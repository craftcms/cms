<?php

declare(strict_types=1);

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\controllers\FieldsController;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Matrix;
use craft\fields\Money;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\helpers\Html;
use craft\test\TestCase;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;

class FieldsControllerTest extends TestCase
{
    public function testTableSearchMatchesTypeLabelsRatherThanClassNames(): void
    {
        $fields = Craft::$app->getFields();
        self::assertTrue($fields->saveField(new PlainText(['name' => 'Summary', 'handle' => 'summary'])));
        self::assertTrue($fields->saveField(new Number(['name' => 'Craft rating', 'handle' => 'rating'])));

        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');
        $controller = new FieldsController('fields', Craft::$app);
        $request->setQueryParams(['search' => 'craft']);
        self::assertSame(['rating'], array_column($controller->actionTableData()->data['data'], 'handle'));

        $request->setQueryParams(['search' => 'plain text']);
        self::assertSame(['summary'], array_column($controller->actionTableData()->data['data'], 'handle'));
    }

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

    public function testLayoutComponentSettingsForDeletedField(): void
    {
        $fields = Craft::$app->getFields();
        $field = new PlainText(['name' => 'Notes', 'handle' => 'notes']);
        self::assertTrue($fields->saveField($field));
        self::assertTrue($fields->deleteField($field));

        Craft::$app->getRequest()->setBodyParams([
            'uid' => 'field-notes',
            'elementType' => Entry::class,
            'layoutConfig' => [
                'tabs' => [[
                    'uid' => 'tab-content',
                    'name' => 'Content',
                    'elements' => [[
                        'uid' => 'field-notes',
                        'type' => CustomField::class,
                        'fieldUid' => $field->uid,
                    ]],
                ]],
            ],
        ]);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The field no longer exists.');
        (new FieldsController('fields', Craft::$app))->actionRenderLayoutComponentSettings();
    }
}
