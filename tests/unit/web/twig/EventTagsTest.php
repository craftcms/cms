<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\web\twig;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\helpers\FileHelper;
use craft\test\TestCase;
use craft\web\View;
use Throwable;
use Twig\TwigFunction;
use yii\web\AssetBundle;

/**
 * Tests the `head()`, `beginBody()`, and `endBody()` event tags across includes, layouts, embeds, and macros.
 *
 * Each case registers CSS, JS, `beginBody` HTML, and an asset bundle from each of its templates, and checks that
 * each one is output exactly once, in its part of the page.
 *
 * @see https://github.com/craftcms/cms/issues/11533
 * @see https://github.com/craftcms/cms/issues/11555
 */
class EventTagsTest extends TestCase
{
    private const LEVELS = ['layout', 'mid', 'page', 'inc', 'outer', 'inner', 'embed', 'macro', 'late'];

    private View $view;
    private View $originalView;
    private string $templatesPath;

    #[DataProvider('eventTagsDataProvider')]
    public function testEventTags(array $templates, array $levels, array $mainNeedles = [], array $order = []): void
    {
        $html = $this->renderPage($templates);

        foreach (['<head>', '</head>', '<body', '</body>', '<main>', '</main>', '<!--begin-body-event-->', '<!--end-body-event-->'] as $needle) {
            self::assertSame(1, substr_count($html, $needle), "`$needle` should be output once:\n$html");
        }
        self::assertStringNotContainsString('CRAFT-BLOCK', $html);

        $regions = [
            'head' => [strpos($html, '<head>'), strpos($html, '</head>')],
            'beginBody' => [strpos($html, '>', strpos($html, '<body')), strpos($html, '<main>')],
            'main' => [strpos($html, '<main>'), strpos($html, '</main>')],
            'endBody' => [strpos($html, '</main>'), strpos($html, '</body>')],
        ];

        $expected = [
            ['<!--begin-body-event-->', 'beginBody'],
            ['<!--end-body-event-->', 'endBody'],
        ];
        foreach ($levels as $level) {
            $expected[] = [".r-$level{}", 'head'];
            $expected[] = ["<i class=\"r-$level\"></i>", 'beginBody'];
            $expected[] = ["window.r_$level=1;", 'endBody'];
            $expected[] = ["/test-bundle-$level.js", 'endBody'];
        }
        foreach ($mainNeedles as $needle) {
            $expected[] = [$needle, 'main'];
        }

        foreach ($expected as [$needle, $region]) {
            self::assertSame(1, substr_count($html, $needle), "`$needle` should be output once:\n$html");
            $pos = strpos($html, (string) $needle);
            [$start, $end] = $regions[$region];
            self::assertTrue($pos > $start && $pos < $end, "`$needle` should be output in the $region region:\n$html");
        }

        // The HTML goes where the first event tag was output
        foreach ($order as [$before, $after]) {
            self::assertLessThan(strpos($html, (string) $after), strpos($html, (string) $before), "`$before` should be output before `$after`:\n$html");
        }
    }

    public function testDiscardedInclude(): void
    {
        // The layout’s event tags still output the HTML, including the events’, when the include’s output is thrown away
        $html = $this->renderPage([
            'page' => self::page(
                head: "{% do include('_begin') %}",
                main: self::reg('page'),
                end: "{% do include('_end') %}",
            ),
            '_begin' => '{{ beginBody() }}',
            '_end' => self::reg('inc') . "{{ endBody() }}\n",
        ]);

        $this->assertOutputOnce($html, [
            '<!--begin-body-event-->',
            '<!--end-body-event-->',
            'window.r_page=1;',
            'window.r_inc=1;',
            '/test-bundle-inc.js',
            '.r-inc{}',
        ]);
        self::assertGreaterThan(strpos($html, '<body'), strpos($html, '<!--begin-body-event-->'));
        self::assertLessThan(strpos($html, '<main>'), strpos($html, '<!--begin-body-event-->'));
        self::assertGreaterThan(strpos($html, '</main>'), strpos($html, '<!--end-body-event-->'));
    }

