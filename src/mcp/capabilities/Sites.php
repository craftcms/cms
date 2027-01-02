<?php

declare(strict_types=1);

namespace craft\mcp\capabilities;

use Craft;
use craft\helpers\StringHelper;
use craft\mcp\attributes\RequiresAdmin;
use craft\mcp\attributes\RequiresAdminChanges;
use craft\models\Site;
use craft\services\Sites as SiteService;
use Illuminate\Support\Arr;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ResourceReadException;
use Mcp\Server\Exception\ToolCallException;

/**
 * @since 5.12.0
 */
class Sites
{
    private const AttributesSchema = [
        'name' => ['type' => 'string', 'description' => 'Site name.'],
        'handle' => ['type' => 'string'],
        'language' => ['type' => 'string', 'description' => 'Site language, such as en-US.'],
        'baseUrl' => ['type' => ['string', 'null'], 'description' => 'Site base URL or alias.'],
        'groupId' => ['type' => 'integer', 'description' => 'Existing site group ID.'],
        'primary' => ['type' => 'boolean', 'description' => 'Whether this is the primary site.'],
        'enabled' => ['type' => ['boolean', 'string'], 'description' => 'Whether the site is enabled.'],
        'hasUrls' => ['type' => 'boolean', 'description' => 'Whether the site has URLs.'],
        'sortOrder' => ['type' => 'integer', 'description' => 'Site sort order.'],
    ];

    public function __construct(private readonly SiteService $sites)
    {
    }

    /** @return array{count: int, sites: list<array<string, mixed>>} */
    #[RequiresAdmin]
    public function list(): array
    {
        $sites = collect($this->sites->getAllSites(true))
            ->map($this->serialize(...))
            ->values();

        return [
            'count' => $sites->count(),
            'sites' => $sites->all(),
        ];
    }

    /** @return array{site: array<string, mixed>} */
    #[RequiresAdmin]
    public function get(
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?string $handle = null,
    ): array {
        if (count(Arr::whereNotNull([$id, $uid, $handle])) !== 1) {
            throw new ToolCallException('Provide exactly one of: id, uid, handle.');
        }

        $site = $this->find($id, $uid, $handle);

        if (!$site) {
            throw new ToolCallException('Site not found.');
        }

        return ['site' => $this->serialize($site)];
    }

    /**
     * @param  array<string, mixed>  $attributes  Native Craft site attributes.
     * @return array{site: array<string, mixed>}
     */
    #[RequiresAdminChanges]
    public function create(
        #[Schema(
            type: 'object',
            properties: self::AttributesSchema,
            additionalProperties: false,
        )]
        array $attributes = [],
    ): array {
        $site = Craft::configure(new Site(), $attributes);

        if (!$this->sites->saveSite($site)) {
            throw new ToolCallException($this->validationErrors($site));
        }

        return ['site' => $this->serialize($site)];
    }

    /**
     * @param  array<string, mixed>  $attributes  Native Craft site attributes to update.
     * @return array{site: array<string, mixed>}
     */
    #[RequiresAdminChanges]
    public function update(
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?string $handle = null,
        #[Schema(
            type: 'object',
            properties: self::AttributesSchema,
            additionalProperties: false,
        )]
        array $attributes = [],
    ): array {
        $site = $this->find($id, $uid, $handle);

        if (!$site) {
            throw new ToolCallException('Site not found.');
        }

        Craft::configure($site, $attributes);

        if (!$this->sites->saveSite($site)) {
            throw new ToolCallException($this->validationErrors($site));
        }

        return ['site' => $this->serialize($site)];
    }

    /**
     * @param  int|null  $transferContentTo  Site ID to transfer content to.
     * @return array{deleted: true}
     */
    #[RequiresAdminChanges]
    public function delete(
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?string $handle = null,
        ?int $transferContentTo = null,
    ): array {
        $site = $this->find($id, $uid, $handle);

        if (!$site) {
            throw new ToolCallException('Site not found.');
        }

        if (!$this->sites->deleteSite($site, $transferContentTo)) {
            throw new ToolCallException('Site could not be deleted.');
        }

        return ['deleted' => true];
    }

    /** @return array{count: int, sites: list<array<string, mixed>>} */
    #[McpResource(
        uri: 'craft://sites',
        name: 'craft-sites',
        title: 'Craft Sites',
        description: 'A JSON list of Craft CMS sites.',
        mimeType: 'application/json',
    )]
    #[RequiresAdmin]
    public function resource(): array
    {
        return $this->list();
    }

    /** @return array{site: array<string, mixed>} */
    #[McpResourceTemplate(
        uriTemplate: 'craft://sites/{site}',
        name: 'craft-sites-get',
        title: 'Craft Site',
        description: 'A JSON Craft CMS site record addressed by site ID, UID, or handle.',
        mimeType: 'application/json',
    )]
    #[RequiresAdmin]
    public function resourceByIdentifier(string $site): array
    {
        $resolved = match (true) {
            ctype_digit($site) => $this->find(id: (int) $site),
            StringHelper::isUUID($site) => $this->find(uid: $site),
            default => $this->find(handle: $site),
        };

        if (!$resolved) {
            throw new ResourceReadException('Site not found.');
        }

        return ['site' => $this->serialize($resolved)];
    }

    private function find(?int $id = null, ?string $uid = null, ?string $handle = null): ?Site
    {
        return collect($this->sites->getAllSites(true))
            ->first(fn (Site $site): bool => match (true) {
                $id !== null => $site->id === $id,
                $uid !== null => $site->uid === $uid,
                $handle !== null => $site->handle === $handle,
                default => false,
            });
    }

    /** @return array<string, mixed> */
    private function serialize(Site $site): array
    {
        return [
            'id' => $site->id,
            'uid' => $site->uid,
            'handle' => $site->handle,
            'name' => $site->getName(),
            'language' => $site->getLanguage(),
            'primary' => $site->primary,
            'enabled' => $site->getEnabled(),
            'hasUrls' => $site->hasUrls,
            'baseUrl' => $site->getBaseUrl(),
        ];
    }

    private function validationErrors(Site $site): string
    {
        return implode("\n", $site->getErrorSummary(true)) ?: 'Site could not be saved.';
    }
}
