<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses\Preprocessors;

use Dom\HTMLDocument;

/**
 * Removes the document head, scripts, styles, and other non-content elements before conversion.
 *
 * @since 6.0.0
 */
class RemoveNonContentElements
{
    public function __invoke(string $html): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR | LIBXML_HTML_NOIMPLIED);
        $selectors = 'head, script, style, noscript, template, iframe, svg, link[rel="stylesheet"]';

        foreach ($document->querySelectorAll($selectors) as $element) {
            $element->remove();
        }

        return $document->saveHtml();
    }
}
