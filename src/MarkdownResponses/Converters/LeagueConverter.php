<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses\Converters;

use CraftCms\Cms\MarkdownResponses\Contracts\HtmlToMarkdownConverter;
use League\HTMLToMarkdown\Converter\TableConverter;
use League\HTMLToMarkdown\HtmlConverter;

/**
 * Converts HTML to Markdown using `league/html-to-markdown`.
 *
 * @since 6.0.0
 */
readonly class LeagueConverter implements HtmlToMarkdownConverter
{
    private HtmlConverter $converter;

    /** @param array<string, mixed> $options Options for `HtmlConverter`. */
    public function __construct(array $options = [])
    {
        $this->converter = new HtmlConverter([
            'header_style' => 'atx',
            'hard_break' => true,
            'strip_tags' => true,
            ...$options,
        ]);
        $this->converter->getEnvironment()->addConverter(new TableConverter);
    }

    public function convert(string $html): string
    {
        return $this->converter->convert($html);
    }
}
