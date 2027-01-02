<?php

declare(strict_types=1);

use CraftCms\Cms\View\InputNamespace;
use Twig\Markup;

beforeEach(function (): void {
    $this->inputNamespace = app(InputNamespace::class);
});

describe('get and set', function (): void {
    it('defaults to null', function (): void {
        expect($this->inputNamespace->get())->toBeNull();
    });

    it('can set and get a namespace', function (): void {
        $this->inputNamespace->set('foo');

        expect($this->inputNamespace->get())->toBe('foo');
    });

    it('can set namespace to null', function (): void {
        $this->inputNamespace->set('foo');
        $this->inputNamespace->set(null);

        expect($this->inputNamespace->get())->toBeNull();
    });

    it('returns self from set for chaining', function (): void {
        $result = $this->inputNamespace->set('foo');

        expect($result)->toBe($this->inputNamespace);
    });
});

describe('with', function (): void {
    it('temporarily sets the namespace during callback', function (): void {
        $this->inputNamespace->set('original');

        $this->inputNamespace->with('temporary', function (): void {
            expect($this->inputNamespace->get())->toBe('temporary');
        });

        expect($this->inputNamespace->get())->toBe('original');
    });

    it('returns the callback result', function (): void {
        $result = $this->inputNamespace->with('foo', fn () => 'bar');

        expect($result)->toBe('bar');
    });

    it('restores the original namespace even when callback throws', function (): void {
        $this->inputNamespace->set('original');

        try {
            $this->inputNamespace->with('temporary', function (): never {
                throw new RuntimeException('test');
            });
        } catch (RuntimeException) {
        }

        expect($this->inputNamespace->get())->toBe('original');
    });

    it('can set a null namespace temporarily', function (): void {
        $this->inputNamespace->set('original');

        $this->inputNamespace->with(null, function (): void {
            expect($this->inputNamespace->get())->toBeNull();
        });

        expect($this->inputNamespace->get())->toBe('original');
    });

    it('passes the service instance to the callback', function (): void {
        $this->inputNamespace->with('foo', function ($instance): void {
            expect($instance)->toBe($this->inputNamespace);
        });
    });
});

describe('namespaceInputName', function (): void {
    it('returns the input name unchanged when no namespace is set or given', function (): void {
        expect($this->inputNamespace->namespaceInputName('title'))->toBe('title');
    });

    it('returns empty string unchanged', function (): void {
        $this->inputNamespace->set('foo');

        expect($this->inputNamespace->namespaceInputName(''))->toBe('');
    });

    it('uses the explicit namespace over the active one', function (): void {
        $this->inputNamespace->set('active');

        expect($this->inputNamespace->namespaceInputName('title', 'explicit'))->toBe('explicit[title]');
    });

    it('falls back to the active namespace', function (): void {
        $this->inputNamespace->set('foo');

        expect($this->inputNamespace->namespaceInputName('title'))->toBe('foo[title]');
    });

    it('namespaces bracketed names', function (string $expected, string $inputName, string $namespace): void {
        expect($this->inputNamespace->namespaceInputName($inputName, $namespace))->toBe($expected);
    })->with([
        'simple name' => ['foo[title]', 'title', 'foo'],
        'nested name' => ['foo[bar][baz]', 'bar[baz]', 'foo'],
        'deeply nested' => ['foo[a][b][c]', 'a[b][c]', 'foo'],
    ]);
});

describe('namespaceInputId', function (): void {
    it('normalizes the id when no namespace is set or given', function (): void {
        expect($this->inputNamespace->namespaceId('my-field'))->toBe('my-field');
    });

    it('returns empty string unchanged', function (): void {
        $this->inputNamespace->set('foo');

        expect($this->inputNamespace->namespaceId(''))->toBe('');
    });

    it('uses the explicit namespace over the active one', function (): void {
        $this->inputNamespace->set('active');

        expect($this->inputNamespace->namespaceId('title', 'explicit'))->toBe('explicit-title');
    });

    it('falls back to the active namespace', function (): void {
        $this->inputNamespace->set('foo');

        expect($this->inputNamespace->namespaceId('title'))->toBe('foo-title');
    });

    it('normalizes special characters in the id', function (): void {
        expect($this->inputNamespace->namespaceId('foo[bar]', 'ns'))->toBe('ns-foo-bar');
    });
});

