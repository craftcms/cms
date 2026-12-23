<?php

declare(strict_types=1);

use CraftCms\Cms\Blade\BladeRenderer;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\View\PageLifecycle;
use CraftCms\Cms\View\TemplateManager;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\WebComponents;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;
use Symfony\Component\Finder\Finder;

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

function webComponentsConfig(string $output): array
{
    preg_match('/<script type="application\/json" id="craft-web-components">(.*?)<\/script>/', $output, $matches);

    return Json::decode($matches[1]);
}

function renderSitePage(string $renderer, string $template): string
{
    return app(PageLifecycle::class)->wrap(fn (): string => $renderer === 'twig'
        ? app(TemplateManager::class)->renderTwigString($template)
        : app(BladeRenderer::class)->renderString($template));
}

test('site templates opt in to web components, which load in the page head', function (string $renderer, string $template, ?array $components) {
    app()->setLocale('de');

    $output = renderSitePage($renderer, $template);
    $config = webComponentsConfig($output);

    expect($output)
        ->toEndWith('<script type="module" src="/build/resources/css/site.css"></script><script type="module" src="/build/resources/js/site.ts"></script></head><body></body>')
        ->and($config['components'])->toBe($components)
        ->and($config['iconBaseUrl'])->toEndWith('/vendor/craft/icons')
        ->and($config['translations']['app'])
        ->toMatchArray(['Loading' => 'Wird geladen', 'Opens in a new window' => 'Öffnet ein neues Fenster'])
        ->not->toHaveKey('Save');
})->with([
    'Twig' => ['twig', '<head>{{ head() }}</head>{% do registerWebComponents() %}<body></body>', null],
    'Twig, with a list' => ['twig', '<head>{{ head() }}</head>{% do registerWebComponents(["craft-button", "craft-card"]) %}<body></body>', ['craft-button', 'craft-card']],
    'Blade' => ['blade', '<head>@craftHead</head>@craftRegisterWebComponents<body></body>', null],
    'Blade, with a list' => ['blade', "<head>@craftHead</head>@craftRegisterWebComponents(['craft-button', 'craft-card'])<body></body>", ['craft-button', 'craft-card']],
]);

test('calls on the same page add up', function (string $calls, ?array $components) {
    expect(webComponentsConfig(renderSitePage('twig', "<head>{{ head() }}</head>$calls"))['components'])->toBe($components);
})->with([
    'lists are merged' => ['{% do registerWebComponents("craft-button") %}{% do registerWebComponents(["craft-card", "craft-button"]) %}', ['craft-button', 'craft-card']],
    'no list wins when it comes first' => ['{% do registerWebComponents() %}{% do registerWebComponents("craft-button") %}', null],
    'no list wins when it comes last' => ['{% do registerWebComponents("craft-button") %}{% do registerWebComponents() %}', null],
]);

test('web components are added to finished HTML that has no head for them', function (string $page, bool $added) {
    TemplateMode::set(TemplateMode::Site);
    $webComponents = app(WebComponents::class);

    expect($webComponents->ensureLoaded($page))->toBe($page);

    $webComponents->register('craft-button');
    $output = $webComponents->ensureLoaded($page);

    if (! $added) {
        expect($output)->toBe($page);

        return;
    }

    expect($output)->toStartWith($page)
        ->and(webComponentsConfig($output)['components'])->toBe(['craft-button'])
        ->and($webComponents->ensureLoaded($output))->toBe($output);
})->with([
    'an HTML fragment' => ["\n<craft-button>Log in</craft-button>", true],
    'JSON' => ['{"button": "<craft-button>Log in</craft-button>"}', false],
    'XML' => ['<?xml version="1.0"?><button/>', false],
]);

test('every string the web components translate is sent to site pages', function () {
    $src = dirname(__DIR__, 3).'/packages/craftcms-ui/src';
    $files = Finder::create()->files()->in(array_map(fn (string $dir): string => "$src/$dir", ['actions', 'components', 'controllers', 'mixins', 'utilities']))
        ->name('*.ts')
        ->notName(['*.test.ts', '*.stories.ts'])
        ->exclude(['element-selector-modal', 'missing-component', 'permission-tree']);

    $messages = [];

    foreach ($files as $file) {
        $code = preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', $file->getContents());
        preg_match_all('/(?<![\w.$])t\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', (string) $code, $matches);
        array_push($messages, ...array_map(stripslashes(...), $matches[1]));
    }

    expect(count($messages))->toBeGreaterThan(50)
        ->and(array_values(array_diff($messages, WebComponents::MESSAGES)))->toBe([]);
});

test('control panel templates already load the web components', function () {
    expect(app(PageLifecycle::class)->wrap(fn (): string => app(TemplateManager::class)->renderTwigString('<head>{{ head() }}</head>{% do registerWebComponents() %}', templateMode: TemplateMode::Cp)))
        ->toBe('<head></head>');
});