    public function testWarmTemplateCache(): void
    {
        // A cached endBody() placeholder is replayed without calling endBody()
        $templates = [
            'page' => self::page(main: self::reg('page'), end: "{% cache globally using key 'event-tags-test' %}{% include '_end' %}{% endcache %}"),
            '_end' => self::reg('inc') . "{{ endBody() }}\n",
        ];

        $this->renderPage($templates);
        $html = $this->view->renderPageTemplate('page');

        $this->assertOutputOnce($html, ['window.r_page=1;', 'window.r_inc=1;', '.r-inc{}']);
    }

    public function testWarmTemplateCacheWithEventTags(): void
    {
        // Cached beginBody() and endBody() placeholders are replayed without calling the tags, so their events
        // fire when the page ends
        $templates = [
            'page' => self::page(
                begin: "{% cache globally using key 'event-tags-test-begin' %}{{ beginBody() }}{% endcache %}",
                main: self::reg('page'),
                end: "{% cache globally using key 'event-tags-test-end' %}{{ endBody() }}{% endcache %}",
            ),
        ];

        $this->renderPage($templates);
        $html = $this->view->renderPageTemplate('page');

        $this->assertOutputOnce($html, [
            '<!--begin-body-event-->',
            '<!--end-body-event-->',
            'window.r_page=1;',
        ]);
        self::assertLessThan(strpos($html, '<main>'), strpos($html, '<!--begin-body-event-->'));
        self::assertGreaterThan(strpos($html, '</main>'), strpos($html, '<!--end-body-event-->'));
    }

