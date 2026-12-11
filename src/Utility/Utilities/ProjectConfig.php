<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Http\Controllers\ConfigSyncController;
use CraftCms\Cms\Http\Controllers\Utilities\ProjectConfigController;
use CraftCms\Cms\ProjectConfig\ProjectConfig as ProjectConfigService;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Enums\Alignment;
use CraftCms\Cms\Ui\Enums\Direction;
use CraftCms\Cms\Ui\Enums\Spacing;
use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Form;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use Override;
use Symfony\Component\Yaml\Yaml;

use function CraftCms\Cms\t;

/**
 * ProjectConfig represents a ProjectConfig utility.
 *
 * @since 6.0.0
 */
class ProjectConfig extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('Project Config');
    }

    #[Override]
    public static function id(): string
    {
        return 'project-config';
    }

    #[Override]
    public static function icon(): string
    {
        return 'gear';
    }

    #[Override]
    public static function ui(): Ui
    {
        $projectConfig = app(ProjectConfigService::class);
        $areChangesPending = $projectConfig->areChangesPending(force: true);
        $invert = $areChangesPending
            && ! $projectConfig->readOnly
            && ! $projectConfig->writeYamlAutomatically
            && $projectConfig->get('dateModified') > $projectConfig->get('dateModified', true);
        $yamlExists = $projectConfig->writeYamlAutomatically || $projectConfig->getDoesExternalConfigExist();

        return Ui::make([
            self::section('changes', match (true) {
                ! $yamlExists => t('Generate YAML Files'),
                $invert => t('Update YAML Files'),
                default => t('Apply YAML Changes'),
            }, [
                MarkdownContent::make('changes-description', match (true) {
                    ! $yamlExists => t('Save the loaded project config data to YAML files in your {folder} folder.', [
                        'folder' => '<code>config/project/</code>',
                    ]),
                    $invert => t('Update your project config YAML files to reflect the latest changes in the loaded project config.'),
                    default => t('Apply changes in your project config YAML files to the loaded project config.'),
                })->displayInPane(false),
                ...self::changesNodes($projectConfig, $yamlExists, $areChangesPending, $invert),
            ]),
            ...($projectConfig->readOnly ? [] : [
                self::section('rebuild', t('Rebuild the Config'), [
                    MarkdownContent::make('rebuild-description', t('Rebuild the project config based on the data stored throughout the database.'))->displayInPane(false),
                    self::buttons('rebuild-buttons', [
                        self::submitForm('rebuild-form', action([ProjectConfigController::class, 'rebuild']), t('Rebuild'), 'neutral'),
                    ]),
                ]),
            ]),
            self::section('loaded', t('Loaded Project Config Data'), [
                TemplateContent::make('loaded-config', Html::tag(
                    'craft-pane',
                    Html::tag('pre', Html::tag('code', Html::encode(
                        Yaml::dump($projectConfig->get(), 20, 2, Yaml::DUMP_COMPACT_NESTED_MAPPING),
                    ), ['class' => 'language-yaml'])),
                    ['variant' => 'code', 'aria-label' => t('Loaded Project Config Data')],
                ))->trusted(),
                self::buttons('loaded-buttons', [
                    Button::make('download', t('Download'))
                        ->icon('download')
                        ->url(action([ProjectConfigController::class, 'download']))
                        ->download(),
                ]),
            ]),
        ])->gap(Spacing::XLarge);
    }

    /** @return list<Node> */
    private static function changesNodes(ProjectConfigService $projectConfig, bool $yamlExists, bool $areChangesPending, bool $invert): array
    {
        $discard = action([ProjectConfigController::class, 'discard']);

        if (! $yamlExists) {
            return [self::buttons('changes-buttons', [self::submitForm('generate', $discard, t('Generate'), 'neutral')])];
        }

        if (! $areChangesPending) {
            return [
                Callout::make('changes-none', t('There aren’t any pending project config changes to apply.'))
                    ->variant('success')
                    ->icon('circle-check'),
                self::buttons('changes-buttons', [self::syncForm('reapply', t('Reapply everything'), force: true)]),
            ];
        }

        $confirmDiscard = t('Are you sure you want to discard the pending project config YAML changes?');

        return [
            TemplateContent::make('changes-diff', self::diffHtml($invert))->trusted(),
            Callout::make('changes-note', $invert
                ? t('Make sure you’re not overwriting changes in the YAML files that were made on another environment.')
                : t('Make sure you’ve followed the <a href="{url}" target="_blank">Environment Setup</a> instructions before applying project config YAML changes.', [
                    'url' => 'https://craftcms.com/docs/5.x/system/project-config.html#environment-setup',
                ]))
                ->allowHtml(),
            self::buttons('changes-buttons', $invert
                ? [
                    self::submitForm('update-yaml', $discard, t('Update YAML files'), 'neutral')->confirm($confirmDiscard),
                    self::syncForm('apply-yaml', t('Apply YAML changes'), force: true),
                ]
                : [
                    self::syncForm('apply', t('Apply changes only'), variant: 'neutral'),
                    self::syncForm('reapply', t('Reapply everything'), force: true),
                    ...($projectConfig->readOnly ? [] : [
                        self::submitForm('discard', $discard, t('Discard changes'))->confirm($confirmDiscard),
                    ]),
                ]),
        ];
    }

    /** @param list<Node> $nodes */
    private static function section(string $uid, string $heading, array $nodes): Group
    {
        return Group::make($uid, [Heading::make("$uid-heading", $heading), ...$nodes])->gap(Spacing::Medium);
    }

    /** @param list<Node> $nodes */
    private static function buttons(string $uid, array $nodes): Group
    {
        return Group::make($uid, $nodes)
            ->direction(Direction::Horizontal)
            ->gap(Spacing::Small)
            ->align(Alignment::Center)
            ->wrap();
    }

    private static function submitForm(string $uid, string $action, string $label, ?string $variant = null): Form
    {
        return Form::make($uid, [Button::make("$uid-submit", $label)->variant($variant)->submit()])->action($action);
    }

    private static function syncForm(string $uid, string $label, bool $force = false, string $variant = 'accent'): Form
    {
        return self::submitForm($uid, action([ConfigSyncController::class, 'index']), $label, $variant)
            ->params(['return' => 'utilities/project-config', ...($force ? ['force' => 1] : [])])
            ->navigates();
    }

    /**
     * The pending changes, highlighted as a diff.
     */
    private static function diffHtml(bool $invert): string
    {
        return Html::tag('craft-pane', Html::tag('pre', Html::tag('code', Html::encode(ProjectConfigHelper::diff($invert)), [
            'class' => 'language-diff',
        ])), [
            'variant' => 'code',
            'aria-label' => t('Project config changes'),
        ]);
    }
}
