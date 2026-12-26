<?php

declare(strict_types=1);

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\controllers\FieldsController;
use craft\fields\Matrix;
use craft\fields\Money;
use craft\fields\Number;
use craft\helpers\Html;
use craft\test\TestCase;
use yii\web\BadRequestHttpException;

class FieldsControllerTest extends TestCase
{
    public static function invalidSettings(): array
    {
        return [
            [Number::class, 'invalid'],
            [Number::class, 'null'],
            ['stdClass', []],
            [Number::class, ['unknownSetting' => 'invalid']],
            [Number::class, [], ['types' => 'invalid']],
            [Number::class, [], ['type' => ['invalid']]],
            [Number::class, [], ['fieldId' => ['invalid']]],
            [Number::class, ['decimals' => [2]]],
            [Matrix::class, ['propagationMethod' => 'invalid']],
            [Matrix::class, ['siteSettings' => ['site' => 'invalid']]],
            [Matrix::class, ['siteSettings' => ['site' => ['uriFormat' => ['invalid']]]]],
            [Money::class, ['min' => ['locale' => 'en', 'value' => ['2']]]],
            [Money::class, ['min' => ['locale' => 'en', 'value' => 'invalid']]],
            [Money::class, ['currency' => 'ZZZ', 'min' => ['locale' => 'en', 'value' => '2']]],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function testInvalidSettings(string $type, array|string $settings, array $overrides = []): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            Craft::$app->getRequest()->setBodyParams($overrides + [
                'name' => 'Price',
                'handle' => 'price',
                'type' => $type,
                'types' => [Html::id($type) => $settings],
            ]);
            $this->expectException(BadRequestHttpException::class);
            (new FieldsController('fields', Craft::$app))->actionSaveField();
        } finally {
            if ($method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $method;
            }
        }
    }
}
