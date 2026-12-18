<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Formats;

use CraftCms\Cms\Component\TypeRegistry;
use Illuminate\Container\Attributes\Singleton;
use Override;

/**
 * Registers the formats that exports can be written as, by the file extensions they write.
 *
 * Plugins may register formats from their service provider:
 *
 * ```php
 * public function boot(ExportFormats $exportFormats): void
 * {
 *     $exportFormats->register(Ods::class);
 * }
 * ```
 *
 * @extends TypeRegistry<ExportFormatInterface>
 *
 * @since 6.0.0
 */
#[Singleton]
class ExportFormats extends TypeRegistry
{
    protected const string CONTRACT = ExportFormatInterface::class;

    protected const array DEFAULT_TYPES = [
        Csv::class,
        Xlsx::class,
        Json::class,
        Xml::class,
        Yaml::class,
        Craft::class,
    ];

    /**
     * Returns the format that writes files with an extension, or null if none is registered.
     *
     * @return class-string<ExportFormatInterface>|null
     */
    public function get(string $extension): ?string
    {
        return $this->typeByIdentity(strtolower($extension));
    }

    /**
     * Returns the extensions of the registered formats, in registration order.
     *
     * @return list<string>
     */
    public function extensions(): array
    {
        return $this->typesByIdentity()->keys()->all();
    }

    #[Override]
    protected function identity(string $type): string
    {
        return strtolower($type::extension());
    }
}
