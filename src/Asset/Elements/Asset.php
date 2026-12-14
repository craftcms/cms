<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Elements;

use Closure;
use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Asset\Actions\AnalyzeImages;
use CraftCms\Cms\Asset\Actions\DeleteAssets;
use CraftCms\Cms\Asset\Analysis\Data\ImageAnalysis;
use CraftCms\Cms\Asset\Analysis\ImageAnalyzer;
use CraftCms\Cms\Asset\Analysis\Tasks\TagImage;
use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Concerns\LegacyConstants;
use CraftCms\Cms\Asset\Conditions\AssetCondition;
use CraftCms\Cms\Asset\Data\AssetTransformResult;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Enums\AssetFileChange;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Asset\Enums\ImageOrientation;
use CraftCms\Cms\Asset\Enums\ImageType;
use CraftCms\Cms\Asset\Events\AssetFileChanged;
use CraftCms\Cms\Asset\Events\AssetFileHandling;
use CraftCms\Cms\Asset\Events\AssetUrlDefined;
use CraftCms\Cms\Asset\Events\AssetUrlResolving;
use CraftCms\Cms\Asset\Exceptions\AssetException;
use CraftCms\Cms\Asset\Exceptions\AssetTransformException;
use CraftCms\Cms\Asset\Exceptions\FileException;
use CraftCms\Cms\Asset\Exceptions\ImageTransformException;
use CraftCms\Cms\Asset\Exceptions\VolumeException;
use CraftCms\Cms\Asset\ImageDuplicates;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Asset\Validation\Rules\AssetLocationRule;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\AssetsConfig;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\FormFields;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Actions\ClientAction;
use CraftCms\Cms\Element\Actions\DeleteForSite;
use CraftCms\Cms\Element\Actions\Restore;
use CraftCms\Cms\Element\Attributes\ElementProperty;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\CurrentElementIndex;
use CraftCms\Cms\Element\Data\EagerLoadPlan;
use CraftCms\Cms\Element\Data\Thumb;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementAttributeRenderer;
use CraftCms\Cms\Element\Enums\ElementActionContext;
use CraftCms\Cms\Element\Enums\ElementPropertyType;
use CraftCms\Cms\Element\Enums\MenuItemType;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\Exceptions\QueryAbortedException;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Filesystem\Data\UploadedFile;
use CraftCms\Cms\Filesystem\Exceptions\FilesystemException;
use CraftCms\Cms\Gql\Attributes\Gql;
use CraftCms\Cms\Gql\Interfaces\Elements\Asset as AssetInterface;
use CraftCms\Cms\Http\Requests\ElementRequest;
use CraftCms\Cms\Http\ViewModels\AssetEditViewModel;
use CraftCms\Cms\Image\Blurhash;
use CraftCms\Cms\Image\ColorGrid;
use CraftCms\Cms\Image\ColorNames;
use CraftCms\Cms\Image\Data\ImageColors;
use CraftCms\Cms\Image\Data\ImageMetadata;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Image\ImageHash;
use CraftCms\Cms\Image\ImageHelper;
use CraftCms\Cms\Image\ImageTransformHelper;
use CraftCms\Cms\Mcp\Attributes\Mcp;
use CraftCms\Cms\Search\SearchQuery;
use CraftCms\Cms\Search\SearchQueryTerm;
use CraftCms\Cms\Search\SearchQueryTermGroup;
use CraftCms\Cms\Shared\Exceptions\NotSupportedException;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Assets as AssetsService;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Images;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\Facades\Search;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Template;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Translation\Formatter;
use CraftCms\Cms\Twig\Attributes\AllowedInSandbox;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\User\Elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTimeInterface;
use Exception;
use GraphQL\Type\Definition\Type;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Imagick;
use InvalidArgumentException;
use League\Flysystem\MountManager;
use League\Flysystem\UnableToDeleteFile;
use Override;
use RuntimeException;
use Stringable;
use Throwable;
use Twig\Markup;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * @property int|null $height the image height
 * @property int|null $width the image width
 * @property int|null $volumeId the volume ID
 * @property string $filename the filename (with extension)
 * @property string|array{x: float, y: float}|null $focalPoint the focal point represented as an array with `x` and `y` keys, or null if it’s not an image
 * @property-read Markup|null $img an `<img>` tag based on this asset
 * @property-read VolumeFolder $folder the asset’s volume folder
 * @property-read Volume $volume the asset’s volume
 * @property-read bool $hasFocalPoint whether a user-defined focal point is set on the asset
 * @property-read string $extension the file extension
 * @property-read string $path the asset's path in the volume
 * @property-write string $transformSource
 * @property-read null|string $dimensions
 * @property-read string $copyOfFile
 * @property-read string[] $cacheTags
 * @property-read string $contents
 * @property-read bool $hasCheckeredThumb
 * @property-read bool $supportsImageEditor
 * @property-read list<array{label: string, url: string}> $previewTargets
 * @property-read string $titleTranslationKey
 * @property-read null|string $titleTranslationDescription
 * @property-read string $dataUrl
 * @property-read bool $isTitleTranslatable
 * @property-read string $previewHtml
 * @property-read string $imageTransformSourcePath
 * @property User|null $uploader
 * @property-read resource $stream
 * @property-read string $gqlTypeName
 * @property-read string|null $mimeType the file’s MIME type, if it can be determined
 *
 * @phpstan-type TransformConfig array<string, bool|float|int|string|array<string, bool|float|int|string|null>|null>
 * @phpstan-type SourcePathInfo array{uri: string, folderId: int, hasChildren: bool, canView: bool, canCreate: bool, canMoveSubItems: bool, key: string, label: string, icon?: string, handle?: string|null, criteria?: array{folderId: int|null}, canRename?: bool, canMove?: bool, canDelete?: bool}
 * @phpstan-type SourceInfo array{key: string, label: string|null, hasThumbs: bool, criteria: array{folderId: int|null, uploaderId?: int|null}, defaultSort: array{string, string}, defaultSourcePath: list<SourcePathInfo>|null, data: array{volume-handle: string|false, folder-id: int|null, can-upload: bool, can-move-to: bool, can-move-peer-files-to?: bool}}
 *
 * @phpstan-import-type EagerLoadingMap from ElementInterface
 *
 * @since 6.0.0
 */
#[Ruleset(AssetRules::class)]
class Asset extends Element
{
    use LegacyConstants;

    // Location error codes
    // -------------------------------------------------------------------------

    public const string ERROR_DISALLOWED_EXTENSION = 'disallowed_extension';

    public const string ERROR_FILENAME_CONFLICT = 'filename_conflict';

    /** The width and height of the image that covers element cards, from {@see getCardCoverUrl()}. */
    public const array CARD_COVER_SIZE = [800, 600];

    /** How many times the color grid is scaled up for {@see getPlaceholderDataUrl()}. */
    private const int PLACEHOLDER_SCALE = 3;

    /**
     * @var bool Whether this asset represents a folder.
     *
     * @internal
     */
    #[AllowedInSandbox]
    public bool $isFolder = false;

    /**
     * @var list<array<string, bool|int|string|null>>|null The source path, if this represents a folder.
     *
     * @internal
     */
    #[AllowedInSandbox]
    public ?array $sourcePath = null;

    /**
     * @var int|null Folder ID
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::Id, 'The ID of the folder that the asset belongs to.', readable: true, nonNull: true)]
    #[Gql(write: false)]
    #[Mcp(hint: 'Changing it moves the file.')]
    public ?int $folderId = null;

    /**
     * @var int|null The ID of the user who first added this asset (if known)
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::Id, 'The ID of the user who first added the asset, if known.', nullable: true, readable: true)]
    #[Gql(Gql::CanQueryAllUsers)]
    #[Mcp(hint: 'Null marks it unknown. Changing it requires permission to save other users’ assets in the volume.')]
    public ?int $uploaderId = null;

    /**
     * @var string|null Folder path
     */
    #[AllowedInSandbox]
    public ?string $folderPath = null;

    /**
     * @var string|null Kind
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The file kind.', readable: true, writable: false, nonNull: true)]
    public ?string $kind = null;

    /**
     * @var string|null Alternative text
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'Alternative text for the asset.', nullable: true, readable: true)]
    public ?string $alt = null;

    /**
     * @var int|null Size
     */
    #[AllowedInSandbox]
    public ?int $size = null;

    /**
     * @var ImageAnalysis|null What was found in the image: its colors, and its keywords and the text in it, or `null`
     *                         if it’s not an image, or nothing has been found yet
     *
     * Colors are sampled from the file whenever a new one is uploaded or indexed, and keywords and text are found by
     * the “Tag images” AI task, so it isn’t settable from requests.
     *
     * @see Images::colors()
     * @see TagImage
     */
    #[AllowedInSandbox]
    public ?ImageAnalysis $analysis = null {
        /** @param ImageAnalysis|array<array-key, mixed>|string|null $value */
        set(ImageAnalysis|array|string|null $value) {
            if (is_string($value)) {
                $value = Json::decodeIfJson($value);
            }

            $this->analysis = match (true) {
                $value instanceof ImageAnalysis, $value === null => $value,
                is_array($value) => ImageAnalysis::fromArray($value),
                default => null,
            };
        }
    }

    /**
     * @var string|null The start of a text file’s contents, an empty string if it has nothing to show, or `null` if
     *                  it isn’t a text file or hasn’t been read yet
     *
     * Read from the file whenever a new one is uploaded or indexed, so it isn’t settable from requests. Asset queries
     * don’t load it, so it’s only known once it’s been set; it’s only saved then, too.
     *
     * @see AssetsHelper::previewText()
     *
     * @internal
     */
    public ?string $previewText = null {
        set {
            $this->previewText = $value;
            $this->previewTextChanged = true;
        }
    }

    /**
     * Whether {@see $previewText} has been set since the asset was loaded, and should be saved.
     */
    private bool $previewTextChanged = false;

    /**
     * @var bool Whether the file was moved to the trashed asset disk when the asset was soft-deleted, so it can be put
     *           back if the asset is restored
     *
     * @see AssetsConfig::$trashDisk
     */
    #[AllowedInSandbox]
    public bool $trashedFileExists = false;

    /**
     * @var DateTimeInterface|null Date modified
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::DateTime, 'The date the asset file was last modified.', readable: true, writable: false)]
    public ?DateTimeInterface $dateModified = null;

    /**
     * @var string|null New file location
     */
    #[AllowedInSandbox]
    public ?string $newLocation = null;

    /**
     * @var string|null Location error code
     *
     * @see AssetLocationRule
     */
    #[AllowedInSandbox]
    public ?string $locationError = null;

    /**
     * @var string|null New filename
     */
    public ?string $newFilename = null;

    /**
     * @var int|null New folder ID
     */
    #[ElementProperty(ElementPropertyType::Id, 'The ID of the folder to move the asset to.')]
    #[Mcp(create: false, update: false)]
    public ?int $newFolderId = null;

    /**
     * @var string|null The temp file path
     */
    public ?string $tempFilePath = null;

    /** The staged upload, before it has been promoted into its volume. */
    public ?UploadedFile $uploadSource = null;

    /**
     * What was already read from the incoming file, such as by the browser that uploaded it: its colors, difference
     * hash, and embedded metadata, which are stored in place of reading the file again. Its hash is only used alongside
     * its colors, and anything else in it is ignored.
     */
    public ?ImageAnalysis $uploadAnalysis = null;

    /**
     * The metadata read from the incoming file before it was cleaned.
     */
    private ?ImageMetadata $_uploadMetadata = null;

    /**
     * @var ImageMetadata|null An uploaded image’s metadata, for filling in the asset’s other sites once it’s been saved to them
     */
    private ?ImageMetadata $_otherSitesMetadata = null;

    /**
     * The width and height of a staged image that wasn't downloaded, read from the start of its file.
     *
     * @var array{int, int}|null
     */
    private ?array $_uploadDimensions = null;

    /**
     * @var bool Whether the asset should avoid filename conflicts when saved.
     */
    public bool $avoidFilenameConflicts = false;

    /**
     * @var string|null The suggested filename in case of a conflict.
     */
    public ?string $suggestedFilename = null;

    /**
     * @var string|null The filename that was used that caused a conflict.
     */
    public ?string $conflictingFilename = null;

    /**
     * @var bool Whether the asset was deleted along with its volume
     *
     * @see beforeDelete()
     */
    public bool $deletedWithVolume = false;

    /**
     * @var bool Whether the associated file should be preserved if the asset record is deleted.
     *
     * @see beforeDelete()
     * @see afterDelete()
     */
    public bool $keepFileOnDelete = false;

    /** A move will overwrite this file. Keep its trash copy, but never unlink the replacement. */
    public bool $replaceFileOnDelete = false;

    /**
     * Whether the asset is in the trash and its file already left its volume, so deleting it again shouldn’t touch
     * whatever file is at its path now.
     *
     * @see beforeDelete()
     */
    private bool $fileGoneWithTrash = false;

    /**
     * @var bool|null Whether the associated file should be sanitized on upload, if it's an image. Defaults to `true`,
     *                unless it’s a control panel request and the `assets.sanitizeCpImageUploads` config setting is disabled.
     *
     * @see afterSave()
     */
    public ?bool $sanitizeOnUpload = null;

    /**
     * @var int|null Volume ID
     */
    private ?int $_volumeId = null;

    /**
     * @var string Filename
     */
    private string $_filename;

    private ?string $_mimeType = null;

    /**
     * @var int|null Width
     */
    private ?int $_width = null;

    /**
     * @var int|null Height
     */
    private ?int $_height = null;

    /**
     * @var array{x: float, y: float}|null Focal point
     */
    private ?array $_focalPoint = null;

    /** @var array{list<list<string>>, string}|null The color grid {@see getPlaceholderDataUrl()} last painted, and its data URL */
    private ?array $_placeholder = null;

    private ?Volume $_volume = null;

    private ?User $_uploader = null;

    private ?int $_oldVolumeId = null;

    private ?int $_oldFolderId = null;

    public function __construct($config = [])
    {
        parent::__construct($config);

        if (isset($this->alt)) {
            $this->alt = trim($this->alt);
        }

        $this->_oldVolumeId = $this->_volumeId;
        $this->_oldFolderId = $this->folderId;
    }

    #[Override]
    public static function displayName(): string
    {
        return self::isFolderIndex() ? t('Folder') : t('Asset');
    }

    #[Override]
    public static function objectTemplateSuggestions(): array
    {
        return [
            ...parent::objectTemplateSuggestions(),
            'filename' => t('Filename'),
            'extension' => t('File Extension'),
            'kind' => t('File Kind'),
            'width' => t('Image Width'),
            'height' => t('Image Height'),
            'alt' => t('Alternative Text'),
            'volume.handle' => t('Volume Handle'),
            'uploader.username' => t('Uploader Username'),
        ];
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('asset');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Assets');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('assets');
    }

    public static function refHandle(): string
    {
        return 'asset';
    }

    #[Override]
    public static function editViewModelClass(): string
    {
        return AssetEditViewModel::class;
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return true;
    }

    #[Override]
    public static function hasThumbs(): bool
    {
        return true;
    }

    #[Override]
    public static function isLocalized(): bool
    {
        return true;
    }

    /** @return list<int|array{siteId: int, propagate: bool}> */
    #[Override]
    public function getSupportedSites(): array
    {
        $siteIds = parent::getSupportedSites();

        if ($this->getVolume()->propagationMethod !== PropagationMethod::Custom) {
            return $siteIds;
        }

        // Figure out which sites the asset is currently saved in
        $currentSites = [];
        $sourceIds = array_filter([$this->id, $this->duplicateOf->id ?? null]);

        if (! empty($sourceIds)) {
            $currentSites = array_flip(DB::table(Table::ELEMENTS_SITES)
                ->whereIn('elementId', $sourceIds)
                ->pluck('siteId')
                ->all());
        }

        return array_map(fn (int $siteId) => [
            'siteId' => $siteId,
            // Only actually propagate to this site if it's the current site, or the asset has been assigned
            // a status for this site, or the asset already exists for this site
            'propagate' => (
                $siteId === $this->siteId ||
                $this->getEnabledForSite($siteId) !== null ||
                isset($currentSites[$siteId])
            ),
        ], $siteIds);
    }

    /** @return AssetQuery<self> */
    #[Override]
    public static function find(): AssetQuery
    {
        return new AssetQuery;
    }

    /**
     * @return AssetCondition
     */
    #[Override]
    public static function createCondition(): ElementConditionInterface
    {
        return new AssetCondition(self::class);
    }

    /** @return array{elementType?: class-string<ElementInterface>, map: list<array{elementType?: class-string<ElementInterface>, source: int, target: int}>, criteria?: array<string, bool|int|string|null>, createElement?: callable}|list<array{elementType?: class-string<ElementInterface>, map: list<array{elementType?: class-string<ElementInterface>, source: int, target: int}>, criteria?: array<string, bool|int|string|null>, createElement?: callable}>|false|null */
    #[Override]
    public static function eagerLoadingMap(array $sourceElements, string $handle): array|null|false
    {
        if ($handle === 'uploader') {
            // Get the source element IDs
            $sourceElementIds = array_map(fn (ElementInterface $element) => $element->id, $sourceElements);

            $map = DB::table(Table::ASSETS)
                ->select(['id as source', 'uploaderId as target'])
                ->whereIn('id', $sourceElementIds)
                ->whereNotNull('uploaderId')
                ->get()
                ->map(fn (object $row) => (array) $row)
                ->all();

            return [
                'elementType' => User::class,
                'map' => $map,
            ];
        }

        return parent::eagerLoadingMap($sourceElements, $handle);
    }

