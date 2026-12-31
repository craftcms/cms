<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses\Postprocessors;

/**
 * Decodes HTML entities that the converter leaves in text, such as `&amp;`.
 *
 * @since 6.0.0
 */
class DecodeHtmlEntities
{
    public function __invoke(string $markdown): string
    {
        return html_entity_decode($markdown, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