describe('namespaceInputs with string html', function (): void {
    it('returns empty string unchanged', function (): void {
        $this->inputNamespace->set('foo');

        expect($this->inputNamespace->namespaceInputs(''))->toBe('');
    });

    it('returns html unchanged when no namespace is set or given', function (): void {
        $html = '<input type="text" name="title" id="title">';

        expect($this->inputNamespace->namespaceInputs($html))->toBe($html);
    });

    it('accepts markup html', function (): void {
        $html = new Markup('<input type="text" name="title" id="title">', 'UTF-8');

        $result = $this->inputNamespace->namespaceInputs($html, 'foo');

        expect($result)
            ->toContain('name="foo[title]"')
            ->toContain('id="foo-title"');
    });

    it('namespaces html with an explicit namespace', function (): void {
        $html = '<input type="text" name="title" id="title">';

        $result = $this->inputNamespace->namespaceInputs($html, 'foo');

        expect($result)
            ->toContain('name="foo[title]"')
            ->toContain('id="foo-title"');
    });

    it('falls back to the active namespace', function (): void {
        $this->inputNamespace->set('foo');
        $html = '<input type="text" name="title" id="title">';

        $result = $this->inputNamespace->namespaceInputs($html);

        expect($result)
            ->toContain('name="foo[title]"')
            ->toContain('id="foo-title"');
    });

    it('only namespaces name attributes when otherAttributes is false', function (): void {
        $html = '<input type="text" name="title" id="title">';

        $result = $this->inputNamespace->namespaceInputs($html, 'foo', otherAttributes: false);

        expect($result)
            ->toContain('name="foo[title]"')
            ->toContain('id="title"');
    });

    it('namespaces class attributes when withClasses is true', function (): void {
        $html = '<div class="my-class"><input type="text" name="title"></div>';

        $result = $this->inputNamespace->namespaceInputs($html, 'foo', otherAttributes: true, withClasses: true);

        expect($result)
            ->toContain('name="foo[title]"')
            ->toContain('class="foo-my-class"');
    });

    it('namespaces for and label attributes', function (): void {
        $html = '<label for="title">Title</label><input type="text" name="title" id="title">';

        $result = $this->inputNamespace->namespaceInputs($html, 'foo');

        expect($result)
            ->toContain('for="foo-title"')
            ->toContain('name="foo[title]"')
            ->toContain('id="foo-title"');
    });

    it('does not call text that matches a global function name', function (string $text): void {
        expect($this->inputNamespace->namespaceInputs($text, 'foo'))->toBe($text)
            ->and($this->inputNamespace->namespaceInputs(fn () => $text, 'foo'))->toBe($text);
    })->with(['Blank', 'Time']);

    it('does not namespace excluded element name attributes', function (): void {
        $html = '<input type="text" name="title"><craft-icon name="check"><slot name="prefix">';

        $result = $this->inputNamespace->namespaceInputs($html, 'foo');

        expect($result)
            ->toContain('name="foo[title]"')
            ->toContain('<craft-icon name="check">')
            ->toContain('<slot name="prefix">');
    });
});

describe('namespaceInputs with callable', function (): void {
    it('returns callable result directly when no explicit namespace is given', function (): void {
        $this->inputNamespace->set('active');
        $html = '<input type="text" name="title" id="title">';

        $result = $this->inputNamespace->namespaceInputs(fn () => $html);

        expect($result)->toBe($html);
    });

    it('sets the composed namespace before executing the callable', function (): void {
        $capturedNamespace = null;

        $this->inputNamespace->namespaceInputs(function () use (&$capturedNamespace): string {
            $capturedNamespace = $this->inputNamespace->get();

            return '';
        }, 'widget');

        expect($capturedNamespace)->toBe('widget');
    });

    it('restores the original namespace after the callable', function (): void {
        $this->inputNamespace->set('original');

        $this->inputNamespace->namespaceInputs(fn () => '', 'widget');

        expect($this->inputNamespace->get())->toBe('original');
    });

    it('restores the original namespace when the callable throws', function (): void {
        $this->inputNamespace->set('original');

        try {
            $this->inputNamespace->namespaceInputs(function (): never {
                throw new RuntimeException('test');
            }, 'widget');
        } catch (RuntimeException) {
        }

        expect($this->inputNamespace->get())->toBe('original');
    });

    it('namespaces the callable output html', function (): void {
        $result = $this->inputNamespace->namespaceInputs(
            fn () => '<input type="text" name="title" id="title">',
            'foo',
        );

        expect($result)
            ->toContain('name="foo[title]"')
            ->toContain('id="foo-title"');
    });

    it('composes the explicit namespace with the active namespace for nested callables', function (): void {
        $this->inputNamespace->set('outer');
        $capturedNamespace = null;

        $this->inputNamespace->namespaceInputs(function () use (&$capturedNamespace): string {
            $capturedNamespace = $this->inputNamespace->get();

            return '';
        }, 'inner');

        expect($capturedNamespace)->toBe('outer[inner]');
    });
});
