<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries\Concerns\Asset;

use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;

/**
 * @internal
 */
trait QueriesAlt
{
    /**
     * @var bool|null Whether the query should filter assets depending on whether they have alternative text.
     *
     * @used-by hasAlt()
     */
    public ?bool $hasAlt = null;

    protected function initQueriesAlt(): void
    {
        $this->beforeQuery(static function (AssetQuery $assetQuery): void {
            static::applyHasAlt($assetQuery, $assetQuery->hasAlt);
        });
    }

    public static function applyHasAlt(BuilderContract $query, ?bool $value): void
    {
        if ($value === null) {
            return;
        }

        if ($value) {
            $query->where(function (Builder $query): void {
                $query->where('assets_sites.alt', '!=', '')
                    ->whereNotNull('assets_sites.alt');
            });
        } else {
            $query->where(function (Builder $query): void {
                $query->where('assets_sites.alt', '=', '')
                    ->orWhereNull('assets_sites.alt');
            });
        }
    }

    /**
     * Narrows the query results based on whether the assets have alternative text.
     *
     * @uses $hasAlt
     */
    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the query results based on whether the assets have alternative text.')]
    public function hasAlt(?bool $value = true): static
    {
        $this->hasAlt = $value;

        return $this;
    }
}
