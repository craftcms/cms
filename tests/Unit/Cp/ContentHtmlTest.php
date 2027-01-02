<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Html\ContentHtml;
use CraftCms\Cms\Support\Html;

describe('metadataHtml', function (): void {
    it('renders metadata rows and omits false values', function (): void {
        $html = app(ContentHtml::class)->metadataHtml([
            'One' => 'Value',
            'Two' => fn () => 'Computed',
            'Three' => fn () => Html::ul(['Item']),
            'Hidden' => fn () => false,
        ]);

        expect($html)->toContain('<dl class="cp-metadata-list">')
            ->and($html)->toContain('>One</dt>')
            ->and($html)->toContain('<dd>Value</dd>')
            ->and($html)->toContain('<dd>Computed</dd>')
            ->and($html)->toContain("<dd><ul>\n<li>Item</li>\n</ul></dd>")
            ->and($html)->not->toContain('Hidden');
    });

    it('gives each of a list of values its own dd', function (): void {
        $html = app(ContentHtml::class)->metadataHtml(['Location' => fn () => ['<a href="#">Link</a>', '<div>Map</div>']]);

        expect(substr_count($html, '<dd>'))->toBe(2)
            ->and($html)->toContain('<dd><a href="#">Link</a></dd>', '<dd><div>Map</div></dd>');
    });

    it('separates groups of metadata with a rule, leaving out groups with nothing to show', function (): void {
        $contentHtml = app(ContentHtml::class);

        expect(substr_count($contentHtml->metadataHtml(['One' => 'Value'], ['Two' => 'Value']), '<hr'))->toBe(1)
            ->and($contentHtml->metadataHtml(['One' => 'Value'], ['Hidden' => false], []))->not->toContain('<hr')
            ->and($contentHtml->metadataHtml(['Hidden' => false], ['Two' => 'Value']))->not->toContain('<hr');
    });
});

describe('readOnlyNoticeHtml', function (): void {
    it('renders the read-only settings notice', function (): void {
        $html = app(ContentHtml::class)->readOnlyNoticeHtml();

        expect($html)->toContain('content-notice')
            ->and($html)->toContain('content-notice-icon')
            ->and($html)->toContain('cp-icon');
    });
});

describe('parseMarkdown', function (): void {
    it('converts markdown to html', function (): void {
        $html = app(ContentHtml::class)->parseMarkdown('**bold**');

        expect($html)->toBe("<p><strong>bold</strong></p>\n");
    });

    it('relies on commonmark unsafe link handling by default', function (): void {
        $html = app(ContentHtml::class)->parseMarkdown('[test](javascript:alert(1))');

        expect($html)->toBe("<p><a>test</a></p>\n");
    });
});
