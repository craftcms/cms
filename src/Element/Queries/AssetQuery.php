<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\Concerns\Asset\EagerloadsTransforms;
use CraftCms\Cms\Element\Queries\Concerns\Asset\QueriesAlt;
use CraftCms\Cms\Element\Queries\Concerns\Asset\QueriesAssetLocation;
use CraftCms\Cms\Element\Queries\Concerns\Asset\QueriesAssetProperties;
use CraftCms\Cms\Element\Queries\Concerns\Asset\QueriesImageType;
use CraftCms\Cms\Element\Queries\Concerns\Asset\QueriesOrientation;
use CraftCms\Cms\Element\Queries\Concerns\Asset\QueriesSizes;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Gql\Attributes\Gql;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Volumes;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Override;

use function CraftCms\Cms\currentUser;

/**
 * @template T of Asset
 *
 * @extends ElementQuery<T>
 *
 * @since 6.0.0
 */
class AssetQuery extends ElementQuery
{
    use EagerloadsTransforms;
    use QueriesAlt;
    use QueriesAssetLocation;
    use QueriesAssetProperties;
    use QueriesImageType;
    use QueriesOrientation;
    use QueriesSizes;

    #[Override]
    protected string $table = Table::ASSETS;

    /** @var array<string, int> */
    #[Override]
    protected array $defaultOrderBy = [
        'assets.dateCreated' => SORT_DESC,
        'assets.id' => SORT_DESC,
    ];

    /**
     * @var bool|null Whether to only return assets that the user has permission to view.
     *
     * @used-by editable()
     */
    public ?bool $editable = null;

    /**
     * @var bool|null Whether to only return entries that the user has permission to save.
     *
     * @used-by savable()
     */
    public ?bool $savable = null;

    /**
     * @param  array<string, mixed>  $config
     * @param  class-string<Asset>  $elementClass
     */
    public function __construct(array $config = [], string $elementClass = Asset::class)
    {
        parent::__construct($elementClass, $config);

        $this->query->addSelect([
            'assets.volumeId as volumeId',
            'assets.folderId as folderId',
            'assets.uploaderId as uploaderId',
            'assets.filename as filename',
            'assets.kind as kind',
            'assets.width as width',
            'assets.height as height',
            'assets.size as size',
            'assets.focalPoint as focalPoint',
            'assets.analysis as analysis',
            'assets.deletedWithVolume as deletedWithVolume',
            'assets.trashedFileExists as trashedFileExists',
            'assets.dateModified as dateModified',
            'assets.mimeType as mimeType',
            'assets_sites.alt as siteAlt',
            'volumeFolders.path as folderPath',
        ]);

        $this->beforeQuery(static function (self $elementQuery): void {
            $elementQuery->query->leftJoin(Table::ASSETS_SITES.' as assets_sites', function (JoinClause $join): void {
                $join->on('assets_sites.assetId', '=', 'assets.id')
                    ->whereColumn('assets_sites.siteId', '=', 'elements_sites.siteId');
            });

            static::applyEditable($elementQuery, $elementQuery->editable);
            static::applySavable($elementQuery, $elementQuery->savable);
        });
    }

    /**
     * Sets the [[$editable]] property.
     *
     * @uses $editable
     *
     * @phpstan-return static
     */
    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Whether to only return {elements} that the user has permission to view.')]
    #[Gql(exclude: true)]
    public function editable(?bool $value = true): self
    {
        $this->editable = $value;

        return $this;
    }

    /**
     * Sets the [[$savable]] property.
     *
     * @uses $savable
     *
     * @phpstan-return static
     */
    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Whether to only return {elements} that the user has permission to save.')]
    #[Gql(exclude: true)]
    public function savable(?bool $value = true): self
    {
        $this->savable = $value;

        return $this;
    }

    public static function applyEditable(BuilderContract $query, ?bool $value): void
    {
        self::applyAuthParam($query, $value, 'viewAssets', 'viewPeerAssets');
    }

