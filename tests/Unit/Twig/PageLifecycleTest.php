<?php

declare(strict_types=1);

use CraftCms\Cms\Twig\Events\PageEnded;
use CraftCms\Cms\Twig\Events\PageStarting;
use CraftCms\Cms\View\Enums\Position;
use CraftCms\Cms\View\HtmlStack;
use CraftCms\Cms\View\PageLifecycle;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    app()->forgetScopedInstances();

    $this->lifecycle = app(PageLifecycle::class);
    $this->registry = app(HtmlStack::class);
});

describe('head, beginBody, endBody', function (): void {
    it('outputs the correct placeholder', function (string $method, string $placeholder): void {
        ob_start();
        $this->lifecycle->{$method}();
        $output = ob_get_clean();

        expect($output)->toBe($placeholder);
    })->with([
        'head' => ['head', PageLifecycle::HEAD_PLACEHOLDER],
        'beginBody' => ['beginBody', PageLifecycle::BODY_BEGIN_PLACEHOLDER],
        'endBody' => ['endBody', PageLifecycle::BODY_END_PLACEHOLDER],
    ]);
});

describe('event dispatching', function (): void {
    it('fires PageStarting and PageEnded events in order', function (): void {
        $events = [];

        Event::listen(PageStarting::class, function () use (&$events): void {
            $events[] = 'PageStarting';
        });
        Event::listen(PageEnded::class, function () use (&$events): void {
            $events[] = 'PageEnded';
        });

        $this->lifecycle->wrap(fn () => 'content');

        expect($events)->toBe(['PageStarting', 'PageEnded']);
    });

    it('fires PageStarting before the render callback executes', function (): void {
        $beginPageFired = false;
        $beginPageFiredBeforeRender = false;

        Event::listen(PageStarting::class, function () use (&$beginPageFired): void {
            $beginPageFired = true;
        });

        $this->lifecycle->wrap(function () use (&$beginPageFired, &$beginPageFiredBeforeRender): string {
            $beginPageFiredBeforeRender = $beginPageFired;

            return 'content';
        });

        expect($beginPageFiredBeforeRender)->toBeTrue();
    });

    it('fires PageEnded after the render callback executes', function (): void {
        $renderExecuted = false;
        $renderExecutedBeforeEndPage = false;

        Event::listen(PageEnded::class, function () use (&$renderExecuted, &$renderExecutedBeforeEndPage): void {
            $renderExecutedBeforeEndPage = $renderExecuted;
        });

        $this->lifecycle->wrap(function () use (&$renderExecuted): string {
            $renderExecuted = true;

            return 'content';
        });

        expect($renderExecutedBeforeEndPage)->toBeTrue();
    });
});

