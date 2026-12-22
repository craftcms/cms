<?php

declare(strict_types=1);

use CraftCms\Cms\Blade\BladeRenderer;
use CraftCms\Cms\View\PageLifecycle;
use CraftCms\Cms\View\TemplateManager;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;

beforeEach(function () {
    $this->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null): HtmlString
        {
            return new HtmlString(implode('', array_map(
                fn (string $entrypoint): string => "<script type=\"module\" src=\"/build/$entrypoint\"></script>",
                (array) $entrypoints,
            )));
        }

        public function manifestHash($buildDirectory = null): ?string
        {
            return null;
        }
    });

    TemplateMode::set(TemplateMode::Site);
    app()->forgetScopedInstances();
});

test('site templates opt in to web components, which load in the page head', function (string $renderer, string $template) {
    app()->setLocale('de');

    $output = app(PageLifecycle::class)->wrap(fn (): string => $renderer === 'twig'
        ? app(TemplateManager::class)->renderTwigString($template)
        : app(BladeRenderer::class)->renderString($template));

    expect($output)->toBe(<<<'HTML'
<head><script type="application/json" id="craft-web-components-translations">{"app":{"Loading":"Wird geladen","Opens in a new window":"Öffnet ein neues Fenster"}}</script>
<script type="module" src="/build/resources/css/site.css"></script><script type="module" src="/build/resources/js/site.ts"></script></head><body></body>
HTML);
})->with([
    'Twig' => ['twig', '<head>{{ head() }}</head>{% do registerWebComponents() %}<body></body>'],
    'Blade' => ['blade', '<head>@craftHead</head>@craftRegisterWebComponents<body></body>'],
]);

test('control panel templates already load the web components', function () {
    expect(app(PageLifecycle::class)->wrap(fn (): string => app(TemplateManager::class)->renderTwigString('<head>{{ head() }}</head>{% do registerWebComponents() %}', templateMode: TemplateMode::Cp)))
        ->toBe('<head></head>');
});