    public function testCaughtNestedPageFailure(): void
    {
        // A nested page that fails after calling endBody() doesn’t keep the outer page’s endBody() from firing
        $this->view->getTwig()->addFunction(new TwigFunction('renderBroken', function (): void {
            $level = ob_get_level();
            try {
                $this->view->renderPageTemplate('_broken');
            } catch (Throwable) {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
        }));

        $html = $this->renderPage([
            'page' => self::page(main: '{% do renderBroken() %}' . self::reg('page')),
            '_broken' => '<html><head></head><body>{{ endBody() }}{{ craft.nonexistent.method() }}</body></html>',
        ]);

        $this->assertOutputOnce($html, ['<!--end-body-event-->', 'window.r_page=1;', '/test-bundle-page.js']);
    }

    public static function eventTagsDataProvider(): array
    {
        $calls = [
            'head' => '{{ head() }}',
            'begin' => '{{ beginBody() }}',
            'end' => '{{ endBody() }}',
        ];

        return [
            'tags added automatically' => [
                ['page' => self::page(main: self::reg('page'))],
                ['page'],
            ],
            'explicit tags in the page' => [
                ['page' => self::page(self::reg('page') . $calls['head'], $calls['begin'], '', $calls['end'])],
                ['page'],
            ],
            'endBody() in an include' => [
                [
                    'page' => self::page(main: self::reg('page'), end: "{% include '_end' %}"),
                    '_end' => self::reg('inc') . "<footer></footer>\n{{ endBody() }}\n",
                ],
                ['page', 'inc'],
            ],
            'head() in an include' => [
                [
                    'page' => self::page(head: "{% include '_head' %}\n<meta name=\"after-include\">", main: self::reg('page')),
                    '_head' => self::reg('inc') . "<meta charset=\"utf-8\">\n{{ head() }}\n",
                ],
                ['page', 'inc'],
                [],
                [['.r-page{}', '<meta name="after-include">']],
            ],
            'beginBody() in an include' => [
                [
                    'page' => self::page(begin: "{% include '_begin' %}", main: self::reg('page')),
                    '_begin' => "{{ beginBody() }}\n<nav></nav>\n" . self::reg('inc'),
                ],
                ['page', 'inc'],
                [],
                [['<i class="r-page"></i>', '<nav>']],
            ],
            'all tags in includes' => [
                [
                    'page' => self::page("{% include '_head' %}", "{% include '_begin' %}", self::reg('page'), "{% include '_end' %}"),
                    '_head' => "{{ head() }}\n",
                    '_begin' => "{{ beginBody() }}\n",
                    '_end' => self::reg('inc') . "{{ endBody() }}\n",
                ],
                ['page', 'inc'],
            ],
            'asset bundle registered after endBody() in an include' => [
                [
                    'page' => self::page(main: self::reg('page'), end: "{% include '_end' %}\n" . self::reg('late')),
                    '_end' => self::reg('inc') . "{{ endBody() }}\n",
                ],
                ['page', 'inc', 'late'],
            ],
            'endBody() in a nested include' => [
                [
                    'page' => self::page(main: self::reg('page'), end: "{% include '_outer' %}"),
                    '_outer' => self::reg('outer') . "<footer>{% include '_inner' %}</footer>\n",
                    '_inner' => self::reg('inner') . "{{ endBody() }}\n",
                ],
                ['page', 'outer', 'inner'],
                [],
                [['window.r_page=1;', '</footer>']],
            ],
            'layout with tags added automatically' => [
                [
                    '_layout' => self::page(main: self::reg('layout') . '{% block main %}{% endblock %}'),
                    'page' => "{% extends '_layout' %}\n{% block main %}" . self::reg('page') . '<p>Page</p>{% endblock %}',
                ],
                ['layout', 'page'],
            ],
            'tags in a child template’s blocks' => [
                [
                    '_layout' => self::layout(main: self::reg('layout') . '{% block main %}{% endblock %}'),
                    'page' => "{% extends '_layout' %}\n" .
                        "{% block head %}{{ head() }}{% endblock %}\n" .
                        "{% block begin %}{{ beginBody() }}{% endblock %}\n" .
                        '{% block main %}' . self::reg('page') . "{% endblock %}\n" .
                        '{% block end %}{{ endBody() }}{% endblock %}',
                ],
                ['layout', 'page'],
            ],
            'endBody() in an include from a child template’s block' => [
                [
                    '_layout' => self::layout(main: '{% block main %}{% endblock %}'),
                    'page' => "{% extends '_layout' %}\n" .
                        '{% block main %}' . self::reg('page') . "{% endblock %}\n" .
                        "{% block end %}{% include '_end' %}{% endblock %}",
                    '_end' => self::reg('inc') . "{{ endBody() }}\n",
                ],
                ['page', 'inc'],
            ],
            'tags across multi-level layouts' => [
                [
                    '_layout' => self::layout(main: self::reg('layout') . '{% block main %}{% endblock %}'),
                    '_mid' => "{% extends '_layout' %}\n" .
                        '{% block head %}' . self::reg('mid') . "{{ head() }}{% endblock %}\n" .
                        '{% block main %}<article>{% block content %}{% endblock %}</article>{% endblock %}',
                    'page' => "{% extends '_mid' %}\n" .
                        '{% block content %}' . self::reg('page') . "{% endblock %}\n" .
                        "{% block end %}{% include '_end' %}{% endblock %}",
                    '_end' => self::reg('inc') . "{{ endBody() }}\n",
                ],
                ['layout', 'mid', 'page', 'inc'],
            ],
            'explicit tags in both a multi-level layout and its child' => [
                [
                    '_layout' => self::page(
                        '{% block head %}{% endblock %}{{ head() }}',
                        '{{ beginBody() }}',
                        self::reg('layout') . '{% block main %}{% endblock %}',
                        '{% block end %}{% endblock %}{{ endBody() }}',
                    ),
                    '_mid' => "{% extends '_layout' %}\n{% block main %}" . self::reg('mid') . '{% block content %}{% endblock %}{% endblock %}',
                    'page' => "{% extends '_mid' %}\n" .
                        "{% block head %}{{ head() }}{% endblock %}\n" .
                        '{% block content %}' . self::reg('page') . "{% endblock %}\n" .
                        '{% block end %}{{ endBody() }}{% endblock %}',
                ],
                ['layout', 'mid', 'page'],
            ],
            'beginBody() in a child template’s block after the <body> tag' => [
                [
                    '_layout' => self::layout(main: '{% block main %}{% endblock %}'),
                    'page' => "{% extends '_layout' %}\n" .
                        "{% block begin %}<div class=\"wrap\">{{ beginBody() }}</div>{% endblock %}\n" .
                        '{% block main %}' . self::reg('page') . '{% endblock %}',
                ],
                ['page'],
            ],
            'endBody() in an embed' => [
                [
                    'page' => self::page(
                        main: self::reg('page'),
                        end: "{% embed '_card' %}{% block extra %}{{ endBody() }}{% endblock %}{% endembed %}",
                    ),
                    '_card' => '<section>' . self::reg('embed') . '{% block extra %}{% endblock %}</section>',
                ],
                ['page', 'embed'],
            ],
            'endBody() in a macro' => [
                [
                    'page' => "{% import '_macros' as m %}\n" . self::page(main: self::reg('page'), end: '{{ m.footer() }}'),
                    '_macros' => '{% macro footer() %}' . self::reg('macro') . '<footer></footer>{{ endBody() }}{% endmacro %}',
                ],
                ['page', 'macro'],
            ],
            'svg(include()) alongside endBody() in an include' => [
                [
                    'page' => self::page(main: self::reg('page') . "{{ svg(include('_icon.svg')) }}", end: "{% include '_end' %}"),
                    '_icon.svg' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>',
                    '_end' => self::reg('inc') . "{{ endBody() }}\n",
                ],
                ['page', 'inc'],
                ['<svg', '<rect'],
            ],
            'endBody() in both an include and the page' => [
                [
                    'page' => self::page(main: self::reg('page'), end: "{% include '_end' %}\n{{ endBody() }}"),
                    '_end' => self::reg('inc') . "{{ endBody() }}\n",
                ],
                ['page', 'inc'],
            ],
            'head() in both an include and the page' => [
                [
                    'page' => self::page(head: "{% include '_head' %}\n{{ head() }}", main: self::reg('page')),
                    '_head' => self::reg('inc') . "{{ head() }}\n",
                ],
                ['page', 'inc'],
            ],
            'another page rendered before endBody()' => [
                [
                    'page' => self::page(
                        main: "{% do view.renderPageTemplate('_other') %}" . self::reg('page'),
                        end: "{% include '_end' %}",
                    ),
                    '_other' => "<html><head></head><body>{% js %}window.other=1;{% endjs %}{{ endBody() }}</body></html>",
                    '_end' => self::reg('inc') . "{{ endBody() }}\n",
                ],
                ['page', 'inc'],
            ],
        ];
    }

    protected function _before(): void
    {
        parent::_before();

        $this->templatesPath = Craft::$app->getPath()->getTempPath() . '/event-tags-' . uniqid();
        $this->view = Craft::createObject(View::class);
        $this->view->setTemplateMode(View::TEMPLATE_MODE_SITE);
        $this->view->setTemplatesPath($this->templatesPath);
        $this->view->on(View::EVENT_BEGIN_BODY, fn (): int => print('<!--begin-body-event-->'));
        $this->view->on(View::EVENT_END_BODY, fn (): int => print('<!--end-body-event-->'));

        foreach (self::LEVELS as $level) {
            $this->view->getAssetManager()->bundles["test-bundle-$level"] = [
                'class' => AssetBundle::class,
                'js' => ["https://example.com/test-bundle-$level.js"],
            ];
        }

        $this->originalView = Craft::$app->getView();
        Craft::$app->set('view', $this->view);
    }

    protected function _after(): void
    {
        Craft::$app->set('view', $this->originalView);
        FileHelper::removeDirectory($this->templatesPath);
        parent::_after();
    }

    private function renderPage(array $templates): string
    {
        foreach ($templates as $name => $content) {
            FileHelper::writeToFile("$this->templatesPath/$name" . (str_contains($name, '.') ? '' : '.twig'), $content);
        }

        return $this->view->renderPageTemplate('page');
    }

    private function assertOutputOnce(string $html, array $needles): void
    {
        self::assertStringNotContainsString('CRAFT-BLOCK', $html);
        foreach ($needles as $needle) {
            self::assertSame(1, substr_count($html, $needle), "`$needle` should be output once:\n$html");
        }
    }

    /**
     * Returns Twig that registers CSS, JS, `beginBody` HTML, and an asset bundle named after a template.
     */
    private static function reg(string $level): string
    {
        return "{% css %}.r-$level{}{% endcss %}" .
            "{% js %}window.r_$level=1;{% endjs %}" .
            "{% html at beginBody %}<i class=\"r-$level\"></i>{% endhtml %}" .
            "{% do view.registerAssetBundle('test-bundle-$level') %}\n";
    }

    private static function page(string $head = '', string $begin = '', string $main = '', string $end = ''): string
    {
        return <<<TWIG
<!DOCTYPE html>
<html>
<head>
<title>Test</title>
$head
</head>
<body class="test">
$begin
<main>
$main
</main>
$end
</body>
</html>
TWIG;
    }

    /**
     * Returns a layout with `head`, `begin`, and `end` blocks where each event tag would go.
     */
    private static function layout(string $main): string
    {
        return self::page('{% block head %}{% endblock %}', '{% block begin %}{% endblock %}', $main, '{% block end %}{% endblock %}');
    }
}
