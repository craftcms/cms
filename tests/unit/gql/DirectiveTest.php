<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\config\GeneralConfig;
use craft\elements\Asset;
use craft\gql\base\Directive;
use craft\gql\directives\FormatDateTime;
use craft\gql\directives\Markdown;
use craft\gql\directives\Money;
use craft\gql\directives\StripTags;
use craft\gql\directives\Transform;
use craft\gql\directives\Trim;
use craft\gql\GqlEntityRegistry;
use craft\gql\types\elements\Asset as GqlAssetType;
use craft\gql\types\elements\Entry as GqlEntryType;
use craft\helpers\Gql;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\services\Config;
use craft\test\mockclasses\elements\ExampleElement;
use craft\test\mockclasses\gql\MockDirective;
use craft\test\TestCase;
use DateTime;
use DateTimeZone;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\ResolveInfo;

class DirectiveTest extends TestCase
{
    protected function _before(): void
    {
    }

    protected function _after(): void
    {
    }

    /**
     * Test directives
     *
     * @param mixed $in input
     * @param array $directives an array of directive data as expected by GQL
     * @param string $result expected result
     */
    #[DataProvider('directiveDataProvider')]
    public function testDirectivesBeingApplied(mixed $in, mixed $directiveClass, array $directives, string $result): void
    {
        $this->_registerDirective($directiveClass);

        /** @var GqlEntryType $type */
        $type = $this->make(GqlEntryType::class);
        $element = new ExampleElement();
        $element->someField = $in;

        $fieldNodes = new \ArrayObject([Json::decode('{"directives":[' . implode(',', $directives) . ']}', false)]);

        $resolveInfo = $this->make(ResolveInfo::class, [
            'fieldName' => 'someField',
            'fieldNodes' => $fieldNodes,
        ]);

        self::assertEquals($result, $type->resolveWithDirectives($element, [], null, $resolveInfo));
    }

    /**
     * Test if transform is only correctly applied to URL.
     */
    public function testTransformOnlyUrl(): void
    {
        /** @var Asset $asset */
        $asset = $this->make(Asset::class, [
            'filename' => StringHelper::randomString() . '.jpg',
            'getMimeType' => 'image/jpeg',
        ]);

        /** @var GqlAssetType $type */
        $type = $this->make(GqlAssetType::class);

        $fieldNodes = new \ArrayObject([Json::decode('{"directives":[' . self::_buildDirective(Transform::class, ['width' => 200]) . ']}', false)]);

        $resolveInfo = $this->make(ResolveInfo::class, [
            'fieldName' => 'filename',
            'fieldNodes' => $fieldNodes,
        ]);

        self::assertEquals($asset->getFilename(), $type->resolveWithDirectives($asset, [], null, $resolveInfo));
    }

    /**
     * Test that variables within directives’ list arguments are passed to the directives.
     *
     * @see https://github.com/craftcms/cms/issues/21641
     */
    #[DataProvider('directiveListVariablesDataProvider')]
    public function testDirectiveListVariables(string $allowed, array $variables, string $result): void
    {
        $this->_registerDirective(StripTags::class);

        /** @var OperationDefinitionNode $operation */
        $operation = Parser::parse("query (\$first: String, \$second: String) { someField @stripTags(allowed: $allowed) }")->definitions[0];
        $resolveInfo = $this->make(ResolveInfo::class, [
            'fieldNodes' => $operation->selectionSet->selections,
            'variableValues' => $variables,
        ]);

        self::assertSame($result, Gql::applyDirectives(null, $resolveInfo, '<b>b</b><i>i</i><u>u</u>'));
    }

    public static function directiveListVariablesDataProvider(): array
    {
        return [
            'variable and literal' => ['[$first, "i"]', ['first' => 'b'], '<b>b</b><i>i</i>u'],
            'multiple variables' => ['[$first, $second]', ['first' => 'b', 'second' => 'u'], '<b>b</b>i<u>u</u>'],
            'null and unset variables' => ['[$first, $second, "i"]', ['first' => null], 'b<i>i</i>u'],
        ];
    }

