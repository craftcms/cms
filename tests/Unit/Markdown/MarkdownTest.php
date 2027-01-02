<?php

declare(strict_types=1);

use CraftCms\Cms\Markdown\Flavors\GfmFlavor;
use CraftCms\Cms\Markdown\Markdown;
use CraftCms\Cms\Markdown\MarkdownOptions;
use League\CommonMark\MarkdownConverter;

beforeEach(function (): void {
    $this->markdown = app(Markdown::class);
});

describe('Markdown', function (): void {
    it('renders block markdown', function (): void {
        expect($this->markdown->parse('**bold**'))->toBe("<p><strong>bold</strong></p>\n");
    });

    it('renders inline-only markdown', function (): void {
        expect($this->markdown->parseParagraph('**bold**'))->toBe('<strong>bold</strong>');
    });

    it('uses comment line breaks for gfm-comment', function (): void {
        expect($this->markdown->parse("line one\nline two", 'gfm-comment'))
            ->toBe("<p>line one<br>\nline two</p>\n");
    });

    it('relies on commonmark unsafe link handling by default', function (): void {
        expect($this->markdown->parse('[test](javascript:alert(1))'))
            ->toBe("<p><a>test</a></p>\n");
    });

    it('preserves the starting number for ordered lists', function (): void {
        expect($this->markdown->parse("5. five\n6. six"))
            ->toBe("<ol start=\"5\">\n<li>five</li>\n<li>six</li>\n</ol>\n");
    });

    it('can allow unsafe links for compatibility shims', function (): void {
        expect($this->markdown->parse('[test](javascript:alert(1))', allowUnsafeLinks: true))
            ->toBe("<p><a href=\"javascript:alert(1)\">test</a></p>\n");
    });

    it('does not double-escape pre-encoded inline code', function (): void {
        expect($this->markdown->parse('`&lt;b&gt;`', 'pre-encoded'))
            ->toBe("<p><code>&lt;b&gt;</code></p>\n");
    });

    it('does not double-escape pre-encoded fenced code', function (): void {
        $markdown = "```html\n&lt;b&gt;\n```";

        expect($this->markdown->parse($markdown, 'pre-encoded'))
            ->toContain('<pre><code class="language-html">&lt;b&gt;');
    });

    it('exposes registered flavor names', function (): void {
        expect($this->markdown->flavors())->toContain(
            Markdown::FLAVOR_ORIGINAL,
            Markdown::FLAVOR_PRE_ENCODED,
            Markdown::FLAVOR_GFM,
            Markdown::FLAVOR_GFM_COMMENT,
            Markdown::FLAVOR_EXTRA,
        );
    });

    it('preserves indented markup when indented code is disabled without changing default rendering', function (string $flavor): void {
        $markdown = "<div>\n    <div class=\"info\">\n        First paragraph.\n\n        Second paragraph.\n    </div>\n</div>";

        $html = $this->markdown->convert($markdown, new MarkdownOptions(flavor: $flavor, indentedCode: false));

        expect($html)
            ->not->toContain('<pre><code>')
            ->and(substr_count($html, '</div>'))->toBe(2)
            ->and($this->markdown->parse($markdown, $flavor))->toContain('<pre><code>');
    })->with(['original', 'pre-encoded', 'gfm', 'gfm-comment', 'extra']);

    it('renders fenced code when indented code is disabled', function (string $flavor): void {
        $html = $this->markdown->convert("Text\n\n```\ncode line\n```", new MarkdownOptions(flavor: $flavor, indentedCode: false));

        expect($html)->toContain('<pre><code>code line');
    })->with(['original', 'pre-encoded', 'gfm', 'gfm-comment', 'extra']);

    it('supports extending flavors with lazy callables', function (): void {
        $calls = 0;

        $flavor = new GfmFlavor("<br>\n");

        $this->markdown->extend('custom', function (MarkdownOptions $options) use (&$calls, $flavor): MarkdownConverter {
            $calls++;

            return $flavor($options);
        });

        expect($this->markdown->parse("one\ntwo", 'custom'))
            ->toBe("<p>one<br>\ntwo</p>\n")
            ->and($this->markdown->parse('**bold**', 'custom'))
            ->toBe("<p><strong>bold</strong></p>\n")
            ->and($this->markdown->flavors())->toContain('custom')
            ->and($calls)->toBe(1);
    });

    it('throws for unknown flavors', function (): void {
        $this->markdown->parse('text', 'missing');
    })->throws(InvalidArgumentException::class, 'Unknown Markdown flavor [missing].');
});
