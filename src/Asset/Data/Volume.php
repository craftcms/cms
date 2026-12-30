<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Data;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Events\VolumeConfigPreparing;
use CraftCms\Cms\Asset\Validation\VolumeRules;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Component\Contracts\Chippable;
use CraftCms\Cms\Component\Contracts\CpEditable;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\FieldLayout\Concerns\HasFieldLayout;
use CraftCms\Cms\FieldLayout\Contracts\CustomFieldLayoutProviderInterface;
use CraftCms\Cms\Filesystem\Exceptions\FilesystemException;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\Url;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Override;
use RuntimeException;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @property string|null $fsHandle Deprecated in 6.0.0. [[disk]] should be used instead.
 * @property string|null $assetTransformer
 * @property string $subpath
 *
 * @since 6.0.0
 */
#[Ruleset(VolumeRules::class)]
class Volume extends Component implements Chippable, CpEditable, CustomFieldLayoutProviderInterface
{
    use HasFieldLayout;

    public const array INTERNAL_DISK_NAMES = ['craft-tmp', 'craft-asset-temp', 'rebrand'];

    public ?int $id = null;

    public ?string $name = null;

    public ?string $handle = null;

    public TranslationMethod $titleTranslationMethod = TranslationMethod::Site;

    public ?string $titleTranslationKeyFormat = null;

    public TranslationMethod $altTranslationMethod = TranslationMethod::None;

    public ?string $altTranslationKeyFormat = null;

    /**
     * Which sites assets in the volume should be saved to.
     *
     * Either {@see PropagationMethod::All} (save assets to all sites) or
     * {@see PropagationMethod::Custom} (let each asset choose which sites it
     * should be saved to). Volumes that existed on multi-site installs before
     * the setting was introduced use {@see PropagationMethod::All}.
     */
    public PropagationMethod $propagationMethod = PropagationMethod::Custom;

    public ?int $sortOrder = null;

    public ?int $fieldLayoutId = null;

    public ?string $uid = null;

    /**
     * The name of the Laravel filesystem disk that the volume’s assets are stored on, or an environment variable that
     * names one. Reading it returns the disk name with environment variables resolved.
     */
    public ?string $disk {
        get => $this->getDisk();
        set {
            $this->setDisk($value);
        }
    }

    public ?string $subpath {
        get => $this->getSubpath();
        set {
            $this->setSubpath($value);
        }
    }

    public bool $hasUrls = false;

    /**
     * The asset transformer for this volume’s assets, or an environment variable that names one. `null` uses the
     * `default` in the `assets` general config setting.
     */
    public ?string $assetTransformer = null;

    private string $_subpath = '';

    private ?string $_disk = null;

    private bool $_temporary = false;

    public function __construct(array|object $config = [])
    {
        if (is_object($config)) {
            $config = (array) $config;
        }

        foreach (['fs', 'fsHandle'] as $oldKey) {
            // Other values, such as a Craft 5 filesystem object, are left for the Yii adapter’s `setFs()`
            if (array_key_exists($oldKey, $config) && (is_string($config[$oldKey]) || $config[$oldKey] === null)) {
                Deprecator::log("Volume::$oldKey", "The `$oldKey` volume setting has been renamed to `disk`.");
                $config['disk'] ??= $config[$oldKey];
                unset($config[$oldKey]);
            }
        }

        parent::__construct($config);
    }

    #[Override]
    public function validationData(): array
    {
        if (is_string($this->name)) {
            $this->name = trim($this->name);
        }

        if (is_string($this->handle)) {
            $this->handle = trim($this->handle);
        }

        try {
            $fieldLayout = $this->getFieldLayout();
        } catch (RuntimeException) {
            $fieldLayout = null;
        }

        return array_merge(parent::validationData(), [
            'fieldLayout' => $fieldLayout,
            'disk' => $this->getDisk(false),
            'assetTransformer' => $this->assetTransformer,
            'subpath' => $this->getSubpath(ensureTrailing: false, parse: false),
        ]);
    }

    #[Override]
    public function attributeLabels(): array
    {
        return [
            'handle' => t('Handle'),
            'name' => t('Name'),
            'disk' => t('Disk'),
            'assetTransformer' => t('Asset Transformer'),
            'subpath' => t('Subpath'),
            'propagationMethod' => t('Propagation Method'),
        ];
    }

    #[Override]
    public function getAttributeLabel(string $attribute): string
    {
        return $this->attributeLabels()[$attribute] ?? $attribute;
    }

    public function resolveStorageTargetKey(?string $value, bool $parse = true): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = $parse ? Env::parse($value) : $value;
        if ($value === null || $value === '') {
            return null;
        }

        if ($this->diskExists($value)) {
            if ($this->isInternalDiskName($value) && ! $this->_temporary) {
                return null;
            }

            return $value;
        }

