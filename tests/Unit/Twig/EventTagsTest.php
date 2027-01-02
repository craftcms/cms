<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\View\TemplateManager;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\File;

/**
 * Tests the `head()`, `beginBody()`, and `endBody()` event tags across includes, layouts, embeds, and macros.
 *
 * Each case registers CSS, JS, a JS file, and `beginBody` HTML from each of its templates, and checks that each
 * one is output exactly once, in its part of the page.
 *
 * @see https://github.com/craftcms/cms/issues/11533
 */
function eventTagsReg(string $level): string
{
    return "{% css %}.r-{$level}{}{% endcss %}"
        ."{% js %}window.r_{$level}=1;{% endjs %}"
        ."{% js 'https://example.com/test-file-{$level}.js' %}"
        ."{% html at beginBody %}<i class=\"r-{$level}\"></i>{% endhtml %}\n";
}

function eventTagsPage(string $head = '', string $begin = '', string $main = '', string $end = ''): string
{
    return <<<TWIG
<!DOCTYPE html>
<html>
<head>
<title>Test</title>
{$head}
</head>
<body class="test">
{$begin}
<main>
{$main}
</main>
{$end}
</body>
</html>
TWIG;
}

/**
 * Returns a layout with `head`, `begin`, and `end` blocks where each event tag would go.
 */
function eventTagsLayout(string $main): string
{
    return eventTagsPage('{% block head %}{% endblock %}', '{% block begin %}{% endblock %}', $main, '{% block end %}{% endblock %}');
}

beforeEach(function (): void {
    $this->templatesPath = Aliases::getAll()['@templates'] ?? null;
    $this->tempDir = sys_get_temp_dir().'/craft-event-tags-test-'.uniqid();
    File::ensureDirectoryExists($this->tempDir);
    Aliases::set('@templates', $this->tempDir);
    TemplateMode::set(TemplateMode::Site);
    app()->forgetScopedInstances();
});

afterEach(function (): void {
    File::deleteDirectory($this->tempDir);

    $this->templatesPath === null
        ? Aliases::remove('@templates')
        : Aliases::set('@templates', $this->templatesPath);
});

