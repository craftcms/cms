<?php

declare(strict_types=1);

use CraftCms\Cms\Twig\Extensions\TextTwigExtension;
use CraftCms\Cms\Twig\Twig;
use CraftCms\Cms\View\PageLifecycle;

beforeEach(function (): void {
    $this->pageLifecycle = app(PageLifecycle::class);
    $this->env = app(Twig::class)->create();
});

function textFilterNames(array $filters): array
{
    return array_map(fn ($filter) => $filter->getName(), $filters);
}

function textFunctionNames(array $functions): array
{
    return array_map(fn ($function) => $function->getName(), $functions);
}

describe('TextTwigExtension', function (): void {
    it('registers expected filters and functions', function (): void {
        $extension = new TextTwigExtension($this->pageLifecycle, $this->env);

        expect(textFilterNames($extension->getFilters()))->toContain(
            'truncate',
            'camel',
            'pascal',
            'snake',
            'replace',
            'hash',
            'capitalize',
            'lower',
            'title',
            'upper',
        );
        expect(textFilterNames($extension->getFilters()))->not->toContain('ucfirst', 'ucwords');
        expect(textFunctionNames($extension->getFunctions()))->toContain('randomString', 'uuid', 'uuid7');
    });

    it('supports text transforms', function (): void {
        $extension = new TextTwigExtension($this->pageLifecycle, $this->env);

        expect($extension->camelFilter('foo bar'))->toBe('fooBar');
        expect($extension->pascalFilter('foo bar'))->toBe('FooBar');
        expect($extension->snakeFilter('foo bar'))->toBe('foo_bar');
        expect($extension->truncateFilter('Hello world', 8))->toStartWith('Hello');
    });

    it('removes punctuation in case transforms', function (): void {
        $extension = new TextTwigExtension($this->pageLifecycle, $this->env);

        expect($extension->camelFilter('Hello, world!'))->toBe('helloWorld');
        expect($extension->pascalFilter('Hello, world!'))->toBe('HelloWorld');
        expect($extension->snakeFilter('Hello, world!'))->toBe('hello_world');
        expect($extension->kebabFilter('foo bar?'))->toBe('foo-bar');
        expect($extension->snakeFilter('https://example.com/hello-world-dash'))->toBe('https_example_com_hello_world_dash');
        expect($extension->camelFilter('https://example.com/hello-world-dash'))->toBe('httpsExampleComHelloWorldDash');
        expect($extension->camelFilter('ßeta test'))->toBe('ßetaTest');
        expect($extension->camelFilter('!?'))->toBe('');
        expect($extension->snakeFilter('fooBar'))->toBe('foo_bar');
        expect($extension->kebabFilter('fooBar', lower: false))->toBe('foo-Bar');
    });

    it('supports language-aware case transforms', function (): void {
        $extension = new TextTwigExtension($this->pageLifecycle, $this->env);

        // Dutch title-cases the "ij" digraph as a single letter, capitalizing both characters
        expect($extension->titleFilter('ijsselmeer'))->toBe('Ijsselmeer');
        expect($extension->titleFilter('ijsselmeer', 'nl'))->toBe('IJsselmeer');

        // Turkish uppercases a dotted "i" to a dotted "İ", not "I"
        expect($extension->capitalizeFilter('UTF-8', 'istanbul'))->toBe('Istanbul');
        expect($extension->capitalizeFilter('UTF-8', 'istanbul', 'tr'))->toBe('İstanbul');
        expect($extension->upperFilter('istanbul'))->toBe('ISTANBUL');
        expect($extension->upperFilter('istanbul', 'tr'))->toBe('İSTANBUL');

        // Turkish lowercases a dotless "I" to a dotless "ı", not "i"
        expect($extension->lowerFilter('Istanbul'))->toBe('istanbul');
        expect($extension->lowerFilter('Istanbul', 'tr'))->toBe('ıstanbul');
    });

    it('supports replace and hash helpers', function (): void {
        $extension = new TextTwigExtension($this->pageLifecycle, $this->env);

        expect($extension->replaceFilter('a-b-c', '-', '_'))->toBe('a_b_c');
        expect($extension->replaceFilter('a1b2', '/\d/', '#', true))->toBe('a#b#');
        expect($extension->hashFilter('abc', 'sha256'))->toBe(hash('sha256', 'abc'));
    });

    it('replaces text in markup and numbers', function (): void {
        $template = $this->env->createTemplate(<<<'TWIG'
            {%- macro box() %}a <b>b</b>{% endmacro -%}
            {%- set text %}a <b>b</b>{% endset -%}
            {{ text|replace('<b>', '<i>')|raw }}|{{ text|replace({'<b>': '<i>'})|raw }}|{{ _self.box()|replace('/<\\/?b>/', '')|raw }}|{{ 5|replace('5', '6') }}|{{ 1.5|replace({'.': ','}) }}
            TWIG);

        expect($template->render())->toBe('a <i>b</b>|a <i>b</b>|a b|6|1,5');
    });

    it('generates lowercase random strings unless extendedChars is set', function (): void {
        expect($this->env->createTemplate('{{ randomString() }}')->render())->toMatch('/^[a-z]{36}$/')
            ->and($this->env->createTemplate('{{ randomString(40) }}')->render())->toMatch('/^[a-z]{40}$/')
            ->and($this->env->createTemplate('{{ randomString(200, extendedChars=true) }}')->render())->toMatch('/^[a-zA-Z0-9]{200}$/')->toMatch('/[A-Z0-9]/');
    });
});