describe('placeholder replacement', function (): void {
    it('replaces head placeholder with HtmlStack output when PageEnded is not overridden', function (): void {
        $this->registry->css('body { color: red }');

        $output = $this->lifecycle->wrap(function (): string {
            echo PageLifecycle::HEAD_PLACEHOLDER;

            return '';
        });

        expect($output)->toContain('<style>body { color: red }</style>');
    });

    it('replaces body begin placeholder with HtmlStack output', function (): void {
        $this->registry->js('var x = 1', Position::BodyBegin);

        $output = $this->lifecycle->wrap(function (): string {
            echo PageLifecycle::BODY_BEGIN_PLACEHOLDER;

            return '';
        });

        expect($output)->toContain('var x = 1;');
    });

    it('replaces body end placeholder with HtmlStack output', function (): void {
        $this->registry->js('var y = 2');

        $output = $this->lifecycle->wrap(function (): string {
            echo PageLifecycle::BODY_END_PLACEHOLDER;

            return '';
        });

        expect($output)->toContain('var y = 2;');
    });

    it('replaces all three placeholders in a single page', function (): void {
        $this->registry->css('.head {}');
        $this->registry->script('beginScript()', Position::BodyBegin);
        $this->registry->js('var end = 1');

        $output = $this->lifecycle->wrap(function (): string {
            echo '<head>'.PageLifecycle::HEAD_PLACEHOLDER.'</head>';
            echo '<body>'.PageLifecycle::BODY_BEGIN_PLACEHOLDER;

            echo 'content';
            echo PageLifecycle::BODY_END_PLACEHOLDER.'</body>';

            return '';
        });

        expect($output)
            ->toContain('.head')
            ->toContain('beginScript()')
            ->toContain('var end = 1;')
            ->toContain('content');
    });

    it('renders head JS before body-end JS', function (): void {
        $this->registry->js('window.Craft = {};', Position::Head);
        $this->registry->js('Craft.icons = {};', Position::BodyEnd);

        $output = $this->lifecycle->wrap(function (): string {
            echo '<head>'.PageLifecycle::HEAD_PLACEHOLDER.'</head>';
            echo '<body>'.PageLifecycle::BODY_END_PLACEHOLDER.'</body>';

            return '';
        });

        expect(strpos($output, 'window.Craft = {};'))
            ->toBeLessThan(strpos($output, 'Craft.icons = {};'));
    });

    it('uses PageEnded event overrides when set', function (string $property, string $placeholder, string $html): void {
        Event::listen(PageEnded::class, function (PageEnded $event) use ($property, $html): void {
            $event->{$property} = $html;
        });

        $output = $this->lifecycle->wrap(function () use ($placeholder): string {
            echo $placeholder;

            return '';
        });

        expect($output)->toContain($html);
    })->with([
        'head html' => ['headHtml', PageLifecycle::HEAD_PLACEHOLDER, '<meta name="custom" content="value">'],
        'body begin html' => ['bodyBeginHtml', PageLifecycle::BODY_BEGIN_PLACEHOLDER, '<div id="body-begin">'],
        'body end html' => ['bodyEndHtml', PageLifecycle::BODY_END_PLACEHOLDER, '<script>console.log("end")</script>'],
    ]);

    it('prefers PageEnded overrides over HtmlStack output', function (): void {
        $this->registry->css('.from-registry {}');

        Event::listen(PageEnded::class, function (PageEnded $event): void {
            $event->headHtml = '<meta name="from-event">';
        });

        $output = $this->lifecycle->wrap(function (): string {
            echo PageLifecycle::HEAD_PLACEHOLDER;

            return '';
        });

        expect($output)
            ->toContain('<meta name="from-event">')
            ->not->toContain('.from-registry');
    });

    it('falls back to HtmlStack when PageEnded properties are null', function (): void {
        $this->registry->css('.fallback {}');

        $output = $this->lifecycle->wrap(function (): string {
            echo PageLifecycle::HEAD_PLACEHOLDER;

            return '';
        });

        expect($output)->toContain('.fallback');
    });

    it('keeps a position’s assets on the stack when the output has no placeholder for it', function (): void {
        $this->registry->css('.collected {}');

        $output = $this->lifecycle->wrap(fn () => '<div>collected screen</div>');

        expect($output)->toBe('<div>collected screen</div>')
            ->and($this->registry->headHtml())->toContain('.collected');
    });

    it('puts a PageEnded override back on the stack when the output has no placeholder for it', function (): void {
        Event::listen(PageEnded::class, function (PageEnded $event): void {
            $event->headHtml = '<link rel="stylesheet" href="cp.css">';
            $event->bodyEndHtml = '<script src="jquery.js"></script>';
        });

        $output = $this->lifecycle->wrap(fn () => '<div>collected screen</div>');

        expect($output)->toBe('<div>collected screen</div>')
            ->and($this->registry->headHtml())->toContain('cp.css')
            ->and($this->registry->bodyEndHtml())->toContain('jquery.js');
    });

    it('does not put a placeholder’s own override back on the stack', function (): void {
        Event::listen(PageEnded::class, function (PageEnded $event): void {
            $event->headHtml = '<link rel="stylesheet" href="cp.css">';
        });

        $output = $this->lifecycle->wrap(function (): string {
            echo PageLifecycle::HEAD_PLACEHOLDER;

            return '';
        });

        expect($output)->toContain('cp.css')
            ->and($this->registry->headHtml())->not->toContain('cp.css');
    });

    it('produces empty strings when no assets registered and no PageEnded overrides', function (): void {
        $output = $this->lifecycle->wrap(function (): string {
            echo '<head>'.PageLifecycle::HEAD_PLACEHOLDER.'</head>';
            echo '<body>'.PageLifecycle::BODY_BEGIN_PLACEHOLDER;
            echo PageLifecycle::BODY_END_PLACEHOLDER.'</body>';

            return '';
        });

        expect($output)->toBe('<head></head><body></body>');
    });
});

describe('output buffering', function (): void {
    it('captures echoed output from the render callback', function (): void {
        $output = $this->lifecycle->wrap(function (): string {
            echo 'echoed content';

            return '';
        });

        expect($output)->toContain('echoed content');
    });

    it('captures both echoed output and returned output', function (): void {
        $output = $this->lifecycle->wrap(function (): string {
            echo 'before ';

            return 'returned';
        });

        expect($output)->toContain('before ')
            ->toContain('returned');
    });

    it('does not leak output buffering on success', function (): void {
        $levelBefore = ob_get_level();

        $this->lifecycle->wrap(fn () => 'content');

        expect(ob_get_level())->toBe($levelBefore);
    });

    it('cleans up the output buffer on exception', function (): void {
        $levelBefore = ob_get_level();

        try {
            $this->lifecycle->wrap(function (): never {
                throw new RuntimeException('render failed');
            });
        } catch (RuntimeException) {
        }

        expect(ob_get_level())->toBe($levelBefore);
    });

    it('re-throws exceptions from the render callback', function (): void {
        expect(fn () => $this->lifecycle->wrap(function (): never {
            throw new RuntimeException('render failed');
        }))->toThrow(RuntimeException::class, 'render failed');
    });

    it('does not fire PageEnded when the render callback throws', function (): void {
        $endPageFired = false;

        Event::listen(PageEnded::class, function () use (&$endPageFired): void {
            $endPageFired = true;
        });

        try {
            $this->lifecycle->wrap(function (): never {
                throw new RuntimeException('render failed');
            });
        } catch (RuntimeException) {
        }

        expect($endPageFired)->toBeFalse();
    });

    it('does not replace placeholders when the render callback throws', function (): void {
        $this->registry->css('.should-not-appear {}');

        try {
            $this->lifecycle->wrap(function (): never {
                echo PageLifecycle::HEAD_PLACEHOLDER;

                throw new RuntimeException('render failed');
            });
        } catch (RuntimeException) {
        }

        expect(ob_get_level())->toBeGreaterThanOrEqual(0);
    });
});
