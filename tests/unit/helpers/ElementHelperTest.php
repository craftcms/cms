<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\helpers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\errors\OperationAbortedException;
use craft\helpers\ElementHelper;
use craft\test\mockclasses\elements\ExampleElement;
use craft\test\TestCase;
use craft\web\twig\CpExtension;
use craft\web\twig\GlobalsExtension;
use craft\web\View;
use crafttests\fixtures\EntryFixture;
use DateTime;
use DateTimeZone;
use Exception;
use ReflectionProperty;
use Twig\Extension\CoreExtension;
use UnitTester;

/**
 * Class ElementHelperTest.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class ElementHelperTest extends TestCase
{
    protected UnitTester $tester;

    #[DataProvider('generateSlugDataProvider')]
    public function testGenerateSlug(string $expected, string $input, ?bool $ascii = null, ?string $language = null): void
    {
        $glue = Craft::$app->getConfig()->getGeneral()->slugWordSeparator;
        $expected = str_replace('[separator-here]', $glue, $expected);

        self::assertSame($expected, ElementHelper::generateSlug($input, $ascii, $language));
    }

    #[DataProvider('normalizeSlugDataProvider')]
    public function testNormalizeSlug(string $expected, string $slug): void
    {
        $glue = Craft::$app->getConfig()->getGeneral()->slugWordSeparator;
        $expected = str_replace('[separator-here]', $glue, $expected);

        self::assertSame($expected, ElementHelper::normalizeSlug($slug));
    }

    /**
     *
     */
    public function testLowerRemoveFromCreateSlug(): void
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $general->allowUppercaseInSlug = false;

        self::assertSame('word' . $general->slugWordSeparator . 'word', ElementHelper::normalizeSlug('word WORD'));
    }

    #[DataProvider('normalizeSlugRespectsLanguageDataProvider')]
    public function testNormalizeSlugRespectsLanguage(string $expected, string $slug, ?string $language): void
    {
        // The slug can only get lowercased if uppercase characters aren't allowed
        $general = Craft::$app->getConfig()->getGeneral();
        $general->allowUppercaseInSlug = false;

        self::assertSame($expected, ElementHelper::normalizeSlug($slug, $language));
    }

    #[DataProvider('isTempSlugDataProvider')]
    public function testIsTempSlug(bool $expected, ?string $slug): void
    {
        self::assertSame($expected, ElementHelper::isTempSlug($slug));
    }

    #[DataProvider('doesUriHaveSlugTagDataProvider')]
    public function testDoesUriFormatHaveSlugTag(bool $expected, string $uriFormat): void
    {
        self::assertSame($expected, ElementHelper::doesUriFormatHaveSlugTag($uriFormat));
    }

    /**
     * @throws OperationAbortedException
     */
    #[DataProvider('setUniqueUriDataProvider')]
    public function testSetUniqueUri(array $expected, array $config): void
    {
        $this->tester->haveFixtures([
            'entries' => [
                'class' => EntryFixture::class,
            ],
        ]);

        $example = new ExampleElement($config);
        ElementHelper::setUniqueUri($example);

        foreach ($expected as $key => $res) {
            self::assertSame($res, $example->$key);
        }
    }

    public function testSetUniqueUriRendersDatesInTheSystemTimeZone(): void
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $oldConfigTimeZone = $generalConfig->timezone;
        $oldTimeZone = Craft::$app->getTimeZone();
        $formatter = Craft::$app->getFormatter();
        $oldFormatterTimeZone = $formatter->timeZone;
        $view = Craft::$app->getView();
        $oldTemplateMode = $view->getTemplateMode();
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
        $core = $view->getTwig()->getExtension(CoreExtension::class);
        $oldTwigTimeZone = $core->getTimezone();

        // Control panel requests use the user’s preferred time zone, a day ahead of the system’s here
        $generalConfig->timezone = 'America/Los_Angeles';
        Craft::$app->setTimeZone('Pacific/Kiritimati');
        $formatter->timeZone = 'Pacific/Kiritimati';
        $core->setTimezone('Pacific/Kiritimati');

        try {
            $element = new ExampleElement([
                'uriFormat' => 'news/{dateCreated|date("Y/m/d")}/{dateCreated|atom|slice(0, 10)}/{slug}',
                'slug' => 'launch',
                'dateCreated' => (new DateTime('1995-12-10 13:37', new DateTimeZone('America/Los_Angeles')))
                    ->setTimezone(new DateTimeZone('Pacific/Kiritimati')),
            ]);
            ElementHelper::setUniqueUri($element);

            self::assertSame('news/1995/12/10/1995-12-10/launch', $element->uri);
            self::assertSame('Pacific/Kiritimati', Craft::$app->getTimeZone());
            self::assertSame('Pacific/Kiritimati', $formatter->timeZone);
            self::assertSame('Pacific/Kiritimati', $core->getTimezone()->getName());
        } finally {
            $generalConfig->timezone = $oldConfigTimeZone;
            Craft::$app->setTimeZone($oldTimeZone);
            $formatter->timeZone = $oldFormatterTimeZone;
            $core->setTimezone($oldTwigTimeZone);
            $view->setTemplateMode($oldTemplateMode);
        }
    }

    public function testSetUniqueUriCreatesTheSiteTwigEnvironmentInSiteMode(): void
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $oldConfigTimeZone = $generalConfig->timezone;
        $oldTimeZone = Craft::$app->getTimeZone();
        $view = Craft::$app->getView();
        $oldTemplateMode = $view->getTemplateMode();
        $siteTwig = new ReflectionProperty(View::class, '_siteTwig');
        $oldSiteTwig = $siteTwig->getValue($view);

        // A control panel save, by a user whose preferred time zone isn't the system’s, before anything rendered a site template
        $generalConfig->timezone = 'America/Los_Angeles';
        Craft::$app->setTimeZone('Pacific/Kiritimati');
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $siteTwig->setValue($view, null);

        try {
            ElementHelper::setUniqueUri(new ExampleElement(['uriFormat' => 'news/{slug}', 'slug' => 'launch']));

            self::assertSame(View::TEMPLATE_MODE_CP, $view->getTemplateMode());
            self::assertTrue($view->getTwig(View::TEMPLATE_MODE_SITE)->hasExtension(GlobalsExtension::class));
            self::assertFalse($view->getTwig(View::TEMPLATE_MODE_SITE)->hasExtension(CpExtension::class));
        } finally {
            $generalConfig->timezone = $oldConfigTimeZone;
            Craft::$app->setTimeZone($oldTimeZone);
            $view->setTemplateMode($oldTemplateMode);
            $siteTwig->setValue($view, $oldSiteTwig);
        }
    }

    /**
     *
     */
    public function testMaxSlugIncrementDoesntThrow(): void
    {
        $oldValue = Craft::$app->getConfig()->getGeneral()->maxSlugIncrement;
        Craft::$app->getConfig()->getGeneral()->maxSlugIncrement = 0;

        $this->tester->expectThrowable(OperationAbortedException::class, function(): void {
            $el = new ExampleElement(['uriFormat' => 'test/{slug}']);
            ElementHelper::setUniqueUri($el);
        });

        // reset
        Craft::$app->getConfig()->getGeneral()->maxSlugIncrement = $oldValue;
    }

    /**
     *
     */
    public function testMaxLength(): void
    {
        try {
            $el = new ExampleElement([
                'uriFormat' => 'test/{slug}',
                'slug' => 'asdsadsadaasdasdadssssssssssssssssssssssssssssssssssssssssssssssadsasdsdaadsadsasddasadsdasasasdsadsadaasdasdadssssssssssssssssssssssssssssssssssssssssssssssadsasdsdaadsadsasddasadsdasasasdsadsadaasdasdadsssssssssssssssssssssssssssssssssssssssss22ssss',
            ]);
            ElementHelper::setUniqueUri($el);
            $result = true;
        } catch (Exception) {
            $result = false;
        }

        self::assertTrue($result);
    }

    /**
     *
     */
    public function testSetNextOnPrevElement(): void
    {
        $editable = [
            $one = new ExampleElement(['id' => 1]),
            $two = new ExampleElement(['id' => 2]),
            $three = new ExampleElement(['id' => 3]),
        ];

        ElementHelper::setNextPrevOnElements($editable);
        self::assertNull($one->getPrev());

        self::assertSame($two, $one->getNext());
        self::assertSame($two, $three->getPrev());

        self::assertNull($three->getNext());
    }

    #[DataProvider('rootSourceDataProvider')]
    public function testRootSource(string $expected, string $sourceKey): void
    {
        self::assertSame($expected, ElementHelper::rootSourceKey($sourceKey));
    }

    public static function generateSlugDataProvider(): array
    {
        return [
            ['wordWord', 'wordWord'],
            ['word[separator-here]word', 'word word'],
            ['foo[separator-here]0', 'foo 0'],
            ['word', 'word'],
            ['123456789', '123456789'],
            ['abc[separator-here]dfg', 'abc...dfg'],
            ['abc[separator-here]dfg', 'abc...(dfg)'],
            ['A[separator-here]B[separator-here]C', 'A-B-C'], // https://github.com/craftcms/cms/issues/4266
            ['test[separator-here]slug', 'test_slug'],
            ['Audi[separator-here]S8[separator-here]4E[separator-here]2006[separator-here]2010', 'Audi S8 4E (2006-2010)'], // https://github.com/craftcms/cms/issues/4607
            ['こんにちは', 'こんにちは', false], // https://github.com/craftcms/cms/issues/4628
            ['Сертификация', 'Сертификация', false], // https://github.com/craftcms/cms/issues/1535
        ];
    }

    public static function normalizeSlugDataProvider(): array
    {
        return [
            ['wordWord', 'wordWord'],
            ['word[separator-here]word', 'word word'],
            ['foo[separator-here]0', 'foo 0'],
            ['word', 'word'],
            ['123456789', '123456789'],
            ['abc...dfg', 'abc...dfg'],
            ['abc...dfg', 'abc...(dfg)'],
            ['__home__', '__home__'], // https://github.com/craftcms/cms/issues/4096
            ['A-B-C', 'A-B-C'], // https://github.com/craftcms/cms/issues/4266
            ['test_slug', 'test_slug'],
            ['Audi[separator-here]S8[separator-here]4E[separator-here]2006-2010', 'Audi S8 4E (2006-2010)'], // https://github.com/craftcms/cms/issues/4607
            ['こんにちは', 'こんにちは'], // https://github.com/craftcms/cms/issues/4628
            ['Сертификация', 'Сертификация'], // https://github.com/craftcms/cms/issues/1535
        ];
    }

    public static function normalizeSlugRespectsLanguageDataProvider(): array
    {
        return [
            // Turkish lowercases a dotless "I" to a dotless "ı", not "i"
            // (https://github.com/craftcms/cms/discussions/19555)
            ['ıstanbul', 'Istanbul', 'tr'],
            ['istanbul', 'Istanbul', null],
        ];
    }

    public static function isTempSlugDataProvider(): array
    {
        return [
            [false, null],
            [false, ''],
            [false, 'foo'],
            [false, '_temp_foo'],
            [false, 'foo__temp_bar'],
            [true, '__temp_'],
            [true, '__temp_foo'],
            [true, ElementHelper::tempSlug()],
        ];
    }

    public static function doesUriHaveSlugTagDataProvider(): array
    {
        return [
            [false, ''],
            [true, '{slug}'],
            [true, 'entry/slug'],
            [true, 'entry/{slug}'],
            [false, 'entry/{notASlug}'],
            [false, 'entry/{SLUG}'],
            [false, 'entry/data'],
        ];
    }

    public static function setUniqueUriDataProvider(): array
    {
        return [
            [['uri' => null], ['uriFormat' => null]],
            [['uri' => null], ['uriFormat' => '']],
            [['uri' => 'craft'], ['uriFormat' => '{slug}', 'slug' => 'craft']],
            [['uri' => 'test'], ['uriFormat' => 'test/{slug}']],
            [['uri' => 'test/test'], ['uriFormat' => 'test/{slug}', 'slug' => 'test']],
            [['uri' => 'test/tes.!@#$%^&*()_t'], ['uriFormat' => 'test/{slug}', 'slug' => 'tes.!@#$%^&*()_t']],

            // 254 chars.
            [['uri' => 'test/asdsadsadaasdasdadssssssssssssssssssssssssssssssssssssssssssssssadsasdsdaadsadsasddasadsdasasasdsadsadaasdasdadssssssssssssssssssssssssssssssssssssssssssssssadsasdsdaadsadsasddasadsdasasasdsadsadaasdasdadsssssssssssssssssssssssssssssssssssssssssssss'], ['uriFormat' => 'test/{slug}', 'slug' => 'asdsadsadaasdasdadssssssssssssssssssssssssssssssssssssssssssssssadsasdsdaadsadsasddasadsdasasasdsadsadaasdasdadssssssssssssssssssssssssssssssssssssssssssssssadsasdsdaadsadsasddasadsdasasasdsadsadaasdasdadsssssssssssssssssssssssssssssssssssssssssssss']],

            [['uri' => 'some-uri/With--URL--2--2'], ['uriFormat' => 'some-uri/{slug}', 'slug' => 'With--URL--2']],
            [['uri' => 'some-uri/With--URL--1--2'], ['uriFormat' => 'some-uri/{slug}', 'slug' => 'With--URL--1']],
            [['uri' => 'different-uri/With--URL--1'], ['uriFormat' => 'different-uri/{slug}', 'slug' => 'With--URL--1']],
        ];
    }

    public static function rootSourceDataProvider(): array
    {
        return [
            ['foo', 'foo'],
            ['foo', 'foo/bar'],
            ['foo', 'foo/bar/baz'],
        ];
    }
}
