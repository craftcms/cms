<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Capabilities;

use Closure;
use CraftCms\Cms\Mcp\Attributes\RequiresAdmin;
use CraftCms\Cms\Mcp\Attributes\RequiresAdminChanges;
use CraftCms\Cms\Mcp\SensitiveValues;
use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\ProjectConfig\ProjectConfig as ProjectConfigService;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Diff;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use SensitiveParameter;

/**
 * @since 6.0.0
 */
readonly class ProjectConfig
{
    public function __construct(
        private ProjectConfigService $projectConfig,
        private SensitiveValues $sensitiveValues,
        private ChannelTypes $channelTypes,
    ) {}

    /** @return array{path: string|null, external: bool, value: mixed} */
    #[McpTool(
        name: 'project_config_get',
        description: 'Gets a loaded or external Craft CMS project config value by path. Omit the path to return the full config.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function get(?string $path = null, bool $external = false): array
    {
        $value = $this->redactChannelSettings($this->projectConfig->get($path, $external), $path ?? '', $external);

        return [
            'path' => $path,
            'external' => $external,
            'value' => $this->sensitiveValues->redact(is_array($value) ? ProjectConfigHelper::cleanupConfig($value) : $value, $path ?? ''),
        ];
    }

    /** @return array{status: array<string, mixed>} */
    #[McpTool(
        name: 'project_config_status',
        description: 'Returns Craft CMS project config status, including pending YAML changes and write issues.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function status(?string $path = null): array
    {
        $schemaIssues = [];
        $pendingChanges = $this->projectConfig->getPendingChanges();

        return ['status' => [
            'path' => $path,
            'externalConfigExists' => $this->projectConfig->getDoesExternalConfigExist(),
            'changesPending' => $this->changesPending($path, $pendingChanges),
            'pendingChanges' => $pendingChanges,
            'isApplyingExternalChanges' => $this->projectConfig->isApplyingExternalChanges(),
            'hadFileWriteIssues' => $this->projectConfig->getHadFileWriteIssues(),
            'schemaVersionsCompatible' => $this->projectConfig->getAreConfigSchemaVersionsCompatible($schemaIssues),
            'schemaIssues' => $schemaIssues,
            'appliedChanges' => $this->appliedChanges(),
        ]];
    }

    /** @return array{invert: bool, diff: string} */
    #[McpTool(
        name: 'project_config_diff',
        description: 'Returns a diff of pending Craft CMS project config YAML changes.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function diff(bool $invert = false): array
    {
        // Each distinct credential gets its own placeholder, so a rotated one still shows as changed, even when the new
        // value is as long as the old one.
        $placeholders = [];
        $masks = [];
        $placeholder = function (#[SensitiveParameter] string $value) use (&$placeholders, &$masks): string {
            if (! isset($placeholders[$value])) {
                $token = '__redacted'.count($placeholders).'__';
                $placeholders[$value] = $token;
                $masks[$token] = str_repeat('•', mb_strlen($value));
            }

            return $placeholders[$value];
        };

        $current = $this->redactChannelSettings(ProjectConfigHelper::cleanupConfig($this->projectConfig->get()), '', false, $placeholder);
        $pending = $this->redactChannelSettings(ProjectConfigHelper::cleanupConfig($this->projectConfig->get(null, true)), '', true, $placeholder);
        $diff = $invert ? Diff::diff($pending, $current) : Diff::diff($current, $pending);

        return [
            'invert' => $invert,
            'diff' => $this->sensitiveValues->redactYaml(strtr($diff, $masks)),
        ];
    }

    /** @return array{applied: true, appliedChanges: list<array{added?: array<string, mixed>, removed?: array<string, mixed>, message?: string}>} */
    #[McpTool(
        name: 'project_config_apply',
        description: 'Applies external YAML to loaded project config and its database configuration. Read project_config_status and project_config_diff first to identify pending changes and schema compatibility. Applying can remove configuration and content; authorization must cover those effects. Inspect appliedChanges and read status again to confirm the requested changes were applied.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresAdminChanges]
    public function apply(): array
    {
        $this->projectConfig->applyExternalChanges();

        return [
            'applied' => true,
            'appliedChanges' => $this->appliedChanges(),
        ];
    }

    /** @return array{written: true, forced: bool, hadFileWriteIssues: bool} */
    #[McpTool(
        name: 'project_config_write',
        description: 'Writes loaded project config to YAML files, overwriting external configuration. Read project_config_status and project_config_diff first to identify YAML changes that would be overwritten; authorization must cover that effect. Use apply instead when external YAML should update the database. Inspect hadFileWriteIssues and read status again to confirm the write.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresAdminChanges]
    public function write(bool $force = false): array
    {
        $this->projectConfig->writeYamlFiles($force);

        return [
            'written' => true,
            'forced' => $force,
            'hadFileWriteIssues' => $this->projectConfig->getHadFileWriteIssues(),
        ];
    }

    /** @return array{rebuilt: true} */
    #[McpTool(
        name: 'project_config_rebuild',
        description: 'Rebuilds the loaded project config from what’s stored in the database, as the Project Config utility does, and writes it to the YAML files when they’re written automatically. Use it when project config has fallen out of sync with the database.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresAdmin]
    public function rebuild(): array
    {
        if ($this->projectConfig->readOnly) {
            throw new ToolCallException('Rebuilding the project config is not allowed while it’s in read-only mode.');
        }

        $this->projectConfig->rebuild();

        return ['rebuilt' => true];
    }

    /** @return list<array{added?: array<string, mixed>, removed?: array<string, mixed>, message?: string}> */
    private function appliedChanges(): array
    {
        $changes = $this->projectConfig->getAppliedChanges();

        // Each change's values are redacted by the channel types they name, since the types may have changed since.
        foreach ($changes as &$change) {
            foreach (['added', 'removed'] as $kind) {
                if (! isset($change[$kind])) {
                    continue;
                }

                $snapshot = [];

                foreach ($change[$kind] as $path => $value) {
                    Arr::set($snapshot, (string) $path, $value);
                }

                $snapshot = $this->redactChannelSettings($snapshot, '', null);

                foreach (array_keys($change[$kind]) as $path) {
                    $change[$kind][$path] = Arr::get($snapshot, (string) $path);
                }
            }
        }

        unset($change);

        return $this->sensitiveValues->redact($changes);
    }

    /**
     * Redacts the notification channel settings within a project config value that the channels’ types say hold
     * credentials. Key names alone don’t reveal these, such as a Slack webhook URL.
     *
     * @param  bool|null  $external  Whether to look up types the value leaves out in the external config, or `null` to
     *                               mask every setting of channels whose type the value leaves out.
     * @param  (Closure(string): string)|null  $mask
     */
    private function redactChannelSettings(#[SensitiveParameter] mixed $value, string $path, ?bool $external = false, ?Closure $mask = null): mixed
    {
        $channelsPath = ProjectConfigService::PATH_NOTIFICATIONS.'.channels';
        $tree = $value;

        foreach (array_reverse($path === '' ? [] : explode('.', $path)) as $segment) {
            $tree = [$segment => $tree];
        }

        $channels = Arr::get($tree, $channelsPath);

        if (! is_array($channels)) {
            return $value;
        }

        foreach ($channels as $handle => $channel) {
            if (is_array($channel) && is_array($channel['settings'] ?? null)) {
                $type = $channel['type'] ?? ($external !== null ? $this->projectConfig->get("$channelsPath.$handle.type", $external) : null);
                Arr::set($tree, "$channelsPath.$handle.settings", $this->channelTypes->redactSettings((string) $type, $channel['settings'], $mask));
            }
        }

        return $path === '' ? $tree : Arr::get($tree, $path);
    }

    /**
     * @param  array{newItems: list<string>, removedItems: list<string>, changedItems: list<string>}  $pendingChanges
     */
    private function changesPending(?string $path, array $pendingChanges): bool
    {
        if ($path === null) {
            return array_filter($pendingChanges) !== [];
        }

        return ProjectConfigHelper::encodeValueAsString($this->projectConfig->get($path))
            !== ProjectConfigHelper::encodeValueAsString($this->projectConfig->get($path, true));
    }
}
