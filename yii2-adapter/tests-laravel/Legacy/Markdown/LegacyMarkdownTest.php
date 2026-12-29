<?php

use craft\helpers\Cp;
use craft\helpers\Markdown as CraftMarkdownHelper;
use craft\markdown\GithubMarkdown;
use craft\markdown\Markdown;
use yii\helpers\Markdown as MarkdownHelper;

beforeEach(function(): void {
    app()->forgetScopedInstances();
});

it('renders markdown through the yii helper flavors', function(): void {
    expect(MarkdownHelper::process('**bold**'))->toBe("<p><strong>bold</strong></p>\n")
        ->and(MarkdownHelper::processParagraph('**bold**', 'gfm'))->toBe('<strong>bold</strong>');
});

it('renders every flavor through the craft helper', function(string $flavor): void {
    expect(CraftMarkdownHelper::process('**bold**', $flavor))->toBe("<p><strong>bold</strong></p>\n")
        ->and(CraftMarkdownHelper::processParagraph('**bold**', $flavor))->toBe('<strong>bold</strong>');
})->with(['original', 'pre-encoded', 'gfm', 'gfm-comment', 'extra']);

it('preserves gfm-comment line break behavior', function(): void {
    expect(MarkdownHelper::process("line one\nline two", 'gfm-comment'))
        ->toBe("<p>line one<br>\nline two</p>\n");
});

it('forwards cp markdown parsing to the source-side implementation', function(): void {
    expect(Cp::parseMarkdown('**bold**'))->toBe("<p><strong>bold</strong></p>\n");
});

it('uses commonmark unsafe link handling by default in legacy parser classes', function(): void {
    $parser = new Markdown();

    expect($parser->parse('[test](javascript:alert(1))'))
        ->toBe("<p><a>test</a></p>\n");
});

it('allows unsafe links when the legacy toggle is enabled', function(): void {
    $parser = new Markdown();
    $parser->parseJavaScriptLinks = true;

    expect($parser->parse('[test](javascript:alert(1))'))
        ->toBe("<p><a href=\"javascript:alert(1)\">test</a></p>\n");
});

it('honors the github parser newline toggle', function(): void {
    $parser = new GithubMarkdown();
    $parser->enableNewlines = true;

    expect($parser->parse("line one\nline two"))
        ->toBe("<p>line one<br>\nline two</p>\n");
});