    #[Override]
    public function setEagerLoadedElements(string $handle, array $elements, EagerLoadPlan $plan): void
    {
        switch ($plan->handle) {
            case 'uploader':
                /** @var User|null $uploader */
                $uploader = $elements[0] ?? null;
                $this->setUploader($uploader);
                break;
            default:
                parent::setEagerLoadedElements($handle, $elements, $plan);
        }
    }

    /**
     * Returns the GraphQL type name that assets should use, based on their volume.
     */
    public static function gqlTypeName(Volume $volume): string
    {
        return sprintf('%s_Asset', $volume->handle);
    }

    #[Override]
    public static function baseGqlType(): Type
    {
        return AssetInterface::getType();
    }

    /** @return list<string> */
    #[Override]
    public static function gqlScopesByContext(mixed $context): array
    {
        return ['volumes.'.$context->uid];
    }

    /** @return list<SourceInfo> */
    /**
     * `assets/{volume handle}`, matching the folder URIs
     * {@see VolumeFolder::getSourcePathInfo()} hands the index.
     */
    #[Override]
    public static function sourceCpUri(array $source, ?string $page = null): ?string
    {
        // Only a volume's root folder carries a handle — a nested folder sets
        // this to `false`, and is reached through the index rather than by a
        // URL of its own.
        $handle = $source['data']['volume-handle'] ?? null;

        if (! is_string($handle) || $handle === '') {
            return null;
        }

        return 'assets/'.$handle;
    }

    #[Override]
    protected static function defineSources(string $context): array
    {
        $sources = [];
        $forNavigation = $context === ElementSources::CONTEXT_NAVIGATION;
        $user = $forNavigation ? null : currentUserElement();
        $volumeIds = in_array($context, [ElementSources::CONTEXT_INDEX, ElementSources::CONTEXT_RESTRICTED_MODAL, ElementSources::CONTEXT_NAVIGATION])
            ? Volumes::getViewableVolumeIds()
            : Volumes::getAllVolumeIds();

        foreach ($volumeIds as $volumeId) {
            $folder = Folders::getRootFolderByVolumeId($volumeId);

            if ($forNavigation) {
                $volume = $folder->getVolume();
                $sources[] = [
                    'key' => "volume:$volume->uid",
                    'label' => t($folder->name, category: 'site'),
                    'data' => ['volume-handle' => $volume->handle],
                ];

                continue;
            }

            $sources[] = self::_assembleSourceInfoForFolder($folder, $user);
        }

        // Add the Temporary Uploads location
        if (
            $context !== ElementSources::CONTEXT_SETTINGS &&
            ! app()->runningInConsole()
        ) {
            $source = [
                'key' => 'temp',
                'label' => t('Temporary Uploads'),
                'data' => ['volume-handle' => false],
            ];

            if ($forNavigation) {
                $sources[] = $source;

                return $sources;
            }

            $temporaryUploadFolder = AssetsService::getUserTemporaryUploadFolder();
            $sources[] = [
                ...$source,
                'hasThumbs' => true,
                'criteria' => ['folderId' => $temporaryUploadFolder->id],
                'defaultSort' => ['dateCreated', 'desc'],
                'data' => [
                    'volume-handle' => false,
                    'folder-id' => $temporaryUploadFolder->id,
                    'can-upload' => true,
                    'can-move-to' => false,
                    'can-move-peer-files-to' => false,
                ],
            ];
        }

        return $sources;
    }

    /** @return SourceInfo|null */
    public static function findSource(string $sourceKey, ?string $context): ?array
    {
        if (preg_match('/^volume:[\w\-]+(?:\/.+)?\/folder:([\w\-]+)$/', $sourceKey, $match)) {
            $folder = Folders::getFolderByUid($match[1]);
            if ($folder) {
                $source = self::_assembleSourceInfoForFolder($folder, currentUserElement());
                $source['keyPath'] = $sourceKey;

                return $source;
            }
        }

        return null;
    }

    /** @return list<array<string, bool|int|string|array{folderId: int|null}|null>>|null */
    public static function sourcePath(string $sourceKey, string $stepKey, ?string $context): ?array
    {
        if (! preg_match('/^folder:([\w\-]+)$/', $stepKey, $match)) {
            return null;
        }

        $folder = Folders::getFolderByUid($match[1]);

        if (! $folder) {
            return null;
        }

        $path = [$folder->getSourcePathInfo()];

        while ($parent = $folder->getParent()) {
            array_unshift($path, $parent->getSourcePathInfo());
            $folder = $parent;
        }

        return $path;
    }

    #[Override]
    protected static function defineFieldLayouts(?string $source): array
    {
        if ($source !== null && preg_match('/^volume:(.+)$/', $source, $matches)) {
            $volumes = array_filter([
                Volumes::getVolumeByUid($matches[1]),
            ]);
        } else {
            $volumes = Volumes::getAllVolumes()->all();
        }

        return array_map(fn (Volume $volume) => $volume->getFieldLayout(), $volumes);
    }

    /** @return list<class-string|array{type: class-string, restorableElementsOnly?: bool}|ClientAction> */
    #[Override]
    protected static function defineActions(string $source): array
    {
        $actions = [];

        if (preg_match('/^volume:([a-z0-9\-]+)/', $source, $matches)) {
            $volume = Volumes::getVolumeByUid($matches[1]);
        } elseif (preg_match('/^folder:([a-z0-9\-]+)/', $source, $matches)) {
            $folder = Folders::getFolderByUid($matches[1]);
            $volume = $folder?->getVolume();
        }

        // Only match the first folder ID - ignore nested folders
        if (isset($volume)) {
            $isTemp = $volume->isTemporary();

            $actions[] = new ClientAction(
                key: 'preview-file',
                label: t('Preview file'),
                event: 'craft:preview-file',
                bulk: false,
            );

            $actions[] = new ClientAction(
                key: 'download-file',
                label: t('Download'),
                event: 'assets:download-file',
                bulk: false,
            );

            if ($isTemp || Gate::check("replaceFiles:$volume->uid")) {
                $actions[] = new ClientAction(
                    key: 'rename-file',
                    label: t('Rename file'),
                    event: 'assets:rename-file',
                    bulk: false,
                    selectionAttribute: 'movable',
                );
                $actions[] = new ClientAction(
                    key: 'replace-file',
                    label: t('Replace file'),
                    event: 'assets:replace-file',
                    bulk: false,
                    selectionAttribute: 'replaceable',
                );
            }

            if ($volume->sourceHasUrls()) {
                $actions[] = new ClientAction(
                    key: 'copy-url',
                    label: t('Copy URL'),
                    event: 'assets:copy-url',
                    bulk: false,
                    selectionAttribute: 'hasUrl',
                );
            }

            // Show in folder
            $query = app(CurrentElementIndex::class)->isActive()
                ? app(CurrentElementIndex::class)->query()
                : null;
            if (
                $query instanceof AssetQuery &&
                isset($query->search) &&
                $query->includeSubfolders
            ) {
                $actions[] = new ClientAction(
                    key: 'show-in-folder',
                    label: t('Show in folder'),
                    event: 'assets:show-in-folder',
                    bulk: false,
                );
            }

            $actions[] = new ClientAction(
                key: 'copy-reference-tag',
                label: t('Copy reference tag'),
                event: 'assets:copy-reference-tag',
                bulk: false,
            );

            if ($isTemp || Gate::check("editImages:$volume->uid")) {
                $actions[] = new ClientAction(
                    key: 'edit-image',
                    label: t('Edit Image'),
                    event: 'assets:edit-image',
                    detail: self::sharedImageEditorSettings(),
                    bulk: false,
                    selectionAttribute: 'imageEditable',
                );
            }

            if (app(ImageAnalyzer::class)->available()) {
                $actions[] = AnalyzeImages::class;
            }

            // The index adds the folders the assets can move to
            $actions[] = new ClientAction(
                key: 'move-assets',
                label: t('Move…'),
                event: 'assets:move-assets',
                selectionAttribute: 'movable',
            );

            // Restore
            $actions[] = [
                'type' => Restore::class,
                'restorableElementsOnly' => true,
            ];

            // Delete
            if (Gate::check("deletePeerAssets:$volume->uid")) {
                $actions[] = DeleteAssets::class;
            }

            // Delete for site
            if (
                $volume->propagationMethod === PropagationMethod::Custom &&
                Sites::isMultiSite() &&
                Gate::check("deleteAssets:$volume->uid")
            ) {
                $actions[] = DeleteForSite::class;
            }
        }

        return $actions;
    }

    #[Override]
    protected static function defineSearchableAttributes(): array
    {
        return ['filename', 'extension', 'kind', 'alt', 'keywords', 'text'];
    }

    #[Override]
    protected function searchKeywords(string $attribute): string
    {
        return match ($attribute) {
            // Along with the keywords the image was tagged with before it was uploaded, and its embedded description
            'keywords' => implode(' ', array_filter([
                ...array_unique([...$this->analysis->keywords ?? [], ...$this->analysis->metadata->keywords ?? []]),
                $this->analysis->metadata->description ?? null,
            ])),
            'text' => $this->analysis->text ?? '',
            default => parent::searchKeywords($attribute),
        };
    }

    /** @return array<int|string, string|array{label: string, orderBy: string, defaultDir: string}> */
    #[Override]
    public static function sortOptions(): array
    {
        if (self::isFolderIndex()) {
            return [
                'title' => t('Folder'),
            ];
        }

        return parent::sortOptions();
    }

    /** @return array<int|string, string|array{label: string, orderBy: string, defaultDir: string}> */
    #[Override]
    protected static function defineSortOptions(): array
    {
        return [
            'title' => t('Title'),
            'filename' => t('Filename'),
            'size' => t('File Size'),
            'kind' => t('File Kind'),
            [
                'label' => t('File Modification Date'),
                'orderBy' => 'dateModified',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Date Uploaded'),
                'orderBy' => 'dateCreated',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Date Updated'),
                'orderBy' => 'dateUpdated',
                'defaultDir' => 'desc',
            ],
            'width' => t('Width'),
            'height' => t('Height'),
        ];
    }

    /** @return array<string, array<string, string>> */
    #[Override]
    public static function tableAttributes(): array
    {
        if (self::isFolderIndex()) {
            return [];
        }

        return parent::tableAttributes();
    }

