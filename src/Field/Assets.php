<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use Closure;
use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\Conditions\FileTypeConditionRule;
use CraftCms\Cms\Asset\Conditions\ViewableConditionRule;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Export\AssetExportSource;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Cp\Html\PreviewHtml;
use CraftCms\Cms\Cp\SelectOptions;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Operations\ElementWrites;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Field\Events\AssetsUploadedFilesLocating;
use CraftCms\Cms\Filesystem\Exceptions\FsObjectNotFoundException;
use CraftCms\Cms\Filesystem\Exceptions\InvalidFsException;
use CraftCms\Cms\Filesystem\Exceptions\InvalidSubpathException;
use CraftCms\Cms\Gql\Arguments\Elements\Asset as AssetArguments;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql as GqlService;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\GqlHelper as Gql;
use CraftCms\Cms\Gql\Interfaces\Elements\Asset as AssetInterface;
use CraftCms\Cms\Gql\Resolvers\Elements\Asset as AssetResolver;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Assets as AssetsService;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\ImportLog;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Controls\AssetSelect;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\FieldWidth;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Separator;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use GraphQL\Type\Definition\Type;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Override;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\t;

/**
 * Assets represents an Assets field.
 *
 * @phpstan-import-type ArgumentConfig from \GraphQL\Type\Definition\Argument
 *
 * @phpstan-type UploadedFileData array{type:'data', filename:string, mimeType:string, data:string}|array{type:'file'|'upload', filename:string, mimeType:string|null, path:string}
 *
 * @since 6.0.0
 */
class Assets extends BaseRelationField
{
    public const string PREVIEW_MODE_FULL = 'full';

    public const string PREVIEW_MODE_THUMBS = 'thumbs';

    #[Override]
    public static function displayName(): string
    {
        return t('Assets');
    }

    #[Override]
    public static function icon(): string
    {
        return 'image';
    }

    public static function elementType(): string
    {
        return Asset::class;
    }

    #[Override]
    protected static function canShowSiteMenu(): bool
    {
        return false;
    }

    #[Override]
    public static function defaultSelectionLabel(): string
    {
        return t('Add an asset');
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%1$s<\\%3$s>|\\%2$s<int, \\%3$s>', AssetQuery::class, ElementCollection::class, Asset::class);
    }

    /**
     * @var bool Whether assets should be restricted to a single location.
     */
    public bool $restrictLocation = false;

    /**
     * @var string|null The source key where assets can be selected from, if assets are restricted.
     */
    public ?string $restrictedLocationSource = null;

    /**
     * @var string|null The subpath where assets can be selected from, if assets are restricted.
     */
    public ?string $restrictedLocationSubpath = null;

    /**
     * @var bool Whether assets can be selected from subfolders, if assets are restricted.
     */
    public bool $allowSubfolders = false;

    /**
     * @var string|null The subpath where assets should be uploaded to by default, if assets are restricted and subfolders are allowed.
     */
    public ?string $restrictedDefaultUploadSubpath = null;

    /**
     * @var string|null The source where assets should be uploaded by default, if assets aren’t restricted.
     */
    public ?string $defaultUploadLocationSource = null;

    /**
     * @var string|null The subpath where assets should be uploaded by default, if assets aren’t restricted.
     */
    public ?string $defaultUploadLocationSubpath = null;

    /**
     * @var bool Whether it should be possible to upload files directly to the field.
     */
    public bool $allowUploads = true;

    /**
     * @var bool Whether to show input sources for volumes the user doesn’t have permission to view.
     */
    public bool $showUnpermittedVolumes = false;

    /**
     * @var string How related assets should be presented within element index views.
     *
     * @phpstan-var self::PREVIEW_MODE_FULL|self::PREVIEW_MODE_THUMBS
     */
    public string $previewMode = self::PREVIEW_MODE_FULL;

    #[Override]
    protected bool $allowLargeThumbsView = true;

    #[Override]
    protected ?string $inputJsClass = 'Craft.AssetSelectInput';

    /** @var array{data:array<array-key, string>, filename:array<array-key, string>}|null References for files uploaded as data strings for this field. */
    private ?array $_uploadedDataFiles = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        // Rename old settings
        $oldSettings = [
            'useSingleFolder' => 'restrictLocation',
            'singleUploadLocationSource' => 'restrictedLocationSource',
            'singleUploadLocationSubpath' => 'restrictedLocationSubpath',
        ];
        foreach ($oldSettings as $old => $new) {
            if (array_key_exists($old, $config)) {
                $config[$new] = Arr::pull($config, $old);
            }
        }

        // Default showUnpermittedVolumes to true for existing Assets fields
        if (isset($config['id']) && ! isset($config['showUnpermittedVolumes'])) {
            $config['showUnpermittedVolumes'] = true;
        }

        parent::__construct($config);