    public static function directiveDataProvider(): array
    {
        $mockDirective = MockDirective::class;
        $formatDateTime = FormatDateTime::class;
        $markDownDirective = Markdown::class;
        $moneyDirective = Money::class;
        $stripTagsDirective = StripTags::class;
        $trimDirective = Trim::class;

        $dateTime = new DateTime('now');

        $dateTimeParameters = [
            ['format' => 'Y-m-d H:i:s', 'timezone' => 'America/New_York'],
            ['format' => DateTime::ATOM, 'timezone' => 'America/New_York'],
            ['format' => DateTime::COOKIE, 'timezone' => 'America/New_York'],
            ['format' => DateTime::COOKIE, 'timezone' => 'America/New_York'],
        ];

        $money = \Money\Money::USD(123456);

        $moneyParameters = [
            ['format' => Money::FORMAT_NUMBER],
            ['format' => Money::FORMAT_NUMBER, 'locale' => 'nl'],
            ['format' => Money::FORMAT_DECIMAL],
            ['format' => Money::FORMAT_STRING],
            ['format' => Money::FORMAT_AMOUNT],
        ];

        return [
            // Mock directive
            ['TestString', $mockDirective, [self::_buildDirective($mockDirective, ['prefix' => 'Foo'])], 'FooTestString'],
            ['TestString', $mockDirective, [self::_buildDirective($mockDirective, ['prefix' => 'Bar']), self::_buildDirective($mockDirective, ['prefix' => 'Foo'])], 'FooBarTestString'],

            // format date time (not as handy as for transform parameters, but still better than duplicating formats.
            [$dateTime, $formatDateTime, [self::_buildDirective($formatDateTime, $dateTimeParameters[0])], $dateTime->setTimezone(new DateTimeZone($dateTimeParameters[0]['timezone']))->format($dateTimeParameters[0]['format'])],
            [$dateTime, $formatDateTime, [self::_buildDirective($formatDateTime, $dateTimeParameters[1])], $dateTime->setTimezone(new DateTimeZone($dateTimeParameters[1]['timezone']))->format($dateTimeParameters[1]['format'])],
            [$dateTime, $formatDateTime, [self::_buildDirective($formatDateTime, $dateTimeParameters[2])], $dateTime->setTimezone(new DateTimeZone($dateTimeParameters[2]['timezone']))->format($dateTimeParameters[2]['format'])],
            [$dateTime, $formatDateTime, [self::_buildDirective($formatDateTime, $dateTimeParameters[3])], $dateTime->setTimezone(new DateTimeZone($dateTimeParameters[3]['timezone']))->format($dateTimeParameters[3]['format'])],
            ['what time is it?', $formatDateTime, [self::_buildDirective($formatDateTime, $dateTimeParameters[2])], 'what time is it?'],

            // format date time with output
            'format-date' => [new DateTime('2026-11-24 13:45:10', new DateTimeZone('UTC')), $formatDateTime, [self::_buildDirective($formatDateTime, ['output' => 'date', 'timezone' => 'UTC'])], '2026-11-24'],
            'format-date-php' => [new DateTime('2026-11-24 03:45:10', new DateTimeZone('UTC')), $formatDateTime, [self::_buildDirective($formatDateTime, ['output' => 'date', 'format' => 'd/m/Y', 'timezone' => 'America/New_York'])], '23/11/2026'],
            'format-time' => [new DateTime('2026-11-24 13:45:10', new DateTimeZone('UTC')), $formatDateTime, [self::_buildDirective($formatDateTime, ['output' => 'time', 'timezone' => 'UTC'])], '13:45:10+00:00'],
            'format-time-php' => [new DateTime('2026-11-24 13:45:10', new DateTimeZone('UTC')), $formatDateTime, [self::_buildDirective($formatDateTime, ['output' => 'time', 'format' => 'H:i', 'timezone' => 'America/New_York'])], '08:45'],
            'format-date-medium' => [new DateTime('2026-11-24 13:45:10', new DateTimeZone('UTC')), $formatDateTime, [self::_buildDirective($formatDateTime, ['output' => 'date', 'format' => 'medium', 'locale' => 'en-US', 'timezone' => 'UTC'])], 'Nov 24, 2026'],
            'format-time-medium' => [new DateTime('2026-11-24 13:45:10', new DateTimeZone('UTC')), $formatDateTime, [self::_buildDirective($formatDateTime, ['output' => 'time', 'format' => 'medium', 'locale' => 'de', 'timezone' => 'UTC'])], '13:45:10'],

            // Markdown
            ['Some *string*', $markDownDirective, [self::_buildDirective($markDownDirective, [])], "<p>Some <em>string</em></p>\n"],

            // Money
            'money-number' => [$money, $moneyDirective, [self::_buildDirective($moneyDirective, $moneyParameters[0])], '1,234.56'],
            'money-number-locale' => [$money, $moneyDirective, [self::_buildDirective($moneyDirective, $moneyParameters[1])], '1.234,56'],
            'money-decimal' => [$money, $moneyDirective, [self::_buildDirective($moneyDirective, $moneyParameters[2])], '1234.56'],
            'money-string' => [$money, $moneyDirective, [self::_buildDirective($moneyDirective, $moneyParameters[3])], '$1,234.56'],
            'money-amount' => [$money, $moneyDirective, [self::_buildDirective($moneyDirective, $moneyParameters[4])], '123456'],

            // Strip tags
            'strip-tags' => ['<p>foo<br>bar</p>', $stripTagsDirective, [self::_buildDirective($stripTagsDirective)], 'foobar'],
            'strip-tags-with-allowed' => ['<p>foo<br>bar</p>', $stripTagsDirective, [self::_buildDirective($stripTagsDirective, ['allowed' => ['br']])], 'foo<br>bar'],

            // Trim
            'trim' => [" \tfoo bar\r\n", $trimDirective, [self::_buildDirective($trimDirective)], 'foo bar'],
        ];
    }