    /** @return array<string, array{label: string, icon?: string, align?: 'start'|'end'}> */
    #[Override]
    protected static function defineTableAttributes(): array
    {
        $attributes = array_merge(parent::defineTableAttributes(), [
            'dateCreated' => ['label' => t('Date Uploaded')],
            'filename' => ['label' => t('Filename')],
            'size' => ['label' => t('File Size'), 'align' => 'end'],
            'kind' => ['label' => t('File Kind')],
            'imageSize' => ['label' => t('Dimensions')],
            'width' => ['label' => t('Image Width'), 'align' => 'end'],
            'height' => ['label' => t('Image Height'), 'align' => 'end'],
            'alt' => ['label' => t('Alternative Text')],
            'location' => ['label' => t('Folder')],
            'link' => ['label' => t('Link'), 'icon' => 'world'],
            'dateModified' => ['label' => t('File Modified Date')],
            'uploader' => ['label' => t('Uploaded By')],
            'imageType' => ['label' => t('Image Type')],
            'colors' => ['label' => t('Colors')],
            'creator' => ['label' => t('Creator')],
            'credit' => ['label' => t('Credit')],
            'copyright' => ['label' => t('Copyright')],
            'dateTaken' => ['label' => t('Date Taken')],
            'camera' => ['label' => t('Camera')],
            'embeddedKeywords' => ['label' => t('Embedded Keywords')],
        ]);

        // Hide Author from Craft Solo
        if (Edition::get() === Edition::Solo) {
            unset($attributes['uploader']);
        }

        return $attributes;
    }

    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        return [
            'filename',
            'size',
            'dateModified',
            'uploader',
            'link',
        ];
    }

    #[Override]
    protected static function prepElementQueryForTableAttribute(ElementQueryInterface $elementQuery, string $attribute): void
    {
        if ($attribute === 'uploader') {
            $elementQuery->andWith('uploader');
        } else {
            parent::prepElementQueryForTableAttribute($elementQuery, $attribute);
        }
    }

    /** @return array<string, array{label: string, placeholder: Closure}> */
    #[Override]
    protected static function defineCardAttributes(): array
    {
        $attributes = array_merge($parentAttributes = parent::defineCardAttributes(), [
            'dateCreated' => [
                'label' => t('Date Uploaded'),
                'placeholder' => $parentAttributes['dateCreated']['placeholder'],
            ],
            'filename' => [
                'label' => t('Filename'),
                'placeholder' => fn () => t('placeholder').'.png',
            ],
            'size' => [
                'label' => t('File Size'),
                'placeholder' => fn () => '2KB',
            ],
            'kind' => [
                'label' => t('File Kind'),
                'placeholder' => fn () => t('Image'),

            ],
            'imageSize' => [
                'label' => t('Dimensions'),
                'placeholder' => fn () => '700x500',
            ],
            'width' => [
                'label' => t('Image Width'),
                'placeholder' => fn () => '700px',
            ],
            'height' => [
                'label' => t('Image Height'),
                'placeholder' => fn () => '500px',
            ],
            'location' => [
                'label' => t('Folder'),
                'placeholder' => fn () => t('Volume'),
            ],
            'link' => [
                'label' => t('Link'),
                'placeholder' => fn () => app(ElementAttributeRenderer::class)->linkAttributeHtml(null),
            ],
            'dateModified' => [
                'label' => t('File Modified Date'),
                'placeholder' => fn () => now()->subDays(14),
            ],
            'uploader' => [
                'label' => t('Uploaded By'),
                'placeholder' => fn () => ($uploader = currentUserElement()) ? app(ElementHtml::class)->elementChipHtml($uploader) : '',
            ],
            'imageType' => [
                'label' => t('Image Type'),
                'placeholder' => fn () => ImageType::Photo->label(),
            ],
            'colors' => [
                'label' => t('Colors'),
                'placeholder' => fn () => self::colorBarHtml(['#c81e28', '#e8a33d', '#1e50c8'], [0.5, 0.3, 0.2]),
            ],
            'creator' => [
                'label' => t('Creator'),
                'placeholder' => fn () => t('Creator'),
            ],
            'credit' => [
                'label' => t('Credit'),
                'placeholder' => fn () => t('Credit'),
            ],
            'copyright' => [
                'label' => t('Copyright'),
                'placeholder' => fn () => '© '.now()->year,
            ],
            'dateTaken' => [
                'label' => t('Date Taken'),
                'placeholder' => fn () => now()->subYear(),
            ],
            'camera' => [
                'label' => t('Camera'),
                'placeholder' => fn () => t('Camera'),
            ],
            'embeddedKeywords' => [
                'label' => t('Embedded Keywords'),
                'placeholder' => fn () => t('Embedded Keywords'),
            ],
        ]);

        // Hide Author from Craft Solo
        if (Edition::get() === Edition::Solo) {
            unset($attributes['uploader']);
        }

        return $attributes;
    }

    /** @param array{value: string, placeholder: mixed} $attribute */
    #[Override]
    public static function attributePreviewHtml(array $attribute): mixed
    {
        return match ($attribute['value']) {
            'uploader', 'colors' => $attribute['placeholder'],
            default => parent::attributePreviewHtml($attribute),
        };
    }

    #[Override]
    public static function indexElements(ElementQueryInterface $elementQuery, ?string $sourceKey): array
    {
        $assets = [];
        $originalLimit = $elementQuery->limit;

        // Include folders in the results?
        /** @var AssetQuery<self> $elementQuery */
        if (self::_includeFoldersInIndexElements($elementQuery, $sourceKey, $queryFolder)) {
            $folderQuery = self::_createFolderQueryForIndex($elementQuery, $queryFolder);
            $totalFolders = $folderQuery->count();

            if ($totalFolders > (int) $elementQuery->offset) {
                $source = ElementSources::findSource(self::class, $sourceKey);
                if (isset($source['criteria']['folderId'])) {
                    $baseFolder = Folders::getFolderById($source['criteria']['folderId']);
                } else {
                    $baseFolder = Folders::getRootFolderByVolumeId($queryFolder->getVolume()->id);
                }
                $baseSourcePathStep = $baseFolder->getSourcePathInfo();

                $folderQuery
                    ->when($elementQuery->getOffset(), fn ($query) => $query->offset($elementQuery->getOffset()))
                    ->when($elementQuery->getLimit(), fn ($query) => $query->limit($elementQuery->getLimit()));

                $folders = $folderQuery->get()->map(fn (object $result) => new VolumeFolder((array) $result))->all();

                $foldersByPath = Arr::keyBy($folders, fn (VolumeFolder $folder) => rtrim((string) $folder->path, '/'));

                foreach ($folders as $folder) {
                    $sourcePath = [$baseSourcePathStep];
                    $path = rtrim($baseFolder->path ?? '', '/');
                    $pathSegs = Arr::whereNotEmpty(explode('/', Str::chopStart($folder->path, $baseFolder->path ?? '')));
                    foreach ($pathSegs as $i => $seg) {
                        $path .= ($path !== '' ? '/' : '').$seg;
                        if (isset($foldersByPath[$path])) {
                            $stepFolder = $foldersByPath[$path];
                        } else {
                            $stepFolder = Folders::findFolder([
                                'volumeId' => $queryFolder->volumeId,
                                'path' => "$path/",
                            ]);
                            if (! $stepFolder) {
                                $stepFolder = Folders::ensureFolderByFullPathAndVolume($path, $queryFolder->getVolume());
                            }
                            $foldersByPath[$path] = $stepFolder;
                        }

                        if ($i < count($pathSegs) - 1) {
                            $stepFolder->setHasChildren(true);
                        }
                        $sourcePath[] = $stepFolder->getSourcePathInfo();
                    }

                    $path = rtrim((string) $folder->path, '/');
                    $path = Str::chopStart($path, $queryFolder->path ?? '');
                    $path = Str::beforeLast($path, $folder->name);

                    $assets[] = new self([
                        'isFolder' => true,
                        'volumeId' => $queryFolder->volumeId,
                        'folderId' => $folder->id,
                        'folderPath' => $path,
                        'title' => $folder->name,
                        'uiLabelPath' => Arr::whereNotEmpty(explode('/', $path)),
                        'sourcePath' => $sourcePath,
                    ]);
                }
            }

            // Is there room for any normal assets as well?
            $totalAssets = count($assets);
            if ($totalAssets < $elementQuery->limit) {
                $elementQuery->offset(max($elementQuery->offset - $totalFolders, 0));
                $elementQuery->limit($elementQuery->limit - $totalAssets);
            }
        }

        // if it's a 'foldersOnly' request, or we have enough folders to hit the query limit,
        // return the folders directly
        if (
            self::isFolderIndex() ||
            count($assets) === $originalLimit
        ) {
            return $assets;
        }

        // otherwise merge in the resulting assets
        return array_merge($assets, $elementQuery->all());
    }

    #[Override]
    public static function supportsSourceBadgeCounts(): bool
    {
        return true;
    }

    #[Override]
    public static function sourceSupportsBadgeCount(array $source): bool
    {
        if (! parent::sourceSupportsBadgeCount($source)) {
            return false;
        }

        return ($source['type'] ?? null) === ElementSources::TYPE_CUSTOM
            || str_starts_with((string) $source['key'], 'volume:');
    }

    /**
     * A volume's count covers every asset in it the current user can view, not just those in its root folder.
     */
    #[Override]
    public static function sourceBadgeCount(array $source, ?int $siteId): int
    {
        if (($source['type'] ?? null) === ElementSources::TYPE_CUSTOM) {
            return parent::sourceBadgeCount($source, $siteId);
        }

        $volume = Volumes::getVolumeByUid(Str::after((string) $source['key'], 'volume:'));

        if ($volume === null) {
            return 0;
        }

        return parent::sourceBadgeCount(['criteria' => ['volumeId' => $volume->id, 'editable' => true]], $siteId);
    }

    #[Override]
    public static function indexElementCount(ElementQueryInterface $elementQuery, ?string $sourceKey): int
    {
        $count = 0;

        /** @var AssetQuery<self> $elementQuery */
        if (self::_includeFoldersInIndexElements($elementQuery, $sourceKey, $queryFolder)) {
            try {
                $count += self::_createFolderQueryForIndex($elementQuery, $queryFolder)->count();
            } catch (QueryAbortedException) {
                return 0;
            }
        }

        if (! self::isFolderIndex()) {
            $count += parent::indexElementCount($elementQuery, $sourceKey);
        }

        return $count;
    }

    /** @param  AssetQuery<self>  $assetQuery */
    private static function _includeFoldersInIndexElements(AssetQuery $assetQuery, ?string $sourceKey, ?VolumeFolder &$queryFolder = null): bool
    {
        if (
            ! request()->input('showFolders') ||
            ! str_starts_with((string) $sourceKey, 'volume:') ||
            ! is_numeric($assetQuery->folderId)
        ) {
            return false;
        }

        if ($queryFolder === null) {
            $queryFolder = Folders::getFolderById($assetQuery->folderId);
            if (! $queryFolder) {
                return false;
            }
        }

        if ($queryFolder->getVolume()->isTemporary()) {
            return false;
        }

        if ($assetQuery->search) {
            $assetQuery->search = $searchQuery = Search::normalizeSearchQuery($assetQuery->search);
            $tokens = $searchQuery->getTokens();
            if (count($tokens) !== 1 || ! self::_validateSearchTermForIndex(reset($tokens))) {
                return false;
            }
        }

        return true;
    }

    private static function _validateSearchTermForIndex(SearchQueryTerm|SearchQueryTermGroup $token): bool
    {
        if ($token instanceof SearchQueryTermGroup) {
            return array_all($token->terms, fn ($term) => self::_validateSearchTermForIndex($term));
        }

        /** @var SearchQueryTerm $token */
        return ! $token->exclude && ! $token->attribute;
    }

    /**
     * @param  AssetQuery<self>  $assetQuery
     *
     * @throws QueryAbortedException
     */
    private static function _createFolderQueryForIndex(AssetQuery $assetQuery, ?VolumeFolder $queryFolder = null): Builder
    {
        // Folders follow a title or filename sort, and list by name ascending for any other sort.
        // Raw orders, such as custom field sorts, have no `column`.
        $firstOrder = $assetQuery->getQuery()->orders[0] ?? [];
        $sortDir = in_array($firstOrder['column'] ?? null, ['title', 'filename'], true)
            ? ($firstOrder['direction'] === 'asc' ? 'asc' : 'desc')
            : 'asc';

        $query = Folders::createFolderQuery()
            ->orderBy('name', $sortDir);

        if ($assetQuery->includeSubfolders) {
            if ($queryFolder === null) {
                $queryFolder = Folders::getFolderById($assetQuery->folderId);
                if (! $queryFolder) {
                    throw new QueryAbortedException;
                }
            }
            $query
                ->where('volumeId', $queryFolder->volumeId)
                ->where('id', '!=', $queryFolder->id)
                ->where('path', 'like', "$queryFolder->path%");
        } else {
            $query->where('parentId', $assetQuery->folderId);
        }

        if ($assetQuery->search) {
            // `search` will already be normalized to a SearchQuery obj via _includeFoldersInIndexElements(),
            // and we already know it only has one token
            /** @var SearchQuery $searchQuery */
            $searchQuery = $assetQuery->search;
            $token = Arr::first($searchQuery->getTokens());
            self::_applyFolderQuerySearchCondition($query, $token);
        }

        return $query;
    }

    private static function _applyFolderQuerySearchCondition(Builder $query, SearchQueryTerm|SearchQueryTermGroup $token): void
    {
        if ($token instanceof SearchQueryTermGroup) {
            $query->where(function (Builder $q) use ($token) {
                foreach ($token->terms as $i => $term) {
                    if ($i === 0) {
                        self::_applyFolderQuerySearchCondition($q, $term);
                    } else {
                        $q->orWhere(function (Builder $sub) use ($term) {
                            self::_applyFolderQuerySearchCondition($sub, $term);
                        });
                    }
                }
            });

            return;
        }

        $isPgsql = DB::getDriverName() === 'pgsql';

        /** @var SearchQueryTerm $token */
        if ($token->subLeft || $token->subRight) {
            $pattern = sprintf(
                '%s%s%s',
                $token->subLeft ? '%' : '',
                $token->term,
                $token->subRight ? '%' : '',
            );
            $query->where('name', $isPgsql ? 'ilike' : 'like', $pattern);

            return;
        }

        // Only Postgres supports case-sensitive queries
        if ($isPgsql) {
            $query->whereRaw('lower("name") = ?', [mb_strtolower((string) $token->term)]);

            return;
        }

        $query->where('name', $token->term);
    }

    /**
     * Transforms an VolumeFolderModel into a source info array.
     */
    /** @return SourceInfo */
    private static function _assembleSourceInfoForFolder(VolumeFolder $folder, ?User $user = null): array
    {
        $volume = $folder->getVolume();
        if (! $folder->parentId) {
            $volumeHandle = $volume->handle ?? false;
        } else {
            $volumeHandle = false;
        }

        $canUpload = $user && Gate::check('uploadAsset', $folder);
        $canMoveTo = $user && Gate::check('moveIntoFolder', $folder);

        $sourcePathInfo = $folder->getSourcePathInfo();

        $source = [
            'key' => $folder->parentId ? "folder:$folder->uid" : "volume:$volume->uid",
            'label' => $folder->parentId ? $folder->name : t($folder->name, category: 'site'),
            'hasThumbs' => true,
            'criteria' => ['folderId' => $folder->id],
            'defaultSort' => ['dateCreated', 'desc'],
            'defaultSourcePath' => $sourcePathInfo ? [$sourcePathInfo] : null,
            'data' => [
                'volume-handle' => $volumeHandle,
                'folder-id' => $folder->id,
                'can-upload' => $folder->volumeId === null || $canUpload,
                'can-move-to' => $canMoveTo,
            ],
        ];

        if ($user && ! $user->can("viewPeerAssets:$volume->uid")) {
            $source['criteria']['uploaderId'] = $user->id;
        }

        return $source;
    }

    private static function isFolderIndex(): bool
    {
        return app(CurrentElementIndex::class)->isActive() && request()->boolean('foldersOnly');
    }

    /**
     * Returns the volume’s ID.
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::Id, 'The ID of the volume that the asset belongs to.', readable: true, writable: false)]
    public function getVolumeId(): ?int
    {
        return (int) $this->_volumeId ?: null;
    }

    /**
     * Sets the volume’s ID.
     */
    /**
     * Returns the volume ID the asset was loaded with.
     *
     * @internal
     */
    public function getOldVolumeId(): ?int
    {
        return $this->_oldVolumeId;
    }

    /**
     * Returns the folder ID the asset was loaded with.
     *
     * @internal
     */
    public function getOldFolderId(): ?int
    {
        return $this->_oldFolderId;
    }

    public function setVolumeId(?int $id = null): void
    {
        if ($id !== $this->getVolumeId()) {
            $this->_volumeId = $id;
            $this->_volume = null;
        }
    }

    #[Override]
    protected function cacheTags(): array
    {
        $tags = [
            "volume:$this->_volumeId",
        ];

        // Did the volume just change?
        if ($this->_volumeId !== $this->_oldVolumeId) {
            $tags[] = "volume:$this->_oldVolumeId";
        }

        return $tags;
    }

    /** @return list<ActionItem> */
    #[Override]
    protected function crumbs(): array
    {
        $volume = $this->getVolume();

        $crumbs = [
            new ActionItem()->label(t('Assets'))->href(Url::cpUrl('assets')),
        ];

        // Is the volume’s source enabled?
        if (ElementSources::sourceExists(Asset::class, "volume:$volume->uid")) {
            $volumes = Volumes::getViewableVolumes();

            // Filter out any volumes that don’t have an enabled source
            $sources = ElementSources::getSources(Asset::class);
            $sourceKeys = array_flip(array_filter(array_map(fn (array $source) => $source['key'] ?? null, $sources->all())));
            $volumes = $volumes->filter(fn (Volume $v) => isset($sourceKeys["volume:$v->uid"]));

            $volumeOptions = $volumes->map(fn (Volume $v) => [
                'type' => 'link',
                'label' => $v->getUiLabel(),
                'href' => Url::cpUrl("assets/$v->handle"),
                'selected' => $v->id === $volume->id,
            ]);

            $current = $volumeOptions->first(fn (array $o) => $o['selected'])
                ?? $volumeOptions->first();

            // A crumb is an action item like the options are, so the current
            // one doubles as the crumb and the whole set as its menu. One
            // option is no choice at all, so it gets a plain crumb.
            $crumbs[] = new ActionItem()
                ->label($current['label'])
                ->href($current['href'])
                ->items($volumeOptions->count() > 1 ? $volumeOptions->all() : []);
        } else {
            // Just show its name w/o a link
            $crumbs[] = new ActionItem()->label($volume->getUiLabel());
        }

        $uri = "assets/$volume->handle";

        if ($this->folderPath !== null) {
            $subfolders = Arr::whereNotEmpty(explode('/', $this->folderPath));
            foreach ($subfolders as $subfolder) {
                $uri .= "/$subfolder";
                $crumbs[] = [
                    'label' => $subfolder,
                    'href' => Url::cpUrl($uri),
                ];
            }
        }

        return $crumbs;
    }

    /**
     * ---
     * ```php
     * $url = $asset->cpEditUrl;
     * ```
     * ```twig{2}
     * {% if asset.isEditable %}
     *   <a href="{{ asset.cpEditUrl }}">Edit</a>
     * {% endif %}
     * ```
     */
    protected function cpEditUrl(): ?string
    {
        $path = $this->cpEditPath();

        return $path ? Url::cpUrl($path) : null;
    }

    /**
     * The CP path this asset is edited at, shared by the edit screen and the
     * image editor nested beneath it.
     */
    private function cpEditPath(): ?string
    {
        if ($this->isFolder) {
            return null;
        }

        if ($this->getVolume()->isTemporary()) {
            return null;
        }

        $filename = preg_replace('/\s+/', '-', $this->getFilename(false));

        return "assets/edit/$this->id-$filename";
    }

    public function getPostEditUrl(): string
    {
        return Url::cpUrl('assets');
    }

    /**
     * The asset's own action menu items for the Inertia editor — the Ui-system
     * counterpart to the items {@see safeActionMenuItems()} builds with inline
     * jQuery. Everything that opens a legacy modal (the file preview, the image
     * editor, the replace-file uploader) is described here and dispatched by the
     * client, which reloads afterwards so the file's details come back from the
     * server rather than being patched into the DOM.
     *
     * @return list<array<string, mixed>>
     */
    #[Override]
    protected function extraActionMenuDescriptors(
        ElementActionContext $context = ElementActionContext::Editor,
    ): array {
        $user = currentUserElement();
        $items = [];

        if (AssetsService::getAssetPreviewHandler($this) !== null) {
            $items[] = [
                'label' => t('Preview file'),
                'icon' => 'view',
                'behavior' => [
                    'type' => 'previewFile',
                    'assetId' => $this->id,
                    'settings' => [
                        'startingWidth' => $this->width,
                        'startingHeight' => $this->height,
                    ],
                ],
            ];
        }

        $items[] = [
            'label' => t('Download'),
            'icon' => 'download',
            'behavior' => [
                'type' => 'download',
                'actionUrl' => Url::actionUrl('assets/download-asset'),
                'params' => ['assetId' => $this->id],
            ],
        ];

        if ($user && $this->volumeId && $this->canView($user)) {
            $items[] = [
                'label' => t('Show in folder'),
                'icon' => 'magnifying-glass',
                'behavior' => [
                    'type' => 'link',
                    'href' => Url::actionUrl('assets/show-in-folder', ['assetId' => $this->id]),
                ],
            ];
        }

        if ($user?->can('replaceFile', $this)) {
            $items[] = [
                'label' => t('Replace file'),
                'icon' => 'upload',
                'showInChips' => false,
                'behavior' => [
                    'type' => 'replaceFile',
                    'assetId' => $this->id,
                ],
            ];
        }

        if ($this->getSupportsImageEditor() && $user?->can('editImage', $this)) {
            $items[] = ['type' => MenuItemType::HR->value];

            $items[] = [
                'label' => t('Open in Image Editor'),
                'icon' => 'edit',
                'behavior' => [
                    'type' => 'editImage',
                    'assetId' => $this->id,
                    'settings' => $this->getImageEditorSettings(),
                ],
            ];
        }

        if ($context->isEditor() && $user?->isAdmin() && Cms::config()->allowAdminChanges) {
            $items[] = [
                'label' => t('Volume settings'),
                'icon' => 'gear',
                'behavior' => [
                    'type' => 'slideout',
                    'url' => Url::cpUrl("settings/assets/volumes/$this->volumeId"),
                ],
            ];

        }

        return $items;
    }

    /** @return list<array<string, bool|int|string|MenuItemType|list<array<string, bool|int|string|MenuItemType>>>> */
    #[Override]
    protected function safeActionMenuItems(): array
    {
        $items = parent::safeActionMenuItems();

        $user = currentUserElement();

        $viewItems = [];

        // Preview
        if (AssetsService::getAssetPreviewHandler($this) !== null) {
            $viewItems[] = [
                'type' => MenuItemType::Button,
                'id' => sprintf('action-preview-%s', mt_rand()),
                'icon' => 'view',
                'label' => t('Preview file'),
                'action' => self::behaviorAction([
                    'type' => 'previewFile',
                    'assetId' => $this->id,
                    'settings' => [
                        'startingWidth' => $this->width,
                        'startingHeight' => $this->height,
                    ],
                ]),
            ];
        }

        // Download
        $viewItems[] = [
            'type' => MenuItemType::Button,
            'id' => sprintf('action-download-%s', mt_rand()),
            'icon' => 'download',
            'label' => t('Download'),
            'action' => self::behaviorAction([
                'type' => 'download',
                'actionUrl' => Url::actionUrl('assets/download-asset'),
                'params' => ['assetId' => $this->id],
            ]),
        ];

        // Show in Folder
        if ($user && $this->volumeId && $this->canView($user)) {
            $viewItems[] = [
                'type' => MenuItemType::Link,
                'icon' => 'magnifying-glass',
                'label' => t('Show in folder'),
                'url' => Url::actionUrl('assets/show-in-folder', [
                    'assetId' => $this->id,
                ]),
            ];
        }

        $viewIndex = Collection::make($items)->search(fn (array $item) => str_starts_with($item['id'] ?? '', 'action-view-'));
        array_splice($items, $viewIndex !== false ? $viewIndex + 1 : 0, 0, $viewItems);

        $items[] = ['type' => MenuItemType::HR];

        // Replace file
        if (
            $user &&
            $user->can('replaceFile', $this)
        ) {
            $items[] = [
                'type' => MenuItemType::Button,
                'id' => sprintf('action-replace-%s', mt_rand()),
                'icon' => 'upload',
                'label' => t('Replace file'),
                'showInChips' => false,
                'action' => self::behaviorAction([
                    'type' => 'replaceFile',
                    'assetId' => $this->id,
                ]),
            ];
        }

        // Image editor
        if (
            $this->getSupportsImageEditor() &&
            $user &&
            $user->can('editImage', $this)
        ) {
            $items[] = [
                'type' => MenuItemType::Button,
                'id' => sprintf('action-image-edit-%s', mt_rand()),
                'icon' => 'edit',
                'label' => t('Open in Image Editor'),
                'action' => self::behaviorAction([
                    'type' => 'editImage',
                    'assetId' => $this->id,
                    'settings' => $this->getImageEditorSettings(),
                ]),
            ];
        }

        if (
            app(ElementRequest::class)->element() === $this &&
            currentUser()->isAdmin() &&
            Cms::config()->allowAdminChanges
        ) {
            $items[] = ['type' => MenuItemType::HR];

            $items[] = [
                'icon' => 'gear',
                'label' => t('Volume settings'),
                'action' => [
                    'type' => 'event',
                    'name' => 'craft:open-slideout',
                    'detail' => ['url' => Url::cpUrl("settings/assets/volumes/$this->volumeId")],
                ],
            ];
        }

        return $items;
    }

    /**
     * Returns an `<img>` tag based on this asset.
     *
     * @param  ImageTransform|string|TransformConfig|null  $transform  The transform to use when generating the html.
     * @param  string[]|null  $sizes  The widths/x-descriptors that should be used for the `srcset` attribute
     *                                (see [[getSrcset()]] for example syntaxes)
     *
     * @throws InvalidArgumentException
     */
    #[AllowedInSandbox]
    public function getImg(mixed $transform = null, ?array $sizes = null): ?Markup
    {
        if ($transform === null) {
            if ($this->kind !== FileKind::Image->value) {
                return null;
            }

            $url = $this->getUrl();
            $width = $this->getWidth();
            $height = $this->getHeight();
        }

        if ($transform !== null) {
            $result = $this->_tryTransform($transform);

            if ($result === null) {
                return null;
            }

            $url = $result->url;
            $width = $result->width;
            $height = $result->height;
        }

        if ($url === null) {
            return null;
        }

        return Template::raw(Html::tag('img', '', [
            'src' => $url,
            'width' => $width,
            'height' => $height,
            'srcset' => $sizes ? $this->getSrcset($sizes, $transform) : false,
            'alt' => $this->thumbAlt(),
            'style' => $this->imgPlaceholderStyle(),
        ]));
    }

    /**
     * Paints the image's placeholder behind an `<img>` tag, so something resembling the image shows while it loads.
     *
     * Nothing takes it down once the image has loaded, so it's left off images with transparent regions, where it
     * would show through.
     *
     * @return array<string, string>
     */
    private function imgPlaceholderStyle(): array
    {
        if ($this->hasTransparency()) {
            return [];
        }

        $placeholderUrl = $this->getPlaceholderDataUrl();

        if ($placeholderUrl === null) {
            return [];
        }

        return [
            'background' => "url($placeholderUrl) center / cover no-repeat",
        ];
    }

    private function hasTransparency(): ?bool
    {
        if (empty($this->analysis->colors->grid)) {
            return null;
        }

        foreach ($this->analysis->colors->grid as $row) {
            foreach ($row as $color) {
                if (strlen($color) > 7) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Returns a `srcset` attribute value based on the given widths or x-descriptors.
     *
     * For example, if you pass `['100w', '200w']`, you will get:
     *
     * ```
     * image-url@100w.ext 100w,
     * image-url@200w.ext 200w
     * ```
     *
     * If you pass x-descriptors, it will be assumed that the image’s current width is the `1x` width.
     * So if you pass `['1x', '2x']` on an image with a 100px-wide transform applied, you will get:
     *
     * ```
     * image-url@100w.ext,
     * image-url@200w.ext 2x
     * ```
     *
     * @param  string[]  $sizes
     * @param  ImageTransform|string|TransformConfig|null  $transform  A transform handle or configuration that should be applied to the image
     * @return string|false The `srcset` attribute value, or `false` if it can’t be determined
     *
     * @throws InvalidArgumentException
     */
    #[AllowedInSandbox]
    public function getSrcset(array $sizes, mixed $transform = null): string|false
    {
        $urls = array_filter($this->getUrlsBySize($sizes, $transform));

        if (empty($urls)) {
            return false;
        }

        $srcset = [];

        foreach ($urls as $size => $url) {
            if ($size === '1x') {
                $srcset[] = $url;
            } else {
                $srcset[] = "$url $size";
            }
        }

        return implode(', ', $srcset);
    }

    /**
     * Returns an array of image transform URLs based on the given widths or x-descriptors.
     *
     * For example, if you pass `['100w', '200w']`, you will get:
     *
     * ```php
     * [
     *     '100w' => 'image-url@100w.ext',
     *     '200w' => 'image-url@200w.ext'
     * ]
     * ```
     *
     * If you pass x-descriptors, it will be assumed that the image’s current width is the indented 1x width.
     * So if you pass `['1x', '2x']` on an image with a 100px-wide transform applied, you will get:
     *
     * ```php
     * [
     *     '1x' => 'image-url@100w.ext',
     *     '2x' => 'image-url@200w.ext'
     * ]
     * ```
     *
     * @param  string[]  $sizes
     * @param  ImageTransform|string|TransformConfig|null  $transform  A transform handle or configuration that should be applied to the image
     * @return array<string, string|null>
     */
    #[AllowedInSandbox]
    public function getUrlsBySize(array $sizes, mixed $transform = null): array
    {
        $urls = [];
        $result = $transform !== null ? $this->_tryTransform($transform) : null;

        if ($transform !== null) {
            if ($result === null) {
                return [];
            }
        }

        [$currentWidth, $currentHeight] = $result
            ? [$result->width, $result->height]
            : $this->_dimensions();

        foreach ($sizes as $size) {
            if ($size === '1x') {
                $urls[$size] = $result !== null ? $result->url : $this->getUrl();

                continue;
            }

            [$value, $unit] = AssetsHelper::parseSrcsetSize($size);

            $sizeTransform = is_array($transform)
                ? $transform
                : ($transform !== null ? ['transform' => $transform] : []);

            if ($unit === 'w') {
                $sizeTransform['width'] = (int) $value;
            } else {
                if (! $currentWidth) {
                    continue;
                }

                $sizeTransform['width'] = (int) ceil($currentWidth * $value);
            }

            // Only set the height if the current transform has a height set on it
            if ($this->_transformHasHeight($transform) && $currentWidth && $currentHeight) {
                if ($unit === 'w') {
                    $sizeTransform['height'] = (int) ceil($currentHeight * $sizeTransform['width'] / $currentWidth);
                } else {
                    $sizeTransform['height'] = (int) ceil($currentHeight * $value);
                }
            }

            $urls["$value$unit"] = $this->_tryTransform($sizeTransform)?->url;
        }

        return $urls;
    }

    #[Override]
    public function getIsTitleTranslatable(): bool
    {
        return $this->getVolume()->titleTranslationMethod !== TranslationMethod::None;
    }

    #[Override]
    public function getTitleTranslationDescription(): ?string
    {
        return $this->getVolume()->titleTranslationMethod->description();
    }

    #[Override]
    public function getTitleTranslationKey(): string
    {
        $volume = $this->getVolume();

        return $volume->titleTranslationMethod->elementKey($this, $volume->titleTranslationKeyFormat);
    }

    /**
     * Returns what kind of image the asset is, as found by the “Classify images” AI task, or `null` if it isn’t an image
     * or hasn’t been classified.
     *
     * @since 6.0.0
     */
    public function getImageType(): ?ImageType
    {
        return $this->kind === FileKind::Image->value ? $this->analysis?->type : null;
    }

    /**
     * Returns whether the asset’s title is missing, or is still the one it was given from its filename.
     *
     * @since 6.0.0
     */
    public function hasDefaultTitle(): bool
    {
        return in_array($this->title, [null, '', AssetsHelper::filename2Title(pathinfo($this->getFilename(), PATHINFO_FILENAME))], true);
    }

    /**
     * Returns the Alternative Text field’s translation key.
     */
    public function getAltTranslationKey(): string
    {
        $volume = $this->getVolume();

        return $volume->altTranslationMethod->elementKey($this, $volume->altTranslationKeyFormat);
    }

    #[Override]
    public function getFieldLayout(): ?FieldLayout
    {
        try {
            return $this->getVolume()->getFieldLayout();
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Returns the asset’s volume folder.
     *
     * @throws RuntimeException if [[folderId]] is missing or invalid
     */
    #[AllowedInSandbox]
    public function getFolder(): VolumeFolder
    {
        if (! isset($this->folderId)) {
            throw new RuntimeException('Asset is missing its folder ID');
        }

        if (($folder = Folders::getFolderById($this->folderId)) === null) {
            throw new RuntimeException('Invalid folder ID: '.$this->folderId);
        }

        return $folder;
    }

    /**
     * Returns the asset’s volume.
     *
     * @throws RuntimeException if [[volumeId]] is missing or invalid
     */
    #[AllowedInSandbox]
    public function getVolume(): Volume
    {
        if (isset($this->_volume)) {
            return $this->_volume;
        }

        if (! isset($this->_volumeId)) {
            return Volumes::getTemporaryVolume();
        }

        if (($volume = Volumes::getVolumeById($this->_volumeId)) === null) {
            throw new RuntimeException('Invalid volume ID: '.$this->_volumeId);
        }

        return $this->_volume = $volume;
    }

    /**
     * Returns the user that uploaded the asset, if known.
     */
    #[AllowedInSandbox]
    public function getUploader(): ?User
    {
        if (isset($this->_uploader)) {
            return $this->_uploader;
        }

        if (! isset($this->uploaderId)) {
            return null;
        }

        if (($this->_uploader = Users::getUserById($this->uploaderId)) === null) {
            // The uploader is probably soft-deleted. Just pretend no uploader is set
            return null;
        }

        return $this->_uploader;
    }

    /**
     * Sets the asset's uploader.
     */
    public function setUploader(?User $uploader = null): void
    {
        $this->_uploader = $uploader;
    }

    #[AllowedInSandbox]
    public function transform(#[\SensitiveParameter] mixed $definition): AssetTransformResult
    {
        return app(AssetTransformers::class)->transform($this, $definition);
    }

    /**
     * Transforms the asset for the deprecated transform arguments of its URL, dimension, and image methods.
     */
    protected function _runTransform(
        #[\SensitiveParameter] mixed $definition,
    ): AssetTransformResult {
        return $this->transform($definition);
    }

    protected function _tryTransform(
        #[\SensitiveParameter] mixed $definition,
    ): ?AssetTransformResult {
        try {
            return $this->_runTransform($definition);
        } catch (NotSupportedException) {
            return null;
        } catch (AssetTransformException|FilesystemException $exception) {
            report($exception);

            return null;
        }
    }

    private function _transformHasHeight(mixed $transform): bool
    {
        if (is_array($transform)) {
            if (array_key_exists('height', $transform)) {
                return $transform['height'] !== null;
            }

            if (! array_key_exists('transform', $transform)) {
                return false;
            }

            return $this->_transformHasHeight($transform['transform']);
        }

        return ImageTransformHelper::normalizeTransform($transform)?->height !== null;
    }

    /**
     * Returns the element’s full URL.
     *
     * @param  ImageTransform|string|TransformConfig|null  $transform  Deprecated. Use {@see transform()} and read the result’s URL instead.
     *
     * @throws RuntimeException
     */
    #[Override]
    public function getUrl(mixed $transform = null): ?string
    {
        if ($transform !== null) {
            Deprecator::log(
                'Asset::getUrl($transform)',
                'Passing transform arguments to `Asset::getUrl()` is deprecated. Use `Asset::transform()->url` instead.',
            );
        }

        if ($this->isFolder) {
            return null;
        }

        event($event = new AssetUrlResolving($this, $transform));

        $url = $event->url;

        // If AssetUrlResolving::$url is set to null, only respect that if $handled is true
        if ($event->url === null && ! $event->handled) {
            $url = $this->_url($transform);
        }

        event($event = new AssetUrlDefined($this, $transform, $url));

        // If AssetUrlDefined::$url is set to null, only respect that if $handled is true
        if ($event->url !== null || $event->handled) {
            $url = $event->url;
        }

        return $url !== null ? Html::encodeSpaces($url) : $url;
    }

    private function _url(mixed $transform = null): ?string
    {
        if ($transform !== null) {
            try {
                return $this->_runTransform($transform)->url;
            } catch (NotSupportedException) {
                // The transformer can’t transform this file, so return its own URL, like Craft 5.
            } catch (AssetTransformException|FilesystemException $exception) {
                report($exception);

                return null;
            }
        }

        if (! $this->folderId) {
            return null;
        }

        $volume = $this->getVolume();

        if (! $volume->sourceHasUrls() || $volume->isTemporary() || is_null($volume->getResolvedDisk())) {
            return null;
        }

        return Html::encodeSpaces(AssetsHelper::generateUrl($this));
    }

    protected function thumb(): Thumb
    {
        return $this->ownThumb($this->isFolder ? null : $this);
    }

    protected function thumbUrl(int $size, ImageTransformMode $mode = ImageTransformMode::Fit): ?string
    {
        // Unsaved assets, such as field preview placeholders, have no file to transform
        if ($this->isFolder || ! $this->id) {
            return null;
        }

        return AssetsService::getThumbUrl($this, $size, $size, false, $mode);
    }

    protected function thumbSvg(): string
    {
        if ($this->isFolder) {
            return AssetsHelper::folderIconSvg();
        }

        return AssetsHelper::iconSvg($this->getExtension());
    }

    protected function thumbAlt(): ?string
    {
        if ($this->isFolder) {
            return null;
        }

        $extension = $this->getExtension();
        if (! ImageHelper::canManipulateAsImage($extension)) {
            return $extension;
        }

        return $this->alt;
    }

    #[Override]
    protected function thumbPlaceholderUrl(): ?string
    {
        return $this->getPlaceholderDataUrl();
    }

    /**
     * A fit thumbnail is the image scaled to fit within `$size`×`$size`, the same as its transform.
     */
    #[Override]
    protected function thumbDimensions(int $size, ImageTransformMode $mode): ?array
    {
        $width = (int) $this->getWidth();
        $height = (int) $this->getHeight();

        if ($this->isFolder || $mode !== ImageTransformMode::Fit || ! $width || ! $height) {
            return null;
        }

        return AssetsHelper::scaledDimensions($width, $height, $size, $size);
    }

    #[Override]
    protected function hasCheckeredThumb(): bool
    {
        if ($this->isFolder) {
            return false;
        }

        return $this->hasTransparency() ?? in_array(strtolower($this->getExtension()), ['png', 'gif', 'svg'], true);
    }

    /**
     * Returns preview thumb image HTML.
     */
    public function getPreviewThumbImg(int $desiredWidth, int $desiredHeight): string
    {
        $srcsets = [];
        [$width, $height] = AssetsHelper::scaledDimensions((int) $this->getWidth(), (int) $this->getHeight(), $desiredWidth, $desiredHeight);
        $thumbSizes = [
            [$width, $height],
            [$width * 2, $height * 2],
        ];
        $src = null;
        foreach ($thumbSizes as [$thumbWidth, $thumbHeight]) {
            $url = AssetsService::getThumbUrl($this, $thumbWidth, $thumbHeight);
            $srcsets[] = sprintf('%s %sw', $url, $thumbWidth);
            $src ??= $url;
        }

        return Html::tag('craft-thumbnail', '', [
            'src' => $src,
            'srcset' => implode(', ', $srcsets),
            'sizes' => "{$width}px",
            'width' => $width,
            'height' => $height,
            'alt' => $this->thumbAlt(),
            'animated' => $this->couldHaveAnimatedThumb() ?: null,
            'placeholder' => $this->getPlaceholderDataUrl(),
            'class' => ['flex', 'items-center', 'justify-center'],
        ]);
    }

    /** @return list<array{label: string, url: string}> */
    #[Override]
    public function getPreviewTargets(): array
    {
        return [];
    }

    /**
     * Returns the filename, with or without the extension.
     *
     * @throws RuntimeException if the filename isn’t set yet
     */
    #[AllowedInSandbox]
    public function getFilename(bool $withExtension = true): string
    {
        if ($this->isFolder) {
            return '';
        }

        if (! isset($this->_filename)) {
            throw new RuntimeException('Asset not configured with its filename');
        }

        if ($withExtension) {
            return $this->_filename;
        }

        return pathinfo($this->_filename, PATHINFO_FILENAME);
    }

    public function filenameWithExtension(string $filename): string
    {
        if ($filename !== '' && pathinfo($filename, PATHINFO_EXTENSION) === '' && $this->getExtension() !== '') {
            return rtrim($filename, '.').'.'.$this->getExtension();
        }

        return $filename;
    }

    /**
     * Sets the filename (with extension).
     */
    #[ElementProperty(ElementPropertyType::String, 'The filename of the asset file.', readable: true, nonNull: true)]
    #[Gql(write: false)]
    #[Mcp(hint: 'Changing it renames the file.')]
    public function setFilename(string $filename): void
    {
        $this->_filename = $filename;
    }

    /**
     * Returns the file extension.
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The file extension for the asset file.', readable: true, writable: false, nonNull: true)]
    public function getExtension(): string
    {
        return pathinfo($this->_filename, PATHINFO_EXTENSION);
    }

    #[Override]
    protected function couldHaveAnimatedThumb(): bool
    {
        if ($this->getExtension() === 'gif') {
            return true;
        }

        return $this->getExtension() === 'webp';
    }

    /**
     * Returns the file’s MIME type based, if it can be determined.
     *
     * If a transform is applied via the `$transform` argument, the MIME type will be based on the transform’s format.
     *
     * @param  ImageTransform|string|TransformConfig|null  $transform  A transform handle or configuration that should be applied to the mime type
     *
     * @throws ImageTransformException if $transform is an invalid transform handle
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The file’s MIME type, if it can be determined.', readable: true, writable: false)]
    public function getMimeType(mixed $transform = null): ?string
    {
        if ($transform !== null) {
            try {
                return $this->transform($transform)->mimeType;
            } catch (NotSupportedException) {
                // The transformer can’t transform this file, so return its own value.
            }
        }

        return $this->_mimeType ?? File::getMimeTypeByExtension($this->_filename);
    }

    /**
     * Sets the file’s MIME type.
     */
    public function setMimeType(?string $mimeType): void
    {
        $this->_mimeType = $mimeType;
    }

    /**
     * Returns the file's format, if it can be determined.
     *
     * @param  ImageTransform|string|TransformConfig|null  $transform  A transform handle or configuration that should be applied to the image
     * @return string The asset's format
     *
     * @throws ImageTransformException If an invalid transform handle is supplied
     */
    #[AllowedInSandbox]
    public function getFormat(mixed $transform = null): string
    {
        if ($transform !== null) {
            try {
                return File::getExtensionByMimeType($this->transform($transform)->mimeType);
            } catch (NotSupportedException) {
                // The transformer can’t transform this file, so return its own value.
            }
        }

        return $this->getExtension();
    }

    /**
     * Returns the image height.
     *
     * @param  ImageTransform|string|TransformConfig|null  $transform  A transform handle or configuration that should be applied to the image
     */
    #[AllowedInSandbox]
    public function getHeight(mixed $transform = null): ?int
    {
        if ($transform !== null) {
            try {
                return $this->transform($transform)->height;
            } catch (NotSupportedException) {
                // The transformer can’t transform this file, so return its own value.
            }
        }

        return $this->_dimensions()[1];
    }

    /**
     * Sets the image height.
     *
     * @param  int|null  $height  the image height
     */
    public function setHeight(?int $height): void
    {
        $this->_height = $height;
    }

    /**
     * Returns the image width.
     *
     * @param  TransformConfig|string|ImageTransform|null  $transform  A transform handle or configuration that should be applied to the image
     */
    #[AllowedInSandbox]
    public function getWidth(array|string|ImageTransform|null $transform = null): ?int
    {
        if ($transform !== null) {
            try {
                return $this->transform($transform)->width;
            } catch (NotSupportedException) {
                // The transformer can’t transform this file, so return its own value.
            }
        }

        return $this->_dimensions()[0];
    }

    /**
     * Sets the image width.
     *
     * @param  int|null  $width  the image width
     */
    public function setWidth(?int $width): void
    {
        $this->_width = $width;
    }

    /**
     * Returns the formatted file size, if known.
     *
     * @param  int|null  $decimals  the number of digits after the decimal point
     * @param  bool  $short  whether the size should be returned in short form (“kB” instead of “kilobytes”)
     */
    #[AllowedInSandbox]
    public function getFormattedSize(?int $decimals = null, bool $short = true): ?string
    {
        if (! isset($this->size)) {
            return null;
        }

        if ($short) {
            return I18N::getFormatter()->asShortSize($this->size, $decimals);
        }

        return I18N::getFormatter()->asSize($this->size, $decimals);
    }

    /**
     * Returns the formatted file size in bytes, if known.
     *
     * @param  bool  $short  whether the size should be returned in short form (“B” instead of “bytes”)
     */
    #[AllowedInSandbox]
    public function getFormattedSizeInBytes(bool $short = true): ?string
    {
        if (! isset($this->size)) {
            return null;
        }
        $params = [
            'n' => $this->size,
            'nFormatted' => I18N::getFormatter()->asDecimal($this->size),
        ];
        if ($short) {
            return t('{nFormatted} B', $params);
        }

        return t('{nFormatted} {n, plural, =1{byte} other{bytes}}', $params);
    }

    /**
     * Returns the image dimensions.
     */
    #[AllowedInSandbox]
    public function getDimensions(): ?string
    {
        $width = $this->getWidth();
        $height = $this->getHeight();
        if (! $width || ! $height) {
            return null;
        }

        return $width.'×'.$height;
    }

    /**
     * Returns whether the image is landscape, portrait, or square, based on its width and height, or `null` if its
     * dimensions aren’t known.
     *
     * Images whose width and height differ by up to 2% count as square.
     *
     * @since 6.0.0
     */
    #[AllowedInSandbox]
    public function getOrientation(): ?ImageOrientation
    {
        $width = (int) $this->getWidth();
        $height = (int) $this->getHeight();

        return $width > 0 && $height > 0 ? ImageOrientation::fromDimensions($width, $height) : null;
    }

    /**
     * Returns the asset's path in the volume.
     *
     * @param  string|null  $filename  Filename to use. If not specified, the asset's filename will be used.
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The asset’s path in the volume.', readable: true, writable: false, nonNull: true)]
    public function getPath(?string $filename = null): string
    {
        return $this->folderPath.($filename ?: $this->_filename);
    }

    /**
     * Return the path where the source for this Asset's transforms should be.
     */
    public function getImageTransformSourcePath(): string
    {
        $volume = $this->getVolume();

        if ($volume->sourceDisk() instanceof LocalFilesystemAdapter) {
            return File::normalizePath($volume->sourceDisk()->path($this->getPath()));
        }

        return Path::assetSources($this->id.'.'.$this->getExtension());
    }

    /**
     * Get a temporary copy of the actual file.
     *
     * @throws VolumeException If unable to fetch file from volume.
     * @throws RuntimeException If no volume can be found.
     */
    public function getCopyOfFile(): string
    {
        $tempFilename = File::uniqueName($this->_filename);
        $tempPath = Path::temp($tempFilename);
        AssetsHelper::downloadFile($this->getVolume()->sourceDisk(), $this->getPath(), $tempPath);

        return $tempPath;
    }

    /**
     * Returns a stream of the actual file.
     *
     * @return resource
     *
     * @throws RuntimeException if [[volumeId]] is missing or invalid
     * @throws FilesystemException if a stream cannot be created
     */
    #[AllowedInSandbox]
    public function getStream()
    {
        $stream = $this->getVolume()->sourceDisk()->readStream($this->getPath());

        if (! is_resource($stream)) {
            throw new FilesystemException("Unable to open {$this->getPath()}.");
        }

        return $stream;
    }

    /**
     * Returns the file’s contents.
     *
     * @throws RuntimeException if [[volumeId]] is missing or invalid
     * @throws AssetException if a stream could not be created
     */
    #[AllowedInSandbox]
    public function getContents(): string
    {
        return stream_get_contents($this->getStream());
    }

    /**
     * Generates a base64-encoded [data URL](https://developer.mozilla.org/en-US/docs/Web/HTTP/Basics_of_HTTP/Data_URIs) for the asset.
     *
     * @throws RuntimeException if [[volumeId]] is missing or invalid
     * @throws AssetException if a stream could not be created
     */
    #[AllowedInSandbox]
    public function getDataUrl(): string
    {
        return Html::dataUrlFromString($this->getContents(), $this->getMimeType());
    }

    /**
     * Returns the URL of a 4:3 thumbnail that can cover an element card, or `null` if one can’t be generated.
     *
     * It’s returned whether or not the image is a good fit for a card (see [[canCoverCard()]]).
     */
    public function getCardCoverUrl(): ?string
    {
        return AssetsService::getThumbUrl($this, ...self::CARD_COVER_SIZE, iconFallback: false, mode: ImageTransformMode::Crop);
    }

    /**
     * Returns whether the asset’s image is a good fit for covering an element card, for cards whose thumb style is
     * `auto`.
     *
     * Only images that could be transparent are left out, along with images smaller than 480×360, which would be scaled
     * up, and images narrower than 3:4 or wider than 2:1, which would be cropped too far to tell what they show.
     */
    public function canCoverCard(): bool
    {
        if ($this->kind !== FileKind::Image->value || $this->hasCheckeredThumb()) {
            return false;
        }

        $width = (int) $this->getWidth();
        $height = (int) $this->getHeight();

        return $width >= 480 && $height >= 360 && $width * 4 >= $height * 3 && $width <= $height * 2;
    }

    /**
     * Returns a base64-encoded [data URL](https://developer.mozilla.org/en-US/docs/Web/HTTP/Basics_of_HTTP/Data_URIs)
     * of a small PNG blurred from the image's color grid, or `null` if its colors aren't known.
     *
     * The grid is scaled up three times with smooth interpolation between its regions, which browsers can scale up the
     * rest of the way without visible seams, so it makes a blurred placeholder for the image when used as a
     * `background-image` with `background-size: cover`.
     *
     * @see ImageColors::$grid
     * @see ColorGrid::interpolate()
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'A data URL of a tiny PNG made from the average colors of the image’s regions, which can be scaled up as a blurred placeholder for it, or null if it’s not an image or its colors aren’t known.', readable: true, writable: false)]
    public function getPlaceholderDataUrl(): ?string
    {
        $grid = $this->kind === FileKind::Image->value ? $this->analysis?->colors?->grid : null;

        if (! $grid) {
            return null;
        }

        // Cards show it twice: behind their cover image and their thumbnail
        if ($this->_placeholder !== null && $this->_placeholder[0] === $grid) {
            return $this->_placeholder[1];
        }

        $pixels = ColorGrid::interpolate($grid, self::PLACEHOLDER_SCALE);

        // Encoded by hand: drawing it pixel by pixel with an image library took ~20ms per image, and element
        // indexes show one for every image on the page.
        $data = '';

        foreach ($pixels as $row) {
            // Each scanline starts with its filter type: none
            $data .= "\0";

            // The pixels are already `#rrggbb` or `#rrggbbaa` strings, so their bytes are the RGBA values
            foreach ($row as $color) {
                $data .= hex2bin(substr($color, 1)).(strlen($color) > 7 ? '' : "\xff");
            }
        }

        $chunk = fn (string $type, string $body): string => pack('N', strlen($body)).$type.$body.pack('N', crc32($type.$body));
        // 8-bit RGBA, with default compression, filtering, and no interlacing
        $header = pack('N2C5', count($pixels[0]), count($pixels), 8, 6, 0, 0, 0);
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', $header).$chunk('IDAT', (string) gzcompress($data)).$chunk('IEND', '');

        $url = 'data:image/png;base64,'.base64_encode($png);
        $this->_placeholder = [$grid, $url];

        return $url;
    }

    /**
     * Returns a [BlurHash](https://blurha.sh) string for the image, or `null` if its colors aren't known.
     *
     * It's encoded from the image's color grid, smoothed the same way as {@see getPlaceholderDataUrl()}, with one
     * component per region: 4×3 for landscape and square images, and 3×4 for portrait ones. BlurHash has no alpha
     * channel, so transparent regions are blended over white.
     *
     * @see ImageColors::$grid
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'A [BlurHash](https://blurha.sh) string encoded from the image’s colors, or null if it’s not an image or its colors aren’t known.', readable: true, writable: false)]
    public function getBlurhash(): ?string
    {
        $grid = $this->kind === FileKind::Image->value ? $this->analysis?->colors?->grid : null;

        if (! $grid) {
            return null;
        }

        return Blurhash::encode(
            ColorGrid::interpolate($grid, self::PLACEHOLDER_SCALE),
            count($grid[0]),
            count($grid),
        );
    }

    /**
     * Returns whether this asset can be edited by the image editor.
     */
    public function getSupportsImageEditor(): bool
    {
        $ext = $this->getExtension();

        return strcasecmp($ext, 'svg') !== 0 && ImageHelper::canManipulateAsImage($ext);
    }

    /**
     * Returns the settings the control panel's image editor dialog opens this asset with.
     *
     * @return array<string, mixed>
     */
    public function getImageEditorSettings(): array
    {
        return [
            'assetId' => $this->id,
            'filename' => $this->getFilename(),
            'focalPoint' => $this->getHasFocalPoint() ? $this->getFocalPoint() : null,
            // The image's own dimensions, so the crop orientation can start on
            // whichever way round the picture already is. Named apart from
            // `orientation` below, which is the locale's text direction.
            'imageWidth' => $this->getWidth(),
            'imageHeight' => $this->getHeight(),
            ...static::sharedImageEditorSettings(),
        ];
    }

    /**
     * Returns the image editor settings that are the same for every asset.
     *
     * @return array<string, mixed>
     *
     * @internal
     */
    public static function sharedImageEditorSettings(): array
    {
        return [
            'imageEditorRatios' => Cms::config()->images->editorRatios,
            // Only Imagick can rotate by a fraction of a degree; GD rounds.
            'allowDegreeFractions' => Images::getIsImagick(),
            // Picks which cropper handles get the left and right labels.
            'orientation' => I18N::getLocale()->getOrientation(),
        ];
    }

    /**
     * Returns whether a user-defined focal point is set on the asset.
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::Boolean, 'Whether a user-defined focal point is set on the asset.', readable: true, writable: false, nonNull: true)]
    public function getHasFocalPoint(): bool
    {
        return isset($this->_focalPoint);
    }

    /**
     * Returns the focal point represented as an array with `x` and `y` keys, or null if it’s not an image.
     *
     * @param  bool  $asCss  whether the value should be returned in CSS syntax ("50% 25%") instead
     */
    /** @return array{x: float, y: float}|string|null */
    #[AllowedInSandbox]
    public function getFocalPoint(bool $asCss = false): array|string|null
    {
        if (! in_array($this->kind, [FileKind::Image->value, FileKind::Video->value], true)) {
            return null;
        }

        $focal = $this->_focalPoint ?? ['x' => 0.5, 'y' => 0.5];

        if ($asCss) {
            return ($focal['x'] * 100).'% '.($focal['y'] * 100).'%';
        }

        return $focal;
    }

    /**
     * Sets the asset's focal point.
     *
     * @throws InvalidArgumentException if $value is invalid
     */
    /** @param array{x: float|int|string, y: float|int|string}|string|null $value */
    #[ElementProperty(ElementPropertyType::String, 'The image or video focal point, as fractions of the width and height from the top-left corner in the format of "x;y", such as "0.5;0.5". Image transforms crop around it. Null clears it.', nullable: true)]
    public function setFocalPoint(array|string|null $value): void
    {
        if (is_array($value)) {
            if (! isset($value['x'], $value['y'])) {
                throw new InvalidArgumentException('$value should be a string or array with \'x\' and \'y\' keys.');
            }
            $value = [
                'x' => (float) $value['x'],
                'y' => (float) $value['y'],
            ];
        } elseif ($value !== null) {
            $focal = explode(';', $value);
            if (count($focal) !== 2) {
                throw new InvalidArgumentException('$value should be a string or array with \'x\' and \'y\' keys.');
            }
            $value = [
                'x' => (float) $focal[0],
                'y' => (float) $focal[1],
            ];
        }

        if ($value !== null && (
            $value['x'] < 0 ||
            $value['x'] > 1 ||
            $value['y'] < 0 ||
            $value['y'] > 1
        )) {
            $value = null;
        }

        $this->_focalPoint = $value;
    }

    #[Override]
    public function setAttributesFromRequest(array $values): void
    {
        // Determined from the file itself when one comes in, not by whoever's saving.
        unset($values['colors'], $values['analysis'], $values['previewText']);

        // The filename can only be changed via `newFilename` or `newLocation`, which validate it and move the file
        unset($values['filename']);

        parent::setAttributesFromRequest($values);
    }

    // Indexes, etc.
    // -------------------------------------------------------------------------

    #[Override]
    public function getAttributeHtml(string $attribute): string|Stringable
    {
        if ($this->isFolder) {
            return '';
        }

        return parent::getAttributeHtml($attribute);
    }

    #[Override]
    protected function attributeHtml(string $attribute): string
    {
        switch ($attribute) {
            case 'uploader':
                $uploader = $this->getUploader();

                return $uploader ? app(ElementHtml::class)->elementChipHtml($uploader) : '';

            case 'filename':
                return Html::tag('span', Html::encode($this->_filename), [
                    'class' => 'break-word',
                ]);

            case 'kind':
                return AssetsHelper::getFileKindLabel($this->kind);

            case 'size':
                if (! isset($this->size)) {
                    return '';
                }

                return Html::tag('span', $this->getFormattedSize(0), [
                    'title' => $this->getFormattedSizeInBytes(false),
                ]);

            case 'imageSize':
                return $this->getDimensions() ?? '';

            case 'width':
            case 'height':
                $size = $this->$attribute;

                return $size ? $size.'px' : '';

            case 'location':
                return $this->locationHtml();

            case 'imageType':
                return $this->imageTypeHtml();

            case 'colors':
                return $this->colorsHtml();

            case 'creator':
            case 'credit':
            case 'copyright':
            case 'dateTaken':
            case 'camera':
                return $this->embeddedMetadataHtml($attribute);

            case 'embeddedKeywords':
                return $this->embeddedMetadataHtml('keywords');
        }

        return parent::attributeHtml($attribute);
    }

    #[Override]
    public function getInlineAttributeInputHtml(string $attribute): string
    {
        if ($this->isFolder) {
            return '';
        }

        return parent::getInlineAttributeInputHtml($attribute);
    }

    #[Override]
    protected function inlineAttributeInputUi(string $attribute): ?Ui
    {
        return $attribute === 'alt'
            ? Ui::make([Field::make(control: Textarea::make('alt')->value($this->alt))])
            : parent::inlineAttributeInputUi($attribute);
    }

    /**
     * Returns the HTML for asset previews.
     *
     * @throws RuntimeException
     */
    public function getPreviewHtml(): string
    {
        $html = '';

        // See if we can show a thumbnail
        try {
            $showsIcon = ! in_array($this->kind, [FileKind::Video->value, FileKind::Audio->value], true)
                && AssetsService::getThumbUrl($this, 350, 190, iconFallback: false) === null;
            $previewInner = match ($this->kind) {
                FileKind::Video->value => Html::tag('video', Html::tag('source', '', [
                    'type' => $this->getMimeType(),
                    'src' => $this->url,
                ]), [
                    'class' => 'preview-thumb',
                    'controls' => true,
                    'preload' => 'metadata',
                ]),
                FileKind::Audio->value => Html::tag('audio', Html::tag('source', '', [
                    'src' => $this->url,
                    'type' => $this->getMimeType(),
                ]), [
                    'controls' => true,
                    'preload' => 'metadata',
                ]),
                default => $showsIcon
                    ? $this->getIconPreviewHtml()
                    : Html::tag('div', $this->getPreviewThumbImg(350, 190), [
                        'class' => 'preview-thumb',
                    ]),
            };

            $previewThumbHtml =
                Html::beginTag('div', [
                    'id' => 'thumb-container',
                    'class' => array_filter([
                        'preview-thumb-container',
                        $this->hasCheckeredThumb() ? 'checkered' : null,
                    ]),
                    ...($showsIcon
                        ? ['style' => ['background-image' => 'linear-gradient(color-mix(in oklab, var(--c-surface-sunken), black 5%), var(--c-surface-sunken))']]
                        : $this->previewBackgroundStyles()),
                ]).
                $previewInner.
                Html::endTag('div'); // .preview-thumb-container

            $html .= $previewThumbHtml;
        } catch (RuntimeException) {
            // NBD
        }

        return $html;
    }

    /**
     * Returns the attributes that fill the space around a letterboxed image.
     *
     * Images with transparent regions get a checkered background, so their
     * edges show. Others get a gradient between the colors of the image's
     * left and right edges, so it bleeds out to the sides, with a black
     * overlay that darkens it by 25% at the top, fading to 5% at the bottom.
     * The edge colors are 40% opaque over a transparent background, so the
     * gradient takes on the color of whatever it sits on.
     *
     * @return array<string, array<string, string>>
     */
    private function previewBackgroundStyles(): array
    {
        if ($this->kind !== FileKind::Image->value) {
            return [];
        }

        if ($this->hasTransparency()) {
            return [
                'style' => [
                    '--_checker-size' => '16px',
                    '--_checker-color' => 'var(--c-thumbnail-checker-color, hsl(211 13% 65% / 0.25));',
                    '--_checker-half' => 'calc(var(--_checker-size) / 2);',
                    'background-image' => <<<'CSS'
linear-gradient(45deg, var(--_checker-color) 25%, transparent 25%),
linear-gradient(135deg, var(--_checker-color) 25%, transparent 25%),
linear-gradient(45deg, transparent 75%, var(--_checker-color) 75%),
linear-gradient(135deg, transparent 75%, var(--_checker-color) 75%)
CSS,
                    'background-size' => 'var(--_checker-size) var(--_checker-size);',
                    'background-position' => <<<'CSS'
0 0,
var(--_checker-half) 0,
var(--_checker-half) calc(-1 * var(--_checker-half)),
0 var(--_checker-half)
CSS,
                ],
            ];
        }

        // ImageColors only holds hex colors, so these are safe to put in a `style` attribute.
        $left = $this->analysis?->colors?->left();
        $right = $this->analysis?->colors?->right();

        if ($left === null || $right === null) {
            return [];
        }

        return [
            'data' => [
                'theme' => 'dark',
            ],
            'style' => [
                'background-color' => 'transparent',
                'background-image' => "linear-gradient(#00000040, #0000000d), linear-gradient(to right, color-mix(in srgb, $left 40%, transparent), color-mix(in srgb, $right 40%, transparent))",
            ],
        ];
    }

    #[Override]
    public function getSidebarHtml(bool $static): string
    {
        return implode("\n", [
            $this->getPreviewHtml(),
            parent::getSidebarHtml($static),
        ]);
    }

    #[Override]
    protected function metaFieldsHtml(bool $static): string
    {
        return implode("\n", [
            FormFields::textFieldHtml([
                'label' => t('Filename'),
                'attribute' => 'newLocation',
                'id' => 'new-filename',
                'name' => 'newFilename',
                'value' => $this->_filename,
                'errors' => $this->errors()->get('newLocation'),
                'first' => true,
                'required' => true,
                'class' => ['text', 'filename'],
                'disabled' => $static,
            ]),
            parent::metaFieldsHtml($static),
        ]);
    }

    /** @return list<Node> */
    #[Override]
    protected function metaFieldsNodes(bool $static): array
    {
        return [
            Field::make(t('Filename'))
                ->icon('file')
                ->required()
                ->control(
                    Text::make('newFilename')
                        ->value($this->_filename)
                        ->mode($static ? ControlMode::Disabled : ControlMode::Editable),
                ),
            ...parent::metaFieldsNodes($static),
        ];
    }

    /**
     * Renaming validates the folder path and the filename together as
     * `newLocation`, but the field that produced the error posts `newFilename`,
     * so its messages move to the name the Control answers to. They're moved
     * rather than copied so the error summary doesn't list each one twice.
     *
     * @return array<string, list<string>>
     */
    #[Override]
    public function uiErrors(): array
    {
        $errors = parent::uiErrors();

        if (isset($errors['newLocation'])) {
            $errors['newFilename'] = [
                ...($errors['newFilename'] ?? []),
                ...$errors['newLocation'],
            ];

            unset($errors['newLocation']);
        }

        return $errors;
    }

    /** @return array<string, Closure(): bool|string> */
    #[Override]
    protected function metadata(): array
    {
        return [
            t('Folder') => $this->locationHtml(...),
            t('File size') => function () {
                $size = $this->getFormattedSize(0);
                if (! $size) {
                    return false;
                }
                $inBytes = $this->getFormattedSizeInBytes(false);

                return Html::tag('div', $size, [
                    'id' => 'file-size-value',
                    'title' => $inBytes,
                ]);
            },
            t('Uploaded by') => function () {
                $uploader = $this->getUploader();

                return $uploader ? app(ElementHtml::class)->elementChipHtml($uploader, [
                    'appearance' => 'plain',
                ]) : false;
            },
            t('Dimensions') => function () {
                $dimensions = $this->getDimensions();
                if (! $dimensions) {
                    return false;
                }

                return Html::tag('div', $dimensions, [
                    'id' => 'dimensions-value',
                ]);
            },
        ];
    }

    /** @return list<array<string, mixed>> */
    #[Override]
    public function getMetadataGroups(): array
    {
        return [...parent::getMetadataGroups(), $this->analysisMetadata()];
    }

    /**
     * Returns what was found in the image, which is shown apart from the rest of its metadata.
     *
     * @return array<string, Closure(): bool|string>
     */
    private function analysisMetadata(): array
    {
        return [
            t('Image type') => fn () => $this->imageTypeHtml() ?: false,
            t('Colors') => fn () => $this->colorsHtml() ?: false,
            // What the file’s own metadata says, where the asset doesn’t say the same already
            t('Embedded title') => fn () => $this->embeddedMetadataHtml('title') ?: false,
            t('Embedded alt text') => fn () => $this->embeddedMetadataHtml('altText') ?: false,
            t('Creator') => fn () => $this->embeddedMetadataHtml('creator') ?: false,
            t('Credit') => fn () => $this->embeddedMetadataHtml('credit') ?: false,
            t('Copyright') => fn () => $this->embeddedMetadataHtml('copyright') ?: false,
            t('Date taken') => fn () => $this->embeddedMetadataHtml('dateTaken') ?: false,
            t('Camera') => fn () => $this->embeddedMetadataHtml('camera') ?: false,
            t('Location') => fn () => $this->photoLocationHtml() ?: false,
        ];
    }

    /**
     * Returns where the image was taken, by its place name if its file has one, and a link to it in Google Maps, and a
     * map of it below, or an empty list if its file didn’t have GPS coordinates.
     *
     * The map is drawn from OpenStreetMap’s tiles rather than embedded, so it has no controls or text over it, and it’s
     * credited below. It’s hidden from assistive technology, since the place name and link say the same.
     *
     * @return list<string> The value, then the map, each its own `<dd>`
     */
    private function photoLocationHtml(): array
    {
        $metadata = $this->kind === FileKind::Image->value ? $this->analysis?->metadata : null;

        if ($metadata?->latitude === null || $metadata->longitude === null) {
            return [];
        }

        [$latitude, $longitude] = [$metadata->latitude, $metadata->longitude];
        $place = self::placeName($metadata);
        // The icon shows the link opens in a new window, which the hidden text says for assistive technology
        $newWindow = Html::tag('span', Icons::svg('external') ?? '', [
            'class' => ['cp-icon', 'ms-1'],
            'style' => ['--c-icon-size' => '0.8em'],
            'aria-hidden' => 'true',
        ]).' '.Html::tag('span', t('Opens in a new window'), ['class' => 'sr-only']);

        return [
            ($place !== null ? Html::tag('div', Html::encode($place)) : '').
            Html::tag('div', Html::a(
                t('View in Google Maps').$newWindow,
                'https://www.google.com/maps/search/?'.http_build_query(['api' => 1, 'query' => sprintf('%.6f,%.6f', $latitude, $longitude)]),
                ['target' => '_blank', 'rel' => 'noopener'],
            )),
            Html::beginTag('div', ['class' => 'cp-photo-location']).
            $this->photoLocationMapHtml($latitude, $longitude).
            Html::tag('div', Html::a(
                '© OpenStreetMap contributors'.$newWindow,
                'https://www.openstreetmap.org/copyright',
                ['target' => '_blank', 'rel' => 'noopener'],
            ), ['class' => 'cp-photo-location__caption text-xs']).
            Html::endTag('div'),
        ];
    }

    /**
     * Returns where an image was taken as a place name, from its city, state, and country, without repeating any of
     * them, such as for a city that’s also its state, or `null` if its file didn’t say.
     */
    private static function placeName(ImageMetadata $metadata): ?string
    {
        $parts = [];

        foreach ([$metadata->city, $metadata->state, $metadata->country] as $part) {
            if ($part !== null && ! in_array(mb_strtolower($part), array_map(mb_strtolower(...), $parts), true)) {
                $parts[] = $part;
            }
        }

        return $parts !== [] ? implode(', ', $parts) : null;
    }

    /**
     * Returns a map centered on a point, as the 3×3 OpenStreetMap tiles around it, which cover the map at any width the
     * sidebar can be, with a marker on the point.
     */
    private function photoLocationMapHtml(float $latitude, float $longitude): string
    {
        $zoom = 15;
        $count = 2 ** $zoom;
        $latitudeRadians = deg2rad($latitude);
        // Where the point is in the Web Mercator projection, in tiles
        $x = ($longitude + 180) / 360 * $count;
        $y = (1 - log(tan($latitudeRadians) + 1 / cos($latitudeRadians)) / M_PI) / 2 * $count;
        [$tileX, $tileY] = [(int) floor($x), (int) floor($y)];
        $tiles = '';

        for ($row = -1; $row <= 1; $row++) {
            for ($column = -1; $column <= 1; $column++) {
                $tileRow = $tileY + $row;

                // Beyond the poles, there’s nothing to show, though the column wraps around the world
                $tiles .= $tileRow >= 0 && $tileRow < $count
                    ? Html::tag('img', '', [
                        'src' => sprintf('https://tile.openstreetmap.org/%d/%d/%d.png', $zoom, (($tileX + $column) % $count + $count) % $count, $tileRow),
                        'alt' => '',
                        'loading' => 'lazy',
                    ])
                    : Html::tag('span');
            }
        }

        return Html::tag('div',
            Html::tag('div', $tiles, [
                'class' => 'cp-photo-location__tiles',
                // The point is a tile in from the grid’s corner, plus where it is in its own tile
                'style' => [
                    'translate' => sprintf('-%.1fpx -%.1fpx', 256 + ($x - $tileX) * 256, 256 + ($y - $tileY) * 256),
                ],
            ]).
            Html::tag('span', Icons::svg('location-dot') ?? '', ['class' => 'cp-photo-location__marker']),
            [
                'class' => 'cp-photo-location__map',
                'aria-hidden' => 'true',
            ],
        );
    }

    private function imageTypeHtml(): string
    {
        return Html::encode($this->getImageType()?->label() ?? '');
    }

    /**
     * Returns the image’s main colors as a bar.
     */
    private function colorsHtml(): string
    {
        $colors = $this->kind === FileKind::Image->value ? $this->analysis?->colors : null;

        return self::colorBarHtml($colors->palette ?? [], $colors->weights ?? []);
    }

    /**
     * Returns a bar of colors tiled together, each as wide as the share of the image it covers, or all the same width
     * if that isn’t known.
     *
     * The bar is named for assistive technology by its colors’ names and shares, so a color is never only told by its
     * color, and its colors’ names show when it’s hovered.
     *
     * @param  list<string>  $palette  Hex colors
     * @param  list<float>  $weights  How much of the image each color covers, or none
     */
    private static function colorBarHtml(array $palette, array $weights): string
    {
        if ($palette === []) {
            return '';
        }

        $formatter = I18N::getFormatter();
        $segments = [];
        $names = [];
        $labels = [];

        foreach ($palette as $index => $hex) {
            $weight = $weights[$index] ?? null;
            $name = ColorNames::label(ColorNames::name($hex));
            $names[] = $name;
            $labels[] = $weight !== null ? "$name {$formatter->asPercent($weight, 0)}" : $name;
            $segments[] = Html::tag('span', '', [
                'style' => [
                    'background-color' => $hex,
                    'flex-grow' => (string) ($weight ?? 1),
                ],
            ]);
        }

        return Html::tag('div', implode('', $segments), [
            'class' => 'cp-color-bar',
            'role' => 'img',
            'aria-label' => implode(', ', $labels),
            // Each name once, since several of an image’s colors often go by the same one
            'title' => implode(', ', array_unique($names)),
        ]);
    }

    /**
     * Returns the HTML for a value from the image’s embedded metadata, or an empty string if it doesn’t have one. Its
     * title and alt text are left out when the asset’s are the same.
     */
    private function embeddedMetadataHtml(string $attribute): string
    {
        $metadata = $this->kind === FileKind::Image->value ? $this->analysis?->metadata : null;

        if ($metadata === null) {
            return '';
        }

        $value = match ($attribute) {
            'title' => $metadata->title !== $this->title ? $metadata->title : null,
            'altText' => $metadata->altText !== $this->alt ? $metadata->altText : null,
            'keywords' => $metadata->keywords !== [] ? implode(', ', $metadata->keywords) : null,
            'dateTaken' => $metadata->dateTaken !== null ? $this->dateTakenText($metadata->dateTaken) : null,
            default => $metadata->$attribute,
        };

        return Html::encode($value ?? '');
    }

    /**
     * Formats when the image was taken in the time it was taken, rather than converting it to the system’s time zone,
     * and as just a date when the file only gives one.
     */
    private function dateTakenText(string $dateTaken): string
    {
        // ISO 8601, so the first 19 characters are the date and time, without the UTC offset
        $date = Date::parse(substr($dateTaken, 0, 19));
        $formatter = I18N::getFormatter();

        return $date->format('H:i:s') === '00:00:00'
            ? $formatter->asDate($date, Formatter::FORMAT_WIDTH_SHORT)
            : $formatter->asDateTime($date, Formatter::FORMAT_WIDTH_SHORT);
    }

    private function locationHtml(): string
    {
        $volume = $this->getVolume();
        $isTemp = $volume->isTemporary();

        if (! $isTemp) {
            $uri = "assets/$volume->handle";
            $items = [
                Html::a(t(Html::encode($volume->name), category: 'site'), Url::cpUrl($uri)),
            ];
        } else {
            $items = [
                Html::tag('span', t(Html::encode($volume->name), category: 'site')),
            ];
        }
        if ($this->folderPath) {
            $subfolders = Arr::whereNotEmpty(explode('/', $this->folderPath));
            foreach ($subfolders as $subfolder) {
                if (! $isTemp) {
                    $uri .= "/$subfolder";
                    $items[] = Html::a($subfolder, Url::cpUrl($uri));
                } else {
                    $items[] = Html::tag('span', $subfolder);
                }
            }
        }

        $items = array_map(fn ($item) => Html::li($item)->encode(false), $items);

        return Html::ul()->items(...$items)->class('path')->render();
    }

    #[Override]
    public function getGqlTypeName(): string
    {
        return self::gqlTypeName($this->getVolume());
    }

    /** @return list<string> */
    #[Override]
    public function attributes(): array
    {
        $names = array_flip(parent::attributes());

        unset(
            $names['avoidFilenameConflicts'],
            $names['keepFileOnDelete'],
            $names['replaceFileOnDelete'],
            $names['previewText'],
            $names['sanitizeOnUpload'],
            $names['uploadAnalysis'],
        );

        $names['extension'] = true;
        $names['filename'] = true;
        $names['focalPoint'] = true;
        $names['hasFocalPoint'] = true;
        $names['height'] = true;
        $names['mimeType'] = true;
        $names['path'] = true;
        $names['volumeId'] = true;
        $names['width'] = true;

        return array_keys($names);
    }

    #[Override]
    public function extraFields(): array
    {
        $names = parent::extraFields();
        $names[] = 'folder';
        $names[] = 'volume';

        return $names;
    }

    // Events
    // -------------------------------------------------------------------------

    #[Override]
    public function beforeSave(bool $isNew): bool
    {
        if (! isset($this->_filename)) {
            if (isset($this->newLocation)) {
                [, $this->filename] = AssetsHelper::parseFileLocation($this->newLocation);
            } elseif (isset($this->newFilename)) {
                $this->filename = $this->newFilename;
                $this->newFilename = null;
            }
        }

        // A rename without an extension keeps the current one (#19950)
        if (isset($this->newFilename, $this->_filename) && ! isset($this->tempFilePath)) {
            $this->newFilename = $this->filenameWithExtension($this->newFilename);
        }

        if ($this->newFilename === '' || $this->newFilename === $this->getFilename()) {
            $this->newFilename = null;
        }

        // newFolderId/newFilename => newLocation
        if (isset($this->newFolderId) || isset($this->newFilename)) {
            $folderId = $this->newFolderId ?: $this->folderId;
            $filename = $this->newFilename ?? $this->_filename;
            $this->newLocation = "{folder:$folderId}$filename";
            $this->newFolderId = $this->newFilename = null;
        }

        // An assigned folder is the upload destination, not a file the new asset already owns.
        if ($isNew && isset($this->folderId) && ($this->tempFilePath !== null || $this->uploadSource !== null)) {
            $this->newLocation ??= "{folder:$this->folderId}$this->_filename";
            $this->folderId = null;
        }

        // Get the (new?) folder ID
        if (isset($this->newLocation)) {
            [$folderId] = AssetsHelper::parseFileLocation($this->newLocation);
        } else {
            $folderId = $this->folderId;
        }

        // A staged image is downloaded when it's on hand anyway, or has to be: to clean it, which would strip its
        // metadata if it weren't read first, or to read its dimensions when they can't be read from the start of the
        // file. Otherwise, such as for an image uploaded straight to a remote filesystem, it's left where it is, and a
        // queue job samples its colors and metadata instead.
        if ($this->uploadSource !== null && AssetsHelper::getFileKindByExtension($this->_filename) === FileKind::Image->value) {
            if ($this->uploadSource->isLocal() || $this->shouldSanitizeUpload()) {
                $this->tempFilePath ??= $this->uploadSource->localPath();
            } elseif (($this->_uploadDimensions = $this->uploadSource->imageSize()) === null) {
                $this->tempFilePath ??= $this->uploadSource->localPath();
            }
        }

        // Fire a 'beforeHandleFile' event if we're going to be doing any file operations in afterSave()
        if (isset($this->newLocation) || isset($this->tempFilePath) || $this->uploadSource !== null) {
            event(new AssetFileHandling($this, isNew: ! $this->id));
        }

        if (! $isNew && ($this->newLocation !== null || $this->tempFilePath !== null || $this->uploadSource !== null) &&
            $this->ruleset instanceof AssetRules && $this->ruleset->lockDestination !== null &&
            ! ($this->ruleset->lockDestination)($this->getFilename(), $this->getFolder())) {
            $this->errors()->add('filename', t('Couldn’t save {type}.', ['type' => self::displayName()]));

            return false;
        }

        // Set the kind based on filename
        $this->_setKind();

        // Give it a default title based on the file name, if it doesn't have a title yet
        if (! $this->id && ! $this->title) {
            $this->title = AssetsHelper::filename2Title(pathinfo($this->_filename, PATHINFO_FILENAME));
        }

        // Take an uploaded image’s metadata from the uploader, or read it before it’s cleaned in afterSave(), which
        // strips it, and fill in its alt text, and a new image’s title, from it
        if (
            ($this->uploadAnalysis?->metadata !== null || (
                isset($this->tempFilePath) &&
                AssetsHelper::getFileKindByExtension($this->tempFilePath) === FileKind::Image->value
            )) &&
            $this->ruleset->inScenarios(AssetRules::SCENARIO_CREATE, AssetRules::SCENARIO_REPLACE)
        ) {
            $this->_uploadMetadata = $this->uploadAnalysis->metadata ?? Images::metadata($this->tempFilePath);

            $changes = app(ImageAnalyzer::class)->metadataChanges($this, $this->_uploadMetadata);

            foreach ($changes->siteAttributes[$this->siteId] ?? [] as $attribute => $value) {
                $this->$attribute = $value;
            }

            // Other sites are filled in once the asset has been saved to them
            $this->_otherSitesMetadata = $this->_uploadMetadata;
        }

        // Set the field layout
        $volume = Folders::getFolderById($folderId)->getVolume();

        if (! $volume->isTemporary()) {
            $this->fieldLayoutId = $volume->fieldLayoutId;
        }

        return parent::beforeSave($isNew);
    }

    /**
     * Returns whether an uploaded image should be sanitized, which strips its metadata, unless the `images.preserveExifData`
     * config setting is enabled.
     */
    private function shouldSanitizeUpload(): bool
    {
        return $this->ruleset->inScenarios(AssetRules::SCENARIO_REPLACE, AssetRules::SCENARIO_CREATE) &&
            ($this->sanitizeOnUpload ?? (
                ! request()->isCpRequest() ||
                Cms::config()->assets->sanitizeCpImageUploads
            ));
    }

    /**
     * Sets the asset’s kind based on its filename.
     */
    private function _setKind(): void
    {
        if (isset($this->_filename)) {
            $this->kind = AssetsHelper::getFileKindByExtension($this->_filename);
        }
    }

    /**
     * @throws RuntimeException
     */
    #[Override]
    public function afterSave(bool $isNew): void
    {
        if (! $this->propagating) {
            $isImage = isset($this->tempFilePath) && AssetsHelper::getFileKindByExtension($this->tempFilePath) === FileKind::Image->value;
            // Includes new assets for files that are already in place, such as ones uploaded straight to their filesystem
            $hasNewFile = $isNew || isset($this->tempFilePath) || $this->uploadSource !== null;

            $fallbackWidth = null;
            $fallbackHeight = null;

            if ($isImage) {
                if ($this->shouldSanitizeUpload()) {
                    ImageHelper::cleanImageByPath($this->tempFilePath);
                }

                // if we're creating or replacing and image, get the width or height via getimagesize
                // in case loadImage is not able to get them properly (e.g. imagick runs out of memory)
                if ($this->ruleset->inScenarios(AssetRules::SCENARIO_REPLACE, AssetRules::SCENARIO_CREATE)) {
                    $imageSize = getimagesize($this->tempFilePath);
                    if (isset($imageSize[0])) {
                        $fallbackWidth = $imageSize[0];
                    }
                    if (isset($imageSize[1])) {
                        $fallbackHeight = $imageSize[1];
                    }
                }
            }

            // Relocate the file?
            if (isset($this->newLocation) || isset($this->tempFilePath) || $this->uploadSource !== null) {
                $this->_relocateFile($isNew);
            }

            // Get the asset record
            if (! $isNew) {
                $model = AssetModel::findOrFail($this->id);
            } else {
                $model = new AssetModel;
                $model->id = (int) $this->id;
            }

            $model->filename = $this->_filename;
            $model->volumeId = $this->getVolumeId();
            $model->folderId = (int) $this->folderId;
            $model->uploaderId = (int) $this->uploaderId ?: null;
            $model->kind = $this->kind;
            $model->size = (int) $this->size ?: null;
            $model->width = (int) $this->_width ?: $fallbackWidth;
            $model->height = (int) $this->_height ?: $fallbackHeight;
            $model->dateModified = Query::prepareDateForDb($this->dateModified);

            if (isset($this->_mimeType)) {
                $model->mimeType = $this->_mimeType;
            }

            if ($this->getHasFocalPoint()) {
                $focal = $this->getFocalPoint();
                $model->focalPoint = number_format($focal['x'], 4).';'.number_format($focal['y'], 4);
            } else {
                $model->focalPoint = null;
            }

            $model->analysis = $this->analysis?->toArray();

            if ($this->previewTextChanged) {
                $model->previewText = $this->previewText;
            }

            $model->save();
            $this->previewTextChanged = false;

            // Copies of the image are found by its hash
            if ($isNew || $model->wasChanged('analysis')) {
                app(ImageDuplicates::class)->index($this->id, $this->analysis?->hash);
            }

            // we're not propagating at this point, so save the alt ONLY against the site we're saving to
            DB::table(Table::ASSETS_SITES)
                ->upsert([
                    'assetId' => $this->id,
                    'siteId' => $this->siteId,
                    'alt' => $this->alt,
                ], ['assetId', 'siteId']);

            // New images are analyzed, such as for alt text, by any AI tasks that are set up, and sampled for anything
            // that neither the uploader nor Craft could read from their file when they were saved
            if ($hasNewFile && $this->kind === FileKind::Image->value) {
                app(ImageAnalyzer::class)->queue($this, sample: true);
            }
        }

        $upsert = false;
        if (
            $this->propagating &&
            $this->propagatingFrom &&
            ! $isNew
        ) {
            /** @var self $from */
            $from = $this->propagatingFrom;

            if (
                $this->alt !== $from->alt &&
                $this->getAltTranslationKey() === $from->getAltTranslationKey()
            ) {
                $upsert = true;
                $this->alt = $from->alt;
            }
        }

        if ($upsert || $this->propagateAll) {
            DB::table(Table::ASSETS_SITES)
                ->upsert([
                    'assetId' => $this->id,
                    'siteId' => $this->siteId,
                    'alt' => $this->alt,
                ], ['assetId', 'siteId']);
        }

        parent::afterSave($isNew);
    }

    #[Override]
    public function afterPropagate(bool $isNew): void
    {
        if ($this->_otherSitesMetadata !== null && ! $this->propagating) {
            $metadata = $this->_otherSitesMetadata;
            $this->_otherSitesMetadata = null;
            app(ImageAnalyzer::class)->fillOtherSitesFromMetadata($this, $metadata);
        }

        parent::afterPropagate($isNew);
    }

    #[Override]
    public function beforeDelete(): bool
    {
        if (! parent::beforeDelete()) {
            return false;
        }

        // Check the stored state, as this instance’s dateDeleted could be from a deletion that was rolled back
        $record = DB::table(Table::ASSETS, 'assets')
            ->join(Table::ELEMENTS.' as elements', 'elements.id', 'assets.id')
            ->where('assets.id', $this->id)
            ->first(['elements.dateDeleted', 'assets.deletedWithVolume']);

        // A trashed asset’s file was moved to the trash or deleted, unless it was deleted with its volume
        $this->fileGoneWithTrash = $record && $record->dateDeleted !== null && ! $record->deletedWithVolume;

        // Update the asset record
        DB::table(Table::ASSETS)
            ->where('id', $this->id)
            ->update([
                'deletedWithVolume' => $this->deletedWithVolume,
            ]);

        return true;
    }

    #[Override]
    public function afterDelete(): void
    {
        $trashedAssetDisk = $this->hardDelete ? null : Cms::config()->assets->getTrashDisk();

        if (! $this->keepFileOnDelete && ! $this->fileGoneWithTrash) {
            $oldUrl = $this->getUrl();

            if ($trashedAssetDisk !== null) {
                $this->moveFileToTrash($trashedAssetDisk);
            } elseif (! $this->replaceFileOnDelete) {
                $disk = $this->getVolume()->sourceDisk();
                $path = $this->getPath();
                // A pending rename may need this file to move it back on rollback.
                if (AssetsService::hasPendingOverwrites()) {
                    $this->backupFile($disk, $path);
                }
                try {
                    $disk->delete($path);
                } catch (UnableToDeleteFile) {
                    // NBD
                }
            }

            event(new AssetFileChanged(
                asset: $this,
                change: AssetFileChange::Deleted,
                oldVolume: $this->getVolume(),
                oldPath: $this->getPath(),
                oldUrl: $oldUrl,
            ));
        }

        if ($this->hardDelete && $this->trashedFileExists) {
            $this->deleteTrashedFile();
        }

        $this->deleteTransformData();
        parent::afterDelete();
    }

    #[Override]
    public function afterDeleteForSite(): void
    {
        // Delete the site-specific asset data
        DB::table(Table::ASSETS_SITES)
            ->where('assetId', $this->id)
            ->where('siteId', $this->siteId)
            ->delete();

        parent::afterDeleteForSite();
    }

    #[Override]
    public function beforeRestore(): bool
    {
        // Only allow the asset to be restored if its file can be too, without overwriting a file that has taken its place
        return $this->canRestoreFile() &&
            ! ($this->trashedFileExists && $this->getVolume()->sourceDisk()->exists($this->getPath())) &&
            parent::beforeRestore();
    }

    #[Override]
    public function afterRestore(): void
    {
        if ($this->trashedFileExists) {
            /** @var AssetRules $rules */
            $rules = $this->ruleset;
            $release = AssetsService::reserveSaveDestinations($rules);
            try {
                if (! ($rules->lockDestination)($this->getFilename(), $this->getFolder())) {
                    throw new FileException(t('Couldn’t save {type}.', ['type' => self::displayName()]));
                }
                $this->restoreFileFromTrash();
            } finally {
                if ($release !== null) {
                    $release();
                }
            }

            event(new AssetFileChanged(
                asset: $this,
                change: AssetFileChange::Restored,
                oldVolume: $this->getVolume(),
                oldPath: $this->getPath(),
                oldUrl: $this->getUrl(),
            ));
        }

        parent::afterRestore();
    }

    /**
     * Returns the path to the asset’s file on the trashed asset disk: its ID, followed by its extension.
     *
     * @see AssetsConfig::$trashDisk
     */
    public function getTrashedFilePath(): string
    {
        $extension = $this->getExtension();

        return $extension !== '' ? "$this->id.$extension" : (string) $this->id;
    }

    /**
     * Returns whether the asset’s file can be restored along with it: either it was moved to the trashed asset disk,
     * which is still configured, or it was left in place when the asset’s volume was deleted.
     */
    private function canRestoreFile(): bool
    {
        return $this->deletedWithVolume || (
            $this->trashedFileExists &&
            Cms::config()->assets->getTrashDisk() !== null
        );
    }

    /**
     * Moves the asset’s file to the trashed asset disk, so it can be put back if the asset is restored.
     */
    private function moveFileToTrash(string $trashedAssetDisk): void
    {
        $sourceDisk = $this->getVolume()->sourceDisk();
        $path = $this->getPath();

        if (! $sourceDisk->exists($path)) {
            return;
        }

        $trashDisk = Storage::disk($trashedAssetDisk);
        $trashPath = $this->getTrashedFilePath();
        $this->copyFileBetweenDisks($sourceDisk, $path, $trashDisk, $trashPath);

        // The disks aren't part of the transaction, so the original only goes once the deletion is committed, and the
        // copy if it's rolled back
        if (! $this->replaceFileOnDelete) {
            DB::afterCommit(fn () => $sourceDisk->delete($path));
        }
        DB::afterRollBack(function () use ($trashDisk, $trashPath) {
            $trashDisk->delete($trashPath);
            $this->trashedFileExists = false;
        });

        DB::table(Table::ASSETS)->where('id', $this->id)->update(['trashedFileExists' => true]);
        $this->trashedFileExists = true;
    }

    /**
     * Moves the asset’s file back from the trashed asset disk into its volume.
     *
     * @throws FileException if a file took the asset’s place after beforeRestore() checked for one
     */
    private function restoreFileFromTrash(): void
    {
        $trashedAssetDisk = Storage::disk((string) Cms::config()->assets->getTrashDisk());
        $volumeDisk = $this->getVolume()->sourceDisk();
        $path = $this->getPath();

        if ($volumeDisk->exists($path)) {
            throw new FileException(t('A file with the name “{filename}” already exists.', ['filename' => $this->_filename]));
        }

        $trashPath = $this->getTrashedFilePath();
        $this->copyFileBetweenDisks($trashedAssetDisk, $trashPath, $volumeDisk, $path);

        // As with trashing it, the trashed file only goes once the restoration is committed, and the copy if it's
        // rolled back
        DB::afterCommit(fn () => $trashedAssetDisk->delete($trashPath));
        AssetsService::onOverwriteRollback(function () use ($volumeDisk, $path) {
            $volumeDisk->delete($path);
            $this->trashedFileExists = true;
        });

        DB::table(Table::ASSETS)->where('id', $this->id)->update(['trashedFileExists' => false]);
        $this->trashedFileExists = false;
    }

    private function deleteTrashedFile(): void
    {
        $trashedAssetDisk = Cms::config()->assets->getTrashDisk();

        if ($trashedAssetDisk !== null) {
            $trashPath = $this->getTrashedFilePath();
            DB::afterCommit(fn () => Storage::disk($trashedAssetDisk)->delete($trashPath));
        }
    }

    private function backupFile(Filesystem $disk, string $path, bool $moveSource = false): void
    {
        // The trash copy has its own rollback cleanup, and unindexed files have no trash copy.
        if (! $disk->exists($path)) {
            if ($moveSource) {
                throw new FilesystemException("Unable to move $path");
            }

            AssetsService::onOverwriteRollback(fn () => $disk->delete($path));

            return;
        }

        $temp = Storage::disk('craft-tmp');
        $backup = 'asset-overwrites/'.Str::uuid();
        $visibility = $disk->getVisibility($path);
        $this->copyFileBetweenDisks($disk, $path, $temp, $backup);
        DB::afterCommit(fn () => $temp->delete($backup));
        AssetsService::onOverwriteRollback(function () use ($disk, $path, $visibility, $temp, $backup, $moveSource) {
            // A failed move may have left the source in place on a read-only disk.
            if (! $moveSource || ! $disk->exists($path)) {
                $this->copyFileBetweenDisks($temp, $backup, $disk, $path, $visibility);
            }
            $temp->delete($backup);
        });
    }

    /**
     * Streams a file from one disk to another, so large files aren’t read into memory.
     *
     * @throws FilesystemException
     */
    private function copyFileBetweenDisks(Filesystem $from, string $fromPath, Filesystem $to, string $toPath, ?string $visibility = null): void
    {
        $stream = $from->readStream($fromPath);

        if (! is_resource($stream)) {
            throw new FilesystemException("Unable to read $fromPath.");
        }

        try {
            $options = $visibility === null ? [] : ['visibility' => $visibility];
            if (! $to->writeStream($toPath, $stream, $options)) {
                throw new FilesystemException("Unable to write $toPath.");
            }
        } finally {
            // Some adapters close the stream themselves
            if (get_resource_type($stream) === 'stream') {
                fclose($stream);
            }
        }
    }

    /** @return array<string, array<string, bool|int|string|null>> */
    #[Override]
    public function getHtmlAttributes(string $context): array
    {
        if ($this->isFolder) {
            $attributes = [
                'data' => [
                    'is-folder' => true,
                    'folder-id' => $this->folderId,
                    'folder-name' => $this->title,
                    'source-path' => Json::encode($this->sourcePath),
                    'has-children' => Folders::foldersExist(['parentId' => $this->folderId]),
                ],
            ];

            $user = currentUser();

            if ($user && Gate::check('moveFolderFrom', $this->getFolder())) {
                $attributes['data']['movable'] = true;
            }

            return $attributes;
        }

        return parent::getHtmlAttributes($context);
    }

    /** @return array<string, array<string, bool|int|string|null>> */
    #[Override]
    protected function htmlAttributes(string $context): array
    {
        $attributes = [
            'data' => [
                'kind' => $this->kind,
                'alt' => $this->alt,
                'filename' => $this->filename,
                'animated' => $this->couldHaveAnimatedThumb(),
            ],
        ];

        if ($this->kind === FileKind::Image->value) {
            $attributes['data']['image-width'] = $this->getWidth();
            $attributes['data']['image-height'] = $this->getHeight();
        }

        $volume = $this->getVolume();
        $imageEditable = $context === ElementSources::CONTEXT_INDEX && $this->getSupportsImageEditor();

        if ($volume->isTemporary() || craftAuth()->id() === $this->uploaderId) {
            $attributes['data']['own-file'] = true;
            $movable = $replaceable = true;
        } else {
            $attributes['data']['peer-file'] = true;
            $movable = (
                Gate::check("savePeerAssets:$volume->uid") &&
                Gate::check("deletePeerAssets:$volume->uid")
            );
            $replaceable = Gate::check("replacePeerFiles:$volume->uid");
            $imageEditable = (
                $imageEditable &&
                (Gate::check("editPeerImages:$volume->uid"))
            );
        }

        if ($movable) {
            $attributes['data']['movable'] = true;
        }

        if ($replaceable) {
            $attributes['data']['replaceable'] = true;
        }

        if ($imageEditable) {
            $attributes['data']['editable-image'] = true;
        }

        if ($this->dateDeleted && $this->canRestoreFile() && Gate::check('save', $this)) {
            $attributes['data']['restorable'] = true;
        }

        return $attributes;
    }

    /**
     * Returns the width and height of the image.
     *
     * @param  ImageTransform|string|TransformConfig|null  $transform
     * @return array{int|null, int|null}
     */
    private function _dimensions(mixed $transform = null): array
    {
        if (! in_array($this->kind, [FileKind::Image->value, FileKind::Video->value], true)) {
            return [null, null];
        }

        if (! $this->_width || ! $this->_height) {
            if (
                $this->kind === FileKind::Image->value &&
                $this->ruleset->getScenario() !== AssetRules::SCENARIO_CREATE
            ) {
                Log::warning("Asset $this->id is missing its width or height", [__METHOD__]);
            }

            return [null, null];
        }

        if ($transform === null || ! ImageHelper::canManipulateAsImage($this->getExtension())) {
            return [$this->_width, $this->_height];
        }

        $transform = ImageTransformHelper::normalizeTransform($transform);

        return ImageHelper::targetDimensions(
            $this->_width,
            $this->_height,
            $transform->width,
            $transform->height,
            $transform->mode,
            $transform->upscale
        );
    }

    /**
     * Relocates the file after the element has been saved.
     *
     * @throws VolumeException if a file operation errored
     * @throws Exception if something else goes wrong
     */
    private function _relocateFile(bool $isNew): void
    {
        // Get the (new?) folder ID & filename
        if (isset($this->newLocation)) {
            [$folderId, $filename] = AssetsHelper::parseFileLocation($this->newLocation);
        } else {
            $folderId = $this->folderId;
            $filename = $this->_filename;
        }

        $hasNewFolder = $folderId !== $this->folderId;

        $tempPath = $this->tempFilePath;

        $oldFolder = $this->folderId ? Folders::getFolderById($this->folderId) : null;
        $oldVolume = $oldFolder?->getVolume();

        $newFolder = $hasNewFolder ? Folders::getFolderById($folderId) : $oldFolder;
        $newVolume = $hasNewFolder ? $newFolder->getVolume() : $oldVolume;

        $oldPath = $this->folderId ? $this->getPath() : null;
        $newPath = ($newFolder->path ? rtrim((string) $newFolder->path, '/').'/' : '').$filename;

        $oldDisk = $oldVolume?->sourceDisk();
        $newDisk = $newVolume->sourceDisk();
        $sameFile = $oldDisk !== null && $oldPath !== null &&
            $oldVolume?->getResolvedDisk() === $newVolume->getResolvedDisk() &&
            $oldDisk->path($oldPath) === $newDisk->path($newPath);

        if ($tempPath !== null && ! $this->_validateTempFilePath()) {
            Log::info("Prevented saving $tempPath as an asset. It must be located within a temp directory or the project root (excluding system directories).");
            throw new FileException(t('There was an error relocating the file.'));
        }

        if (($this->uploadSource !== null || $tempPath !== null) && (! $isNew || AssetsService::hasPendingOverwrites())) {
            $this->backupFile($newDisk, $newPath);
            if (! $isNew && ! $sameFile && $oldDisk !== null && $oldPath !== null) {
                $this->backupFile($oldDisk, $oldPath);
            }
        }

        if ($this->uploadSource !== null) {
            $this->uploadSource->storeAs($newDisk, $newPath, $this->getMimeType() ?? 'application/octet-stream', $tempPath);
        } elseif ($tempPath !== null) {
            if (($stream = fopen($tempPath, 'rb')) === false) {
                File::delete($tempPath);
                throw new FileException(t('Could not open file for streaming at {path}', ['path' => $tempPath]));
            }

            try {
                if (! $newDisk->writeStream($newPath, $stream, [
                    'mimetype' => File::getMimeType($tempPath),
                ])) {
                    throw new FilesystemException("Unable to write stream to path: $newPath");
                }
            } catch (FilesystemException $exception) {
                report($exception);
                throw $exception;
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } elseif (! $sameFile) {
            if ($oldDisk === null || $oldPath === null) {
                throw new FileException(t('There was an error relocating the file.'));
            }

            $nativeMove = $oldVolume->id === $newVolume->id;
            // A standalone rename can be reversed without downloading the whole file. An outer
            // transaction can move or delete it again before rollback, so keep an independent copy.
            $backup = ! $nativeMove || AssetsService::hasOuterTransaction() || AssetsService::hasPendingOverwrites();
            if ($backup) {
                $this->backupFile($oldDisk, $oldPath, moveSource: true);
                $this->backupFile($newDisk, $newPath);
            }

            if ($nativeMove) {
                if (! $oldDisk->move($oldPath, $newPath)) {
                    throw new FilesystemException("Unable to move $oldPath to $newPath");
                }
                if (! $backup) {
                    AssetsService::onOverwriteRollback(function () use ($oldDisk, $newPath, $oldPath) {
                        if (! $oldDisk->move($newPath, $oldPath)) {
                            throw new FilesystemException("Unable to move $newPath to $oldPath");
                        }
                    });
                }
            } else {
                new MountManager([
                    'source' => $oldDisk->getDriver(),
                    'destination' => $newDisk->getDriver(),
                ])->move("source://$oldPath", "destination://$newPath", [
                    'visibility' => $newDisk->getConfig()['visibility'] ?? 'private',
                ]);
            }
        }

        if (
            ($this->uploadSource !== null || $tempPath !== null) &&
            $oldDisk !== null &&
            ! $sameFile
        ) {
            $oldDisk->delete($oldPath);
        }

        if ($this->folderId) {
            // Nuke the transforms
            $this->deleteTransformData();
        }

        $hasNewFile = $this->uploadSource !== null || $tempPath !== null;
        // A new asset can have a folder before its first save, but it has no old file
        if (! $isNew && $oldVolume !== null && $oldPath !== null && ($hasNewFile || ! $sameFile)) {
            event(new AssetFileChanged(
                asset: $this,
                change: $hasNewFile ? AssetFileChange::Replaced : AssetFileChange::Moved,
                oldVolume: $oldVolume,
                oldPath: $oldPath,
                // The asset’s properties aren’t updated yet, so this is still the URL it was served from
                oldUrl: $this->getUrl(),
            ));
        }

        // Update file properties
        $this->setVolumeId($newFolder->volumeId);
        $this->folderId = $folderId;
        $this->folderPath = $newFolder->path;
        $this->_filename = $filename;
        $this->_volume = $newVolume;

        if ($this->uploadSource !== null && $tempPath === null) {
            $this->size = $this->uploadSource->size();
            $this->dateModified = Date::createFromTimestampUTC($this->uploadSource->disk->lastModified($this->uploadSource->path));
            [$this->_width, $this->_height] = $this->_uploadDimensions ?? [null, null];
            // What was found in the old file doesn’t describe the new one, so only what the uploader found in the new
            // one is known. A queue job samples anything it didn’t.
            $this->analysis = $this->uploadAnalysis?->colors !== null || $this->_uploadMetadata !== null
                ? new ImageAnalysis(colors: $this->uploadAnalysis?->colors, hash: $this->uploadHash(), metadata: $this->_uploadMetadata)
                : null;
            $this->previewText = $this->isTextFile($filename)
                ? AssetsHelper::previewText($this->readFileStart($newDisk->readStream($newPath)))
                : null;
        }

        // If there was a new file involved, update file data.
        if ($tempPath && file_exists($tempPath)) {
            $this->kind = AssetsHelper::getFileKindByExtension($filename);

            // What was found in the old file doesn’t describe the new one, so only its colors and metadata are known
            if ($this->kind === FileKind::Image->value) {
                [$this->_width, $this->_height] = ImageHelper::imageSize($tempPath);
                $metadata = $this->_uploadMetadata ?? Images::metadata($tempPath);
                $this->analysis = $this->uploadAnalysis?->colors !== null
                    ? new ImageAnalysis(colors: $this->uploadAnalysis->colors, hash: $this->uploadHash(), metadata: $metadata)
                    : ImageAnalysis::fromSample(Images::sample($tempPath), $metadata);
            } else {
                $this->_width = null;
                $this->_height = null;
                $this->analysis = null;
            }

            $this->previewText = $this->isTextFile($filename)
                ? AssetsHelper::previewText($this->readFileStart(fopen($tempPath, 'rb')))
                : null;
            $this->size = filesize($tempPath);
            $mtime = filemtime($tempPath);
            $this->dateModified = $mtime ? Date::createFromTimestampUTC($mtime) : null;

            // Delete the temp file
            File::delete($tempPath);
        }

        // Take the new file's modification time from where it ended up, which is what indexing compares against, so it
        // isn't mistaken for a changed file and sampled again.
        if ($this->uploadSource !== null || $tempPath !== null) {
            try {
                $this->dateModified = Date::createFromTimestampUTC($newDisk->lastModified($newPath));
            } catch (Throwable $e) {
                Log::info("Couldn’t read the modification time of $newPath: {$e->getMessage()}");
            }
        }

        // Clear out the temp location properties
        $this->newLocation = null;
        $this->tempFilePath = null;
        $this->uploadSource = null;
        $this->_uploadMetadata = null;
        $this->_uploadDimensions = null;
        $this->uploadAnalysis = null;
    }

    /**
     * Returns the preview area’s image for a file without a thumbnail: a closer look at the top of a text file that
     * has something to show, or the file’s icon.
     */
    private function getIconPreviewHtml(): string
    {
        $previewText = $this->isTextFile($this->_filename) ? $this->getStoredPreviewText() : null;

        if ($previewText !== null && $previewText !== '') {
            return Html::tag('div', Html::svg(AssetsHelper::previewTextSvg($previewText), sanitize: false, namespace: true), [
                'class' => ['preview-thumb', 'mx-auto', 'pt-md', 'w-[240px]', 'h-[160px]', 'box-content'],
            ]);
        }

        return Html::tag('div', Html::svg(AssetsHelper::iconSvg($this->getExtension()), sanitize: false, namespace: true), [
            'class' => ['preview-thumb', 'mx-auto', 'py-md', 'w-[160px]', 'h-[160px]', 'box-content'],
        ]);
    }

    /**
     * Returns the asset’s preview text, looking it up if it hasn’t been set since the asset was loaded.
     */
    private function getStoredPreviewText(): ?string
    {
        if ($this->previewTextChanged || ! $this->id) {
            return $this->previewText;
        }

        return DB::table(Table::ASSETS)->where('id', $this->id)->value('previewText');
    }

    /**
     * Returns whether a file is plain text, whose start is kept as its preview text.
     *
     * @see $previewText
     */
    /**
     * Returns the difference hash already found for the incoming file, if it’s valid and was found alongside its colors.
     */
    private function uploadHash(): ?string
    {
        $hash = $this->uploadAnalysis?->hash;

        return $this->uploadAnalysis?->colors !== null && ImageHash::isHash($hash) ? $hash : null;
    }

    private function isTextFile(string $filename): bool
    {
        return FileKind::tryFrom(AssetsHelper::getFileKindByExtension($filename))?->isText() ?? false;
    }

    /**
     * Reads as much from the start of a file as its preview text could need, and closes the stream.
     *
     * @param  resource|false|null  $stream
     */
    private function readFileStart($stream): string
    {
        if (! is_resource($stream)) {
            return '';
        }

        try {
            return (string) fread($stream, AssetsHelper::PREVIEW_TEXT_SOURCE_LENGTH);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Validates that the temp file path exists and is someplace safe.
     */
    private function _validateTempFilePath(): bool
    {
        $tempFilePath = realpath($this->tempFilePath);

        if ($tempFilePath === false || ! is_file($tempFilePath)) {
            return false;
        }

        $tempFilePath = File::normalizePath($tempFilePath);

        // Make sure it's within a known temp path, the project root, or storage/ folder
        $allowedRoots = [
            [Path::temp(), true],
            [Path::tempAssetUploads(), true],
            [sys_get_temp_dir(), true],
            [Aliases::get('@root', false), false],
            [Aliases::get('@storage', false), false],
        ];

        $inAllowedRoot = false;
        foreach ($allowedRoots as [$root, $isTempDir]) {
            $root = $this->_normalizeTempPath($root);
            if ($root !== false && str_starts_with($tempFilePath, $root)) {
                // If this is a known temp dir, we’re good here
                if ($isTempDir) {
                    return true;
                }
                $inAllowedRoot = true;
                break;
            }
        }
        if (! $inAllowedRoot) {
            return false;
        }

        // Make sure it's *not* within a system directory though
        $systemDirs = Path::system();
        $systemDirs = array_map($this->_normalizeTempPath(...), $systemDirs);
        $systemDirs = array_filter($systemDirs, fn ($value) => $value !== false);

        return array_all($systemDirs, fn ($dir) => ! str_starts_with($tempFilePath, (string) $dir));
    }

    /**
     * Returns a normalized temp path or false, if realpath fails.
     */
    private function _normalizeTempPath(string|false $path): string|false
    {
        if (! $path || ! ($path = realpath($path))) {
            return false;
        }

        return File::normalizePath($path).DIRECTORY_SEPARATOR;
    }

    private function deleteTransformData(): void
    {
        app(AssetTransformers::class)->invalidate($this);

        $dir = Path::imageEditorSources((string) $this->id);

        if (file_exists($dir)) {
            $files = glob($dir.'/[0-9]*/'.$this->id.'.[a-z]*');

            if (! is_array($files)) {
                Log::info("Could not list files in {$dir} when deleting resized asset versions.");
            } else {
                foreach ($files as $path) {
                    if (! File::delete($path)) {
                        Log::warning("Unable to delete the asset thumbnail \"{$path}\".", [__METHOD__]);
                    }
                }
            }
        }

        File::delete(Path::assetSources($this->id.'.'.pathinfo($this->getFilename(), PATHINFO_EXTENSION)));

        ImageTransformHelper::forgetLocalImageSource($this);
    }
}
