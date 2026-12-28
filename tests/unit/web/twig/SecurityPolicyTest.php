<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\web\twig;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\Renderable;
use craft\elements\Entry;
use craft\elements\User;
use craft\fields\Link;
use craft\test\TestCase;
use craft\web\twig\AllowedInSandbox;
use craft\web\twig\SecurityPolicy;
use craft\web\View;
use Fiber;
use Illuminate\Support\Collection;
use Stringable;
use Twig\Markup;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use UnitTester;

/**
 * Unit tests for the SecurityPolicy class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.0
 */
class SecurityPolicyTest extends TestCase
{
    protected UnitTester $tester;

    #[DataProvider('historicallyAllowedFunctionsDataProvider')]
    public function testHistoricallyAllowedFunctionsAreRejected(string $function): void
    {
        $policy = new SecurityPolicy();

        self::expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], [$function]);
    }

    public static function historicallyAllowedFunctionsDataProvider(): array
    {
        return [
            ['parent'],
            ['block'],
            ['attribute'],
        ];
    }

    public function testAttributeFunctionIsRejectedWithinSandbox(): void
    {
        Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;
        $view = Craft::$app->getView();
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);

        self::expectException(SecurityError::class);
        $view->renderSandboxedString('{{ attribute(_context, "foo") }}');
    }

    public function testMissingLinkTypeInSandbox(): void
    {
        $link = (new Link())->normalizeValue(['type' => 'retired', 'value' => 'opaque'], null);
        self::assertSame('retired', $this->renderSandboxedString('{{ link.type }}', ['link' => $link]));
        self::expectException(SecurityNotAllowedMethodError::class);
        $this->renderSandboxedString('{{ link.serialize() }}', ['link' => $link]);
    }

    public function testRenderTagIsAllowedWithinSandbox(): void
    {
        $vars = [
            'one' => $this->renderable('a'),
            'array' => [$this->renderable('a'), $this->renderable('b')],
            'collection' => Collection::make([$this->renderable('a'), $this->renderable('b')]),
        ];

        self::assertSame('a', $this->renderSandboxedString('{% render one %}', $vars));
        self::assertSame("a\nb", $this->renderSandboxedString('{% render array %}', $vars));
        self::assertSame("a\nb", $this->renderSandboxedString('{% render collection with {foo: "bar"} only %}', $vars));
    }

    public function testRenderMethodsAreAllowedWithinSandbox(): void
    {
        $vars = [
            'one' => $this->renderable('a'),
            'collection' => Collection::make([$this->renderable('a'), $this->renderable('b')]),
            'query' => User::find()->id(-1),
        ];

        self::assertSame('a', $this->renderSandboxedString('{{ one.render() }}', $vars));
        self::assertSame("a\nb", $this->renderSandboxedString('{{ collection.render() }}', $vars));
        self::assertSame('', $this->renderSandboxedString('{{ query.render() }}', $vars));
    }

    public function testOtherCollectionMethodsAreRejectedWithinSandbox(): void
    {
        self::expectException(SecurityNotAllowedMethodError::class);
        $this->renderSandboxedString('{{ collection.toJson() }}', [
            'collection' => Collection::make([1, 2, 3]),
        ]);
    }

    #[DataProvider('markupContentReplacementDataProvider')]
    public function testMarkupContentCantBeReplacedWithinSandbox(string $template): void
    {
        self::expectException(SecurityNotAllowedMethodError::class);
        $this->renderSandboxedString($template, ['safe' => new Markup('original', 'UTF-8')]);
    }

    public static function markupContentReplacementDataProvider(): array
    {
        return [
            ['{% set x = safe.__construct("<script>", "UTF-8") %}{{ safe }}'],
            ['{{ safe.withContent("<script>") }}'],
        ];
    }

    #[DataProvider('nonStringCoercingTestsDataProvider')]
    public function testTestsThatDontConvertValuesToStringsAreAllowedWithinSandbox(string $template, string $expected): void
    {
        self::assertSame($expected, $this->renderSandboxedString($template, [
            'stringable' => $this->stringable('SECRET'),
            'entry' => new Entry(),
        ]));
    }

    public static function nonStringCoercingTestsDataProvider(): array
    {
        return [
            ['{{ stringable is object ? "y" : "n" }}', 'y'],
            ['{{ stringable is string ? "y" : "n" }}', 'n'],
            ['{{ stringable is instance of("Stringable") ? "y" : "n" }}', 'y'],
            ['{{ entry is empty ? "y" : "n" }}', 'n'],
            ['{{ [entry] is empty ? "y" : "n" }}', 'n'],
        ];
    }

    public function testEmptyTestChecksToStringWithinSandbox(): void
    {
        self::expectException(SecurityNotAllowedMethodError::class);
        $this->renderSandboxedString('{{ stringable is empty ? "y" : "n" }}', ['stringable' => $this->stringable('')]);
    }

    public function testSandboxStaysEnabledWhileAnotherSandboxedRenderFinishes(): void
    {
        $vars = [
            'pause' => new class() {
                #[AllowedInSandbox]
                public function pause(): string
                {
                    Fiber::suspend();
                    return '';
                }
            },
            'target' => new class() {
                public function blocked(): string
                {
                    return 'blocked';
                }
            },
        ];
        $view = Craft::$app->getView();
        $first = new Fiber(fn () => $view->renderSandboxedString('{{ pause.pause() }}', $vars, View::TEMPLATE_MODE_SITE));
        $second = new Fiber(fn () => $view->renderSandboxedString('{{ pause.pause() }}{{ target.blocked() }}', $vars, View::TEMPLATE_MODE_SITE));

        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $enableTwigSandbox = $generalConfig->enableTwigSandbox;
        $generalConfig->enableTwigSandbox = true;
        $level = ob_get_level();

        try {
            $first->start();
            $second->start();
            $first->resume();

            self::expectException(SecurityNotAllowedMethodError::class);
            $second->resume();
        } finally {
            $generalConfig->enableTwigSandbox = $enableTwigSandbox;
            // Renders interleaved in one process can't nest their output buffers, so the failed render leaves one open
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    private function stringable(string $value): Stringable
    {
        return new class($value) implements Stringable {
            public function __construct(private readonly string $value)
            {
            }

            public function __toString(): string
            {
                return $this->value;
            }
        };
    }

    private function renderSandboxedString(string $template, array $variables = []): string
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $enableTwigSandbox = $generalConfig->enableTwigSandbox;
        $generalConfig->enableTwigSandbox = true;

        try {
            return Craft::$app->getView()->renderSandboxedString($template, $variables, View::TEMPLATE_MODE_SITE);
        } finally {
            $generalConfig->enableTwigSandbox = $enableTwigSandbox;
        }
    }

    private function renderable(string $name): Renderable
    {
        return new class($name) implements Renderable {
            public function __construct(
                private readonly string $name,
            ) {
            }

            public function render(array $variables = []): Markup
            {
                return new Markup($this->name, Craft::$app->charset);
            }
        };
    }
}