    public static function assetTransformDirectiveDataProvider(): array
    {
        $assetTransform = Transform::class;

        $transformParameters = [
            ['handle' => 'anExampleTransform', 'immediately' => false],
            ['handle' => 'anExampleTransform', 'immediately' => true],
            ['mode' => 'fit', 'width' => 30, 'height' => 40, 'format' => 'png', 'position' => 'top-left', 'interlace' => 'line', 'quality' => 5, 'immediately' => true],
            ['mode' => 'fit', 'width' => 30, 'height' => 40, 'format' => 'png', 'position' => 'top-left', 'interlace' => 'line', 'quality' => 5, 'immediately' => false],
        ];

        // asset transform
        return [
            [$assetTransform, [self::_buildDirective($assetTransform, $transformParameters[0])], $transformParameters[0]],
            [$assetTransform, [self::_buildDirective($assetTransform, $transformParameters[1])], $transformParameters[1]],
            [$assetTransform, [self::_buildDirective($assetTransform, $transformParameters[2])], $transformParameters[2]],
            [$assetTransform, [self::_buildDirective($assetTransform, $transformParameters[3])], $transformParameters[3]],
        ];
    }

    /**
     * Build the JSON string to be used as a directive object
     *
     * @param class-string<Directive> $className
     */
    private static function _buildDirective(string $className, array $arguments = []): string
    {
        $directiveTemplate = '{"name": {"value": "%s"}, "arguments": [%s]}';
        $argumentTemplate = '{"name": {"value":"%s"}, "value": {"value": %s}}';

        $argumentList = [];
        foreach ($arguments as $key => $value) {
            $argumentList[] = sprintf($argumentTemplate, $key, Json::encode($value));
        }

        return sprintf($directiveTemplate, $className::name(), implode(', ', $argumentList));
    }

    /**
     * Register a directive by class name.
     *
     * @param class-string<Directive> $className
     */
    private function _registerDirective(string $className): void
    {
        // Make sure the mock directive is available in the entity registry
        $directiveName = $className::name();

        Craft::$app->set('config', $this->make(Config::class, [
            'getGeneral' => $this->make(GeneralConfig::class, [
                'gqlTypePrefix' => 'test',
            ]),
        ]));

        GqlEntityRegistry::getOrCreate($directiveName, fn () => $className::create());
    }
}