    public static function applySavable(BuilderContract $query, ?bool $value): void
    {
        self::applyAuthParam($query, $value, 'saveAssets', 'savePeerAssets');
    }

    private static function applyAuthParam(
        BuilderContract $query,
        ?bool $value,
        string $permissionPrefix,
        string $peerPermissionPrefix
    ): void {
        if ($value === null) {
            return;
        }

        $user = currentUser();

        if (! $user) {
            $query->whereRaw('0 = 1');

            return;
        }

        $fullyAuthorizedVolumeIds = [];
        $partiallyAuthorizedVolumeIds = [];
        $unauthorizedVolumeIds = [];

        foreach (Volumes::getAllVolumes() as $volume) {
            if ($user->can("$peerPermissionPrefix:$volume->uid")) {
                $fullyAuthorizedVolumeIds[] = $volume->id;
            } elseif ($user->can("$permissionPrefix:$volume->uid")) {
                $partiallyAuthorizedVolumeIds[] = $volume->id;
            } else {
                $unauthorizedVolumeIds[] = $volume->id;
            }
        }

        if ($value) {
            if (! $fullyAuthorizedVolumeIds && ! $partiallyAuthorizedVolumeIds) {
                $query->whereRaw('0 = 1');

                return;
            }

            $userId = $user->getCraftUserId();

            $query->where(function (Builder $query) use ($userId, $fullyAuthorizedVolumeIds, $partiallyAuthorizedVolumeIds): void {
                if ($fullyAuthorizedVolumeIds !== []) {
                    $query->orWhereIn('assets.volumeId', $fullyAuthorizedVolumeIds);
                }

                if ($partiallyAuthorizedVolumeIds !== []) {
                    $query->orWhere(fn (Builder $query) => $query
                        ->whereIn('assets.volumeId', $partiallyAuthorizedVolumeIds)
                        ->where('assets.uploaderId', $userId),
                    );
                }
            });

            return;
        }

        if (! $unauthorizedVolumeIds && ! $partiallyAuthorizedVolumeIds) {
            $query->whereRaw('0 = 1');

            return;
        }

        $userId = $user->getCraftUserId();

        $query->where(function (Builder $query) use ($userId, $unauthorizedVolumeIds, $partiallyAuthorizedVolumeIds): void {
            if ($unauthorizedVolumeIds !== []) {
                $query->orWhereIn('assets.volumeId', $unauthorizedVolumeIds);
            }

            if ($partiallyAuthorizedVolumeIds !== []) {
                $query->orWhere(function (Builder $query) use ($userId, $partiallyAuthorizedVolumeIds): void {
                    $query->whereIn('assets.volumeId', $partiallyAuthorizedVolumeIds)
                        ->where(function (Builder $query) use ($userId): void {
                            $query->where('assets.uploaderId', '!=', $userId)
                                ->orWhereNull('assets.uploaderId');
                        });
                });
            }
        });
    }

    /** @param array<string, mixed> $row */
    #[Override]
    public function createElement(array $row): ElementInterface
    {
        // Use the site-specific alt text
        $siteAlt = Arr::pull($row, 'siteAlt');
        $row['alt'] = $siteAlt;

        return parent::createElement($row);
    }

    #[Override]
    protected function cacheTags(): array
    {
        $tags = [];

        if ($this->volumeId && $this->volumeId !== ':empty:') {
            foreach ($this->volumeId as $volumeId) {
                $tags[] = "volume:$volumeId";
            }
        }

        return $tags;
    }

    /** @return Collection<int, FieldLayout> */
    #[Override]
    protected function fieldLayouts(): Collection
    {
        if (! $this->volumeId || $this->volumeId === ':empty:') {
            // Asset field layouts always have the base Asset type, even when the query returns a subclass
            return Fields::getLayoutsByType(Asset::class);
        }

        $fieldLayouts = [];

        foreach (Arr::wrap($this->volumeId) as $volumeId) {
            if ($volume = Volumes::getVolumeById((int) $volumeId)) {
                $fieldLayouts[] = $volume->getFieldLayout();
            }
        }

        return new Collection($fieldLayouts);
    }
}