        // Add the “Viewable” rule by default
        if (! isset($config['id']) && is_null($this->getSelectionCondition())) {
            $condition = static::createSelectionCondition();
            $condition->getConditionRules()->addRule(new ViewableConditionRule(['value' => true]));
            $this->setSelectionCondition($condition);
        }
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'previewMode' => Rule::in([self::PREVIEW_MODE_FULL, self::PREVIEW_MODE_THUMBS]),
        ]);
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $objectTemplateTriggers = SelectOptions::getObjectTemplateTextExpanderTriggers(additionalProperties: [
            'author.username' => t('Author Username'),
            'owner.slug' => t('Owner Slug'),
            'owner.title' => t('Owner Title'),
            'owner.uid' => t('Owner UID'),
            'owner.site.handle' => t('Owner Site Handle'),
        ]);
        $objectTemplateTip = SelectOptions::getObjectTemplateTip();
        $sourceOptions = array_map(fn (array $option): array => [
            'label' => (string) $option['label'],
            'value' => $option['value'],
        ], $this->getSourceOptions());
        $sourcesPath = $this->allowMultipleSources ? 'sources' : 'source';

        $subpath = fn (string $name, ?string $value): Text => Text::make($name)
            ->placeholder(t('path/to/subfolder'))
            ->textExpanderTriggers($objectTemplateTriggers)
            ->value($value);

        // Ordered to match Craft 5’s `Assets/settings.twig`, which overrode the
        // shared `fieldSettings` block wholesale. “Maintain hierarchy” is absent
        // because assets can’t relate to a structure (Craft 5 never rendered the
        // block), and “Branch Limit” with it — it only ever showed alongside
        // “Maintain hierarchy”, so it was permanently hidden here.
        return Ui::make(array_values(array_filter([
            UiField::make(t('Restrict assets to a single location'))
                ->control(Lightswitch::make('restrictLocation')
                    ->value($this->restrictLocation)
                    ->reactive()),
            Group::make('asset-location-settings', [
                Group::make('restricted-location', [
                    UiField::make()
                        ->label(t('Source'))
                        ->control(Choice::make('restrictedLocationSource')->options($sourceOptions)->value($this->restrictedLocationSource))
                        ->width(FieldWidth::Third),
                    UiField::make()
                        ->label(t('Subpath'))
                        ->control($subpath('restrictedLocationSubpath', $this->restrictedLocationSubpath))
                        ->width(FieldWidth::TwoThirds),
                ])
                    ->asField()
                    ->label(t('Asset Location'))
                    ->instructions(t('The location where assets can be selected from.'))
                    ->tip($objectTemplateTip)
                    ->visible($this->restrictLocation),
                UiField::make(t('Allow subfolders'))
                    ->control(Lightswitch::make('allowSubfolders')
                        ->value($this->allowSubfolders)
                        ->reactive())
                    ->visible($this->restrictLocation),
                Group::make('asset-subfolder-settings', [
                    UiField::make(t('Default Upload Subpath'))
                        ->control($subpath('restrictedDefaultUploadSubpath', $this->restrictedDefaultUploadSubpath))
                        ->tip($objectTemplateTip)
                        ->visible($this->restrictLocation && $this->allowSubfolders),
                ])->dependsOn('settings.allowSubfolders'),
                $this->sourcesField(reactive: true)->visible(! $this->restrictLocation),
                Group::make('default-upload-location', [
                    UiField::make()
                        ->label(t('Source'))
                        ->control(Choice::make('defaultUploadLocationSource')->options($sourceOptions)->value($this->defaultUploadLocationSource))
                        ->width(FieldWidth::Third),
                    UiField::make()
                        ->label(t('Subpath'))
                        ->control($subpath('defaultUploadLocationSubpath', $this->defaultUploadLocationSubpath))
                        ->tip($objectTemplateTip)
                        ->width(FieldWidth::TwoThirds),
                ])
                    ->asField()
                    ->label(t('Default Upload Location'))
                    ->instructions(t('Where assets should be stored when they are uploaded directly to the field.'))
                    ->visible(! $this->restrictLocation),
            ])->dependsOn('settings.restrictLocation'),
            Separator::make('asset-location-separator'),
            $this->selectionConditionField(),
            UiField::make(t('Show unpermitted volumes'))
                ->instructions(t('Whether to show volumes that the user doesn’t have permission to view.'))
                ->control(Lightswitch::make('showUnpermittedVolumes')->value($this->showUnpermittedVolumes)),
            UiField::make(t('Allow uploading directly to the field'))
                ->instructions(t('Whether authors should be able to upload files directly to the field, rather than requiring them to select/upload assets via the selection modal.'))
                ->control(Lightswitch::make('allowUploads')->value($this->allowUploads)),
            ...$this->limitFields(),
            $this->defaultPlacementField(),
            $this->viewModeField(),
            $this->thumbSizeField(),
            $this->selectionLabelField(),
            Group::make('asset-search-settings', [
                $this->showSearchInputField()->visible($this->canSearchWithinSources()),
            ])->dependsOn("settings.{$sourcesPath}"),
            $this->validateRelatedElementsField(),
            Separator::make('preview-mode-separator'),
            UiField::make(t('Preview Mode'))
                ->instructions(t('How the related {type} should be displayed within element indexes.', [
                    'type' => Asset::pluralLowerDisplayName(),
                ]))
                ->control(Choice::make('previewMode')->options([
                    ['label' => t('Show thumbnails and titles'), 'value' => self::PREVIEW_MODE_FULL],
                    ['label' => t('Show thumbnails only'), 'value' => self::PREVIEW_MODE_THUMBS],
                ])->value($this->previewMode)->withoutPlaceholder()),
            $this->advancedSettingsGroup(),
        ])));
    }

    /**
     * Returns whether the “Show the search input” setting applies.
     *
     * The search input only makes sense when the field draws from one specific
     * place: a single selected source, or a restricted location. Craft 5 drove
     * this from JS in `elementfieldsettings.twig` and `AssetsFieldSettings.js`.
     */
    private function canSearchWithinSources(): bool
    {
        if ($this->restrictLocation) {
            return true;
        }

        if (! $this->allowMultipleSources) {
            return $this->source !== null;
        }

        return is_array($this->sources)
            && count($this->sources) === 1
            && $this->sources[0] !== '*';
    }

    /** @return list<array{label:string, value:string, data:array{'structure-id':int|null}}> */
    #[Override]
    public function getSourceOptions(): array
    {
        $sourceOptions = [];

        foreach (Asset::sources('settings') as $volume) {
            if (! isset($volume['heading'])) {
                $sourceOptions[] = [
                    'label' => $volume['label'],
                    'value' => $volume['key'],
                    'data' => [
                        'structure-id' => $volume['structureId'] ?? null,
                    ],
                ];
            }
        }

        return $sourceOptions;
    }

    #[Override]
    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        try {
            return parent::inputHtml($value, $element, $inline);
        } catch (InvalidSubpathException) {
            return Html::tag('p', t('This field’s target subfolder path is invalid: {path}', [
                'path' => '<code>'.$this->restrictedLocationSubpath.'</code>',
            ]), [
                'class' => ['warning', 'with-icon'],
            ]);
        } catch (InvalidFsException $e) {
            return Html::tag('p', $e->getMessage(), [
                'class' => ['warning', 'with-icon'],
            ]);
        }
    }

    /** @return list<Closure> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        $rules = parent::getElementRules($element);
        $rules[] = fn ($attribute, ElementQueryInterface|ElementCollection $value, Closure $fail, Validator $validator) => $this->validateFileType($element, $value, $attribute, $validator);
        $rules[] = fn ($attribute, ElementQueryInterface|ElementCollection $value, Closure $fail, Validator $validator) => $this->validateFileSize($element, $attribute, $validator);

        return $rules;
    }

    /**
     * Validates the files to make sure they are one of the allowed file kinds.
     *
     * @param  ElementQueryInterface<Asset>|ElementCollection<int, Asset>  $value
     */
    public function validateFileType(ElementInterface $element, ElementQueryInterface|ElementCollection $value, string $attribute, Validator $validator): void
    {
        $allowedExtensions = $this->_getAllowedExtensions();

        if (empty($allowedExtensions)) {
            return;
        }

        $filenames = [];

        // Get all the value's assets' filenames
        foreach ($value->all() as $asset) {
            /** @var Asset $asset */
            // an unsaved asset, such as an import preview's stand-in, whose file has yet to be fetched to find out what it is
            if ($asset->id === null && pathinfo((string) $asset->getFilename(), PATHINFO_EXTENSION) === '') {
                continue;
            }

            $filenames[] = $asset->getFilename();
        }

        // Get any uploaded filenames
        $uploadedFiles = $this->_getUploadedFiles($element);
        foreach ($uploadedFiles as $file) {
            $filenames[] = $file['filename'];
        }

        // Now make sure that they all check out
        foreach ($filenames as $filename) {
            if (! $this->isAllowedFilename((string) $filename, $allowedExtensions)) {
                $validator->errors()->add($attribute, t('“{filename}” is not allowed in this field.', [
                    'filename' => $filename,
                ]));
            }
        }
    }

    /**
     * Validates the files to make sure they are under the allowed max file size.
     */
    public function validateFileSize(ElementInterface $element, string $attribute, Validator $validator): void
    {
        foreach ($this->_getUploadedFiles($element) as $file) {
            if ($this->isTooLarge($file)) {
                $validator->errors()->add($attribute, t('“{filename}” is too large.', [
                    'filename' => $file['filename'],
                ]));
            }
        }
    }

    /**
     * Returns whether any uploaded files would fail {@see validateFileType()} or {@see validateFileSize()}.
     *
     * Uploaded files are saved as assets before the element is validated, so they’re checked first, and left in place
     * for validation to report, rather than leaving assets behind for an element that won’t save.
     *
     * @param  list<UploadedFileData>  $files
     */
    private function hasInvalidUploadedFiles(array $files): bool
    {
        $allowedExtensions = $this->_getAllowedExtensions();

        return array_any($files, fn (array $file): bool => $this->isTooLarge($file) ||
        (! empty($allowedExtensions) && ! $this->isAllowedFilename($file['filename'], $allowedExtensions)));
    }

    /** @param  list<string>  $allowedExtensions */
    private function isAllowedFilename(string $filename, array $allowedExtensions): bool
    {
        return in_array(mb_strtolower(pathinfo($filename, PATHINFO_EXTENSION)), $allowedExtensions, true);
    }

    /** @param  UploadedFileData  $file */
    private function isTooLarge(array $file): bool
    {
        $size = match ($file['type']) {
            'data' => strlen($file['data']),
            default => file_exists($file['path']) ? filesize($file['path']) : 0,
        };

        return $size > AssetsHelper::getMaxAssetUploadSize();
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        // If data strings are passed along, make sure the array keys are retained.
        if (is_array($value) && ! empty($value['data'])) {
            $this->_uploadedDataFiles = ['data' => $value['data'], 'filename' => $value['filename']];
            unset($value['data'], $value['filename']);

            /** @var class-string<Asset> $class */
            $class = self::elementType();
            $query = $class::find();

            $targetSite = $this->targetSiteId($element);
            if ($this->targetSiteId) {
                $query->siteId($targetSite);
            } else {
                $query
                    ->site('*')
                    ->unique()
                    ->preferSites([$targetSite]);
            }

            $query
                ->id(array_values(array_filter($value)))
                ->fixedOrder();

            if ($this->allowLimit && $this->maxRelations) {
                $query->limit($this->maxRelations);
            }

            return $query;
        }

        return parent::normalizeValue($value, $element);
    }

    #[Override]
    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        return parent::isValueEmpty($value, $element) && empty($this->_getUploadedFiles($element));
    }

    /**
     * Resolve source path for uploading for this field.
     *
     * @param  ElementInterface|null  $element  The element the upload location is resolved for.
     * @param  bool  $createDynamicFolders  Whether missing folders should be created in the process.
     */
    public function resolveDynamicPathToFolderId(?ElementInterface $element = null, bool $createDynamicFolders = true): int
    {
        return $this->_uploadFolder($element, $createDynamicFolders)->id;
    }

    /**
     * Returns the file extensions allowed by the field’s file type restrictions, or an empty array if there aren’t any.
     *
     * @return string[]
     */
    public function getAllowedExtensions(): array
    {
        return $this->_getAllowedExtensions();
    }

    #[Override]
    public function includeInGqlSchema(GqlSchema $schema): bool
    {
        return Gql::canQueryAssets($schema);
    }

    /**
     * @return array{
     *     name: string|null,
     *     type: Type,
     *     args: array<string, ArgumentConfig>,
     *     resolve: string,
     *     complexity: callable,
     * }
     */
    #[Override]
    public function getContentGqlType(): array
    {
        return [
            'name' => $this->handle,
            'type' => Type::nonNull(Type::listOf(AssetInterface::getType())),
            'args' => AssetArguments::getArguments(),
            'resolve' => AssetResolver::class.'::resolve',
            'complexity' => GqlHelper::relatedArgumentComplexity(GqlService::GRAPHQL_COMPLEXITY_EAGER_LOAD),
        ];
    }

    /** @param ElementCollection<int, covariant ElementInterface> $elements */
    #[Override]
    protected function previewHtml(ElementCollection $elements): string
    {
        return app(PreviewHtml::class)->elementPreviewHtml(
            $elements->all(),
            showLabel: $this->previewMode === self::PREVIEW_MODE_FULL,
        );
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        $asset = new Asset;
        $asset->title = t('Related {type} Title', ['type' => $asset->displayName()]);

        $extensions = $this->_getAllowedExtensions();
        $asset->filename = sprintf('test.%s', $extensions[0] ?? 'txt');
        $collection = new ElementCollection([$asset]);

        return $this->previewHtml($collection);
    }

    // Events
    // -------------------------------------------------------------------------

    #[Override]
    public function beforeElementSave(ElementInterface $element, bool $isNew): bool
    {
        // Only handle file uploads for the initial site
        if (! $element->propagating) {
            // No special treatment for revisions
            $rootElement = $element->getRootOwner();
            if (! $rootElement->getIsRevision()) {
                // Figure out what we're working with and set up some initial variables.
                $isCanonical = $rootElement->getIsCanonical();
                $query = $element->getFieldValue($this->handle);
                $getUploadFolderId = function () use ($element, $isCanonical, &$_targetFolderId): int {
                    return $_targetFolderId ?? ($_targetFolderId = $this->_uploadFolder($element, $isCanonical)->id);
                };

                // Were there any uploaded files?
                $uploadedFiles = $this->_getUploadedFiles($element);

                if (! empty($uploadedFiles) && ! $this->hasInvalidUploadedFiles($uploadedFiles)) {
                    $uploadFolderId = $getUploadFolderId();

                    // Convert them to assets
                    /** @var Asset[] $assets */
                    $assets = [];
                    $assetIds = [];

                    // The files are saved before the element is validated, so remove them if it isn’t saved. A draft
                    // that can’t be applied is saved anyway, with its uploads, so they’re kept for drafts.
                    if (! $rootElement->getIsDraft()) {
                        $originalValue = $query;
                        $uploadedDataFiles = $this->_uploadedDataFiles;
                        app(ElementWrites::class)->onSaveFailure($element, function () use ($element, &$assets, $originalValue, $uploadedDataFiles): void {
                            foreach ($assets as $asset) {
                                // Skip uploads that weren’t saved, or whose save was rolled back
                                if (! $asset->id || ! Asset::find()->id($asset->id)->status(null)->site('*')->exists()) {
                                    continue;
                                }

                                try {
                                    Elements::deleteElement($asset, hardDelete: true);
                                } catch (Throwable $e) {
                                    report($e);
                                }
                            }

                            $element->setFieldValue($this->handle, $originalValue);
                            $this->_uploadedDataFiles = $uploadedDataFiles;
                        });
                    }

                    foreach ($uploadedFiles as $file) {
                        $tempPath = AssetsHelper::tempFilePath($file['filename']);
                        switch ($file['type']) {
                            case 'data':
                                File::writeToFile($tempPath, $file['data']);
                                break;
                            case 'file':
                                rename($file['path'], $tempPath);
                                break;
                            case 'upload':
                                move_uploaded_file($file['path'], $tempPath);
                                break;
                        }

                        $uploadFolder = Folders::getFolderById($uploadFolderId);
                        $asset = new Asset;
                        $asset->tempFilePath = $tempPath;
                        $asset->setFilename($file['filename']);
                        $asset->setMimeType(File::getMimeType($tempPath, checkExtension: false) ?? $file['mimeType']);
                        $asset->newFolderId = $uploadFolderId;
                        $asset->setVolumeId($uploadFolder->volumeId);
                        $asset->uploaderId = craftAuth()->id();
                        $asset->avoidFilenameConflicts = true;
                        $asset->ruleset->useScenario(AssetRules::SCENARIO_CREATE);

                        // Track it before saving it, in case something throws once it’s saved
                        $assets[] = $asset;

                        if (Elements::saveElement($asset)) {
                            $assetIds[] = $asset->id;
                        } else {
                            Log::warning('Couldn’t save uploaded asset due to validation errors: '.implode(', ', $asset->getFirstErrors()), [__METHOD__]);
                        }
                    }

                    if (! empty($assetIds)) {
                        // Add the newly uploaded IDs to the mix.
                        if (is_array($query->id)) {
                            $query = $this->normalizeValue(array_merge($query->id, $assetIds), $element);
                        } elseif (
                            $query instanceof ElementQuery &&
                            ($where = $query->getWhereForColumn('elements.id')) !== null &&
                            Arr::isNumeric($where['values'])
                        ) {
                            $query = $this->normalizeValue(array_merge($where['values'], $assetIds), $element);
                        } else {
                            $query = $this->normalizeValue($assetIds, $element);
                        }

                        $element->setFieldValue($this->handle, $query);

                        // Make sure that all traces of processed files are removed.
                        $this->_uploadedDataFiles = null;
                    }
                }
            }
        }

        return parent::beforeElementSave($element, $isNew);
    }

    #[Override]
    public function afterElementSave(ElementInterface $element, bool $isNew): void
    {
        // No special treatment for revisions
        $rootElement = $element->getRootOwner();
        if (! $rootElement->getIsRevision()) {
            // Figure out what we're working with and set up some initial variables.
            $isCanonical = $rootElement->getIsCanonical();
            $query = $element->getFieldValue($this->handle);

            $getUploadFolderId = function () use ($element, $isCanonical, &$_targetFolderId): int {
                return $_targetFolderId ?? ($_targetFolderId = $this->_uploadFolder($element, $isCanonical)->id);
            };

            if (! $element->propagating || $this->localizeRelations) {
                // Are there any related assets?
                /** @var AssetQuery $query */
                /** @var Asset[] $assets */
                $assets = $query->all();

                if (! empty($assets)) {
                    // Only enforce the restricted asset location for canonical elements
                    if ($this->restrictLocation && $isCanonical) {
                        if (! $this->allowSubfolders) {
                            $rootRestrictedFolderId = $getUploadFolderId();
                        } else {
                            $rootRestrictedFolderId = $this->_uploadFolder($element, true, false)->id;
                        }

                        $assetsToMove = array_filter($assets, function (Asset $asset) use ($rootRestrictedFolderId): bool {
                            if ($asset->folderId === $rootRestrictedFolderId) {
                                return false;
                            }
                            if (! $this->allowSubfolders) {
                                return true;
                            }
                            $rootRestrictedFolder = Folders::getFolderById($rootRestrictedFolderId);

                            return
                                $asset->volumeId !== $rootRestrictedFolder->volumeId ||
                                ! str_starts_with((string) $asset->folderPath, (string) $rootRestrictedFolder->path);
                        });
                    } else {
                        // Find the files with temp sources and just move those.
                        /** @var Asset[] $assetsToMove */
                        $assetsToMove = AssetsService::createTempAssetQuery()
                            ->id(array_map(fn (Asset $asset): ?int => $asset->id, $assets))
                            ->all();
                    }

                    if (! empty($assetsToMove)) {
                        $uploadFolder = Folders::getFolderById($getUploadFolderId());

                        // Resolve all conflicts by keeping both
                        foreach ($assetsToMove as $asset) {
                            $asset->avoidFilenameConflicts = true;
                            try {
                                AssetsService::moveAsset($asset, $uploadFolder);
                            } catch (FsObjectNotFoundException $e) {
                                // Don't freak out about that.
                                Log::warning('Couldn’t move asset because the file doesn’t exist: '.$e->getMessage());
                                report($e);
                            }
                        }
                    }
                }
            }
        }

        parent::afterElementSave($element, $isNew);
    }

    /** @return array{volumeId:list<int>, editable?:true}|null */
    #[Override]
    public function getEagerLoadingGqlConditions(): ?array
    {
        $allowedEntities = Gql::extractAllowedEntitiesFromSchema();
        $volumeUids = $allowedEntities['volumes'] ?? [];

        if (empty($volumeUids)) {
            return null;
        }

        $volumeIds = array_filter(array_map(function (string $uid) {
            $volume = Volumes::getVolumeByUid($uid);

            return $volume->id ?? null;
        }, $volumeUids));

        $conditions = [
            'volumeId' => $volumeIds,
        ];

        // Limit authenticated queries to assets the user can view
        if (Gql::getSchemaUser()) {
            $conditions['editable'] = true;
        }

        return $conditions;
    }

    /** @return list<string> */
    #[Override]
    public function getInputSources(?ElementInterface $element = null): array
    {
        try {
            $folder = $this->_uploadFolder($element, false, false);
        } catch (InvalidFsException|InvalidSubpathException) {
            // An unconfigured or broken location is reported by uiWarning(), and only matters when it's
            // the one place assets can be selected from.
            $folder = null;
        }

        if ($this->restrictLocation) {
            if (! $folder) {
                return [];
            }

            if (! $this->showUnpermittedVolumes) {
                // Make sure they have permission to view the volume
                // (Use restrictedLocationSource here because the actual folder could belong to a temp volume)
                $volume = $this->_volumeBySourceKey($this->restrictedLocationSource);

                if (! $volume || ! Gate::check("viewAssets:$volume->uid")) {
                    return [];
                }
            }

            $sources = [$this->_sourceKeyByFolder($folder)];

            if ($this->allowSubfolders) {
                $userFolder = AssetsService::getUserTemporaryUploadFolder();
                if ($userFolder->id !== $folder->id) {
                    $sources[] = $this->_sourceKeyByFolder($userFolder);
                }
            }

            return $sources;
        }

        if (is_array($this->sources)) {
            $sources = array_merge($this->sources);
        } else {
            $sources = [];
            // The field context lists every volume, leaving showUnpermittedVolumes to decide below
            foreach (ElementSources::getSources(Asset::class, ElementSources::CONTEXT_FIELD) as $source) {
                if ($source['type'] !== ElementSources::TYPE_HEADING) {
                    $sources[] = $source['key'];
                }
            }
        }

        // Now enforce the showUnpermittedVolumes setting
        if (! $this->showUnpermittedVolumes && ! empty($sources)) {
            return Collection::make($sources)
                ->filter(function (string $source) {
                    // If it’s not a volume folder, let it through
                    if (! str_starts_with($source, 'volume:')) {
                        return true;
                    }

                    // Only show it if they have permission to view it, or if it's the temp volume
                    $volumeUid = explode(':', $source)[1];
                    if (Gate::check("viewAssets:$volumeUid")) {
                        return true;
                    }

                    $volume = Volumes::getVolumeByUid($volumeUid);

                    return $volume?->isTemporary() ?? false;
                })
                ->values()
                ->all();
        }

        return $sources;
    }

    /**
     * Carries the field's upload affordance through to the Vue control.
     *
     * The same three facts {@see inputTemplateVariables()} hands the legacy
     * Twig input, on the same terms: uploads have to be enabled on the field,
     * there has to be a volume to put them in, and the user needs permission
     * to save assets there.
     *
     * Uploads name the field and element rather than a folder, as the legacy
     * input's do, so the server resolves the folder itself and holds each file
     * to the field's selection condition before it's attached.
     */
    #[Override]
    protected function selectControl(FieldContext $context): ElementSelect
    {
        $control = AssetSelect::make($context->path)
            ->showFolders(! $this->restrictLocation || $this->allowSubfolders);

        try {
            $control->defaultSource(...$this->defaultSourceSettings($context->element));
        } catch (InvalidFsException|InvalidSubpathException) {
            // Reported by uiWarning(); the modal opens on its first source instead
        }

        $uploadVolume = $this->getUploadVolume();

        $canUpload = (
            $this->allowUploads &&
            $uploadVolume &&
            Gate::check("saveAssets:$uploadVolume->uid")
        );

        if (! $canUpload) {
            return $control;
        }

        try {
            // Resolved without creating dynamic folders, since rendering a field
            // shouldn't create one, only to find out whether there's a location
            $this->_uploadFolder($context->element, false);
        } catch (InvalidFsException|InvalidSubpathException) {
            // A misconfigured location costs the field its upload affordance,
            // not its ability to relate what's already there. What went wrong
            // reaches the author through {@see uiWarning()}.
            return $control;
        }

        return $control
            ->canUpload()
            ->uploadParams(array_filter([
                'fieldId' => $this->id,
                'elementId' => $context->element?->id,
                'siteId' => $context->element?->siteId,
            ]));
    }

    /**
     * Reports a broken asset location as the field's warning.
     *
     * `_uploadFolder()` throws with a message written for the author — which
     * volume setting is wrong, on which field — so it is passed through as-is.
     * Craft 5 surfaced the same text by replacing the whole input with a
     * warning paragraph; here the field keeps working and carries the warning
     * alongside it.
     *
     * Only asked when a location is actually load-bearing: a field that
     * neither uploads nor restricts never resolves a folder, so a missing
     * default upload location is not a misconfiguration to complain about.
     */
    #[Override]
    public function uiWarning(?ElementInterface $element = null): ?string
    {
        if (! $this->allowUploads && ! $this->restrictLocation) {
            return null;
        }

        try {
            $this->_uploadFolder($element, false);
        } catch (InvalidFsException $e) {
            return $e->getMessage();
        } catch (InvalidSubpathException) {
            return t('This field’s target subfolder path is invalid: {path}', [
                'path' => $this->restrictLocation
                    ? $this->restrictedLocationSubpath
                    : $this->defaultUploadLocationSubpath,
            ]);
        }

        return null;
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function inputTemplateVariables(array|ElementQueryInterface|null $value = null, ?ElementInterface $element = null): array
    {
        $variables = parent::inputTemplateVariables($value, $element);

        $uploadVolume = $this->getUploadVolume();
        $variables['showFolders'] = ! $this->restrictLocation || $this->allowSubfolders;
        $variables['canUpload'] = (
            $this->allowUploads &&
            $uploadVolume &&
            Gate::check("saveAssets:$uploadVolume->uid")
        );
        $variables['defaultFieldLayoutId'] = $uploadVolume->fieldLayoutId ?? null;

        if ($this->restrictLocation && ! $this->allowSubfolders) {
            $variables['showSourcePath'] = false;
        }

        [$defaultSource, $defaultSourcePath] = $this->defaultSourceSettings($element);
        if ($defaultSource !== null) {
            $variables['defaultSource'] = $defaultSource;
            $variables['defaultSourcePath'] = $defaultSourcePath;
        }

        return $variables;
    }

    /** @return array<string, mixed>|null */
    #[Override]
    protected function searchCriteria(?ElementInterface $element): ?array
    {
        $criteria = parent::searchCriteria($element);

        // Include subfolders in the inline search results, if the field allows them
        if ($criteria === null || ($this->restrictLocation && ! $this->allowSubfolders)) {
            return $criteria;
        }

        return [...$criteria, 'includeSubfolders' => true];
    }

    /**
     * Returns the source and folder path the selector modal should open in: the upload folder, within the restricted
     * location if there is one, as in Craft 5. Without subfolders there's only the restricted location to open.
     *
     * @return array{0: string|null, 1: list<array<string, mixed>>|null}
     *
     * @throws InvalidFsException|InvalidSubpathException if the location is misconfigured
     */
    private function defaultSourceSettings(?ElementInterface $element): array
    {
        if ($this->restrictLocation && ! $this->allowSubfolders) {
            return [null, null];
        }

        $uploadFolder = $this->_uploadFolder($element, false);
        if (! $uploadFolder->volumeId) {
            return [null, null];
        }

        // If the location is restricted, don't go passed the base source folder
        $baseUploadFolder = $this->restrictLocation ? $this->_uploadFolder($element, false, false) : null;
        $folders = $this->_folderWithAncestors($uploadFolder, $baseUploadFolder);

        return [
            $this->_sourceKeyByFolder($folders[0]),
            array_map(fn (VolumeFolder $folder): ?array => $folder->getSourcePathInfo(), $folders),
        ];
    }

    /** @param array<string, mixed> $variables */
    #[Override]
    protected function elementSelectHtml(array $variables): string
    {
        $variables['jsSettings'] = [
            'canUpload' => $variables['canUpload'],
            'defaultFieldLayoutId' => $variables['defaultFieldLayoutId'],
            'describedBy' => $variables['describedBy']
                ? implode(' ', array_map(InputNamespace::namespaceId(...), explode(' ', $variables['describedBy'])))
                : null,
        ];
        $variables['modalSettings'] = [
            ...$variables['modalSettings'],
            'hideSidebar' => $variables['hideSidebar'] ?? false,
            'defaultSource' => $variables['defaultSource'] ?? null,
            'defaultSourcePath' => $variables['defaultSourcePath'] ?? null,
            'preferStoredSource' => $variables['preferStoredSource'] ?? false,
            'showSourcePath' => $variables['showSourcePath'] ?? true,
            'indexSettings' => ['showFolders' => $variables['showFolders']],
        ];

        return parent::elementSelectHtml($variables);
    }

    /** @return array<string, mixed> */
    #[Override]
    public function getInputSelectionCriteria(): array
    {
        $criteria = parent::getInputSelectionCriteria();

        // Let the selection condition determine whether they can view unpermitted files
        $criteria['uploaderId'] = null;

        return $criteria;
    }

    protected function createSelectionCondition(): ElementCondition
    {
        return Asset::createCondition();
    }

    #[Override]
    protected function showSearchInput(?ElementInterface $element): bool
    {
        if (! $this->showSearchInput || $this->sources === '*') {
            return false;
        }

        $sources = $this->getInputSources($element);
        $sources = Arr::reject($sources, fn (string $source): bool => $source === 'temp');

        return count($sources) === 1;
    }

    /** @return list<UploadedFileData> */
    private function _getUploadedFiles(ElementInterface $element): array
    {
        $files = [];

        if (ElementHelper::isRevision($element)) {
            return $files;
        }

        // Grab data strings
        if (isset($this->_uploadedDataFiles['data']) && is_array($this->_uploadedDataFiles['data'])) {
            foreach ($this->_uploadedDataFiles['data'] as $index => $dataString) {
                if (preg_match('/^data:(?<type>[a-z0-9]+\/[a-z0-9\+\-\.]+);base64,(?<data>.+)/i', (string) $dataString, $matches)) {
                    $mimeType = $matches['type'];
                    $data = base64_decode($matches['data']);

                    if (! $data) {
                        continue;
                    }

                    if (! empty($this->_uploadedDataFiles['filename'][$index])) {
                        $filename = $this->_uploadedDataFiles['filename'][$index];
                    } else {
                        $extensions = MimeTypes::getDefault()->getExtensions(strtolower($mimeType));

                        if (empty($extensions)) {
                            continue;
                        }

                        $filename = 'Uploaded_file.'.reset($extensions);
                    }

                    $files[] = [
                        'filename' => $filename,
                        'mimeType' => $mimeType,
                        'data' => $data,
                        'type' => 'data',
                    ];
                }
            }
        }

        // See if we have uploaded file(s).
        $paramName = $this->requestParamName($element);

        if ($paramName !== null) {
            $uploadedFiles = request()->file($paramName, []);

            if ($uploadedFiles instanceof UploadedFile) {
                $uploadedFiles = [$uploadedFiles];
            }

            foreach (Arr::flatten($uploadedFiles) as $uploadedFile) {
                if (! $uploadedFile instanceof UploadedFile) {
                    continue;
                }

                // Don’t read the file here: beforeElementSave() moves it before the element is validated,
                // and validation locates the uploaded files again.
                $files[] = [
                    'filename' => $uploadedFile->getClientOriginalName(),
                    'mimeType' => $uploadedFile->getClientMimeType(),
                    'path' => $uploadedFile->getPathname(),
                    'type' => 'upload',
                ];
            }
        }

        $event = new AssetsUploadedFilesLocating(
            field: $this,
            element: $element,
            files: $files,
        );

        event($event);

        return $event->files;
    }

    /**
     * Finds a volume folder by a source key and (dynamic?) subpath.
     *
     * @param  bool  $createDynamicFolders  whether missing folders should be created in the process
     *
     * @throws InvalidSubpathException if the subpath cannot be parsed in full
     * @throws InvalidFsException if the volume root folder doesn’t exist
     */
    private function _findFolder(string $sourceKey, ?string $subpath, ?ElementInterface $element, bool $createDynamicFolders): VolumeFolder
    {
        // Make sure the volume and root folder actually exist
        $volume = $this->_volumeBySourceKey($sourceKey);
        if (! $volume) {
            throw new InvalidFsException("Invalid source key: $sourceKey");
        }

        [$subpath, $folder] = AssetsHelper::resolveSubpath($volume, $subpath, $element);

        // Ensure that the folder exists
        if (! $folder) {
            if (! $createDynamicFolders) {
                throw new InvalidSubpathException($subpath);
            }

            $folder = Folders::ensureFolderByFullPathAndVolume($subpath, $volume);
        }

        return $folder;
    }

    /** @return string[] */
    private function _getAllowedExtensions(): array
    {
        $allowedKinds = $this->_getAllowedKinds();

        if (empty($allowedKinds)) {
            return [];
        }

        $extensions = [];
        $allKinds = AssetsHelper::getFileKinds();

        foreach ($allowedKinds as $allowedKind) {
            foreach ($allKinds[$allowedKind]['extensions'] as $ext) {
                $extensions[] = $ext;
            }
        }

        return $extensions;
    }

    /** @return string[] */
    private function _getAllowedKinds(): array
    {
        $condition = $this->getSelectionCondition();

        if (! $condition) {
            return [];
        }

        $kinds = [];

        /** @var FileTypeConditionRule[] $rules */
        $rules = $condition->getConditionRules()->findRules(fn ($rule): bool => $rule instanceof FileTypeConditionRule);

        foreach ($rules as $rule) {
            foreach ($rule->getValues() as $kind) {
                $kinds[$kind] = true;
            }
        }

        return array_keys($kinds);
    }

    /**
     * Returns the upload folder that should be used for an element.
     *
     * @param  bool  $createDynamicFolders  whether missing folders should be created in the process
     * @param  bool  $resolveSubtreeDefaultLocation  Whether the folder should resolve to the default upload location for subtree fields.
     *
     * @throws InvalidSubpathException if the folder subpath is not valid
     * @throws InvalidFsException if there's a problem with the field's volume configuration
     */
    private function _uploadFolder(
        ?ElementInterface $element = null,
        bool $createDynamicFolders = true,
        bool $resolveSubtreeDefaultLocation = true,
    ): VolumeFolder {
        if ($this->restrictLocation) {
            $uploadVolume = $this->restrictedLocationSource;
            $subpath = $this->restrictedLocationSubpath;

            if ($this->allowSubfolders && $resolveSubtreeDefaultLocation) {
                $subpath = implode('/', Arr::whereNotEmpty(array_map(fn ($segment): string => trim($segment, '/'), [
                    $subpath ?? '',
                    $this->restrictedDefaultUploadSubpath ?? '',
                ])));
                $settingName = fn (): string => t('Default Upload Location');
            } else {
                $settingName = fn (): string => t('Asset Location');
            }
        } else {
            $uploadVolume = $this->defaultUploadLocationSource;
            $subpath = $this->defaultUploadLocationSubpath;
            $settingName = fn (): string => t('Default Upload Location');
        }

        try {
            if (! $uploadVolume) {
                throw new InvalidFsException;
            }

            return $this->_findFolder($uploadVolume, $subpath, $element, $createDynamicFolders);
        } catch (InvalidFsException $e) {
            throw new InvalidFsException(t('The {field} field’s {setting} setting is set to an invalid volume.', [
                'field' => $this->name,
                'setting' => $settingName(),
            ]), 0, $e);
        } catch (InvalidSubpathException $e) {
            // If this is a new/disabled/draft element, the subpath probably just contained a token that returned null, like {id}
            // so use the user’s upload folder instead
            if (
                $element === null ||
                ! $element->id ||
                ! $element->enabled ||
                ! $createDynamicFolders ||
                ElementHelper::isDraft($element)
            ) {
                return AssetsService::getUserTemporaryUploadFolder();
            }

            // Existing element, so this is just a bad subpath
            throw new InvalidSubpathException($e->subpath, t('The {field} field’s {setting} setting has an invalid subpath (“{subpath}”).', [
                'field' => $this->name,
                'setting' => $settingName(),
                'subpath' => $e->subpath,
            ]), 0, $e);
        }
    }

    /**
     * Returns a volume via its source key.
     */
    public function _volumeBySourceKey(?string $sourceKey): ?Volume
    {
        if (! $sourceKey) {
            return null;
        }

        $parts = explode(':', $sourceKey, 2);

        if (count($parts) !== 2) {
            return null;
        }

        return Volumes::getVolumeByUid($parts[1]);
    }

    /**
     * Returns the volume the field uploads to, including uploads kept in the user’s temporary folder until their
     * element is saved.
     */
    public function getUploadVolume(): ?Volume
    {
        if ($this->restrictLocation) {
            return $this->_volumeBySourceKey($this->restrictedLocationSource);
        }

        return $this->_volumeBySourceKey($this->defaultUploadLocationSource);
    }

    /**
     * Returns the full source key for a folder, in the form of `volume:UID/folder:UID/...`.
     */
    private function _sourceKeyByFolder(VolumeFolder $folder): string
    {
        if (! $folder->volumeId) {
            // Probably the user's temp folder
            return 'temp';
        }

        $segments = array_map(function (VolumeFolder $folder): string {
            if ($folder->parentId) {
                return "folder:$folder->uid";
            }

            return sprintf('volume:%s', $folder->getVolume()->uid);
        }, $this->_folderWithAncestors($folder));

        return implode('/', $segments);
    }

    /**
     * Returns the given folder along with each of its ancestors.
     *
     * @return VolumeFolder[]
     */
    private function _folderWithAncestors(VolumeFolder $folder, ?VolumeFolder $untilFolder = null): array
    {
        $folders = [$folder];

        while ($folder->parentId && $folder->volumeId !== null && (! $untilFolder || $folder->id !== $untilFolder->id)) {
            $folder = $folder->getParent();
            array_unshift($folders, $folder);
        }

        return $folders;
    }

    #[Override]
    protected function importSourceKeys(?ElementInterface $rootOwner): array|string|null
    {
        // a restricted field only relates assets from its location, which must be a valid volume
        if ($this->restrictLocation) {
            return [$this->_sourceKeyByFolder($this->_uploadFolder($rootOwner, false, false))];
        }

        return $this->sources;
    }

    #[Override]
    protected function importLookupCriteria(): array
    {
        // a volume or folder source lists only its own folder; an import relates assets from its subfolders too
        return [...parent::importLookupCriteria(), 'includeSubfolders' => true];
    }

    /**
     * Refers to an asset by its UID and filename, with its folder path and its file's URL, which Import downloads.
     * A file without a public URL is referred to without one, and the export warns about it.
     */
    #[Override]
    protected function exportReference(ElementInterface $element): array
    {
        /** @var Asset $element */
        return array_filter([
            ...parent::exportReference($element),
            'folderPath' => $element->getFolder()->path,
            'url' => AssetExportSource::publicUrl($element),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * A reference matched by ID or file gives its file's URL to download, as the Craft export format writes it.
     */
    #[Override]
    protected function importReferenceValue(array $reference, string $matchBy): mixed
    {
        if ($matchBy === 'id' && ! is_string($reference['url'] ?? null)) {
            $filename = is_string($reference['filename'] ?? null) ? $reference['filename'] : '';
            ImportLog::warning("The file “{$filename}” has no URL to download it from, so the “{$this->handle}” field skipped it.");

            return null;
        }

        return parent::importReferenceValue($reference, $matchBy === 'id' ? 'url' : $matchBy);
    }

    #[Override]
    protected function importMatchAttributes(): array
    {
        // matching by ID leaves plain strings as files to upload (see AssetsFieldImportHandler)
        return [
            ...parent::importMatchAttributes(),
            'id' => t('ID or file'),
            'filename' => t('Filename'),
        ];
    }
}
