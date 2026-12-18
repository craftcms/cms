<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Formats;

use CraftCms\Cms\Ui\Contracts\Node;

/**
 * A file format that exported rows can be written as.
 *
 * @since 6.0.0
 */
interface ExportFormatInterface
{
    /**
     * Returns the format's name, such as “CSV”.
     */
    public static function displayName(): string;

    /**
     * Returns the extension of the files this format writes, without a leading dot. It identifies the format, so no
     * two registered formats may share one.
     */
    public static function extension(): string;

    /**
     * Returns the MIME type of the files this format writes.
     */
    public static function mimeType(): string;

    /**
     * Returns the fields for the settings this format writes files with, such as a delimiter.
     *
     * @param  array<string, mixed>  $settings  The format's current settings.
     * @return list<Node>
     */
    public static function settingsUi(array $settings): array;

    /**
     * Returns the validation rules for this format's settings, keyed by setting name.
     *
     * @return array<string, list<mixed>|string>
     */
    public static function getSettingsRules(): array;

    /**
     * Writes rows to a stream as they arrive.
     *
     * Formats that hold rows in columns, such as CSV, write a heading row with the header labels and read each row's
     * values by the header keys, so they leave out any other keys. Formats that hold keyed data, such as JSON, write
     * each row's own keys.
     *
     * @param  iterable<array<string, mixed>>  $rows  The rows, each keyed by column key. Values are scalars, null, or
     *                                                arrays of them.
     * @param  array<string, string>  $headers  The header labels, keyed by column key.
     * @param  resource  $stream  The stream to write to.
     * @param  array<string, mixed>  $settings  The format's settings. `rootTag` holds the source's name, in camel case,
     *                                          for formats that need a root element.
     */
    public static function write(iterable $rows, array $headers, $stream, array $settings = []): void;
}
