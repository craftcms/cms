<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses;

use CraftCms\Cms\Cms;
use CraftCms\Cms\MarkdownResponses\Contracts\HtmlToMarkdownConverter;
use CraftCms\Cms\MarkdownResponses\Converters\LeagueConverter;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Manager;

/**
 * Converts page HTML to Markdown with the configured driver, preprocessors, and postprocessors.
 *
 * @method HtmlToMarkdownConverter driver(string|null $driver = null)
 *
 * @since 6.0.0
 */
#[Singleton]
class MarkdownConverters extends Manager
{
    public function getDefaultDriver(): string
    {
        return Cms::config()->markdownResponses->driver;
    }

    public function convert(string $html, ?string $driver = null): string
    {
        $config = Cms::config()->markdownResponses;

        foreach ($config->preprocessors as $preprocessor) {
            $html = app($preprocessor)($html);
        }

        $markdown = $this->driver($driver)->convert($html);

        foreach ($config->postprocessors as $postprocessor) {
            $markdown = app($postprocessor)($markdown);
        }

        return $markdown;
    }

    protected function createLeagueDriver(): HtmlToMarkdownConverter
    {
        return new LeagueConverter;
    }
}
