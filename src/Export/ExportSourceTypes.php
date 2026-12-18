<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export;

use CraftCms\Cms\Asset\Export\AssetExportSource;
use CraftCms\Cms\Component\TypeRegistry;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Export\EntryExportSource;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\SystemMessage\Export\SystemMessageExportSource;
use CraftCms\Cms\User\Export\UserExportSource;
use Illuminate\Container\Attributes\Singleton;

/**
 * Registers the export sources: the element types and models that can be exported.
 *
 * Plugins may register sources from their service provider:
 *
 * ```php
 * public function boot(ExportSourceTypes $exportSourceTypes): void
 * {
 *     $exportSourceTypes->register(ProductExportSource::class);
 * }
 * ```
 *
 * @extends TypeRegistry<ExportSource>
 *
 * @since 6.0.0
 */
#[Singleton]
class ExportSourceTypes extends TypeRegistry
{
    protected const string CONTRACT = ExportSource::class;

    protected const array DEFAULT_TYPES = [
        EntryExportSource::class,
        AssetExportSource::class,
        UserExportSource::class,
        SystemMessageExportSource::class,
    ];

    /**
     * Returns the registered source that exports an element type, or null if none does.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @return class-string<ElementExportSource>|null
     */
    public function forElementType(string $elementType): ?string
    {
        /** @var class-string<ElementExportSource>|null */
        return $this->types()->first(
            fn (string $type): bool => is_subclass_of($type, ElementExportSource::class) && $type::targetClass() === $elementType,
        );
    }
}
