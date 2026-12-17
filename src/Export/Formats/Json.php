<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Formats;

use CraftCms\Cms\Support\Json as JsonSupport;
use Override;

use function CraftCms\Cms\t;

/**
 * Writes rows as a JSON array with one object per row, streamed as the rows arrive.
 *
 * @since 6.0.0
 */
class Json implements ExportFormatInterface
{
    private const int FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    #[Override]
    public static function displayName(): string
    {
        return t('JSON');
    }

    #[Override]
    public static function extension(): string
    {
        return 'json';
    }

    #[Override]
    public static function mimeType(): string
    {
        return 'application/json';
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
        $first = true;
        fwrite($stream, '[');

        foreach ($rows as $row) {
            // indent each object to sit inside the array, as a pretty-printed array would
            $encoded = str_replace("\n", "\n    ", JsonSupport::encode((object) $row, self::FLAGS));
            fwrite($stream, ($first ? "\n    " : ",\n    ").$encoded);
            $first = false;
        }

        fwrite($stream, $first ? ']' : "\n]");
    }
}
