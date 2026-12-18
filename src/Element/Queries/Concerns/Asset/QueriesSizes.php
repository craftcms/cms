<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries\Concerns\Asset;

use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Support\Query;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Query\Builder as BaseBuilder;

/**
 * @internal
 */
trait QueriesSizes
{
    /**
     * @var mixed The width (in pixels) that the resulting assets must have.
     *            ---
     *            ```php{4}
     *            // fetch images that are at least 500 pixels wide
     *            $images = \CraftCms\Cms\Asset\Elements\Asset::find()
     *            ->kind('image')
     *            ->width('>= 500')
     *            ->all();
     *            ```
     *            ```twig{4}
     *            {# fetch images that are at least 500 pixes wide #}
     *            {% set logos = assets()
     *            .kind('image')
     *            .width('>= 500')
     *            .all() %}
     *            ```
     *
     * @used-by width()
     */
    public mixed $width = null;

    /**
     * @var mixed The height (in pixels) that the resulting assets must have.
     *            ---
     *            ```php{4}
     *            // fetch images that are at least 500 pixels high
     *            $images = \CraftCms\Cms\Asset\Elements\Asset::find()
     *            ->kind('image')
     *            ->height('>= 500')
     *            ->all();
     *            ```
     *            ```twig{4}
     *            {# fetch images that are at least 500 pixes high #}
     *            {% set logos = assets()
     *            .kind('image')
     *            .height('>= 500')
     *            .all() %}
     *            ```
     *
     * @used-by height()
     */
    public mixed $height = null;

    /**
     * @var mixed The size (in bytes) that the resulting assets must have.
     *
     * @used-by size()
     */
    public mixed $size = null;

    protected function initQueriesSizes(): void
    {
        $this->beforeQuery(static function (AssetQuery $assetQuery): void {
            static::applyWidth($assetQuery, $assetQuery->width);
            static::applyHeight($assetQuery, $assetQuery->height);
            static::applySize($assetQuery, $assetQuery->size);
        });
    }

    public static function applyWidth(Builder $query, mixed $value): void
    {
        $query->whereNumericParam('assets.width', $value);
    }

    public static function applyHeight(Builder $query, mixed $value): void
    {
        $query->whereNumericParam('assets.height', $value);
    }

    /**
     * Applies a `size` param value, which may contain nested param values.
     */
    public static function applySize(Builder $query, mixed $value, string $boolean = 'and'): void
    {
        if (! is_array($value) || array_filter($value, is_array(...)) === []) {
            $query->whereNumericParam('assets.size', $value, '=', Query::TYPE_BIGINT, $boolean);

            return;
        }

        $first = reset($value);
        $operator = 'or';

        if (is_string($first) && in_array(strtolower(trim($first)), ['and', 'or', 'not'], true)) {
            $operator = strtolower(trim($first));
            array_shift($value);
        }

        $nested = function (BaseBuilder $query) use ($value, $operator): void {
            foreach ($value as $item) {
                static::applySize($query, $item, $operator === 'and' ? 'and' : 'or');
            }
        };

        if ($operator === 'not') {
            $query->whereNot($nested, null, null, $boolean);
        } else {
            $query->where($nested, null, null, $boolean);
        }
    }

    /**
     * Narrows the query results based on the assets’ image widths.
     *
     * Possible values include:
     *
     * | Value | Fetches assets…
     * | - | -
     * | `100` | with a width of 100.
     * | `'>= 100'` | with a width of at least 100.
     * | `['>= 100', '<= 1000']` | with a width between 100 and 1,000.
     *
     * ---
     *
     * ```twig
     * {# Fetch XL images #}
     * {% set {elements-var} = {twig-method}
     *   .kind('image')
     *   .width('>= 1000')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch XL images
     * ${elements-var} = {php-method}
     *     ->kind('image')
     *     ->width('>= 1000')
     *     ->all();
     * ```
     *
     * @uses $width
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the assets’ image widths.')]
    public function width(mixed $value): static
    {
        $this->width = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the assets’ image heights.
     *
     * Possible values include:
     *
     * | Value | Fetches assets…
     * | - | -
     * | `100` | with a height of 100.
     * | `'>= 100'` | with a height of at least 100.
     * | `['>= 100', '<= 1000']` | with a height between 100 and 1,000.
     *
     * ---
     *
     * ```twig
     * {# Fetch XL images #}
     * {% set {elements-var} = {twig-method}
     *   .kind('image')
     *   .height('>= 1000')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch XL images
     * ${elements-var} = {php-method}
     *     ->kind('image')
     *     ->height('>= 1000')
     *     ->all();
     * ```
     *
     * @uses $height
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the assets’ image heights.')]
    public function height(mixed $value): static
    {
        $this->height = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the assets’ file sizes (in bytes).
     *
     * Possible values include:
     *
     * | Value | Fetches assets…
     * | - | -
     * | `1000` | with a size of 1,000 bytes (1KB).
     * | `'< 1000000'` | with a size of less than 1,000,000 bytes (1MB).
     * | `['>= 1000', '< 1000000']` | with a size between 1KB and 1MB.
     * | `['or', ['and', '>= 500', '< 1500'], ['and', '>= 2500', '< 3500']]` | with a size between 500 and 1,499 bytes, or 2,500 and 3,499 bytes.
     *
     * ---
     *
     * ```twig
     * {# Fetch assets that are smaller than 1KB #}
     * {% set {elements-var} = {twig-method}
     *   .size('< 1000')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch assets that are smaller than 1KB
     * ${elements-var} = {php-method}
     *     ->size('< 1000')
     *     ->all();
     * ```
     *
     * @uses $size
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the assets’ file sizes (in bytes).')]
    public function size(mixed $value): static
    {
        $this->size = $value;

        return $this;
    }
}
