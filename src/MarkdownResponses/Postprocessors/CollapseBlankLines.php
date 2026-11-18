<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses\Postprocessors;

/**
 * Collapses runs of blank lines into one and trims the Markdown.
 *
 * @since 6.0.0
 */
class CollapseBlankLines
{
    public function __invoke(string $markdown): string
    {
        return trim((string) preg_replace('/\n[ \t]*(\n[ \t]*)+\n/', "\n\n", $markdown))."\n";
    }
}
