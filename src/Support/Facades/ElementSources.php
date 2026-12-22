<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static \Illuminate\Support\Collection filterExtraHeadings(mixed[]|\Illuminate\Support\Collection $sources)
 * @method static bool sourceIsAvailableForSite(mixed $source, int $siteId)
 * @method static \Illuminate\Support\Collection filterSourcesBySite(mixed[]|\Illuminate\Support\Collection $sources, int $siteId)
 * @method static \CraftCms\Cms\Condition\Contracts\ConditionInterface createSourceCondition(string $elementType, array $config)
 * @method static \Illuminate\Support\Collection getSources(string $elementType, string $context = 'index', bool $withDisabled = false, string|null $page = null, int|null $siteId = null)
 * @method static bool sourceExists(string $elementType, string $sourceKey, string $context = 'index', bool $withDisabled = false, string|null $page = null)
 * @method static mixed|null findSource(string $elementType, string $sourceKey, string $context = 'index', bool $withDisabled = false, string|null $page = null)
 * @method static \Illuminate\Support\Collection getPages(string $elementType, string $context = 'index')
 * @method static string|null getFirstPage(string $elementType, string $context = 'index', bool $withDisabled = false)
 * @method static bool pageExists(string $elementType, string $page, string $context = 'index', bool $withDisabled = false)
 * @method static string pageNameId(string $page)
 * @method static string pageSlug(string $page)
 * @method static bool showsBadgeCount(string $elementType, mixed $source)
 * @method static bool hasBadgeCountsEnabled(array $elementTypes)
 * @method static void saveSources(string $elementType, mixed[] $sources)
 * @method static \Illuminate\Support\Collection getAvailableTableAttributes(string $elementType)
 * @method static \Illuminate\Support\Collection getTableAttributes(string $elementType, string $sourceKey, string[]|null $customAttributes = null, \CraftCms\Cms\FieldLayout\FieldLayout[]|null $fieldLayouts = null)
 * @method static \Illuminate\Support\Collection getFieldLayoutsForSource(string $elementType, string $sourceKey)
 * @method static \Illuminate\Support\Collection getSourceSortOptions(string $elementType, string $sourceKey, array|\Illuminate\Support\Collection|null $fieldLayouts = null)
 * @method static \Illuminate\Support\Collection getSortOptionsForFieldLayouts(\CraftCms\Cms\FieldLayout\FieldLayout[]|\Illuminate\Support\Collection $fieldLayouts)
 * @method static \Illuminate\Support\Collection getSourceTableAttributes(string $elementType, string $sourceKey)
 * @method static \Illuminate\Support\Collection getTableAttributesForFieldLayouts(\CraftCms\Cms\FieldLayout\FieldLayout[]|\Illuminate\Support\Collection $fieldLayouts)
 * @method static string|null fieldInstanceGroupKey(\CraftCms\Cms\FieldLayout\LayoutElements\CustomField $layoutElement)
 * @method static string resolveFieldInstanceAttribute(string $elementType, string $sourceKey, string $attribute, array|\Illuminate\Support\Collection|null $fieldLayouts = null)
 * @method static array getPageSettings(string $elementType)
 * @method static void savePageSettings(string $elementType, array $pageSettings)
 *
 * @see \CraftCms\Cms\Element\ElementSources
 */
class ElementSources extends Facade
{
    public const string TYPE_HEADING = \CraftCms\Cms\Element\ElementSources::TYPE_HEADING;

    public const string TYPE_NATIVE = \CraftCms\Cms\Element\ElementSources::TYPE_NATIVE;

    public const string TYPE_CUSTOM = \CraftCms\Cms\Element\ElementSources::TYPE_CUSTOM;

    public const string CONTEXT_FIELD = \CraftCms\Cms\Element\ElementSources::CONTEXT_FIELD;

    public const string CONTEXT_INDEX = \CraftCms\Cms\Element\ElementSources::CONTEXT_INDEX;

    public const string CONTEXT_NAVIGATION = \CraftCms\Cms\Element\ElementSources::CONTEXT_NAVIGATION;

    public const string CONTEXT_MODAL = \CraftCms\Cms\Element\ElementSources::CONTEXT_MODAL;

    public const string CONTEXT_RESTRICTED_MODAL = \CraftCms\Cms\Element\ElementSources::CONTEXT_RESTRICTED_MODAL;

    public const string CONTEXT_SETTINGS = \CraftCms\Cms\Element\ElementSources::CONTEXT_SETTINGS;

    public const string CONTEXT_EMBEDDED_INDEX = \CraftCms\Cms\Element\ElementSources::CONTEXT_EMBEDDED_INDEX;

    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Element\ElementSources::class;
    }
}
