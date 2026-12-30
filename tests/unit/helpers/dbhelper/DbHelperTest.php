<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\helpers\dbhelper;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\models\UserGroup;
use craft\test\mockclasses\serializable\Serializable;
use craft\test\TestCase;
use DateTime;
use DateTimeZone;
use stdClass;
use UnitTester;
use yii\db\Exception;
use yii\db\Expression;
use yii\db\Schema;

/**
 * Unit tests for the DB Helper class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class DbHelperTest extends TestCase
{
    public const MULTI_PARSEPARAM_NOT = [
        'or',
        [
            '!=',
            'foo',
            'field_1',
        ],
        [
            '!=',
            'foo',
            'field_2',
        ],
    ];

    public const MULTI_PARSEPARAM = ['foo' => ['field_1', 'field_2']];

    protected UnitTester $tester;

    protected DateTimeZone $systemTimezone;

    protected DateTimeZone $utcTimezone;

    protected DateTimeZone $asiaTokyoTimezone;

    protected bool $isMysql;

    #[DataProvider('parseParamDataProvider')]
    public function testParseParam(
        ?array $expected,
        string $column,
        mixed $value,
        string $defaultOperator = '=',
        bool $caseInsensitive = false,
        ?string $columnType = null,
    ): void {
        self::assertSame($expected, Db::parseParam($column, $value, $defaultOperator, $caseInsensitive, $columnType));
    }

    #[DataProvider('parseParamLikeQueryDataProvider')]
    public function testParseParamLikeQuery(bool $expected, string $text, string $param): void
    {
        $text = Craft::$app->getDb()->quoteValue($text);
        $matches = (new Query())
            ->from(['t' => "(SELECT $text AS [[v]])"])
            ->where(Db::parseParam('t.v', $param))
            ->exists();
        self::assertSame($expected, $matches);
    }

    public static function parseParamLikeQueryDataProvider(): array
    {
        return [
            'literal percent' => [true, 'Save 100% today', '*100%*'],
            'percent is not a wildcard' => [false, '100 items', '*100%*'],
            'escaped percent' => [true, 'Save 100% today', '*100\\%*'],
            'not like literal percent' => [true, '100 items', '!= *100%*'],
            'literal underscore' => [false, 'a1b', '*a_b*'],
        ];
    }

    #[DataProvider('escapeParamDataProvider')]
    public function testEscapeParam(string $expected, string $value): void
    {
        self::assertSame($expected, Db::escapeParam($value));
    }

    #[DataProvider('unescapeParamDataProvider')]
    public function testUnescapeParam(string $expected, string $value): void
    {
        self::assertSame($expected, Db::unescapeParam($value));
    }

    #[DataProvider('escapedParamDataProvider')]
    public function testParseEscapedParam(string $value): void
    {
        $param = Db::escapeParam($value);

        self::assertSame(['foo' => $value], Db::parseParam('foo', $param));
        self::assertSame(['foo' => $value], Db::parseParam('foo', [$param]));
        self::assertSame(['foo' => [$value, 'bar']], Db::parseParam('foo', [$param, 'bar']));
        self::assertSame(['foo' => ['bar', $value]], Db::parseParam('foo', ['or', 'bar', $param]));
        self::assertSame(['not', ['foo' => $value]], Db::parseParam('foo', ['not', $param]));
        self::assertSame(['!=', 'foo', $value], Db::parseParam('foo', "!=$param"));
        self::assertSame(['like', 'foo', "$value%", false], Db::parseParam('foo', "$param*"));
    }

    #[DataProvider('unescapedLogicalOperatorDataProvider')]
    public function testParseUnescapedLogicalOperator(?array $expected, string|array $value): void
    {
        self::assertSame($expected, Db::parseParam('foo', $value));
    }

    #[DataProvider('isSafeOrderByDataProvider')]
    public function testIsSafeOrderBy(bool $expected, mixed $orderBy): void
    {
        self::assertSame($expected, Db::isSafeOrderBy($orderBy));
    }

    #[DataProvider('escapeCommasDataProvider')]
    public function testEscapeCommas(string $expected, string $value): void
    {
        self::assertSame($expected, Db::escapeCommas($value));
    }

    #[DataProvider('escapeForLikeDataProvider')]
    public function testEscapeForLike(string $expected, string $value): void
    {
        self::assertSame($expected, Db::escapeForLike($value));
    }

    public function testNormalizeModelParam(): void
    {
        $group1 = new UserGroup(['id' => 1]);
        $group2 = new UserGroup(['id' => 2]);

        $normalizeUserGroup = fn ($item): ?int => $item instanceof UserGroup ? $item->id : null;

        $value = $group1;
        self::assertEquals(true, Db::normalizeParam($value, $normalizeUserGroup));
        self::assertEquals([1], $value);

        $value = ['and', $group1, $group2];
        self::assertEquals(true, Db::normalizeParam($value, $normalizeUserGroup));
        self::assertEquals(['and', 1, 2], $value);

        $value = null;
        self::assertEquals(true, Db::normalizeParam($value, $normalizeUserGroup));
        self::assertNull($value);

        $value = 'foo';
        self::assertEquals(false, Db::normalizeParam($value, $normalizeUserGroup));
        self::assertEquals('foo', $value);

        $value = ['foo'];
        self::assertEquals(false, Db::normalizeParam($value, $normalizeUserGroup));
        self::assertEquals(['foo'], $value);
    }

    #[DataProvider('parseColumnTypeDataProvider')]
    public function testParseColumnType(?string $expected, string $columnType): void
    {
        self::assertSame($expected, Db::parseColumnType($columnType));
    }

    /**
     * @throws \yii\base\Exception
     */
    #[DataProvider('getNumericalColumnTypeDataProvider')]
    public function testGetNumericalColumnType(string $expected, ?int $min, ?int $max, ?int $decimals = null): void
    {
        self::assertSame($expected, Db::getNumericalColumnType($min, $max, $decimals));
    }

    #[DataProvider('parseColumnLengthDataProvider')]
    public function testParseColumnLength(?int $expected, string $columnType): void
    {
        self::assertSame($expected, Db::parseColumnLength($columnType));
    }

    #[DataProvider('getSimplifiedColumnTypeDataProvider')]
    public function testGetSimplifiedColumnType(string $expected, string $columnType): void
    {
        self::assertSame($expected, Db::getSimplifiedColumnType($columnType));
    }

    /**
     * @throws Exception
     * @todo Set this up with a fixture or a migration so that we can *actually* delete tables
     */
    #[DataProvider('deleteIfExistsDataProvider')]
    public function testDeleteIfExists(int $expected, string $table, string|array $condition = '', array $params = []): void
    {
        self::assertSame($expected, Db::deleteIfExists($table, $condition, $params));
    }

    /*
     * Tests that a Yii\Db\Exception will be thrown if the table *literally* doesnt exist in the schema.
     */
    public function testDeleteIfExistsException(): void
    {
        $this->tester->expectThrowable(Exception::class, function (): void {
            Db::deleteIfExists('iamnotatable12345678900987654321');
        });
    }

    #[DataProvider('prepareValueForDbDataProvider')]
    public function testPrepareValueForDb(mixed $expected, mixed $value): void
    {
        self::assertSame($expected, Db::prepareValueForDb($value));
    }

    public function testPrepareDateForDb(): void
    {
        $date = new DateTime('2018-08-08 20:00:00', $this->utcTimezone);
        self::assertSame($date->format('Y-m-d H:i:s'), Db::prepareDateForDb($date));

        $date = new DateTime('2018-08-08 20:00:00', $this->asiaTokyoTimezone);
        $dbPrepared = Db::prepareDateForDb($date);

        // Ensure db makes no changes.
        self::assertSame('2018-08-08 20:00:00', $date->format('Y-m-d H:i:s'));
        self::assertSame('Asia/Tokyo', $date->getTimezone()->getName());

        // Set the time to utc from tokyo and ensure its the same as that from prepare.
        $date->setTimezone($this->utcTimezone);
        self::assertSame($date->format('Y-m-d H:i:s'), $dbPrepared);

        // One test to ensure that when a date time is passed in via, for example, string format but with a timezone
        // It is created as a \DateTime with its predefined timezone, set to system, set to utc and then formatted as MySql format.
        $date = new DateTime('2018-08-09 20:00:00', new DateTimeZone('+09:00'));
        $preparedWithTz = Db::prepareDateForDb('2018-08-09T20:00:00+09:00');

        $date->setTimezone($this->systemTimezone);
        $date->setTimezone($this->utcTimezone);
        self::assertSame($date->format('Y-m-d H:i:s'), $preparedWithTz);

        // Test that an invalid format will return null.
        self::assertNull(Db::prepareDateForDb(['date' => '']));
    }

    #[DataProvider('areColumnTypesCompatibleDataProvider')]
    public function testAreColumnTypesCompatible(bool $expected, string $typeA, string $typeB): void
    {
        self::assertSame($expected, Db::areColumnTypesCompatible($typeA, $typeB));
    }

    #[DataProvider('isNumericColumnTypeDataProvider')]
    public function testIsNumericColumnType(bool $expected, string $columnType): void
    {
        self::assertSame($expected, Db::isNumericColumnType($columnType));
    }

    #[DataProvider('isTextualColumnTypeDataProvider')]
    public function testIsTextualColumnType(bool $expected, string $columnType): void
    {
        self::assertSame($expected, Db::isTextualColumnType($columnType));
    }

    #[DataProvider('getTextualColumnStorageCapacityDataProvider')]
    public function testGetTextualColumnStorageCapacity(int|null|false $expected, string $columnType): void
    {
        self::assertSame($expected, Db::getTextualColumnStorageCapacity($columnType));
    }

    #[DataProvider('getMaxAllowedValueForNumericColumnDataProvider')]
    public function testGetMaxAllowedValueForNumericColumn(int|false $expected, string $columnType): void
    {
        self::assertSame($expected, Db::getMaxAllowedValueForNumericColumn($columnType));
    }

    #[DataProvider('getMinAllowedValueForNumericColumnDataProvider')]
    public function testGetMinAllowedValueForNumericColumn(int|false $expected, string $columnType): void
    {
        self::assertSame($expected, Db::getMinAllowedValueForNumericColumn($columnType));
    }

    #[DataProvider('prepareValuesForDbDataProvider')]
    public function testPrepareValuesForDb(array $expected, mixed $values): void
    {
        self::assertSame($expected, Db::prepareValuesForDb($values));
    }

    public function testBatch(): void
    {
        $result = Db::batch((new Query())->from([Table::SITES]), 50);
        self::assertFalse($result->each);
        self::assertSame(50, $result->batchSize);
    }

    public function testEach(): void
    {
        $result = Db::each((new Query())->from([Table::SITES]), 50);
        self::assertTrue($result->each);
        self::assertSame(50, $result->batchSize);
    }

    #[DataProvider('rawTableShortNameDataProvider')]
    public function testRawTableShortName(string $expected, string $name): void
    {
        self::assertSame($expected, Db::rawTableShortName($name));
    }

    public static function parseParamDataProvider(): array
    {
        return [
            'basic' => [
                ['foo' => 'bar'],
                'foo',
                'bar',
            ],
            'like' => [
                ['like', 'foo', '%100%', false],
                'foo',
                '*100*',
            ],
            'like-literal-percent' => [
                ['like', 'foo', '%100\\%%', false],
                'foo',
                '*100%*',
            ],
            'like-escaped-percent' => [
                ['like', 'foo', '%100\\%%', false],
                'foo',
                '*100\\%*',
            ],
            'not-like-literal-percent' => [
                ['not like', 'foo', '100\\%%', false],
                'foo',
                '!= 100%*',
            ],
            'equals-percent' => [
                ['foo' => '100%'],
                'foo',
                '100%',
            ],
            'multi-array-format' => [
                self::MULTI_PARSEPARAM,
                'foo',
                ['field_1', 'field_2'],
            ],
            'multi-split-by-comma' => [
                self::MULTI_PARSEPARAM,
                'foo',
                'field_1, field_2',
            ],
            'multi-not-param' => [
                self::MULTI_PARSEPARAM_NOT,
                'foo',
                'field_1, field_2',
                'not',
            ],
            'multi-not-symbol' => [
                self::MULTI_PARSEPARAM_NOT,
                'foo',
                'field_1, field_2',
                '!=',
            ],
            'random-symbol' => [
                ['raaa', 'foo', 'field_1'],
                'foo',
                'field_1',
                'raaa',
            ],
            'random-symbol-multi' => [
                [
                    'or',
                    ['raaa', 'foo', 'field_1'],
                    ['raaa', 'foo', 'field_2'],
                ],
                'foo',
                'field_1, field_2',
                'raaa',
            ],
            [
                null,
                'foo',
                'not',
            ],
            [
                null,
                'foo',
                [],
            ],
            [
                null,
                '',
                '',
            ],
            [
                null,
                'foo',
                null,
            ],
            [
                null,
                'foo',
                '',
            ],
            [
                ['foo' => ['field_1', 'field_2']],
                'foo',
                ['or', 'field_1', 'field_2'],
            ],
            [
                ['not', ['foo' => ['field_1', 'field_2']]],
                'foo',
                ['not', 'field_1', 'field_2'],
            ],
            [
                [
                    'or',
                    ['foo' => null],
                    ['not', ['foo' => ['field_1', 'field_2']]],
                ],
                'foo',
                ['not', 'field_1', 'field_2'],
                '=',
                false,
                Schema::TYPE_JSON,
            ],
            [
                ['foo' => true],
                'foo',
                true,
                '=',
                false,
                Schema::TYPE_BOOLEAN,
            ],
            [
                ['foo' => true],
                'foo',
                1,
                '=',
                false,
                Schema::TYPE_BOOLEAN,
            ],
            [
                ['foo' => true],
                'foo',
                '1',
                '=',
                false,
                Schema::TYPE_BOOLEAN,
            ],
            [
                ['foo' => true],
                'foo', 'not 0', '=', false, Schema::TYPE_BOOLEAN,
            ],
            [
                ['foo' => true],
                'foo',
                'not :empty:',
                '=',
                false,
                Schema::TYPE_BOOLEAN,
            ],
            [
                ['foo' => false],
                'foo',
                false,
                '=',
                false,
                Schema::TYPE_BOOLEAN,
            ],
            [
                ['foo' => false],
                'foo',
                0,
                '=',
                false,
                Schema::TYPE_BOOLEAN,
            ],
            [
                ['foo' => false],
                'foo',
                '0',
                '=',
                false,
                Schema::TYPE_BOOLEAN,
            ],
            [
                ['foo' => false],
                'foo',
                'not 1',
                '=',
                false,
                Schema::TYPE_BOOLEAN,
            ],
            [
                ['foo' => false],
                'foo',
                ':empty:',
                '=',
                false,
                Schema::TYPE_BOOLEAN,
            ],
        ];
    }

    public static function isSafeOrderByDataProvider(): array
    {
        return [
            [true, 'id'],
            [true, 'id desc'],
            [true, 'elements.id DESC'],
            [true, 'postDate desc, title asc'],
            [true, ' postDate  desc ,title '],
            [true, ['postDate' => SORT_DESC, 'elements.id' => SORT_ASC]],
            [true, new Expression('field([[elements.id]], 3, 1, 2)')],
            [true, [new Expression('field([[elements.id]], 3, 1, 2)'), 'title' => SORT_ASC]],
            [false, 'rand()'],
            [false, 'field(id, 3, 1, 2)'],
            [false, 'id desc, (select 1)'],
            [false, 'id desc limit 1'],
            [false, 'id; drop table users'],
            [false, 'elements.id.foo'],
            [false, ['(select 1)' => SORT_ASC]],
            [false, ['id' => 'desc']],
            [false, ['id desc']],
            [false, 1],
            [false, null],
        ];
    }

    public static function escapeParamDataProvider(): array
    {
        return [
            ['\*', '*'],
            ['\,', ','],
            ['\,\*', ',*'],
            ['\,\*', '\,\*'],
            ['\>10', '>10'],
            ['\not :empty:', 'not :empty:'],
            ['\:notempty:', ':notempty:'],
            ['\:empty:', ':empty:'],
            ['\NOT :EMPTY:', 'NOT :EMPTY:'],
            ['\:NOTEMPTY:', ':NOTEMPTY:'],
            ['\:EMPTY:', ':EMPTY:'],
            [':foo:', ':foo:'],
            ['\or', 'or'],
            ['\AND', 'AND'],
            ['\Not', 'Not'],
            ['\Or Jazz', 'Or Jazz'],
            ['\and then', 'and then'],
            ['\Not Jazz', 'Not Jazz'],
            ['\Or a\, b', 'Or a, b'],
            ['Or\, b', 'Or, b'],
            ['Oregon', 'Oregon'],
            ['Andy', 'Andy'],
            ['nothing', 'nothing'],
            ['or-jazz', 'or-jazz'],
            ['this or that', 'this or that'],
        ];
    }

    public static function unescapeParamDataProvider(): array
    {
        return [
            ['*', '\*'],
            ['>10', '\>10'],
            ['not :empty:', '\not :empty:'],
            ['or', '\or'],
            ['AND', '\AND'],
            ['Not', '\Not'],
            ['Or Jazz', '\Or Jazz'],
            ['Or a, b', '\Or a\, b'],
            ['Oregon', 'Oregon'],
            ['\Oregon', '\Oregon'],
            ['this \or that', 'this \or that'],
            ['\or-jazz', '\or-jazz'],
        ];
    }

    public static function escapedParamDataProvider(): array
    {
        return [
            ['or'],
            ['AND'],
            ['Not'],
            ['Or Jazz'],
            ['and then'],
            ['Not Jazz'],
            ['Oregon'],
            ['Andy'],
            ['nothing'],
            ['this or that'],
        ];
    }

    public static function unescapedLogicalOperatorDataProvider(): array
    {
        return [
            [null, 'or'],
            [null, 'and'],
            [null, 'not'],
            [['foo' => ['a', 'b']], 'or a, b'],
            [['foo' => ['a', 'b']], ['OR', 'a', 'b']],
            [['and', ['>=', 'foo', '1'], ['<', 'foo', '5']], ['and', '>= 1', '< 5']],
            [['and', ['>=', 'foo', '1'], ['<', 'foo', '5']], 'and >= 1, < 5'],
            [['not', ['foo' => ['a', 'b']]], 'not a, b'],
            [['foo' => 'Oregon'], 'Oregon'],
            [['foo' => 'Andy'], 'Andy'],
            [['foo' => 'nothing'], 'nothing'],
            [['foo' => '\or-jazz'], '\or-jazz'],
        ];
    }

    public static function escapeCommasDataProvider(): array
    {
        return [
            ['foo\, bar', 'foo, bar'],
            ['foo\, bar*', 'foo, bar*'],
            ['foo\, bar', 'foo\, bar'],
        ];
    }

    public static function escapeForLikeDataProvider(): array
    {
        return [
            ['\\_foo', '_foo'],
            ['foo\\_bar', 'foo_bar'],
            ['foo\\_', 'foo_'],
        ];
    }

    public static function parseColumnTypeDataProvider(): array
    {
        return [
            ['string', 'STRING(255)'],
            ['decimal', 'DECIMAL(14,4)'],
            [null, '"invalid"'],
        ];
    }

    public static function getNumericalColumnTypeDataProvider(): array
    {
        return [
            'smallint1-minus' => ['smallint(1)', -0, -5],
            'smallint1' => ['smallint(1)', 0, 5],
            'smallint1-minus-string' => ['smallint(1)', -2, -5],
            'smallint1-string' => ['smallint(1)', 0, 5],
            'smallint0' => ['smallint(0)', 0, 0],
            'smallint2' => ['smallint(2)', 0, 10],
            'smallint3' => ['smallint(3)', 0, 100],
            'smallint3-2' => ['smallint(3)', 100, 0],
            'smallint7' => ['integer(7)', 0, 1231224],
            'smallint9' => ['integer(9)', 0, 230221224],
            'non-numeric' => ['integer(10)', null, null],
            'decimals' => ['decimal(6,2)', 123, 1233, 2],
        ];
    }

    public static function parseColumnLengthDataProvider(): array
    {
        return [
            [2, 'integer(2)'],
            [null, '2'],
            [100, 'craftcms(100)'],
            [null, '(100)'],
            [null, '!@#$%^&*(100)'],
            [null, '!@#$%^&*(100)'],
            [null, '(integer(2))'],
        ];
    }

    public static function getSimplifiedColumnTypeDataProvider(): array
    {
        return [
            ['textual', 'Textual'],
            ['numeric', 'Integer'],
            ['raaa', 'RAAA'],
            ['textual', 'Tinytext'],
            ['numeric', 'Decimal'],
            ['textual', 'Longtext'],
            ['textual', 'string!@#$%^&*()'],
            ['!@#$%', '!@#$%'],
        ];
    }

    public static function deleteIfExistsDataProvider(): array
    {
        return [
            [0, Table::USERS, ['id' => 1234567890]],
        ];
    }

    public static function prepareValueForDbDataProvider(): array
    {
        $jsonableArray = ['JsonArray' => 'SomeArray'];
        $jsonableClass = new stdClass();
        $jsonableClass->name = 'name';
        $serializable = new Serializable();

        $dateTime = new DateTime('2018-06-06 18:00:00', new DateTimeZone('UTC'));

        return [
            ['2018-06-06 18:00:00', $dateTime],
            ['{"name":"name"}', $jsonableClass],
            ['{"JsonArray":"SomeArray"}', $jsonableArray],
            ['Serialized data', $serializable],
            [false, false],
            ['😀😘', '😀😘'],
            ['🆔', '🆔'],
        ];
    }

    public static function areColumnTypesCompatibleDataProvider(): array
    {
        return [
            [true, 'Tinytext', 'Longtext'],
            [true, 'Decimal', 'Decimal'],
            [true, '!@#$%', '!@#$%'],
            [true, 'string', 'string!@#$%'],
            [false, 'decimal', 'string'],
            [false, 'abc', '123'],
            [false, 'datetime', 'timestamp'],
        ];
    }

    public static function isNumericColumnTypeDataProvider(): array
    {
        return [
            [true, 'smallint'],
            [true, 'integer'],
            [true, 'integer(1)'],
            [true, 'bigint(5)'],
            [true, 'float'],
            [true, 'double'],
            [true, 'decimal(14,4)'],
            [false, 'string(255)'],
        ];
    }

    public static function isTextualColumnTypeDataProvider(): array
    {
        return [
            [true, 'string(255)'],
            [true, 'string'],
            [true, 'char'],
            [true, 'text'],
            [true, 'tinytext'],
            [true, 'mediumtext'],
            [true, 'longtext'],
            [true, "enum('foo', 'bar', 'baz')"],
            [false, 'smallint'],
            [false, 'integer'],
            [false, 'integer(1)'],
            [false, 'bigint(5)'],
            [false, 'float'],
            [false, 'double'],
            [false, 'decimal(14,4)'],
        ];
    }

    public static function getTextualColumnStorageCapacityDataProvider(): array
    {
        return [
            [1, Schema::TYPE_CHAR],
            [5, sprintf('%s(5)', Schema::TYPE_CHAR)],
            [255, Schema::TYPE_STRING],
            [50, sprintf('%s(50)', Schema::TYPE_STRING)],
            [false, Schema::TYPE_MONEY],
            [false, Schema::TYPE_BOOLEAN],
        ];
    }

    public static function getMaxAllowedValueForNumericColumnDataProvider(): array
    {
        return [
            [2147483647, 'integer(9)'],
            [false, 'stuff(9)'],
            [9223372036854775807, 'bigint(9223372036854775807)'],
        ];
    }

    public static function getMinAllowedValueForNumericColumnDataProvider(): array
    {
        return [
            [-2147483648, 'integer(9)'],
            [false, 'stuff(9)'],
        ];
    }

    public static function prepareValuesForDbDataProvider(): array
    {
        $jsonableArray = ['JsonArray' => 'SomeArray'];
        $jsonableClass = new stdClass();
        $jsonableClass->name = 'name';
        $serializable = new Serializable();

        $dateTime = new DateTime('2018-06-06 18:00:00', new DateTimeZone('UTC'));

        return [
            [['2018-06-06 18:00:00'], [$dateTime]],
            [['{"name":"name"}'], [$jsonableClass]],
            [['{"JsonArray":"SomeArray"}'], [$jsonableArray]],
            [['Serialized data'], [$serializable]],
            [[false], [false]],
            [['😀😘'], ['😀😘']],
        ];
    }

    public static function rawTableShortNameDataProvider(): array
    {
        return [
            ['foo', 'foo'],
            ['foo}}', 'foo}}'],
            ['foo', '{{foo}}'],
            ['foo', '{{%foo}}'],
            ['foo', '{{foo%}}'],
            ['foo', '{{fo%o}}'],
        ];
    }

    protected function _before(): void
    {
        $this->systemTimezone = new DateTimeZone(Craft::$app->getTimeZone());
        $this->utcTimezone = new DateTimeZone('UTC');
        $this->asiaTokyoTimezone = new DateTimeZone('Asia/Tokyo');
        $this->isMysql = Craft::$app->getDb()->getIsMysql();
    }
}
