<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Formats;

use Override;
use Symfony\Component\Yaml\Yaml as SymfonyYaml;

use function CraftCms\Cms\t;

/**
 * Writes rows as a YAML sequence with one mapping per row, streamed as the rows arrive.
 *
 * @since 6.0.0
 */
class Yaml implements ExportFormatInterface
{
    #[Override]
    public static function displayName(): string
    {
        return t('YAML');
    }

    #[Override]
    public static function extension(): string
    {
        return 'yaml';
    }

    #[Override]
    public static function mimeType(): string
    {
        return 'application/x-yaml';
    }

    #[Override]
    public static function settingsUi(array $settings): array
    {
        return [];
    }

    #[Override]
    public static function getSettingsRules(): array
    {
        return [];
    }

    #[Override]
    public static function write(iterable $rows, array $headers, $stream, array $settings = []): void
    {
        $empty = true;

        foreach ($rows as $row) {
            // dumping a one-item sequence gives the row's own item, indented as it is in the whole sequence
            fwrite($stream, SymfonyYaml::dump([$row], 20, 2, SymfonyYaml::DUMP_COMPACT_NESTED_MAPPING | SymfonyYaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE));
            $empty = false;
        }

        if ($empty) {
            fwrite($stream, "[]\n");
        }
    }
}
