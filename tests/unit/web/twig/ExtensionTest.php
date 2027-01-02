<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\web\twig;

use ArrayAccess;
use ArrayIterator;
use ArrayObject;
use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\Model;
use craft\base\Renderable;
use craft\elements\Address;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\fields\MissingField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\helpers\Template as TemplateHelper;
use craft\models\FieldLayout;
use craft\test\TestCase;
use craft\test\TestSetup;
use craft\web\View;
use crafttests\fixtures\GlobalSetFixture;
use DateInterval;
use DateTime;
use DateTimeInterface;
use DirectoryIterator;
use Illuminate\Support\Collection;
use IteratorAggregate;
use ReflectionMethod;
use SimpleXMLElement;
use stdClass;
use Throwable;
use Traversable;
use Twig\Error\Error as TwigError;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Extension\SandboxExtension;
use Twig\Markup;
use UnitTester;
use yii\base\ErrorException;
use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\base\NotSupportedException;
use yii\web\ServerErrorHttpException;

/**
 * Unit tests for the Various functions in the Extension class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class ExtensionTest extends TestCase
{
    protected View $view;

    protected UnitTester $tester;

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testGlobals(): void
    {
        // We want web for this part.
        Craft::$app->getRequest()->setIsConsoleRequest(false);
        $user = new User([
            'active' => true,
            'firstName' => 'John',
            'lastName' => 'Smith',
        ]);
        Craft::$app->getUser()->setIdentity($user);
        Craft::$app->getRequest()->setRawBody('This is a raw body');

        // Current user
        $this->testRenderResult(
            'John | Smith',
            '{{ currentUser.firstName }} | {{ currentUser.lastName }}'
        );

        // Craft variable - poke various calls.
        $this->testRenderResult(
            'John',
            '{{ craft.app.user.getIdentity().firstName }}'
        );

        $this->testRenderResult(
            'This is a raw body',
            '{{ craft.app.request.getRawBody() }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     * @throws Exception
     */
    public function testCraftSystemGlobals(): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        $this->testRenderResult(
            implode(',', [CmsEdition::Solo->value, CmsEdition::Team->value, CmsEdition::Pro->value]),
            '{{ [CraftSolo, CraftTeam, CraftPro]|join(",") }}',
            templateMode: View::TEMPLATE_MODE_CP,
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testGlobalsWithUninstalledCraft(): void
    {
        Craft::$app->setIsInstalled(false);
        $this->testRenderResult(
            ' |  |  | ',
            '{{ systemName }} | {{ currentSite }} | {{ siteName }} | {{ siteUrl }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     * @throws ErrorException
     * @throws Exception
     * @throws NotSupportedException
     * @throws ServerErrorHttpException
     */
    public function testSiteGlobals(): void
    {
        Craft::$app->getProjectConfig()->set('system.name', 'Im a test system');
        $this->testRenderResult(
            'Im a test system | defaultSite Craft test site ' . TestSetup::SITE_URL,
            '{{ systemName }} | {{ currentSite.handle }} {{ currentSite }} {{ siteUrl }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     * @throws \Throwable
     */
    public function testElementGlobals(): void
    {
        $this->tester->haveFixtures([
            'globals' => [
                'class' => GlobalSetFixture::class,
            ],
        ]);

        $this->testRenderResult(
            'A global set | A different global set',
            '{{ aGlobalSet }} | {{ aDifferentGlobalSet }}'
        );
    }

    public function testInstanceOfTest(): void
    {
        $this->testRenderResult(
            'yes',
            '{{ foo is instance of(class) ? "yes" : "no" }}',
            [
                'foo' => new PlainText(),
                'class' => PlainText::class,
            ]
        );
        $this->testRenderResult(
            'no',
            '{{ foo is instance of(class) ? "yes" : "no" }}',
            [
                'foo' => new PlainText(),
                'class' => 'foo\\bar\\Baz',
            ]
        );
    }

    public function testMissingTest(): void
    {
        $this->testRenderResult(
            'yes',
            '{{ foo is missing ? "yes" : "no" }}',
            [
                'foo' => new MissingField(),
            ]
        );
        $this->testRenderResult(
            'no',
            '{{ foo is missing ? "yes" : "no" }}',
            [
                'foo' => new PlainText(),
            ]
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testNullSafeOperator(): void
    {
        // property access on null short-circuits instead of erroring
        $this->testRenderResult(
            '',
            '{{ user?.name }}',
            ['user' => null]
        );

        // method call on null short-circuits
        $this->testRenderResult(
            '',
            '{{ user?.getName() }}',
            ['user' => null]
        );

        // chained null-safe access short-circuits at the first null
        $this->testRenderResult(
            '',
            '{{ user?.profile?.name }}',
            ['user' => null]
        );

        // non-null case still resolves normally
        $this->testRenderResult(
            'Bob',
            '{{ user?.name }}',
            ['user' => ['name' => 'Bob']]
        );

        // non-null case still resolves normally for method calls
        $this->testRenderResult(
            'Bob',
            '{{ user?.getName() }}',
            [
                'user' => new class() {
                    public function getName(): string
                    {
                        return 'Bob';
                    }
                },
            ]
        );
    }

    public function testEmptyTest(): void
    {
        $this->testRenderResult('empty', '{{ foo is empty ? "empty" : "not empty" }}', [
            'foo' => null,
        ]);

        $this->testRenderResult('empty', '{{ foo is empty ? "empty" : "not empty" }}', [
            'foo' => new class() implements IteratorAggregate {
                public function getIterator(): Traversable
                {
                    return new ArrayIterator([]);
                }
            },
        ]);

        $this->testRenderResult('not empty', '{{ foo is empty ? "empty" : "not empty" }}', [
            'foo' => new class() implements IteratorAggregate {
                public function getIterator(): Traversable
                {
                    return new ArrayIterator([1, 2, 3]);
                }
            },
        ]);

        $this->testRenderResult('not empty', '{{ foo is empty ? "empty" : "not empty" }}', [
            'foo' => new class() extends Model {
            },
        ]);
    }

    public function testTranslateFilter(): void
    {
        $this->testRenderResult(
            'Translated message',
            '{{ "Source message"|t("site") }}'
        );
        $this->testRenderResult(
            'Translated message with foo',
            '{{ "Source message with {var}"|t("site", {var: myVar}) }}',
            [
                'myVar' => 'foo',
            ]
        );

        // 'site' category is optional
        $this->testRenderResult(
            'Translated message',
            '{{ "Source message"|t }}'
        );
        $this->testRenderResult(
            'Translated message with foo',
            '{{ "Source message with {var}"|t({var: myVar}) }}',
            [
                'myVar' => 'foo',
            ]
        );

        // |translate should swallow the InvalidConfigException here
        $this->testRenderResult(
            'Source message',
            '{{ "Source message"|t("invalidCategory") }}'
        );

        $this->expectException(InvalidConfigException::class);
        Craft::t('invalidCategory', 'Source message');
        $this->view->renderString('{{ "Source message"|t("invalidCategory") }}');
    }

    public function testTruncateFilter(): void
    {
        $this->testRenderResult(
            '',
            '{{ ""|truncate(8) }}'
        );
        $this->testRenderResult(
            'Test...',
            '{{ "Test foo bar"|truncate(8, "...") }}'
        );
    }

    public function testUcfirstFilter(): void
    {
        $this->testRenderResult(
            'Foo bar',
            '{{ "foo bar"|ucfirst }}'
        );
    }

    /**
     * @deprecated
     */
    public function testUcwordsFilter(): void
    {
        $this->testRenderResult(
            'Foo Bar',
            '{{ "foo bar"|ucwords }}'
        );
    }

    public function testLcfirstFilter(): void
    {
        $this->testRenderResult(
            'foo Bar',
            '{{ "Foo Bar"|lcfirst }}'
        );
    }

    /**
     * `title`, `capitalize`, `upper`, and `lower` all accept an optional `language` argument
     * that should be respected for language-specific casing rules
     * (https://github.com/craftcms/cms/discussions/19555).
     */
    public function testTitleFilter(): void
    {
        $this->testRenderResult(
            'Ijsselmeer',
            '{{ "ijsselmeer"|title }}'
        );

        // Dutch title-cases the "ij" digraph as a single letter, capitalizing both characters
        $this->testRenderResult(
            'IJsselmeer',
            '{{ "ijsselmeer"|title("nl") }}'
        );
    }

    /**
     * @see testTitleFilter()
     */
    public function testCapitalizeFilter(): void
    {
        $this->testRenderResult(
            'Istanbul',
            '{{ "istanbul"|capitalize }}'
        );

        // Turkish uppercases a dotted "i" to a dotted "İ", not "I"
        $this->testRenderResult(
            'İstanbul',
            '{{ "istanbul"|capitalize("tr") }}'
        );
    }

    /**
     * @see testTitleFilter()
     */
    public function testUpperFilter(): void
    {
        $this->testRenderResult(
            'ISTANBUL',
            '{{ "istanbul"|upper }}'
        );

        $this->testRenderResult(
            'İSTANBUL',
            '{{ "istanbul"|upper("tr") }}'
        );
    }

    /**
     * @see testTitleFilter()
     */
    public function testLowerFilter(): void
    {
        $this->testRenderResult(
            'istanbul',
            '{{ "Istanbul"|lower }}'
        );

        // Turkish lowercases a dotless "I" to a dotless "ı", not "i"
        $this->testRenderResult(
            'ıstanbul',
            '{{ "Istanbul"|lower("tr") }}'
        );
    }

    public function testKebabFilter(): void
    {
        $this->testRenderResult(
            'foo-bar',
            '{{ "foo bar"|kebab }}'
        );
    }

    public function testCamelFilter(): void
    {
        $this->testRenderResult(
            'fooBar',
            '{{ "foo bar"|camel }}'
        );
        $this->testRenderResult(
            'fooBar',
            '{{ "foo_bar"|camel }}'
        );
        $this->testRenderResult(
            'helloWorld',
            '{{ "Hello, world!"|camel }}'
        );
        $this->testRenderResult(
            'httpsExampleComHelloWorldDash',
            '{{ "https://example.com/hello-world-dash"|camel }}'
        );
        $this->testRenderResult(
            'ßetaTest',
            '{{ "ßeta test"|camel }}'
        );
        $this->testRenderResult(
            '',
            '{{ "!?"|camel }}'
        );
    }

    public function testPascalFilter(): void
    {
        $this->testRenderResult(
            'FooBar',
            '{{ "foo bar"|pascal }}'
        );
    }

    public function testSnakeFilter(): void
    {
        $this->testRenderResult(
            'foo_bar',
            '{{ "foo bar"|snake }}'
        );
        $this->testRenderResult(
            'foo_bar',
            '{{ "fooBar"|snake }}'
        );
        $this->testRenderResult(
            'hello_world',
            '{{ "Hello, world!"|snake }}'
        );
        $this->testRenderResult(
            'https_example_com_hello_world_dash',
            '{{ "https://example.com/hello-world-dash"|snake }}'
        );
    }

    public function testJsonEncodeFilter(): void
    {
        $this->testRenderResult(
            '{"foo":true}',
            '{{ myVar|json_encode }}',
            [
                'myVar' => ['foo' => true],
            ]
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testWithoutFilter(): void
    {
        $this->testRenderResult(
            'foo,bar',
            '{{ ["foo","bar","baz"]|without("baz")|join(",") }}'
        );
        $this->testRenderResult(
            'foo',
            '{{ ["foo","bar","baz"]|without(["bar","baz"])|join(",") }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testWithoutKeyFilter(): void
    {
        $this->testRenderResult(
            'foo,bar',
            '{{ {a:"foo",b:"bar",c:"baz"}|withoutKey("c")|join(",") }}'
        );
        $this->testRenderResult(
            'foo',
            '{{ {a:"foo",b:"bar",c:"baz"}|withoutKey(["b","c"])|join(",") }}'
        );
    }

    public function testAttrFilter(): void
    {
        $this->testRenderResult(
            '<p class="foo">Hey</p>',
            '{{ "<p>Hey</p>"|attr({class: "foo"}) }}'
        );

        // |attr should swallow the InvalidArgumentException here
        $this->testRenderResult(
            'Hey',
            '{{ "Hey"|attr({class: "foo"}) }}'
        );
    }

    public function testBase64DecodeFilter(): void
    {
        $encoded = base64_encode('foo');
        $this->testRenderResult(
            'foo',
            "{{ '$encoded'|base64_decode }}",
        );
    }

    public function testBase64EncodeFilter(): void
    {
        $this->testRenderResult(
            base64_encode('foo'),
            '{{ "foo"|base64_encode }}',
        );
    }

    public function testParseAttrFilter(): void
    {
        $this->testRenderResult(
            '{"id":"foo","class":["bar","baz"]}',
            '{{ \'<p id="foo" class="bar baz">Hello</p>\'|parseAttr|json_encode }}'
        );

        // |parseAttr should swallow the InvalidArgumentException here
        $this->testRenderResult(
            '[]',
            '{{ "foo"|parseAttr|json_encode }}'
        );
    }

    public function testParseRefsFilter(): void
    {
        $this->testRenderResult(
            TestSetup::USERNAME,
            '{{ "{user:1:username}"|parseRefs }}'
        );
    }

    public function testAppendFilter(): void
    {
        $this->testRenderResult(
            '<p><span>foo</span><span>bar</span></p>',
            '{{ "<p><span>foo</span></p>"|append("<span>bar</span>") }}'
        );
        $this->testRenderResult(
            '<p><span>foo</span></p>',
            '{{ "<p><span>bar</span></p>"|append("<span>foo</span>", "replace") }}'
        );
    }

    public function testPrependFilter(): void
    {
        $this->testRenderResult(
            '<p><span>foo</span><span>bar</span></p>',
            '{{ "<p><span>bar</span></p>"|prepend("<span>foo</span>") }}'
        );
        $this->testRenderResult(
            '<p><span>foo</span></p>',
            '{{ "<p><span>bar</span></p>"|prepend("<span>foo</span>", "replace") }}'
        );
    }

    public function testPurifyFilter(): void
    {
        $this->testRenderResult(
            '<p>foo</p>',
            '{{ \'<p bad-attr="bad-value">foo</p>\'|purify }}'
        );
    }

    public function testPushFilter(): void
    {
        $this->testRenderResult(
            '["foo","bar","baz"]',
            '{{ ["foo"]|push("bar", "baz")|json_encode }}'
        );
    }

    public function testUnshiftFilter(): void
    {
        $this->testRenderResult(
            '["foo","bar","baz"]',
            '{{ ["baz"]|unshift("foo", "bar")|json_encode }}'
        );
    }

    public function testRemoveClassFilter(): void
    {
        $this->testRenderResult('<div>', '{{ \'<div class="foo">\'|removeClass("foo") }}');
        $this->testRenderResult('<div class="bar">', '{{ \'<div class="foo bar">\'|removeClass("foo") }}');
        $this->testRenderResult('<div class="baz">', '{{ \'<div class="foo bar baz">\'|removeClass(["foo", "bar"]) }}');
        $this->testRenderResult('foo', '{{ \'foo\'|removeClass("foo") }}');
    }

    public function testReplaceFilter(): void
    {
        $this->testRenderResult(
            'qux quux corge',
            '{{ "foo bar baz"|replace({foo: "qux", bar: "quux", baz: "corge"}) }}'
        );

        $this->testRenderResult(
            'qux',
            '{{ "foo bar baz"|replace("/f.*z/", "qux") }}'
        );

        $this->testRenderResult(
            'foo qux baz',
            '{{ "foo bar baz"|replace("bar", "qux") }}'
        );

        $this->testRenderResult(
            'foo zar zazzy',
            '{{ "foo bar baz"|replace({"/b(\\\w+)/": "z$1", zaz: "zazzy"}) }}',
        );

        // https://github.com/craftcms/cms/issues/13618
        $this->testRenderResult(
            'qux',
            '{{ "https://foo.com/bar/baz/"|replace("/(http(s?):)?\\\/\\\/foo\\\.com\\\/bar\\\/baz\\\//", "qux") }}',
        );

        $this->testRenderResult(
            '/baz/bar/',
            '{{ "/foo/bar/"|replace({"/foo/": "baz"}, regex=true) }}',
        );

        $this->testRenderResult(
            'bazbar/',
            '{{ "/foo/bar/"|replace({"/foo/": "baz"}, regex=false) }}',
        );

        // https://github.com/craftcms/cms/issues/22450
        $this->testRenderResult(
            'a <i>b</b>|a <i>b</b>|a b|6|1,5',
            '{%- macro box() %}a <b>b</b>{% endmacro -%}' .
            '{%- set text %}a <b>b</b>{% endset -%}' .
            '{{ text|replace("<b>", "<i>")|raw }}|{{ text|replace({"<b>": "<i>"})|raw }}|{{ _self.box()|replace("/<\\\/?b>/", "")|raw }}|{{ 5|replace("5", "6") }}|{{ 1.5|replace({".": ","}) }}',
        );
    }

    public function testDateFilter(): void
    {
        // DateInterval
        $this->testRenderResult(
            '4 days',
            '{{ d|date("%d days") }}',
            [
                'd' => new DateInterval('P2Y4DT6H8M'),
            ]
        );

        $d = new DateTime('2021-01-20 10:00:00');

        // ICU format
        $this->testRenderResult(
            '2021-01-20',
            '{{ d|date("icu:YYYY-MM-dd") }}',
            ['d' => $d]
        );

        // PHP format
        $this->testRenderResult(
            '2021-01-20',
            '{{ d|date("Y-m-d") }}',
            ['d' => $d]
        );
        $this->testRenderResult(
            '2021-01-20',
            '{{ d|date("php:Y-m-d") }}',
            ['d' => $d]
        );
    }

    public function testTimeFilter(): void
    {
        $d = new DateTime('2021-01-20 10:00:00');

        // ICU format
        $this->testRenderResult(
            '10:00:00',
            '{{ d|time("icu:HH:mm:ss") }}',
            ['d' => $d]
        );

        // PHP format
        $this->testRenderResult(
            '10:00:00',
            '{{ d|time("h:i:s") }}',
            ['d' => $d]
        );
        $this->testRenderResult(
            '10:00:00',
            '{{ d|time("php:h:i:s") }}',
            ['d' => $d]
        );
    }

    public function testDatetimeFilter(): void
    {
        $d = new DateTime('2021-01-20 10:00:00');

        // ICU format
        $this->testRenderResult(
            '2021-01-20 10:00:00',
            '{{ d|datetime("icu:YYYY-MM-dd HH:mm:ss") }}',
            ['d' => $d]
        );

        // PHP format
        $this->testRenderResult(
            '2021-01-20 10:00:00',
            '{{ d|datetime("Y-m-d h:i:s") }}',
            ['d' => $d]
        );
        $this->testRenderResult(
            '2021-01-20 10:00:00',
            '{{ d|datetime("php:Y-m-d h:i:s") }}',
            ['d' => $d]
        );
    }

    public function testAtomFilter(): void
    {
        $d = new DateTime();
        $this->testRenderResult(
            $d->format(DateTime::ATOM),
            '{{ d|atom }}',
            ['d' => $d]
        );
    }

    public function testRssFilter(): void
    {
        $d = new DateTime();
        $this->testRenderResult(
            $d->format(DateTime::RSS),
            '{{ d|rss }}',
            ['d' => $d]
        );
    }

    public function testHttpdateFilter(): void
    {
        $d = new DateTime();
        $this->testRenderResult(
            $d->format(DateTime::RFC7231),
            '{{ d|httpdate }}',
            ['d' => $d]
        );
    }

    public function testEncencFilter(): void
    {
        $enc = $this->view->renderString('{{ "foo"|encenc }}');
        self::assertStringStartsWith('base64:', $enc);
    }

    public function testFilterFilter(): void
    {
        $this->testRenderResult(
            'foo bar baz',
            '{{ ["foo", "", "bar", "", "baz"]|filter|join(" ") }}'
        );

        $this->testRenderResult(
            'foo bar',
            '{{ ["foo", "bar", "baz"]|filter(i => i != "baz")|join(" ") }}'
        );
    }

    public function testGroupFilter(): void
    {
        $this->testRenderResult(
            TestSetup::USERNAME,
            '{{ craft.users().id(1).all()|group("username")|keys|join(",") }}'
        );

        $this->testRenderResult(
            TestSetup::USERNAME,
            '{{ craft.users().id(1).all()|group(u => u.username)|keys|join(",") }}'
        );

        // invalid value
        self::expectException(RuntimeError::class);
        $this->view->renderString('{% do "foo"|group("bar") %}');
    }

    /**
     * The `has some`/`has every` operators must reject callables that aren't real Closures
     * (e.g. a bare string naming a PHP function) when rendered within the Twig sandbox,
     * rather than silently invoking arbitrary PHP functions.
     *
     * `str_contains()` is used here (rather than something like `strtoupper()`) because it
     * happily accepts the two arguments (`$value`, `$key`) that `has some`/`has every` pass
     * to the callable, so if the sandbox bypass were still present, the function would just
     * execute and return a boolean rather than incidentally erroring out for unrelated
     * (arg-count) reasons, which would mask the real vulnerability.
     */
    public function testHasSomeSandboxRejectsNonClosureCallable(): void
    {
        Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;

        self::expectException(RuntimeError::class);
        $this->view->renderSandboxedString(
            '{{ {x: "y"} has some "str_contains" }}'
        );
    }

    /**
     * @see testHasSomeSandboxRejectsNonClosureCallable()
     */
    public function testHasEverySandboxRejectsNonClosureCallable(): void
    {
        Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;

        self::expectException(RuntimeError::class);
        $this->view->renderSandboxedString(
            '{{ {x: "y"} has every "str_contains" }}'
        );
    }

    /**
     * Legitimate arrow-function usages of `has some`/`has every` should still work fine
     * when rendered within the Twig sandbox.
     */
    public function testHasSomeAndHasEveryWorkWithinSandbox(): void
    {
        Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;

        $result = $this->view->renderSandboxedString(
            '{{ {x: "y"} has some (v => v is same as("y")) ? "yes" : "no" }}'
        );
        self::assertSame('yes', $result);

        $result = $this->view->renderSandboxedString(
            '{{ {x: "y"} has every (v => v is same as("y")) ? "yes" : "no" }}'
        );
        self::assertSame('yes', $result);

        $result = $this->view->renderSandboxedString(
            '{{ {x: "y"} has some (v => v is same as("z")) ? "yes" : "no" }}'
        );
        self::assertSame('no', $result);
    }

    /**
     * Array filters that read a key from each element must not let sandboxed templates access anything that they
     * couldn’t access directly, whether via nested key paths or properties the sandbox doesn’t allow.
     */
    #[DataProvider('sandboxedArrayFilterKeyDataProvider')]
    public function testSandboxedArrayFiltersCheckKeys(string $template, string $templateMode = View::TEMPLATE_MODE_SITE): void
    {
        Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;
        $obj = new stdClass();
        $obj->secret = 'shh';
        // ArrayAccess objects that aren’t one of Twig’s array-like classes get the same checks as properties
        $arrayAccess = new class() implements ArrayAccess {
            public function offsetExists(mixed $offset): bool
            {
                return $offset === 'secret';
            }

            public function offsetGet(mixed $offset): mixed
            {
                return 'shh';
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };

        $stringable = new class() {
            public function __toString(): string
            {
                return 'shh';
            }
        };

        $target = new class() {
            public int $calls = 0;

            public function boom(): bool
            {
                $this->calls++;
                return true;
            }
        };

        self::expectException(TwigError::class);
        try {
            $this->view->renderSandboxedString($template, ['obj' => $obj, 'arrayAccess' => $arrayAccess, 'stringable' => $stringable, 'target' => $target], $templateMode);
        } finally {
            self::assertSame(0, $target->calls);
        }
    }

    public static function sandboxedArrayFilterKeyDataProvider(): array
    {
        return [
            'index with a key path' => ["{{ [craft]|index(['app', 'config', 'general', 'securityKey'])|keys|first }}"],
            'index with a group path' => ["{{ [craft]|index(null, [['app', 'config', 'general', 'securityKey']])|keys|first }}"],
            'index with an object as its groups' => ["{{ [{shh: 'hit'}]|index(null, obj)|keys|first }}"],
            'column with a key path' => ["{{ [craft]|column(['app', 'config', 'general', 'securityKey'])|first }}"],
            'multisort with a key path' => ["{{ [craft]|multisort([['app', 'config', 'general', 'securityKey']])|length }}"],
            'where with a callable array' => ["{{ ['x']|where([target, 'boom'])|length }}"],
            'contains with a callable array' => ["{{ ['x']|contains([target, 'boom']) ? 'y' : 'n' }}"],
            'multisort with a callable array' => ["{{ ['x', 'y']|multisort([target, 'boom'])|length }}"],
            'index with a disallowed property' => ["{{ [obj]|index('secret')|keys|first }}"],
            'where with a disallowed property' => ["{{ [obj]|where('secret', 'shh')|length }}"],
            'contains with a disallowed property' => ["{{ [obj]|contains('secret', 'shh') }}"],
            'multisort with a disallowed property' => ["{{ [obj]|multisort('secret')|length }}"],
            'column with a disallowed ArrayAccess offset' => ["{{ [arrayAccess]|column('secret')|first }}"],
            // group used to render property names as object templates in the site template mode’s environment
            'group with a disallowed property in a control panel template' => ["{{ [obj]|group('secret')|keys|first }}", View::TEMPLATE_MODE_CP],
            'group with an arrow function returning an object that can’t be a string' => ["{{ [1]|group(i => stringable)|keys|first }}"],
            'multisort with a sort key that can’t be a string' => ["{{ [1, 2]|multisort(v => stringable, 4, 2)|length }}"],
            'multisort with sort keys that can’t be strings' => ["{{ [1, 2]|multisort([v => stringable, v => 1], 4, 2)|length }}"],
            'multisort with an array sort key containing an object that can’t be a string' => ["{{ [1, 2]|multisort(v => [stringable])|length }}"],
            // Comparing objects with strings using == calls __toString()
            'where comparing an object that can’t be a string with a string' => ["{{ [1]|where(v => stringable, 'shh')|length }}"],
            'where comparing an array containing an object that can’t be a string with an array' => ["{{ [1]|where(v => [stringable], ['shh'])|length }}"],
            'contains comparing an object that can’t be a string with a string' => ["{{ [1]|contains(v => stringable, 'shh') ? 'y' : 'n' }}"],
            'filterByValue comparing an object that can’t be a string with a string' => ["{{ [1]|filterByValue(v => stringable, 'shh')|length }}"],
            // Yii converts list items, and whatever the item formatter returns, to strings
            'ul with an item that can’t be a string' => ['{{ ul([stringable]) }}'],
            'ol with an item that can’t be a string' => ['{{ ol([stringable]) }}'],
            'ul with an item formatter returning an object that can’t be a string' => ['{{ ul([1], {item: i => stringable}) }}'],
            'ol with an item formatter returning an object that can’t be a string' => ['{{ ol([1], {item: i => stringable}) }}'],
            'group with a Twig tag in a control panel template' => ["{{ [{x: 1}]|group('x}{{ craft.app.config.general.securityKey }}{x')|keys|first }}", View::TEMPLATE_MODE_CP],
        ];
    }

    /**
     * multisort must read each item of a key list as a key name in the sandbox, never call it as a callable array.
     */
    public function testSandboxedMultisortNeverCallsCallableArrays(): void
    {
        Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;
        self::$callableArrayTargetCalls = 0;

        $this->view->renderSandboxedString("{{ ['x', 'y']|multisort([targetClass, 'callableArrayTarget'])|length }}", ['targetClass' => self::class]);
        self::assertSame(0, self::$callableArrayTargetCalls);
    }

    /**
     * ul() and ol() must only accept an arrow function for their `item` option in the sandbox, never a PHP function
     * name or a callable array.
     */
    #[DataProvider('sandboxedListItemCallableDataProvider')]
    public function testSandboxedListsRejectItemCallables(string $template): void
    {
        Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;
        self::$callableArrayTargetCalls = 0;

        self::expectException(RuntimeError::class);
        try {
            $this->view->renderSandboxedString($template, ['targetClass' => self::class]);
        } finally {
            self::assertSame(0, self::$callableArrayTargetCalls);
        }
    }

    public static function sandboxedListItemCallableDataProvider(): array
    {
        return [
            // str_repeat() accepts the item and index that Yii passes, so it would run without erroring if allowed
            'ul with a function name' => ["{{ ul(['x'], {item: 'str_repeat'}) }}"],
            'ol with a function name' => ["{{ ol(['x'], {item: 'str_repeat'}) }}"],
            'ul with a callable array' => ["{{ ul(['x'], {item: [targetClass, 'callableArrayTarget']}) }}"],
            'ol with a callable array' => ["{{ ol(['x'], {item: [targetClass, 'callableArrayTarget']}) }}"],
        ];
    }

    /**
     * ul() and ol() must keep working in and out of the sandbox, including with an arrow function as the `item` option.
     */
    public function testListFunctions(): void
    {
        $expectedUl = "<ul>\n<li>a &amp; b</li>\n<li>c</li>\n</ul>";
        $expectedOl = "<ol>\n<li>0: a</li>\n<li>1: c</li>\n</ol>";
        $ul = "{{ ul(['a & b', 'c']) }}";
        $ol = "{{ ol(['a', 'c'], {item: (item, index) => '<li>' ~ index ~ ': ' ~ item ~ '</li>'}) }}";

        self::assertSame($expectedUl, $this->view->renderString($ul));
        self::assertSame($expectedOl, $this->view->renderString($ol));
        // Outside the sandbox, any callable still works
        self::assertSame("<ul>\nx\n</ul>", $this->view->renderString("{{ ul(['x'], {item: 'sprintf'}) }}"));

        Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;
        self::assertSame($expectedUl, $this->view->renderSandboxedString($ul));
        self::assertSame($expectedOl, $this->view->renderSandboxedString($ol));
    }

    private static int $callableArrayTargetCalls = 0;

    public static function callableArrayTarget(): int
    {
        self::$callableArrayTargetCalls++;
        return 0;
    }

    /**
     * Calls every filter and function allowed in the sandbox with an object whose properties and methods the sandbox
     * doesn’t allow, and makes sure none of them expose its data: neither by returning it (or an object the template
     * couldn’t access), nor by returning different results depending on it. Filters and functions are covered as soon
     * as they’re added to the sandbox config.
     */
    public function testSandboxedCallablesDontExposeDisallowedObjectData(): void
    {
        Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;
        $twig = $this->view->getTwig();
        $config = require Craft::getAlias('@app/config/twig-sandbox.php');

        $obj = new class() {
            public string $pub = 'SECRET_PUB';
            protected string $prot = 'SECRET_PROT';
            private string $priv = 'SECRET_PRIV';
            public ArrayObject $inner;

            public function __construct()
            {
                $this->inner = new ArrayObject(['x' => 'SECRET_INNER']);
            }

            public function getSecret(): string
            {
                return 'SECRET_GETTER';
            }

            // Reads $priv without exposing it, so static analysis keeps the property
            public function privLength(): int
            {
                return strlen($this->priv);
            }
        };
        $secrets = ['pub' => 'SECRET_PUB', 'prot' => 'SECRET_PROT', 'priv' => 'SECRET_PRIV', 'secret' => 'SECRET_GETTER'];
        $inputs = [$obj, [$obj], ['k' => $obj], ['data' => ['k' => $obj]]];
        $argSets = [[], ['pub'], ['prot'], ['priv'], ['secret'], ['inner'], ['inner.x'], [['inner', 'x']], [[['inner', 'x']]], [null, ['inner']], [[$obj, 'getSecret']], [$obj]];

        // Returns a description of any secret or new object within the result
        $findLeak = function (mixed $value, int $depth = 0) use (&$findLeak, $obj): ?string {
            if (is_string($value)) {
                return str_contains($value, 'SECRET_') ? $value : null;
            }
            if (is_object($value) && $value !== $obj) {
                if ($value instanceof Markup) {
                    return $findLeak((string)$value);
                }
                if (!$value instanceof Traversable) {
                    return $value instanceof DateTimeInterface ? null : $value::class;
                }
            }
            if (is_iterable($value) && $depth < 5) {
                foreach ($value as $k => $item) {
                    if ($leak = $findLeak($k) ?? $findLeak($item, $depth + 1)) {
                        return $leak;
                    }
                }
            }
            return null;
        };
        $fingerprint = function (mixed $value) use (&$fingerprint): string {
            if (is_array($value)) {
                return '[' . implode(',', array_map(fn ($k): string => "$k:" . $fingerprint($value[$k]), array_keys($value))) . ']';
            }
            return is_object($value) ? 'object#' . spl_object_id($value) : var_export($value, true);
        };

        $failures = [];
        $checker = $twig->getExtension(SandboxExtension::class)->getChecker();
        $checker->setSandboxed(true);

        try {
            $callables = [
                ...array_map(fn ($name): array => ['filter', $name, $twig->getFilter($name)], array_unique($config['allowedFilters'])),
                ...array_map(fn ($name): array => ['function', $name, $twig->getFunction($name)], array_unique($config['allowedFunctions'])),
            ];

            foreach ($callables as [$type, $name, $callable]) {
                if (!$callable) {
                    continue;
                }

                $fn = $callable->getCallable();
                if (is_array($fn) && is_string($fn[0]) && !(new ReflectionMethod($fn[0], $fn[1]))->isStatic()) {
                    // Twig calls non-static callbacks on the class’s runtime, e.g. EscaperRuntime::escape()
                    $fn = [$twig->getRuntime($fn[0]), $fn[1]];
                }

                $call = function (mixed ...$args) use ($callable, $fn, $twig): mixed {
                    $prefix = array_filter([
                        $callable->needsCharset() ? ['UTF-8'] : null,
                        $callable->needsEnvironment() ? [$twig] : null,
                        $callable->needsContext() ? [[]] : null,
                        $callable->needsIsSandboxed() ? [true] : null,
                    ]);
                    try {
                        return $fn(...array_merge(...$prefix), ...$args);
                    } catch (Throwable) {
                        return 'error';
                    }
                };

                foreach ($inputs as $i => $input) {
                    foreach ($argSets as $j => $args) {
                        if ($leak = $findLeak($call($input, ...$args))) {
                            $failures["$type $name"] ??= "input $i, args $j: $leak";
                        }
                    }

                    // The result must not depend on whether a value matches a secret
                    foreach ($secrets as $key => $secret) {
                        [$a, $b, $c] = array_map(fn ($value): string => $fingerprint($call($input, $key, $value)), [$secret, 'SECRET_X', 'SECRET_Y']);
                        if ($b === $c && $a !== $b) {
                            $failures["$type $name"] ??= "input $i: reveals whether \"$key\" matches";
                        }
                    }
                }
            }
        } finally {
            $checker->setSandboxed(false);
        }

        self::assertSame([], $failures);
    }

    /**
     * Passing a single non-traversable object to an array filter in the sandbox must not enumerate its public
     * properties, while legitimate array filter usages still work.
     */
    public function testSandboxedArrayFiltersWork(): void
    {
        Craft::$app->getConfig()->getGeneral()->enableTwigSandbox = true;
        $obj = new stdClass();
        $obj->secret = 'shh';

        self::assertSame('ok', $this->view->renderSandboxedString(
            "{{ obj|column(v => v is same as('shh') ? 'leaked' : 'ok')|join }}",
            ['obj' => $obj],
        ));

        // Comparisons that don’t cast objects to strings still work with objects that can’t be strings
        $stringable = new class() {
            public function __toString(): string
            {
                return 'shh';
            }
        };
        self::assertSame('0|1', $this->view->renderSandboxedString(implode('|', [
            "{{ [1]|where(v => stringable, 'shh', true)|length }}",
            '{{ [1]|where(v => stringable)|length }}',
        ]), ['stringable' => $stringable]));

        self::assertSame('x,y|1,2|1|2,4|x,y', $this->view->renderSandboxedString(implode('|', [
            "{{ [{a: 'x'}, {a: 'y'}]|index('a')|keys|join(',') }}",
            "{{ [{a: 2}, {a: 1}]|multisort('a')|column('a')|join(',') }}",
            "{{ [{a: 1}, {a: 2}]|where(i => i.a, 2)|length }}",
            "{{ [[1, 2], [3, 4]]|column(1)|join(',') }}",
            "{{ [{a: 'x'}, {a: 'y'}, {a: 'x'}]|group('a')|keys|join(',') }}",
        ])));
        self::assertSame('x', $this->view->renderSandboxedString("{{ [{a: 'x'}]|group('a')|keys|first }}", templateMode: View::TEMPLATE_MODE_CP));

        // Twig allows offset reads on its array-like classes, e.g. `row[0]`
        self::assertSame('7,8|1|7', $this->view->renderSandboxedString(implode('|', [
            "{{ rows|column(0)|join(',') }}",
            '{{ rows|where(0, 8)|length }}',
            '{{ rows|index(0)|keys|first }}',
        ]), ['rows' => [new ArrayObject([7]), new ArrayObject([8])]]));
    }

    public function testHashFilter(): void
    {
        $this->testRenderResult(
            Craft::$app->getSecurity()->hashData('test'),
            '{{ "test"|hash }}'
        );

        $this->testRenderResult(
            '098f6bcd4621d373cade4e832627b4f6',
            '{{ "test"|hash("md5") }}'
        );

        $this->testRenderResult(
            '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08',
            '{{ "test"|hash("sha256") }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testIndexOfFilter(): void
    {
        $array = new ArrayObject(['John', 'Smith']);

        $this->testRenderResult(
            '3',
            '{{ "Im a string"|indexOf("a") }}'
        );

        $this->testRenderResult(
            '1',
            '{{ [2, 3, 4, 5]|indexOf(3) }}'
        );

        $this->testRenderResult(
            '1',
            '{{ array|indexOf("Smith") }}',
            ['array' => $array]
        );

        $this->testRenderResult(
            '-1',
            '{{ array|indexOf("Doe") }}',
            ['array' => $array]
        );
    }

    public function testLiteralFilter(): void
    {
        $this->testRenderResult(
            '\\*foo\\*',
            '{{ "*foo*"|literal }}'
        );
        $this->testRenderResult(
            '\\Or Jazz',
            '{{ "Or Jazz"|literal }}'
        );
    }

    public function testMarkdownFilter(): void
    {
        $this->testRenderResult(
            "<p><strong>Hello</strong></p>\n",
            '{{ "**Hello**"|md }}'
        );

        $this->testRenderResult(
            "<p><strong>Hello</strong></p>\n",
            '{{ "**Hello**"|markdown }}'
        );

        $this->testRenderResult(
            '<strong>Hello</strong>',
            '{{ "**Hello**"|md(inlineOnly=true) }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    #[DataProvider('addressFilterDataProvider')]
    public function testAddressFilter(string $renderString, array $variables, string $expected): void
    {
        $this->testRenderResult($expected, $renderString, $variables);
    }

    public static function addressFilterDataProvider(): array
    {
        return [
            ['{{ myAddress|address }}', ['myAddress' => Craft::createObject(Address::class, ['config' => ['attributes' => ['addressLine1' => '1 Main Stree', 'postalCode' => '12345', 'countryCode' => 'US', 'administrativeArea' => 'OR']]])], '<p translate="no">
<span class="address-line1">1 Main Stree</span><br>
<span class="administrative-area">OR</span> <span class="postal-code">12345</span><br>
<span class="country">United States</span>
</p>'],
            ['{{ myAddress|address }}', ['myAddress' => null], ''],
        ];
    }

    public function testMergeFilter(): void
    {
        $this->testRenderResult(
            'foo bar baz',
            '{{ ["foo"]|merge(["bar", "baz"])|join(" ") }}'
        );

        $this->testRenderResult(
            '{"f":"foo","b":["baz"]}',
            '{{ {f: "foo", b: ["bar"]}|merge({b: ["baz"]})|json_encode }}'
        );

        $this->testRenderResult(
            '{"f":"foo","b":["bar","baz"]}',
            '{{ {f: "foo", b: ["bar"]}|merge({b: ["baz"]}, recursive=true)|json_encode }}'
        );
    }

    public function testMultisortFilter(): void
    {
        $this->testRenderResult(
            'bar baz foo',
            '{{ [{k:"foo"},{k:"bar"},{k:"baz"}]|multisort("k")|column("k")|join(" ") }}'
        );
    }

    public function testCurrencyFilter(): void
    {
        $this->testRenderResult(
            '',
            '{{ null|currency }}'
        );

        $this->testRenderResult(
            '$299.00',
            '{{ 299|currency }}'
        );

        $this->testRenderResult(
            '$299',
            '{{ 299|currency(stripZeros=true) }}'
        );

        // |currency should swallow the InvalidArgumentException here
        $this->testRenderResult(
            'foo',
            '{{ "foo"|currency }}'
        );
    }

    public function testFilesizeFilter(): void
    {
        $this->testRenderResult(
            '',
            '{{ null|filesize }}'
        );

        $this->testRenderResult(
            '1 KB',
            '{{ 1000|filesize }}'
        );

        // |filesize should swallow the InvalidArgumentException here
        $this->testRenderResult(
            'foo',
            '{{ "foo"|filesize }}'
        );
    }

    public function testNumberFilter(): void
    {
        $this->testRenderResult(
            '',
            '{{ null|number }}'
        );

        $this->testRenderResult(
            '1,000',
            '{{ 1000|number }}'
        );

        $this->testRenderResult(
            '1,000.00',
            '{{ 1000|number(decimals=2) }}'
        );

        $this->testRenderResult(
            '1 000,00',
            '{{ 1000|number(decimals=2, locale="fr") }}',
        );

        // |number should swallow the InvalidArgumentException here
        $this->testRenderResult(
            'foo',
            '{{ "foo"|number }}'
        );
    }

    public function testPercentageFilter(): void
    {
        $this->testRenderResult(
            '',
            '{{ null|percentage }}'
        );

        $this->testRenderResult(
            '80%',
            '{{ 0.8|percentage }}'
        );

        $this->testRenderResult(
            '80.0%',
            '{{ 0.8|percentage(decimals=1) }}'
        );

        // |percentage should swallow the InvalidArgumentException here
        $this->testRenderResult(
            'foo',
            '{{ "foo"|percentage }}'
        );
    }

    public function testWidontFilter(): void
    {
        $this->testRenderResult('foo bar&nbsp;baz', '{{ "foo bar baz"|widont }}');
    }

    public function testDefaultFilter(): void
    {
        $this->testRenderResult('default', '{{ foo|default("default") }}');

        $this->testRenderResult('default', '{{ foo|default("default") }}', [
            'foo' => new class() implements IteratorAggregate {
                public function __toString(): string
                {
                    return 'foo';
                }
                public function getIterator(): Traversable
                {
                    return new ArrayIterator([]);
                }
            },
        ]);

        $this->testRenderResult('foo', '{{ foo|default("default") }}', [
            'foo' => new class() implements IteratorAggregate {
                public function __toString(): string
                {
                    return 'foo';
                }
                public function getIterator(): Traversable
                {
                    return new ArrayIterator([1, 2, 3]);
                }
            },
        ]);

        $this->testRenderResult('foo', '{{ foo|default("default") }}', [
            'foo' => new class() extends Model {
                public function __toString(): string
                {
                    return 'foo';
                }
            },
        ]);
    }

    public function testCloneFunction(): void
    {
        $this->testRenderResult(
            'yes',
            '{% set q2 = clone(q) %}{{ q2.sectionId == q.sectionId and q2 is not same as(q) ? "yes" : "no" }}',
            [
                'q' => Entry::find()->sectionId(10),
            ]
        );
    }

    #[DataProvider('createFunctionDataProvider')]
    public function testCreateFunction(bool $allowed, string $class): void
    {
        if (!class_exists($class) && !interface_exists($class)) {
            self::markTestSkipped(sprintf("%s isn't available in this environment.", $class));
        }

        if (!$allowed) {
            $this->expectException(RuntimeError::class);
            $this->expectExceptionMessage(sprintf('create() cannot be used to create instances of %s.', $class));
        }

        $result = trim($this->view->renderTemplate('create.twig', ['class' => $class], View::TEMPLATE_MODE_SITE));

        if ($allowed) {
            self::assertSame('created', $result);
        }
    }

    public static function createFunctionDataProvider(): array
    {
        return [
            // Ordinary classes remain creatable.
            'Craft model' => [true, FieldLayout::class],
            'craft\helpers class' => [true, StringHelper::class],
            // The read gadget from the report: not on the denylist by class or by the
            // Spl*/*Iterator name patterns, so it was reachable despite GHSA-957r-qf9p-67xw.
            'DOMDocument (reported bypass)' => [false, 'DOMDocument'],
            // Pre-existing denylist entries.
            'SplFileObject' => [false, 'SplFileObject'],
            'SimpleXMLElement' => [false, SimpleXMLElement::class],
            'DirectoryIterator' => [false, DirectoryIterator::class],
            'AttributeTypecastBehavior' => [false, \yii\behaviors\AttributeTypecastBehavior::class],
            // Newly added denylist entries.
            'XMLReader' => [false, \XMLReader::class],
            'XSLTProcessor' => [false, \XSLTProcessor::class],
            'SoapClient' => [false, \SoapClient::class],
            \GuzzleHttp\Client::class => [false, \GuzzleHttp\Client::class],
            'PDO' => [false, \PDO::class],
            'mysqli' => [false, \mysqli::class],
            'ReflectionClass (via the Reflector interface)' => [false, \ReflectionClass::class],
            'ReflectionMethod (via the Reflector interface)' => [false, \ReflectionMethod::class],
            // Only present when the optional imagick extension is installed; skipped
            // otherwise (see the class_exists() guard above).
            'Imagick' => [false, \Imagick::class],
            // Phar/PharData aren't listed explicitly: they extend RecursiveDirectoryIterator,
            // which extends FilesystemIterator, which extends DirectoryIterator, so is_a()'s
            // ancestry walk already denies them via the DirectoryIterator entry above.
            'PharData (via DirectoryIterator ancestry)' => [false, \PharData::class],
            // File-writing classes
            'XMLWriter' => [false, \XMLWriter::class],
            'ZipArchive' => [false, \ZipArchive::class],
            'SQLite3' => [false, \SQLite3::class],
            // *Iterator classes
            'ArrayIterator' => [false, \ArrayIterator::class],
        ];
    }

    #[DataProvider('createFunctionInStringTemplateDataProvider')]
    public function testCreateFunctionInStringTemplate(callable $render): void
    {
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('create() cannot be used in string or object templates.');
        $render($this->view);
    }

    public static function createFunctionInStringTemplateDataProvider(): array
    {
        $create = '{{ create("stdClass") ? "created" : "not created" }}';

        return [
            'renderString()' => [
                fn (View $view): string => $view->renderString($create),
            ],
            'renderSandboxedString() with the sandbox disabled' => [
                function (View $view) use ($create): void {
                    $generalConfig = Craft::$app->getConfig()->getGeneral();
                    $generalConfig->enableTwigSandbox = false;
                    try {
                        $view->renderSandboxedString($create);
                    } finally {
                        $generalConfig->enableTwigSandbox = true;
                    }
                },
            ],
            'renderObjectTemplate()' => [
                fn (View $view): string => $view->renderObjectTemplate($create, new stdClass()),
            ],
            'renderObjectTemplate() with XMLWriter' => [
                fn (View $view): string => $view->renderObjectTemplate('{% set w = create("XMLWriter") %}', new stdClass()),
            ],
            'renderObjectTemplate() with a config array' => [
                fn (View $view): string => $view->renderObjectTemplate('{{ create({class: "stdClass"}) ? "created" }}', new stdClass()),
            ],
            'file template included from a string template' => [
                fn (View $view): string => $view->renderString('{% include "create.twig" %}', ['class' => stdClass::class], View::TEMPLATE_MODE_SITE),
            ],
            'object template nested in a string template' => [
                fn (View $view): string => $view->renderString('{{ view.renderObjectTemplate(t, o) }}', [
                    'view' => $view,
                    't' => $create,
                    'o' => new stdClass(),
                ]),
            ],
        ];
    }

    public function testCreateFunctionAfterStringTemplate(): void
    {
        try {
            $this->view->renderObjectTemplate('{{ create("stdClass") }}', new stdClass());
        } catch (RuntimeError) {
        }

        self::assertFalse($this->view->getIsRenderingStringTemplate());
        self::assertSame('created', trim($this->view->renderTemplate('create.twig', ['class' => stdClass::class], View::TEMPLATE_MODE_SITE)));
    }

    public function testDataUrlFunction(): void
    {
        $path = '@root/.github/workflows/ci.yml';
        $dataUrl = $this->view->renderString('{{ dataUrl(path) }}', ['path' => $path]);
        self::assertStringStartsWith('data:application/x-yaml;base64,', $dataUrl);
    }

    public function testEncodeUrlFunction(): void
    {
        $this->testRenderResult(
            'https://domain/fr/offices/gen%C3%AAve',
            '{{ encodeUrl("https://domain/fr/offices/genêve") }}',
        );
    }

    public function testExpressionFunction(): void
    {
        $this->testRenderResult(
            'Im an expression | var | Im an expression',
            '{% set expression =  expression("Im an expression", ["var"]) %}{{ expression }} | {{ expression.params[0] }} | {{ expression.expression }}'
        );
    }

    public function testFieldValueSqlFunction(): void
    {
        $this->tester->haveFixtures([
            'globals' => [
                'class' => GlobalSetFixture::class,
            ],
        ]);

        $entryType = Craft::$app->getEntries()->getEntryTypeByHandle('test1');
        $field = $entryType->getFieldLayout()->getFieldByHandle('plainTextField');
        $valueSql = $field->getValueSql();
        $this->testRenderResult(
            $valueSql,
            "{{ fieldValueSql(entryType('test1'), 'plainTextField') }}"
        );
    }

    public function testGqlFunction(): void
    {
        $this->testRenderResult(
            '{"data":{"ping":"pong"}}',
            '{{ gql("{ping}")|json_encode }}'
        );
    }

    public function testPluginFunction(): void
    {
        $this->testRenderResult(
            'invalid',
            '{{ plugin("no-a-real-plugin") is same as(null) ? "invalid" }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testShuffleFunction(): void
    {
        $array = [
            0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l', 'm',
            'n', 'o', 'p', 'q', 'r', 's', 't', 'u', 'v', 'w', 'x', 'y', 'z',
        ];

        $this->testRenderResult(
            'yes',
            '{{ array != shuffle(array) or array != shuffle(array) ? "yes" : "no" }}',
            ['array' => $array]
        );

        $this->testRenderResult(
            'yes',
            '{{ array != shuffle(array) or array != shuffle(array) ? "yes" : "no" }}',
            [
                'array' => new ArrayObject($array),
            ]
        );
    }

    public function testSvgFunction(): void
    {
        $path = dirname(__DIR__, 3) . '/_data/assets/files/craft-logo.svg';
        $contents = file_get_contents($path);

        $svg = $this->view->renderString('{{ svg(path) }}', ['path' => $path]);
        self::assertStringStartsWith('<svg', $svg);
        self::assertStringContainsString('id="Symbols"', $svg);

        $svg = $this->view->renderString('{{ svg(contents) }}', ['contents' => $contents]);
        self::assertStringStartsWith('<svg', $svg);
        self::assertRegExp('/id="\w+\-Symbols"/', $svg);

        $svg = $this->view->renderString('{{ svg(contents, namespace=false) }}', ['contents' => $contents]);
        self::assertStringStartsWith('<svg', $svg);
        self::assertStringContainsString('id="Symbols"', $svg);

        // deprecated
        $svg = $this->view->renderString('{{ svg(contents, class="foobar") }}', ['contents' => $contents]);
        self::assertStringContainsString('class="foobar"', $svg);
    }

    public function testTagFunction(): void
    {
        $this->testRenderResult(
            '<p>Hello</p>',
            '{{ tag("p", "Hello") }}'
        );

        $this->testRenderResult(
            '<p>&lt;script&gt;alert(&#039;Hello&#039;);&lt;/script&gt;</p>',
            '{{ tag("p", "<script>alert(\'Hello\');</script>") }}'
        );

        $this->testRenderResult(
            '<p class="foo">Hello</p>',
            '{{ tag("p", {text: "Hello", class: "foo"}) }}'
        );

        $this->testRenderResult(
            '<p>&lt;script&gt;alert(&#039;Hello&#039;);&lt;/script&gt;</p>',
            '{{ tag("p", {text: "<script>alert(\'Hello\');</script>"}) }}'
        );

        $this->testRenderResult(
            "<p><script>alert('Hello');</script></p>",
            '{{ tag("p", {html: "<script>alert(\'Hello\');</script>"}) }}'
        );
    }

    public function testHeadingFunctions(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->testRenderResult(
                "<h$i>Hello</h$i>",
                "{{ heading($i, 'Hello') }}"
            );
            $this->testRenderResult(
                "<h$i>Hello</h$i>",
                "{{ h($i, 'Hello') }}"
            );
            $this->testRenderResult(
                "<h$i>Hello</h$i>",
                "{{ h$i('Hello') }}"
            );
        }

        $this->testRenderResult(
            '<h1>&lt;script&gt;alert(&#039;Hello&#039;);&lt;/script&gt;</h1>',
            '{{ h1("<script>alert(\'Hello\');</script>") }}'
        );

        $this->testRenderResult(
            '<h1 class="foo">Hello</h1>',
            '{{ h1({text: "Hello", class: "foo"}) }}'
        );

        $this->testRenderResult(
            '<h1>&lt;script&gt;alert(&#039;Hello&#039;);&lt;/script&gt;</h1>',
            '{{ h1({text: "<script>alert(\'Hello\');</script>"}) }}'
        );

        $this->testRenderResult(
            "<h1><script>alert('Hello');</script></h1>",
            '{{ h1({html: "<script>alert(\'Hello\');</script>"}) }}'
        );

        self::expectException(RuntimeError::class);
        $this->view->renderString("{{ heading(7, 'Hello') }}");
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testCsrfInputFunction(): void
    {
        Craft::$app->getConfig()->getGeneral()->enableCsrfProtection = true;
        $this->testRenderResult(
            '<input type="hidden" name="CRAFT_CSRF_TOKEN" value="' . Craft::$app->getRequest()->getCsrfToken() . '">',
            '{{ csrfInput() }}'
        );

        // Custom name - just to be sure.
        Craft::$app->getRequest()->csrfParam = 'HACKER_POOF';
        $this->testRenderResult(
            '<input type="hidden" name="HACKER_POOF" value="' . Craft::$app->getRequest()->getCsrfToken() . '">',
            '{{ csrfInput() }}'
        );

        // Tokens are never checked in origin-only mode
        Craft::$app->getConfig()->getGeneral()->csrfOriginOnly = true;
        try {
            $this->testRenderResult('', '{{ csrfInput() }}');
        } finally {
            Craft::$app->getConfig()->getGeneral()->csrfOriginOnly = false;
        }
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     * @throws Exception
     * @throws InvalidConfigException
     */
    public function testRedirectInputFunction(): void
    {
        $this->testRenderResult(
            '<input type="hidden" name="redirect" value="' . Craft::$app->getSecurity()->hashData('A URL') . '">',
            '{{ redirectInput("A URL") }}'
        );

        $this->testRenderResult(
            '<input type="hidden" name="redirect" value="' . Craft::$app->getSecurity()->hashData('A URL WITH CHARS !@#$%^*()😋') . '">',
            '{{ redirectInput("A URL WITH CHARS !@#$%^*()😋") }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testActionInputFunction(): void
    {
        $this->testRenderResult(
            '<input type="hidden" name="action" value="A URL">',
            '{{ actionInput("A URL") }}'
        );

        $this->testRenderResult(
            '<input type="hidden" name="action" value="A URL WITH CHARS !@#$%^&amp;*()😋">',
            '{{ actionInput("A URL WITH CHARS !@#$%^&*()😋") }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testRenderObjectTemplateFunction(): void
    {
        // This is some next level inception stuff IMO.....
        $this->testRenderResult(
            'John',
            '{{ renderObjectTemplate("{{ object.firstName}}", {firstName: "John"}) }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testGetenvFunction(): void
    {
        $this->testRenderResult(
            'Craft CMS | info@craftcms.com',
            '{{ getenv("FROM_EMAIL_NAME") }} | {{ getenv("FROM_EMAIL_ADDRESS") }}'
        );
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testParseEnvFunction(): void
    {
        $this->testRenderResult(
            'Craft CMS',
            '{{ parseEnv("$FROM_EMAIL_NAME") }}'
        );

        $this->testRenderResult(
            'FROM_EMAIL_NAME',
            '{{ parseEnv("FROM_EMAIL_NAME") }}'
        );
    }

    #[DataProvider('collectFunctionDataProvider')]
    public function testCollectFunction(string $expectedClass, array $items): void
    {
        $this->testRenderResult(
            $expectedClass,
            "{{ className(collect(items)) }}",
            ['items' => $items],
        );
    }

    public static function collectFunctionDataProvider(): array
    {
        $entry = new Entry();

        return [
            [Collection::class, []],
            [Collection::class, ['foo']],
            [Collection::class, [$entry, 'foo']],
            [ElementCollection::class, [$entry]],
        ];
    }

    public function testSwitchTag(): void
    {
        $vars = [
            'foo' => 'foo',
            'bar' => 'bar or baz',
            'baz' => 'bar or baz',
            'qux' => 'qux or quux or corge',
            'quux' => 'qux or quux or corge',
            'corge' => 'qux or quux or corge',
            'xyz' => 'default',
        ];

        $template = <<<EOL
{%- switch var -%}
  {%- case 'foo' -%}
    foo
  {%- case 'bar' or 'baz' -%}
    bar or baz
  {%- case 'qux' or 'quux' or 'corge' -%}
    qux or quux or corge
  {%- default -%}
    default
{%- endswitch -%}
EOL;

        foreach ($vars as $var => $expected) {
            $this->testRenderResult(
                $expected,
                $template,
                ['var' => $var],
            );
        }
    }

    public function testRenderTag(): void
    {
        $template = '{{ name }}:{{ foo ?? "-" }}:{{ bar ?? "-" }}';
        $a = $this->renderable('a', $template);
        $b = $this->renderable('b', $template);
        $c = $this->renderable('c', $template);
        $vars = [
            'one' => $a,
            'array' => [$a, $b, $c],
            'collection' => Collection::make([$a, $b, $c]),
            'foo' => 'F',
        ];

        // individual objects
        $this->testRenderResult('a:F:-', '{% render one %}', $vars);
        $this->testRenderResult('a:F:B', '{% render one with {bar: "B"} %}', $vars);
        $this->testRenderResult('a:-:-', '{% render one only %}', $vars);
        $this->testRenderResult('a:-:B', '{% render one with {bar: "B"} only %}', $vars);

        // arrays
        $this->testRenderResult("a:F:-\nb:F:-\nc:F:-", '{% render array %}', $vars);
        $this->testRenderResult("a:F:B\nb:F:B\nc:F:B", '{% render array with {bar: "B"} %}', $vars);
        $this->testRenderResult("a:-:-\nb:-:-\nc:-:-", '{% render array only %}', $vars);
        $this->testRenderResult("a:-:B\nb:-:B\nc:-:B", '{% render array with {bar: "B"} only %}', $vars);
        $this->testRenderResult("a:F:-\nb:F:-", '{% render [one, array[1]] %}', $vars);
        $this->testRenderResult('', '{% render [] %}', $vars);

        // collections
        $this->testRenderResult("a:F:-\nb:F:-\nc:F:-", '{% render collection %}', $vars);
        $this->testRenderResult("a:F:B\nb:F:B\nc:F:B", '{% render collection with {bar: "B"} %}', $vars);
        $this->testRenderResult("a:-:-\nb:-:-\nc:-:-", '{% render collection only %}', $vars);
        $this->testRenderResult("a:-:B\nb:-:B\nc:-:B", '{% render collection with {bar: "B"} only %}', $vars);
        $this->testRenderResult("b:F:-\nc:F:-", '{% render collection.slice(1) %}', $vars);
        $this->testRenderResult("a:-:B\nb:-:B\nc:-:B", '{{ collection.render({bar: "B"}) }}', $vars);

        // null
        $this->testRenderResult('', '{% render null %}', $vars);

        // non-renderable items
        $this->expectException(RuntimeError::class);
        $this->view->renderString('{% render [one, "foo"] %}', $vars);
    }

    public function testRenderTagLoop(): void
    {
        $template = '{{ name }}:{{ loop.index }}/{{ loop.length }}:{{ loop.index0 }}:{{ loop.revindex }}:{{ loop.revindex0 }}:{{ loop.first ? "first" }}{{ loop.last ? "last" }}:{{ loop.parent.foo ?? "-" }}';
        $a = $this->renderable('a', $template);
        $b = $this->renderable('b', $template);
        $c = $this->renderable('c', $template);
        $expected = implode("\n", [
            'a:1/3:0:3:2:first:F',
            'b:2/3:1:2:1::F',
            'c:3/3:2:1:0:last:F',
        ]);
        $vars = [
            'array' => [$a, $b, $c],
            'collection' => Collection::make([$a, $b, $c]),
            'foo' => 'F',
        ];

        $this->testRenderResult($expected, '{% render array %}', $vars);
        $this->testRenderResult($expected, '{% render collection %}', $vars);
        $this->testRenderResult($expected, '{{ collection.render({foo: "F"}) }}', $vars);

        // non-sequential keys
        $this->testRenderResult($expected, '{% render {x: array[0], y: array[1], z: array[2]} %}', $vars);

        // `loop` still works with `only`, but `loop.parent` won't have the context
        $this->testRenderResult('a:1/1:0:1:0:firstlast:-', '{% render [array[0]] only %}', $vars);

        // single item
        $this->testRenderResult('a:1/1:0:1:0:firstlast:F', '{% render [array[0]] %}', $vars);

        // within a {% for %} loop, rendered objects get their own `loop` variable, and the outer loop is available
        // via `loop.parent.loop`
        $inner = $this->renderable('i', '{{ name }}{{ loop.index }}/{{ loop.parent.loop.index }}');
        $this->testRenderResult(
            "i1/1\ni2/1\ni1/2\ni2/2",
            '{% for x in 1..2 %}{% render items %}{% if not loop.last %}{{ "\n" }}{% endif %}{% endfor %}',
            ['items' => [$inner, $inner]],
        );

        // a `loop` variable passed via `with` is left alone
        $custom = $this->renderable('a', '{{ name }}:{{ loop }}');
        $this->testRenderResult('a:custom', '{% render [obj] with {loop: "custom"} %}', ['obj' => $custom]);
        $this->testRenderResult('a:custom', '{% render [obj] with {loop: "custom"} only %}', ['obj' => $custom]);
        $this->testRenderResult(
            'a:custom',
            '{% for x in 1..1 %}{% render [obj] with {loop: "custom"} %}{% endfor %}',
            ['obj' => $custom],
        );

        // ...whereas `loop` variables in the context are replaced
        $this->testRenderResult('a1/1', '{% render [obj] %}', [
            'obj' => $this->renderable('a', '{{ name }}{{ loop.index }}/{{ loop.length }}'),
            'loop' => 'context',
        ]);

        // the same goes for Template::render()
        self::assertSame('a:custom', (string)TemplateHelper::render([$custom], ['loop' => 'custom']));
        self::assertSame('a1/1', (string)TemplateHelper::render(
            [$this->renderable('a', '{{ name }}{{ loop.index }}/{{ loop.length }}')],
            context: ['loop' => 'context'],
        ));

        // individual objects rendered within a {% for %} loop get its `loop` variable
        $this->testRenderResult(
            implode("\n", [
                'a:1/3:0:3:2:first:F',
                'b:2/3:1:2:1::F',
                'c:3/3:2:1:0:last:F',
            ]),
            '{% for obj in array %}{% render obj %}{% if not loop.last %}{{ "\n" }}{% endif %}{% endfor %}',
            $vars,
        );

        // ...unless `only` is used
        $loopCheck = $this->renderable('a', '{{ loop is defined ? "yes" : "no" }}');
        $this->testRenderResult('yes,no', '{% for i in 1..1 %}{% render one %},{% render one only %}{% endfor %}', [
            'one' => $loopCheck,
        ]);

        // individual objects rendered outside of a {% for %} loop don’t get a `loop` variable
        $this->testRenderResult('no', '{% render one %}', [
            'one' => $loopCheck,
        ]);
    }

    private function renderable(string $name, string $template): Renderable
    {
        return new class($name, $template) implements Renderable {
            public function __construct(
                public string $name,
                private readonly string $template,
            ) {
            }

            public function render(array $variables = []): Markup
            {
                $output = Craft::$app->getView()->renderString($this->template, array_merge($variables, [
                    'name' => $this->name,
                ]));
                return new Markup($output, Craft::$app->charset);
            }
        };
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    protected function testRenderResult(
        string $expectedString,
        string $renderString,
        array $variables = [],
        string $templateMode = View::TEMPLATE_MODE_SITE,
    ): void {
        $result = $this->view->renderString($renderString, $variables, $templateMode);
        self::assertSame(
            $expectedString,
            $result
        );
    }

    protected function _before(): void
    {
        parent::_before();

        $this->view = Craft::$app->getView();
    }
}
