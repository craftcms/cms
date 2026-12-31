<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses\Contracts;

/**
 * Converts HTML to Markdown. Plugins register their own converters with `MarkdownConverters::extend()`.
 *
 * @since 6.0.0
 */
interface HtmlToMarkdownConverter
{
    public function convert(string $html): string;
}
