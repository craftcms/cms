<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses\Postprocessors;

/**
 * Collapses runs of blank lines into one, trims surrounding whitespace, and ends with a single newline.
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
