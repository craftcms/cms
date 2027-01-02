<?php

declare(strict_types=1);

use CraftCms\Cms\View\TemplateHooks;

beforeEach(function () {
    $this->hooks = app(TemplateHooks::class);
});

describe('hook registration', function () {
    it('registers and invokes a hook handler', function () {
        $this->hooks->register('test', fn (array &$context): string => 'hello');

        $ctx = [];
        expect($this->hooks->invoke('test', $ctx))->toBe('hello');
    });

    it('concatenates output from multiple handlers', function () {
        $this->hooks->register('test', fn (): string => 'a');
        $this->hooks->register('test', fn (): string => 'b');

        $ctx = [];
        expect($this->hooks->invoke('test', $ctx))->toBe('ab');
    });

    it('prepends handlers when append is false', function () {
        $this->hooks->register('test', fn (): string => 'second');
        $this->hooks->register('test', fn (): string => 'first', append: false);

        $ctx = [];
        expect($this->hooks->invoke('test', $ctx))->toBe('firstsecond');
    });
});

describe('hook invocation', function () {
    it('returns empty string for unregistered hooks', function () {
        $ctx = [];
        expect($this->hooks->invoke('nonexistent', $ctx))->toBe('');
    });

    it('short-circuits when handler sets handled to true', function () {
        $this->hooks->register('test', function (array &$context, bool &$handled) {
            $handled = true;

            return 'only-this';
        });
        $this->hooks->register('test', fn (): string => 'never-reached');

        $ctx = [];
        expect($this->hooks->invoke('test', $ctx))->toBe('only-this');
    });

    it('passes context by reference to handlers', function () {
        $this->hooks->register('test', function (array &$context) {
            $context['injected'] = true;

            return '';
        });

        $ctx = [];
        $this->hooks->invoke('test', $ctx);
        expect($ctx['injected'])->toBeTrue();
    });

    it('allows handlers to read context set by previous handlers', function () {
        $this->hooks->register('test', function (array &$context) {
            $context['value'] = 'from-first';

            return '';
        });
        $this->hooks->register('test', fn (array &$context) => $context['value'] ?? 'missing');

        $ctx = [];
        expect($this->hooks->invoke('test', $ctx))->toBe('from-first');
    });
});
