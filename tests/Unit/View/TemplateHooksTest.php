<?php

declare(strict_types=1);

use CraftCms\Cms\View\TemplateHooks;

beforeEach(function (): void {
    $this->hooks = app(TemplateHooks::class);
});

describe('hook registration', function (): void {
    it('registers and invokes a hook handler', function (): void {
        $this->hooks->register('test', fn (array &$context) => 'hello');

        $ctx = [];
        expect($this->hooks->invoke('test', $ctx))->toBe('hello');
    });

    it('concatenates output from multiple handlers', function (): void {
        $this->hooks->register('test', fn () => 'a');
        $this->hooks->register('test', fn () => 'b');

        $ctx = [];
        expect($this->hooks->invoke('test', $ctx))->toBe('ab');
    });

    it('prepends handlers when append is false', function (): void {
        $this->hooks->register('test', fn () => 'second');
        $this->hooks->register('test', fn () => 'first', append: false);

        $ctx = [];
        expect($this->hooks->invoke('test', $ctx))->toBe('firstsecond');
    });
});

describe('hook invocation', function (): void {
    it('returns empty string for unregistered hooks', function (): void {
        $ctx = [];
        expect($this->hooks->invoke('nonexistent', $ctx))->toBe('');
    });

    it('short-circuits when handler sets handled to true', function (): void {
        $this->hooks->register('test', function (array &$context, bool &$handled): string {
            $handled = true;

            return 'only-this';
        });
        $this->hooks->register('test', fn () => 'never-reached');

        $ctx = [];
        expect($this->hooks->invoke('test', $ctx))->toBe('only-this');
    });

    it('passes context by reference to handlers', function (): void {
        $this->hooks->register('test', function (array &$context): string {
            $context['injected'] = true;

            return '';
        });

        $ctx = [];
        $this->hooks->invoke('test', $ctx);
        expect($ctx['injected'])->toBeTrue();
    });

    it('allows handlers to read context set by previous handlers', function (): void {
        $this->hooks->register('test', function (array &$context): string {
            $context['value'] = 'from-first';

            return '';
        });
        $this->hooks->register('test', fn (array &$context) => $context['value'] ?? 'missing');

        $ctx = [];
        expect($this->hooks->invoke('test', $ctx))->toBe('from-first');
    });
});
