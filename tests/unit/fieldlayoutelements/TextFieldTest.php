<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fieldlayoutelements;

use craft\fieldlayoutelements\TextField;
use craft\test\TestCase;
use Symfony\Component\DomCrawler\Crawler;

class TextFieldTest extends TestCase
{
    public function testFieldLayoutDesignerTooltipShowsTheFieldLabelVerbatim(): void
    {
        $field = new TextField(['attribute' => 'title', 'label' => 'Details & notes']);
        $heading = (new Crawler($field->selectorHtml()))->filter('h4');

        self::assertSame('Details & notes', $heading->text());
        self::assertSame('Details & notes', $heading->attr('title'));
    }
}
