<?php

declare(strict_types=1);

namespace craft\mcp\capabilities;

use Craft;
use craft\elements\Asset;
use craft\elements\conditions\ElementCondition;
use craft\errors\InvalidFsException;
use craft\errors\InvalidSubpathException;
use craft\fields\Assets as AssetsField;
use craft\helpers\DateTimeHelper;
use craft\helpers\Image;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\image\Raster;
use craft\mcp\AssetUploads as McpAssetUploads;
use craft\mcp\Authorization;
use craft\mcp\ElementResourceLinks;
use craft\mcp\elements\adapters\AssetAdapter;
use craft\mcp\McpActor;
use craft\mcp\schema\CustomFieldSchema;
use craft\mcp\serializers\ElementSerializer;
use craft\mcp\Settings;
use craft\models\VolumeFolder;
use craft\services\Assets as AssetService;
use craft\services\Elements;
use craft\services\Fields;
use Mcp\Schema\Content\ImageContent;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Capability\Formatter\ToolResultFormatter;
use Mcp\Server\Exception\ResourceReadException;
use Mcp\Server\Exception\ToolCallException;

/**
 * Asset-specific MCP capabilities: creating assets from files, replacing files, uploads, downloads, viewing images,
 * and transform URLs. Assets are listed and managed through the `elements_*` tools.
 *
 * @since 5.12.0
 */
