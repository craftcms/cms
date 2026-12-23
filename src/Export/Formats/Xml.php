<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Formats;

use Override;
use XMLWriter;

use function CraftCms\Cms\t;

/**
 * Writes rows as XML, one `<item>` element per row inside a root element named after the source, streamed as the
 * rows arrive.
 *
 * The elements follow Symfony's `XmlEncoder`, which wrote XML exports before: lists repeat their element, and keys
 * that aren't valid element names become `<item key="…">` elements.
 *
 * @since 6.0.0
 */
class Xml implements ExportFormatInterface
{
    /**
     * Rows written between flushes of the writer's buffer to the stream.
     */
    private const int FLUSH_EVERY = 100;

    #[Override]
    public static function displayName(): string
    {
        return t('XML');
    }

    #[Override]
    public static function extension(): string
    {
        return 'xml';
    }

    #[Override]
    public static function mimeType(): string
    {
        return 'application/xml';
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
        $rootTag = $settings['rootTag'] ?? null;
        $writer = new XMLWriter;
        $writer->openMemory();
        $writer->startDocument('1.0');
        $writer->startElement(is_string($rootTag) && self::isValidName($rootTag) ? $rootTag : 'response');

        foreach ($rows as $i => $row) {
            $writer->startElement('item');
            $writer->writeAttribute('key', (string) $i);
            self::writeChildren($writer, $row);
            $writer->endElement();

            if (($i + 1) % self::FLUSH_EVERY === 0) {
                fwrite($stream, $writer->flush());
            }
        }

        $writer->endElement();
        $writer->endDocument();
        fwrite($stream, $writer->flush());
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function writeChildren(XMLWriter $writer, array $data): void
    {
        foreach ($data as $key => $value) {
            $key = (string) $key;

            if (is_array($value) && array_is_list($value) && $value !== [] && self::isValidName($key)) {
                // a list repeats its element, once per item
                foreach ($value as $item) {
                    self::writeElement($writer, $key, $item);
                }

                continue;
            }

            self::writeElement($writer, $key, $value);
        }
    }

    private static function writeElement(XMLWriter $writer, string $name, mixed $value): void
    {
        if (self::isValidName($name)) {
            $writer->startElement($name);
        } else {
            $writer->startElement('item');
            $writer->writeAttribute('key', $name);
        }

        if (is_array($value)) {
            self::writeChildren($writer, $value);
        } elseif ($value !== null) {
            $text = is_bool($value) ? ($value ? '1' : '0') : (string) $value;

            if (preg_match('/[<>&]/', $text) && ! str_contains($text, ']]>')) {
                $writer->writeCdata($text);
            } else {
                $writer->text($text);
            }
        }

        $writer->endElement();
    }

    private static function isValidName(string $name): bool
    {
        return $name !== '' && ! is_numeric($name[0]) && preg_match('/^[\pL_][\pL\pN_.-]*$/u', $name) === 1
            && ! str_starts_with(strtolower($name), 'xml');
    }
}