        return null;
    }

    private function diskExists(string $diskName): bool
    {
        $disks = config('filesystems.disks', []);

        return is_array($disks) && array_key_exists($diskName, $disks);
    }

    private function isInternalDiskName(string $diskName): bool
    {
        return in_array($diskName, self::INTERNAL_DISK_NAMES, true);
    }

    public static function get(int|string $id): ?self
    {
        return Volumes::getVolumeById((int) $id);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUiLabel(): string
    {
        return t($this->name, category: 'site');
    }

    public function getCpEditUrl(): ?string
    {
        if (! $this->id || ! currentUser()?->isAdmin()) {
            return null;
        }

        return Url::cpUrl("settings/assets/volumes/$this->id");
    }

    public function validateFieldLayout(): void
    {
        $fieldLayout = $this->getFieldLayout();
        $fieldLayout->reservedFieldHandles = [
            'alt',
            'extension',
            'filename',
            'folder',
            'height',
            'kind',
            'size',
            'volume',
            'width',
        ];

        if (! $fieldLayout->validate()) {
            foreach ($fieldLayout->errors()->getMessages() as $attribute => $errors) {
                foreach ($errors as $error) {
                    $this->errors()->add("fieldLayout.$attribute", $error);
                }
            }
        }
    }

    public function getHandle(): ?string
    {
        return $this->handle;
    }

    public function getElementType(): string
    {
        return Asset::class;
    }

    /**
     * Returns the volume’s disk name, with environment variables resolved if `$parse` is `true`.
     */
    public function getDisk(bool $parse = true): ?string
    {
        return $this->parseStorageHandle($this->_disk, $parse);
    }

    public function setDisk(?string $disk): void
    {
        $this->_disk = $disk;
    }

    /**
     * Returns the volume’s disk name if it’s a configured disk that volumes can use, or `null` otherwise.
     */
    public function getResolvedDisk(bool $parse = true): ?string
    {
        return $this->resolveStorageTargetKey($this->_disk, $parse);
    }

    /**
     * @deprecated in 6.0.0. [[getDisk()]] should be used instead.
     */
    public function getFsHandle(bool $parse = true): ?string
    {
        Deprecator::log('Volume::getFsHandle()', '`Volume::getFsHandle()` has been renamed to `getDisk()`.');

        return $this->getDisk($parse);
    }

    /**
     * @deprecated in 6.0.0. [[setDisk()]] should be used instead.
     */
    public function setFsHandle(?string $handle): void
    {
        Deprecator::log('Volume::setFsHandle()', '`Volume::setFsHandle()` has been renamed to `setDisk()`.');
        $this->setDisk($handle);
    }

    /**
     * @deprecated in 6.0.0. [[getResolvedDisk()]] should be used instead.
     */
    public function getResolvedFsTarget(bool $parse = true): ?string
    {
        Deprecator::log('Volume::getResolvedFsTarget()', '`Volume::getResolvedFsTarget()` has been renamed to `getResolvedDisk()`.');

        return $this->getResolvedDisk($parse);
    }

    /**
     * Returns the asset transformer name the volume sets, with environment variables resolved, or `null` if it
     * doesn’t set one.
     */
    public function getAssetTransformer(bool $parse = true): ?string
    {
        $name = $parse ? Env::parse($this->assetTransformer) : $this->assetTransformer;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        $config = [
            'name' => $this->name,
            'handle' => $this->handle,
            'disk' => $this->_disk,
            'hasUrls' => $this->hasUrls,
            'subpath' => $this->_subpath,
            'assetTransformer' => $this->assetTransformer ?: null,
            'titleTranslationMethod' => $this->titleTranslationMethod->value,
            'titleTranslationKeyFormat' => $this->titleTranslationKeyFormat ?: null,
            'altTranslationMethod' => $this->altTranslationMethod->value,
            'altTranslationKeyFormat' => $this->altTranslationKeyFormat ?: null,
            'propagationMethod' => $this->propagationMethod->value,
            'sortOrder' => $this->sortOrder,
        ];

        $fieldLayout = $this->getFieldLayout();
        $fieldLayoutConfig = $fieldLayout->getConfig();
        if ($fieldLayoutConfig) {
            $config['fieldLayouts'] = [
                $fieldLayout->uid => $fieldLayoutConfig,
            ];
        }

        event($event = new VolumeConfigPreparing($this, $config));

        return $event->config;
    }

    public function getSubpath(bool $ensureTrailing = true, bool $parse = true): string
    {
        $subpath = $parse ? (Env::parse($this->_subpath) ?? '') : $this->_subpath;

        if ($ensureTrailing && $subpath !== '' && ! str_ends_with($subpath, '/')) {
            $subpath .= '/';
        }

        return $subpath;
    }

    public function setSubpath(?string $subpath): void
    {
        $this->_subpath = $subpath ?? '';
    }

    public function sourceDisk(): FilesystemAdapter
    {
        $diskName = $this->diskNameForOperations();
        $subpath = $this->getSubpath(ensureTrailing: false);

        if ($subpath === '') {
            return Storage::disk($diskName);
        }

        $disk = Storage::build([
            'driver' => 'scoped',
            'disk' => $diskName,
            'prefix' => $subpath,
        ]);

        if (! $disk instanceof FilesystemAdapter) {
            throw new FilesystemException("Unable to create a scoped Laravel filesystem disk for volume [$this->name].");
        }

        return $disk;
    }

    public function sourceHasUrls(): bool
    {
        return $this->hasUrls;
    }

    public function isTemporary(): bool
    {
        if ($this->_temporary) {
            return true;
        }

        return $this->resolveStorageTargetKey($this->_disk) === Cms::config()->assets->getTempUploadDisk();
    }

    public function markAsTemporary(): void
    {
        $this->_temporary = true;
    }

    private function parseStorageHandle(?string $handle, bool $parse): ?string
    {
        if (! $handle) {
            return null;
        }

        return $parse ? Env::parse($handle) : $handle;
    }

    private function diskNameForOperations(?string $handle = null): string
    {
        $target = $this->resolveStorageTargetKey($handle ?? $this->_disk);
        if ($target === null) {
            throw new FilesystemException('Volume is missing or has an invalid disk.');
        }

        return $target;
    }
}