readonly class Assets
{
    private const CreateAttributesSchema = [
        'type' => 'object',
        'properties' => [
            'title' => ['type' => ['string', 'null'], 'description' => 'Asset title.'],
            'alt' => ['type' => ['string', 'null'], 'description' => 'Alternative text.'],
            'enabled' => ['type' => 'boolean', 'description' => 'Whether the asset is enabled.'],
            'siteId' => ['type' => 'integer', 'description' => 'Site ID for the asset element.'],
        ],
        'additionalProperties' => false,
    ];

    private const FieldsSchema = [
        'type' => 'object',
        'description' => 'Custom field values keyed by field handle. Use elements_field_schema for the applicable schema.',
        'additionalProperties' => true,
    ];

    private const FileSchema = [
        'type' => 'object',
        'description' => 'The file, from exactly one source: download_url, data, path, or upload_id. The filename defaults to file_name, then to the URL or path basename.',
        'properties' => [
            'download_url' => ['type' => 'string', 'format' => 'uri', 'description' => 'Public HTTPS URL to download. Up to 3 redirects are followed.'],
            'data' => ['type' => 'string', 'description' => 'Base64-encoded file contents, or a base64 data URL. Best for small files; use upload_id for larger ones.'],
            'path' => ['type' => 'string', 'description' => 'Absolute path to a file within the Craft project, outside of system directories such as config/, storage/, and vendor/. Only supported by the stdio server (craft mcp/serve).'],
            'upload_id' => ['type' => 'string', 'description' => 'ID from assets_upload_url, after sending the file to its upload_url. Requires file_name or filename.'],
            'file_id' => ['type' => 'string', 'minLength' => 1],
            'mime_type' => ['type' => 'string'],
            'file_name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
        ],
        'additionalProperties' => false,
    ];

    public function __construct(
        private McpActor $actor,
        private AssetAdapter $assetAdapter,
        private AssetService $assets,
        private ElementSerializer $elementSerializer,
        private Elements $elements,
        private Fields $fields,
        private McpAssetUploads $mcpAssetUploads,
        private Settings $settings,
    ) {
    }

    /**
     * @param  array<string, mixed>|string  $transform  Named image transform handle or inline transform parameters.
     * @param  int|null  $siteId  Site ID to load the asset in.
     * @param  string|null  $transformer  Reserved for compatibility; custom transformer selection is unavailable in Craft 5.
     * @return array{url: string, mimeType: string, width: int|null, height: int|null}
     */
    #[McpTool(
        name: 'assets_transform_url',
        description: 'Gets a transformed asset URL for previewing. Accepts a named image transform handle or inline parameters such as width, height, mode, and format. Uses Craft 5 transform generation settings and may return a temporary generation URL.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function transformUrl(
        #[Schema(definition: [
            'anyOf' => [
                ['type' => 'string', 'minLength' => 1],
                ['type' => 'object', 'additionalProperties' => true],
            ],
        ])]
        array | string $transform,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?int $siteId = null,
        ?string $transformer = null,
    ): array {
        $asset = $this->assetAdapter->find($id, $uid, $siteId);

        if (!$asset instanceof Asset || !$this->assetAdapter->canView($this->actor->user(), $asset)) {
            throw new ToolCallException('Asset not found.');
        }

        if ($transformer !== null) {
            throw new ToolCallException('Custom transformer selection is not supported in Craft 5.');
        }

        try {
            $url = $asset->getUrl($transform);
            $width = $asset->getWidth($transform);
            $height = $asset->getHeight($transform);
        } catch (\Throwable $exception) {
            throw new ToolCallException('The asset transform could not be generated.', previous: $exception);
        }

        return [
            // Volumes can have root-relative URLs, which MCP clients can’t resolve
            'url' => $url !== null ? UrlHelper::absoluteUrl($url, $asset->getSite()->getBaseUrl()) : null,
            'mimeType' => $asset->getMimeType($transform),
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    #[McpTool(
        name: 'assets_create',
        description: 'Creates an asset from a file reference. Target exactly one of: folderId, volumeId (its root folder), or fieldId (an Assets field’s default upload location; pass elementId, and attributes.siteId if needed, for the element the field belongs to so dynamic subpaths resolve). Use elements_field_schema to discover custom fields.',
        meta: ['openai/fileParams' => ['file']],
    )]
    public function create(
        #[Schema(definition: self::CreateAttributesSchema)]
        array $attributes = [],
        #[Schema(definition: self::FieldsSchema)]
        array $fields = [],
        #[Schema(definition: self::FileSchema)]
        ?array $file = null,
        #[Schema(minimum: 1)]
        ?int $folderId = null,
        #[Schema(minimum: 1)]
        ?int $volumeId = null,
        #[Schema(minLength: 1, maxLength: 255)]
        ?string $filename = null,
        #[Schema(minimum: 1)]
        ?int $fieldId = null,
        #[Schema(minimum: 1)]
        ?int $elementId = null,
    ): array {
        $actor = $this->actor->user();
        $selectionCondition = null;

        if ($fieldId !== null) {
            if ($folderId !== null || $volumeId !== null) {
                throw new ToolCallException('Provide exactly one of: folderId, volumeId, fieldId.');
            }

            [$folder, $selectionCondition] = $this->fieldUploadFolder($fieldId, $elementId, $attributes['siteId'] ?? null);
        } else {
            if ($elementId !== null) {
                throw new ToolCallException('elementId is only used with fieldId.');
            }

            $folder = $this->assetAdapter->targetFolder($folderId, $volumeId);
        }

        if (!$folder || !$this->canUploadTo($folder)) {
            throw new ToolCallException('You are not authorized to upload assets to this folder.');
        }

        $this->assertAttributes($attributes);

        if (!$file) {
            throw new ToolCallException('Provide a file reference.');
        }

        $asset = new Asset();
        Craft::configure($asset, $attributes);
        $asset->newFolderId = $folder->id;
        $asset->setVolumeId($folder->volumeId);
        $asset->uploaderId = $actor->id;
        $fieldValues = (new CustomFieldSchema())->prepareValues($asset, $fields);
        $asset->setFieldValues($fieldValues);
        $this->assetAdapter->authorizeAssetSave($actor, $asset);

        return $this->mcpAssetUploads->consumeFile($file, $filename, function (string $path, string $filename) use ($actor, $asset, $fieldValues, $folder, $selectionCondition): array {
            $filename = \craft\helpers\Assets::prepareAssetName($filename);
            $tempFolder = $selectionCondition ? $this->assets->getUserTemporaryUploadFolder($actor) : null;
            $staged = $tempFolder && $tempFolder->id !== $folder->id;

            // Like the control panel, stage files for fields with selection conditions in the user’s temporary
            // folder, so rejected files never reach the destination volume
            if ($staged) {
                $filename = $this->assets->getNameReplacementInFolder($filename, $folder->id);
                $asset->newFolderId = $tempFolder->id;
                $asset->setVolumeId($tempFolder->volumeId);
                $asset->title ??= \craft\helpers\Assets::filename2Title(pathinfo($filename, PATHINFO_FILENAME));
                // Drop the dot uniqid() adds, so a file without an extension doesn’t get one when it’s moved
                $extension = pathinfo($filename, PATHINFO_EXTENSION);
                $stagedFilename = str_replace('.', '', uniqid('asset', true)) . ($extension !== '' ? ".$extension" : '');
            }

            $asset->tempFilePath = $path;
            $asset->setFilename($stagedFilename ?? $filename);
            $asset->setMimeType(\craft\helpers\FileHelper::getMimeType($path, checkExtension: false));
            $asset->avoidFilenameConflicts = true;
            $asset->sanitizeOnUpload = true;
            $asset->setScenario(Asset::SCENARIO_CREATE);

            if (!$this->elements->saveElement($asset)) {
                throw new ToolCallException(implode("\n", $asset->getErrorSummary(true)) ?: 'Asset could not be created.');
            }

            if ($selectionCondition) {
                // Match the asset as it will be once it’s moved to its upload location
                $candidate = $asset;

                if ($staged) {
                    $candidate = clone $asset;
                    $candidate->setFilename($filename);
                    $candidate->folderId = $folder->id;
                    $candidate->setVolumeId($folder->volumeId);
                }

                if (!$selectionCondition->matchElement($candidate)) {
                    $this->elements->deleteElement($asset, true);
                    throw new ToolCallException("$filename isn’t selectable for this field.");
                }
            }

            if ($staged) {
                $asset->newFilename = $filename;
                $asset->newFolderId = $folder->id;
                // Fail rather than rename if the checked filename was taken since, so the condition still holds
                $asset->avoidFilenameConflicts = false;
                $asset->setScenario(Asset::SCENARIO_MOVE);

                if (!$this->elements->saveElement($asset)) {
                    $errors = implode("\n", $asset->getErrorSummary(true));
                    $this->elements->deleteElement($asset, true);
                    throw new ToolCallException($errors ?: 'Asset could not be moved to its upload location.');
                }

                // The staged asset was saved with the temporary volume’s field layout, so save its field values now
                if ($fieldValues !== []) {
                    $asset->setVolumeId($folder->volumeId);
                    $asset->setFieldValues($fieldValues);
                    $asset->setScenario(Asset::SCENARIO_DEFAULT);

                    if (!$this->elements->saveElement($asset)) {
                        $errors = implode("\n", $asset->getErrorSummary(true));
                        $this->elements->deleteElement($asset, true);
                        throw new ToolCallException($errors ?: 'Asset could not be created.');
                    }
                }
            }

            return ['asset' => $this->elementSerializer->serialize($asset)];
        });
    }

    #[McpTool(
        name: 'assets_replace',
        description: 'Replaces an existing asset file from a file reference while preserving its ID and references. Adopts the incoming filename, which may change its URL.',
        annotations: new ToolAnnotations(destructiveHint: true),
        meta: ['openai/fileParams' => ['file']],
    )]
    public function replace(
        #[Schema(minimum: 1)]
        int $assetId,
        #[Schema(definition: self::FileSchema)]
        ?array $file = null,
        #[Schema(minLength: 1, maxLength: 255)]
        ?string $filename = null,
    ): array {
        $actor = $this->actor->user();
        $asset = $this->assets->getAssetById($assetId);

        if (!$asset || !Authorization::assetPermission($actor, $asset, 'replaceFiles', 'replacePeerFiles')
            || !$this->assetAdapter->canView($actor, $asset)) {
            throw new ToolCallException('Asset not found or you are not authorized to replace its file.');
        }

        if (!$file) {
            throw new ToolCallException('Provide a file reference.');
        }

        return $this->mcpAssetUploads->consumeFile($file, $filename, function (string $path, string $filename) use ($asset): array {
            $asset->sanitizeOnUpload = true;
            $this->assets->replaceAssetFile($asset, $path, \craft\helpers\Assets::prepareAssetName($filename), \craft\helpers\FileHelper::getMimeType($path, checkExtension: false));

            if ($asset->hasErrors()) {
                throw new ToolCallException(implode("\n", $asset->getErrorSummary(true)) ?: 'The asset file could not be replaced.');
            }

            return ['asset' => $this->elementSerializer->serialize($asset)];
        });
    }

    /**
     * @return array{upload_id: string, upload_url: string, method: string, headers: object, expires_at: string, max_size: int}
     */
    #[McpTool(
        name: 'assets_upload_url',
        description: 'Gets a single-use URL for uploading a local or large file. Send the raw file bytes as the body of a PUT request to upload_url before expires_at, with every header in headers (for example, curl -T ./photo.jpg -H "<name>: <value>" "<upload_url>"), then pass {"upload_id": "...", "file_name": "photo.jpg"} as the file for assets_create or assets_replace. The file name is required, since it can’t be derived from the upload. Pass size, the file’s size in bytes, when you know it; the URL then only accepts a file of that size. Requires permission to save assets in at least one volume.',
    )]
    public function uploadUrl(?int $size = null): array
    {
        return $this->mcpAssetUploads->createUpload($this->actor->user(), $this->tokenUrl('uploads/transfer'), $size);
    }

    /**
     * @return array{url: string, filename: string, mimeType: string|null, size: int|null, expires_at: string}
     */
    #[McpTool(
        name: 'assets_download_url',
        description: 'Gets a single-use URL for downloading an asset’s original file, including from volumes without public URLs, for example with curl -o photo.jpg "<url>". The URL expires at expires_at, or once it’s used. To look at an image, use assets_view.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function downloadUrl(
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
    ): array {
        $actor = $this->actor->user();
        $asset = $this->viewableAsset($id, $uid, null);
        $expiresAt = DateTimeHelper::currentUTCDateTime()->modify('+10 minutes');
        $route = 'assets/download-file';
        $token = Craft::$app->getTokens()->createToken([$route, ['assetId' => $asset->id, 'userId' => $actor->id]], 1, $expiresAt);

        if ($token === false) {
            throw new ToolCallException('Could not create a download URL.');
        }

        return [
            'url' => UrlHelper::urlWithToken($this->tokenUrl($route), $token),
            'filename' => $asset->getFilename(),
            'mimeType' => $asset->getMimeType(),
            'size' => $asset->size,
            'expires_at' => DateTimeHelper::toIso8601($expiresAt),
        ];
    }

    /**
     * @param  list<int>  $ids
     */
    #[McpTool(
        name: 'assets_view',
        description: 'Shows up to 4 image assets, scaled to fit within size pixels, so you can see what they depict: to choose images, write alt text, or place focal points. Returns each asset’s id, title, alt, filename, original width and height, and focal point, then a label and image for each asset in the same order. Works for volumes without public URLs. Other kinds of files return an error; use assets_download_url for them.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function view(
        #[Schema(items: ['type' => 'integer', 'minimum' => 1], minItems: 1, maxItems: 4)]
        array $ids,
        #[Schema(minimum: 1)]
        ?int $siteId = null,
        #[Schema(description: 'Longest side of each image, in pixels. Images are never scaled up.', minimum: 64, maximum: 2048)]
        int $size = 1024,
    ): CallToolResult {
        $assets = [];

        foreach (array_unique($ids) as $id) {
            $asset = $this->viewableAsset($id, null, $siteId);

            if ($asset->kind !== Asset::KIND_IMAGE || !Image::canManipulateAsImage($asset->getExtension())) {
                throw new ToolCallException("Asset $id ({$asset->getFilename()}) isn’t an image that can be shown. Use assets_download_url to get the file.");
            }

            if (strtolower($asset->getExtension()) === 'svg' && Craft::$app->getImages()->getIsGd()) {
                throw new ToolCallException("Asset $id ({$asset->getFilename()}) is an SVG, which can’t be shown without the Imagick image driver. Use assets_download_url to get the file.");
            }

            $assets[] = $asset;
        }

        $data = ['assets' => array_map(fn (Asset $asset): array => [
            'id' => $asset->id,
            'title' => $asset->title,
            'alt' => $asset->alt,
            'filename' => $asset->getFilename(),
            'width' => $asset->getWidth(),
            'height' => $asset->getHeight(),
            'focalPoint' => $asset->getFocalPoint(),
        ], $assets)];
        $content = (new ToolResultFormatter())->format($data);

        foreach ($assets as $asset) {
            $content[] = new TextContent("Asset $asset->id ({$asset->getFilename()}):");
            $content[] = $this->scaledImage($asset, $size);
        }

        return new CallToolResult(content: $content, structuredContent: $data);
    }

    /**
     * Returns an asset the user can view. Without a site ID, the asset can be in any site, preferring the current one,
     * since assets in volumes with custom propagation may not be in the current site.
     */
    private function viewableAsset(?int $id, ?string $uid, ?int $siteId): Asset
    {
        if (($id === null) === ($uid === null)) {
            throw new ToolCallException('Provide exactly one of: id, uid.');
        }

        $asset = Asset::find()
            ->id($id)
            ->uid($uid)
            ->siteId($siteId ?? '*')
            ->preferSites([$siteId ?? Craft::$app->getSites()->getCurrentSite()->id])
            ->unique()
            ->one();

        if (!$asset || !$this->assetAdapter->canView($this->actor->user(), $asset)) {
            throw new ToolCallException('Asset ' . ($id ?? $uid) . ' not found.');
        }

        return $asset;
    }

    /** Returns a copy of an image asset scaled to fit within a square, as PNG, or as JPEG for JPEGs. */
    private function scaledImage(Asset $asset, int $size): ImageContent
    {
        $jpeg = in_array(strtolower($asset->getExtension()), ['jpg', 'jpeg'], true);
        $source = null;
        $target = Craft::$app->getPath()->getTempPath() . '/' . StringHelper::UUID() . ($jpeg ? '.jpg' : '.png');

        try {
            $source = $asset->getCopyOfFile();
            // Rasterizes SVGs at the requested size
            $image = Craft::$app->getImages()->loadImage($source, true, $size);

            if ($image instanceof Raster) {
                $image->disableAnimation();
            }

            $image->scaleToFit($size, $size, false);
            $image->saveAs($target);

            return new ImageContent(base64_encode(file_get_contents($target)), $jpeg ? 'image/jpeg' : 'image/png');
        } catch (\Throwable $exception) {
            throw new ToolCallException("Asset $asset->id ({$asset->getFilename()}) couldn’t be shown as an image.", previous: $exception);
        } finally {
            foreach ([$source, $target] as $path) {
                if ($path !== null && is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    /**
     * Returns a URL that reaches Craft, for a token to route to an action. Over HTTP, that’s the MCP server’s own URL,
     * which the client can already reach.
     */
    private function tokenUrl(string $action): string
    {
        if (!Craft::$app->getRequest()->getIsConsoleRequest()) {
            return $this->settings->url($this->settings->route);
        }

        // Console URLs are built without a host or the site's subdirectory, so the stdio server uses the site's base
        // URL. The token routes the request whatever the path, but the path can't be the base URL itself, since nginx
        // only serves directory indexes for GET, HEAD, and POST requests. With rewrites, an action path reaches the
        // front controller even when the base URL has a path of its own, such as a language prefix. Without them,
        // the base URL must be the web root, where the front controller is.
        $baseUrl = UrlHelper::baseSiteUrl();

        if (!UrlHelper::isAbsoluteUrl($baseUrl)) {
            throw new ToolCallException('Upload and download URLs over stdio require the site to have an absolute base URL.');
        }

        $general = Craft::$app->getConfig()->getGeneral();
        $path = $general->omitScriptNameInUrls ? "$general->actionTrigger/$action" : 'index.php';

        return rtrim($baseUrl, '/') . "/$path";
    }

    /**
     * Resolves an Assets field’s default upload location, the same way the control panel does when uploading
     * files to the field.
     *
     * @return array{VolumeFolder, ElementCondition|null}
     */
    private function fieldUploadFolder(int $fieldId, ?int $elementId, ?int $siteId): array
    {
        $field = $this->fields->getFieldById($fieldId);

        if (!$field instanceof AssetsField) {
            throw new ToolCallException('fieldId must be the ID of an Assets field.');
        }

        // Check the field’s volume before resolving its dynamic path, which can create folders
        $volume = $field->_volumeBySourceKey($field->restrictLocation ? $field->restrictedLocationSource : $field->defaultUploadLocationSource);

        if ($volume && !$this->actor->user()->can("saveAssets:$volume->uid")) {
            throw new ToolCallException('You are not authorized to upload assets to this folder.');
        }

        $element = null;

        if ($elementId !== null) {
            $element = $this->elements->getElementById($elementId, null, $siteId);

            if (!$element || !Authorization::allows($this->actor->user(), 'view', $element)) {
                throw new ToolCallException('Element not found.');
            }
        }

        try {
            $folder = $this->assets->getFolderById($field->resolveDynamicPathToFolderId($element));
        } catch (InvalidFsException|InvalidSubpathException $exception) {
            throw new ToolCallException($exception->getMessage(), previous: $exception);
        }

        $condition = $field->getSelectionCondition();

        if ($condition instanceof ElementCondition) {
            $condition->referenceElement = $element;
        } else {
            $condition = null;
        }

        return [$folder, $condition];
    }

    /** Whether the actor may upload to a folder, which may be their temporary upload folder. */
    private function canUploadTo(VolumeFolder $folder): bool
    {
        if (!$folder->volumeId) {
            return $folder->id === $this->assets->getUserTemporaryUploadFolder($this->actor->user())->id;
        }

        return Authorization::allows($this->actor->user(), 'uploadAsset', $folder);
    }

    private function assertAttributes(array $attributes): void
    {
        $errors = (new \Mcp\Server\Capability\Discovery\SchemaValidator())->validateAgainstJsonSchema($attributes ?: (object) [], self::CreateAttributesSchema);

        if ($errors !== []) {
            throw new ToolCallException('Invalid asset attributes.');
        }
    }

    /** @return array{asset: array<string, mixed>} */
    #[McpResourceTemplate(
        uriTemplate: ElementResourceLinks::Templates[Asset::class],
        name: 'craft-assets-get',
        title: 'Craft Asset',
        description: 'A JSON Craft CMS asset record addressed by element ID and site ID.',
        mimeType: 'application/json',
    )]
    public function resourceByIdAndSite(int $id, int $siteId): array
    {
        $asset = $this->elements->getElementById($id, Asset::class, $siteId, [
            'status' => [Asset::STATUS_ENABLED, Asset::STATUS_DISABLED, Asset::STATUS_ARCHIVED],
            'trashed' => null,
        ]);

        if (!$asset || !Authorization::allows($this->actor->user(), 'view', $asset)) {
            throw new ResourceReadException('Asset not found.');
        }

        return ['asset' => $this->elementSerializer->serialize($asset)];
    }
}
