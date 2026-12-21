<?php

declare(strict_types=1);

namespace craft\mcp\capabilities;

use craft\errors\AssetException;
use craft\errors\FsException;
use craft\helpers\Assets as AssetsHelper;
use craft\mcp\Authorization;
use craft\mcp\McpActor;
use craft\models\VolumeFolder;
use craft\services\Assets as Folders;
use Illuminate\Support\Arr;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;

/**
 * @since 5.12.0
 */
readonly class AssetFolders
{
    private const CriteriaSchema = [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'integer'],
            'uid' => ['type' => 'string', 'format' => 'uuid'],
            'volumeId' => ['type' => 'integer'],
            'parentId' => ['type' => ['integer', 'null'], 'description' => 'Parent folder ID, or null for root folders: one per volume, across all volumes unless volumeId is also given. A volume’s top-level folders have its root folder’s ID as their parentId.'],
            'name' => ['type' => 'string', 'description' => 'Folder name.'],
            'path' => ['type' => 'string', 'description' => 'Folder path.'],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Number of folders to skip.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Maximum number of folders to return.'],
        ],
        'additionalProperties' => false,
    ];

    public function __construct(
        private McpActor $actor,
        private Folders $folders,
    ) {
    }

    /**
     * @param  array<string, mixed>  $criteria  Asset folder query criteria.
     * @return array{count: int, folders: list<array<string, mixed>>}
     */
    #[McpTool(
        name: 'asset_folders_list',
        description: 'Lists Craft CMS asset folders available to the current user.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function list(
        #[Schema(definition: self::CriteriaSchema)]
        array $criteria = [],
    ): array {
        $actor = $this->actor->user();

        // Only pass on the criteria the schema declares; folder criteria such as `order` can contain raw SQL
        $criteria = Arr::only($criteria, array_keys(self::CriteriaSchema['properties']));
        $criteria['limit'] = max(1, min(500, (int)($criteria['limit'] ?? 100)));

        // Folder criteria ignore a null parentId, so match root folders explicitly
        if (array_key_exists('parentId', $criteria) && $criteria['parentId'] === null) {
            $criteria['parentId'] = ':empty:';
        }

        $folders = array_values(array_filter(
            $this->folders->findFolders($criteria),
            static fn (VolumeFolder $folder): bool => Authorization::allows($actor, 'viewContents', $folder),
        ));

        return [
            'count' => count($folders),
            'folders' => array_map($this->serialize(...), $folders),
        ];
    }

    /** @return array{folder: array<string, mixed>} */
    #[McpTool(
        name: 'asset_folders_get',
        description: 'Gets a Craft CMS asset folder by ID or UID.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function get(
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
    ): array {
        $folder = $this->find($id, $uid);

        if (!$folder || !Authorization::allows($this->actor->user(), 'viewContents', $folder)) {
            throw new ToolCallException('Asset folder not found.');
        }

        return ['folder' => $this->serialize($folder)];
    }

    /** @return array{folder: array<string, mixed>} */
    #[McpTool(name: 'asset_folders_create', description: 'Creates a Craft CMS asset folder.')]
    public function create(
        #[Schema(minLength: 1, maxLength: 255)]
        string $name,
        int $parentId,
    ): array {
        $parent = $this->folders->getFolderById($parentId);

        if (!$parent) {
            throw new ToolCallException('Parent asset folder not found.');
        }

        if (!Authorization::allows($this->actor->user(), 'createFolder', $parent)) {
            throw new ToolCallException('You are not authorized to create folders in this volume.');
        }

        $name = AssetsHelper::prepareAssetName($name, false);

        if ($name === '') {
            throw new ToolCallException('Provide an asset folder name.');
        }

        $folder = new VolumeFolder([
            'name' => $name,
            'parentId' => $parent->id,
            'volumeId' => $parent->volumeId,
            'path' => $parent->path . $name . '/',
        ]);

        try {
            $this->folders->createFolder($folder);
        } catch (AssetException|FsException $exception) {
            throw new ToolCallException($exception->getMessage(), previous: $exception);
        }

        return ['folder' => $this->serialize($folder)];
    }

    /** @return array{folder: array<string, mixed>} */
    #[McpTool(
        name: 'asset_folders_update',
        description: 'Renames a Craft CMS asset folder.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    public function update(
        #[Schema(minLength: 1, maxLength: 255)]
        string $name,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
    ): array {
        $folder = $this->find($id, $uid);

        if (!$folder) {
            throw new ToolCallException('Asset folder not found.');
        }

        if (!Authorization::allows($this->actor->user(), 'renameFolder', $folder)) {
            throw new ToolCallException('You are not authorized to rename this asset folder.');
        }

        try {
            $this->folders->renameFolderById((int) $folder->id, $name);
        } catch (AssetException|FsException $exception) {
            throw new ToolCallException($exception->getMessage(), previous: $exception);
        }

        $folder = $this->folders->getFolderById((int) $folder->id);

        if (!$folder) {
            throw new ToolCallException('Asset folder not found after rename.');
        }

        return ['folder' => $this->serialize($folder)];
    }

    /** @return array{deleted: true} */
    #[McpTool(
        name: 'asset_folders_delete',
        description: 'Permanently deletes a folder, its subfolders, and all their asset records. These assets cannot be restored with elements_restore, even when deleteDirectory is false. Defaults to also deleting the directory and its files.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    public function delete(
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        #[Schema(description: 'Whether to delete the directory and files from the volume filesystem. Defaults to true. Setting false preserves files but still permanently deletes the folder and contained asset records.')]
        bool $deleteDirectory = true,
    ): array {
        $folder = $this->find($id, $uid);

        if (!$folder) {
            throw new ToolCallException('Asset folder not found.');
        }

        if (!Authorization::allows($this->actor->user(), 'deleteFolder', $folder)) {
            throw new ToolCallException('You are not authorized to delete this asset folder.');
        }

        $this->folders->deleteFoldersByIds((int) $folder->id, $deleteDirectory);

        return ['deleted' => true];
    }

    private function find(?int $id, ?string $uid): ?VolumeFolder
    {
        if (count(Arr::whereNotNull([$id, $uid])) !== 1) {
            throw new ToolCallException('Provide exactly one of: id, uid.');
        }

        return match (true) {
            $id !== null => $this->folders->getFolderById($id),
            $uid !== null => $this->folders->getFolderByUid($uid),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function serialize(VolumeFolder $folder): array
    {
        return [
            'id' => $folder->id,
            'uid' => $folder->uid,
            'name' => $folder->name,
            'path' => $folder->path,
            'parentId' => $folder->parentId,
            'volumeId' => $folder->volumeId,
            'volumeHandle' => $folder->volumeId ? $folder->getVolume()->handle : null,
        ];
    }
}
