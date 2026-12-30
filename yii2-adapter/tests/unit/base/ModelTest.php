<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\base;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use Craft;
use craft\test\mockclasses\models\ExampleModel;
use craft\test\TestCase;
use CraftCms\Cms\Cms;
use DateTime;
use DateTimeZone;
use Exception;
use TypeError;

/**
 * Unit tests for ModelTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class ModelTest extends TestCase
{
    /**
     * Tests a model for errors.
     */
    #[DataProvider('hasErrorsDataProvider')]
    public function testHasErrors(bool $expected, string $attribute, string $error, string $searchParam): void
    {
        $model1 = new ExampleModel();
        $model1->addError($attribute, $error);

        $this->assertSame($expected, $model1->hasErrors($searchParam));
    }

    /**
     * Test the DateTimeAttributes function of the base Model
     *
     * @throws Exception
     */
    #[DataProvider('dateTimeAttributesDataProvider')]
    public function testDateTimeAttributes(string $paramName, string $dateForInput): void
    {
        $model = new ExampleModel([$paramName => $dateForInput]);

        $dateTime = new DateTime($dateForInput, new DateTimeZone('UTC'));
        $dateTime->setTimezone(new DateTimeZone(Cms::timezone()));

        $this->assertSame($dateTime->format('Y-m-d H:i:s'), $model->{$paramName}->format('Y-m-d H:i:s'));
        $this->assertSame($dateTime->getTimezone()->getName(), $model->{$paramName}->getTimezone()->getName());
    }

    /**
     * Test that if you pass in a MySql date string to a param not specified in dateTimeAttributes it is left alone(Not converted to \DateTime)
     */
    public function testAutomaticDetectionOfDatesDoesntHappen(): void
    {
        $model = new ExampleModel(['exampleParam' => '2018-11-12 20:00:00']);

        $this->assertSame('2018-11-12 20:00:00', $model->exampleParam);
    }

    /**
     * Test that if you create an empty model and then set the param it isn't converted to \DateTime
     */
    public function testRetroFittingDoesntWork(): void
    {
        $model = new ExampleModel();
        $model->exampleDateParam = '2018-11-12 20:00:00';

        $this->assertSame('2018-11-12 20:00:00', $model->exampleDateParam);
    }

    public function testStringProperties(): void
    {
        $this->assertNull((new ExampleModel(['nullableStringParam' => '']))->nullableStringParam);
        $this->assertNull((new ExampleModel(['nullableStringParam' => null]))->nullableStringParam);
        $this->assertSame('', (new ExampleModel(['stringParam' => null]))->stringParam);
        $this->assertSame('foo', (new ExampleModel(['stringParam' => 'foo']))->stringParam);
        $this->assertSame('1', (new ExampleModel(['stringParam' => 1]))->stringParam);
        $this->expectException(TypeError::class);
        new ExampleModel(['stringParam' => []]);
    }

    public function testIntProperties(): void
    {
        $this->assertNull((new ExampleModel(['nullableIntParam' => '']))->nullableIntParam);
        $this->assertNull((new ExampleModel(['nullableIntParam' => null]))->nullableIntParam);
        $this->assertSame(0, (new ExampleModel(['intParam' => null]))->intParam);
        $this->assertSame(0, (new ExampleModel(['intParam' => 'foo']))->intParam);
        $this->assertSame(10, (new ExampleModel(['intParam' => '10']))->intParam);
        $this->assertSame(10, (new ExampleModel(['intParam' => '10.1']))->intParam);
        $this->expectException(TypeError::class);
        new ExampleModel(['intParam' => []]);
    }

    public function testFloatProperties(): void
    {
        $this->assertNull((new ExampleModel(['nullableFloatParam' => '']))->nullableFloatParam);
        $this->assertNull((new ExampleModel(['nullableFloatParam' => null]))->nullableFloatParam);
        $this->assertSame(0.0, (new ExampleModel(['floatParam' => null]))->floatParam);
        $this->assertSame(0.0, (new ExampleModel(['floatParam' => 'foo']))->floatParam);
        $this->assertSame(10.0, (new ExampleModel(['floatParam' => '10']))->floatParam);
        $this->assertSame(10.1, (new ExampleModel(['floatParam' => '10.1']))->floatParam);
        $this->expectException(TypeError::class);
        new ExampleModel(['floatParam' => []]);
    }

    /**
     * Test float properties
     */
    public function testNumericProperties(): void
    {
        $this->assertNull((new ExampleModel(['nullableNumericParam' => '']))->nullableNumericParam);
        $this->assertNull((new ExampleModel(['nullableNumericParam' => null]))->nullableNumericParam);
        $this->assertSame(0, (new ExampleModel(['numericParam' => null]))->numericParam);
        $this->assertSame(10, (new ExampleModel(['numericParam' => '10']))->numericParam);
        $this->assertSame(10.1, (new ExampleModel(['numericParam' => '10.1']))->numericParam);
        $this->expectException(TypeError::class);
        new ExampleModel(['numericParam' => []]);
    }

    public function testBoolProperties(): void
    {
        $this->assertNull((new ExampleModel(['nullableBoolParam' => '']))->nullableBoolParam);
        $this->assertNull((new ExampleModel(['nullableBoolParam' => null]))->nullableBoolParam);
        $this->assertFalse((new ExampleModel(['boolParam' => null]))->boolParam);
        $this->assertFalse((new ExampleModel(['boolParam' => 'foo']))->boolParam);
        $this->assertFalse((new ExampleModel(['boolParam' => '10']))->boolParam);
        $this->assertTrue((new ExampleModel(['boolParam' => true]))->boolParam);
        $this->expectException(TypeError::class);
        new ExampleModel(['boolParam' => []]);
    }

    /**
     * Basic merge test
     */
    public function testMergingOfErrors(): void
    {
        $model1 = new ExampleModel();
        $model2 = new ExampleModel();
        $model2->addError('exampleParam', 'thisAintGood');

        $model1->addModelErrors($model2);

        $this->assertCount(1, $model1->getErrors());
        $this->assertCount(1, $model1->getErrors()['exampleParam']);

        $this->assertSame('thisAintGood', $model1->getErrors()['exampleParam'][0]);
    }

    /**
     * What happens if both models have errors?
     */
    public function testMergingWithExistingParams(): void
    {
        $model1 = new ExampleModel();
        $model1->addError('exampleParam', 'thisAintGood');

        $model2 = new ExampleModel();
        $model2->addError('exampleParam', 'alsoAintGood');

        $model1->addModelErrors($model2);

        $this->assertCount(1, $model1->getErrors());
        $this->assertCount(2, $model1->getErrors()['exampleParam']);

        $this->assertSame('thisAintGood', $model1->getErrors()['exampleParam'][0]);
        $this->assertSame('alsoAintGood', $model1->getErrors()['exampleParam'][1]);
    }

    /**
     * Test what happens when we pass in an attribute prefix at addModelErrors.
     */
    public function testAttributePrefix(): void
    {
        $model1 = new ExampleModel();
        $model1->addError('exampleParam', 'thisAintGood');

        $model2 = new ExampleModel();
        $model2->addError('exampleParam', 'alsoAintGood');

        $model1->addModelErrors($model2, '-custom-');

        $this->assertCount(2, $model1->getErrors());
        $this->assertCount(1, $model1->getErrors()['exampleParam']);
        $this->assertCount(1, $model1->getErrors()['-custom-.exampleParam']);

        $this->assertSame('thisAintGood', $model1->getErrors()['exampleParam'][0]);
        $this->assertSame('alsoAintGood', $model1->getErrors()['-custom-.exampleParam'][0]);
    }

    public static function dateTimeAttributesDataProvider(): array
    {
        return [
            // Craft defaults
            ['dateCreated', '2018-11-12 20:00:00'],
            ['dateUpdated', '2018-11-12 20:00:00'],

            // Added by ExampleModel
            ['exampleDateParam', '2018-11-12 20:00:00'],
        ];
    }

    public static function hasErrorsDataProvider(): array
    {
        return [
            [true, 'fields[body]', 'error', 'fields.*'],
            [true, 'fields.body', 'error', 'fields.*'],
            [true, 'fields[body', 'error', 'fields.*'],
            [true, 'fields.[body', 'error', 'fields.*'],
            [true, 'fields.[body]', 'error', 'fields.*'],
            [true, 'exampleParam', 'error', 'exampleParam'],
        ];
    }
}