it('outputs registered HTML once, in its part of the page', function (array $templates, array $levels, array $mainNeedles = [], array $order = []): void {
    foreach ($templates as $name => $content) {
        File::put($this->tempDir.'/'.$name.(str_contains($name, '.') ? '' : '.twig'), $content);
    }

    $html = app(TemplateManager::class)->renderPageTemplate('page');

    foreach (['<head>', '</head>', '<body', '</body>', '<main>', '</main>'] as $needle) {
        expect(substr_count($html, $needle))->toBe(1, "`{$needle}` should be output once:\n{$html}");
    }

    expect($html)->not->toContain('CRAFT-BLOCK');

    $regions = [
        'head' => [strpos($html, '<head>'), strpos($html, '</head>')],
        'beginBody' => [strpos($html, '>', strpos($html, '<body')), strpos($html, '<main>')],
        'main' => [strpos($html, '<main>'), strpos($html, '</main>')],
        'endBody' => [strpos($html, '</main>'), strpos($html, '</body>')],
    ];

    $expected = [];

    foreach ($levels as $level) {
        $expected[] = [".r-{$level}{}", 'head'];
        $expected[] = ["<i class=\"r-{$level}\"></i>", 'beginBody'];
        $expected[] = ["window.r_{$level}=1;", 'endBody'];
        $expected[] = ["/test-file-{$level}.js", 'endBody'];
    }

    foreach ($mainNeedles as $needle) {
        $expected[] = [$needle, 'main'];
    }

    foreach ($expected as [$needle, $region]) {
        expect(substr_count($html, $needle))->toBe(1, "`{$needle}` should be output once:\n{$html}");
        $pos = strpos($html, (string) $needle);
        [$start, $end] = $regions[$region];
        expect($pos > $start && $pos < $end)->toBeTrue("`{$needle}` should be output in the {$region} region:\n{$html}");
    }

    // The HTML goes where the first event tag was output
    foreach ($order as [$before, $after]) {
        expect(strpos($html, (string) $before))->toBeLessThan(strpos($html, (string) $after), "`{$before}` should be output before `{$after}`:\n{$html}");
    }
})->with(fn () => [
    'tags added automatically' => [
        ['page' => eventTagsPage(main: eventTagsReg('page'))],
        ['page'],
    ],
    'explicit tags in the page' => [
        ['page' => eventTagsPage(eventTagsReg('page').'{{ head() }}', '{{ beginBody() }}', '', '{{ endBody() }}')],
        ['page'],
    ],
    'endBody() in an include' => [
        [
            'page' => eventTagsPage(main: eventTagsReg('page'), end: "{% include '_end' %}"),
            '_end' => eventTagsReg('inc')."<footer></footer>\n{{ endBody() }}\n",
        ],
        ['page', 'inc'],
    ],
    'head() in an include' => [
        [
            'page' => eventTagsPage(head: "{% include '_head' %}\n<meta name=\"after-include\">", main: eventTagsReg('page')),
            '_head' => eventTagsReg('inc')."<meta charset=\"utf-8\">\n{{ head() }}\n",
        ],
        ['page', 'inc'],
        [],
        [['.r-page{}', '<meta name="after-include">']],
    ],
    'beginBody() in an include' => [
        [
            'page' => eventTagsPage(begin: "{% include '_begin' %}", main: eventTagsReg('page')),
            '_begin' => "{{ beginBody() }}\n<nav></nav>\n".eventTagsReg('inc'),
        ],
        ['page', 'inc'],
        [],
        [['<i class="r-page"></i>', '<nav>']],
    ],
    'all tags in includes' => [
        [
            'page' => eventTagsPage("{% include '_head' %}", "{% include '_begin' %}", eventTagsReg('page'), "{% include '_end' %}"),
            '_head' => "{{ head() }}\n",
            '_begin' => "{{ beginBody() }}\n",
            '_end' => eventTagsReg('inc')."{{ endBody() }}\n",
        ],
        ['page', 'inc'],
    ],
    'registered after endBody() in an include' => [
        [
            'page' => eventTagsPage(main: eventTagsReg('page'), end: "{% include '_end' %}\n".eventTagsReg('late')),
            '_end' => eventTagsReg('inc')."{{ endBody() }}\n",
        ],
        ['page', 'inc', 'late'],
    ],
    'endBody() in a nested include' => [
        [
            'page' => eventTagsPage(main: eventTagsReg('page'), end: "{% include '_outer' %}"),
            '_outer' => eventTagsReg('outer')."<footer>{% include '_inner' %}</footer>\n",
            '_inner' => eventTagsReg('inner')."{{ endBody() }}\n",
        ],
        ['page', 'outer', 'inner'],
        [],
        [['window.r_page=1;', '</footer>']],
    ],
    'endBody() in an include whose output is discarded' => [
        [
            'page' => eventTagsPage(main: eventTagsReg('page'), end: "{% do include('_end') %}"),
            '_end' => eventTagsReg('inc')."{{ endBody() }}\n",
        ],
        ['page', 'inc'],
    ],
    'layout with tags added automatically' => [
        [
            '_layout' => eventTagsPage(main: eventTagsReg('layout').'{% block main %}{% endblock %}'),
            'page' => "{% extends '_layout' %}\n{% block main %}".eventTagsReg('page').'<p>Page</p>{% endblock %}',
        ],
        ['layout', 'page'],
    ],
    'tags in a child template’s blocks' => [
        [
            '_layout' => eventTagsLayout(eventTagsReg('layout').'{% block main %}{% endblock %}'),
            'page' => "{% extends '_layout' %}\n"
                ."{% block head %}{{ head() }}{% endblock %}\n"
                ."{% block begin %}{{ beginBody() }}{% endblock %}\n"
                .'{% block main %}'.eventTagsReg('page')."{% endblock %}\n"
                .'{% block end %}{{ endBody() }}{% endblock %}',
        ],
        ['layout', 'page'],
    ],
    'endBody() in an include from a child template’s block' => [
        [
            '_layout' => eventTagsLayout('{% block main %}{% endblock %}'),
            'page' => "{% extends '_layout' %}\n"
                .'{% block main %}'.eventTagsReg('page')."{% endblock %}\n"
                ."{% block end %}{% include '_end' %}{% endblock %}",
            '_end' => eventTagsReg('inc')."{{ endBody() }}\n",
        ],
        ['page', 'inc'],
    ],
    'tags across multi-level layouts' => [
        [
            '_layout' => eventTagsLayout(eventTagsReg('layout').'{% block main %}{% endblock %}'),
            '_mid' => "{% extends '_layout' %}\n"
                .'{% block head %}'.eventTagsReg('mid')."{{ head() }}{% endblock %}\n"
                .'{% block main %}<article>{% block content %}{% endblock %}</article>{% endblock %}',
            'page' => "{% extends '_mid' %}\n"
                .'{% block content %}'.eventTagsReg('page')."{% endblock %}\n"
                ."{% block end %}{% include '_end' %}{% endblock %}",
            '_end' => eventTagsReg('inc')."{{ endBody() }}\n",
        ],
        ['layout', 'mid', 'page', 'inc'],
    ],
    'explicit tags in both a multi-level layout and its child' => [
        [
            '_layout' => eventTagsPage(
                '{% block head %}{% endblock %}{{ head() }}',
                '{{ beginBody() }}',
                eventTagsReg('layout').'{% block main %}{% endblock %}',
                '{% block end %}{% endblock %}{{ endBody() }}',
            ),
            '_mid' => "{% extends '_layout' %}\n{% block main %}".eventTagsReg('mid').'{% block content %}{% endblock %}{% endblock %}',
            'page' => "{% extends '_mid' %}\n"
                ."{% block head %}{{ head() }}{% endblock %}\n"
                .'{% block content %}'.eventTagsReg('page')."{% endblock %}\n"
                .'{% block end %}{{ endBody() }}{% endblock %}',
        ],
        ['layout', 'mid', 'page'],
    ],
    'beginBody() in a child template’s block after the <body> tag' => [
        [
            '_layout' => eventTagsLayout('{% block main %}{% endblock %}'),
            'page' => "{% extends '_layout' %}\n"
                ."{% block begin %}<div class=\"wrap\">{{ beginBody() }}</div>{% endblock %}\n"
                .'{% block main %}'.eventTagsReg('page').'{% endblock %}',
        ],
        ['page'],
    ],
    'endBody() in an embed' => [
        [
            'page' => eventTagsPage(
                main: eventTagsReg('page'),
                end: "{% embed '_card' %}{% block extra %}{{ endBody() }}{% endblock %}{% endembed %}",
            ),
            '_card' => '<section>'.eventTagsReg('embed').'{% block extra %}{% endblock %}</section>',
        ],
        ['page', 'embed'],
    ],
    'endBody() in a macro' => [
        [
            'page' => "{% import '_macros' as m %}\n".eventTagsPage(main: eventTagsReg('page'), end: '{{ m.footer() }}'),
            '_macros' => '{% macro footer() %}'.eventTagsReg('macro').'<footer></footer>{{ endBody() }}{% endmacro %}',
        ],
        ['page', 'macro'],
    ],
    'svg(include()) alongside endBody() in an include' => [
        [
            'page' => eventTagsPage(main: eventTagsReg('page')."{{ svg(include('_icon.svg')) }}", end: "{% include '_end' %}"),
            '_icon.svg' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>',
            '_end' => eventTagsReg('inc')."{{ endBody() }}\n",
        ],
        ['page', 'inc'],
        ['<svg', '<rect'],
    ],
    'endBody() in both an include and the page' => [
        [
            'page' => eventTagsPage(main: eventTagsReg('page'), end: "{% include '_end' %}\n{{ endBody() }}"),
            '_end' => eventTagsReg('inc')."{{ endBody() }}\n",
        ],
        ['page', 'inc'],
    ],
    'head() in both an include and the page' => [
        [
            'page' => eventTagsPage(head: "{% include '_head' %}\n{{ head() }}", main: eventTagsReg('page')),
            '_head' => eventTagsReg('inc')."{{ head() }}\n",
        ],
        ['page', 'inc'],
    ],
]);
