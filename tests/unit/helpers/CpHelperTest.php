<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\helpers;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use craft\base\Statusable;
use craft\elements\User;
use craft\helpers\Cp;
use craft\test\TestCase;
use craft\web\twig\TemplateLoaderException;
use crafttests\fixtures\SitesFixture;
use UnitTester;
use yii\base\InvalidArgumentException;

/**
 * Unit tests for the CP Helper class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.6.0
 */
class CpHelperTest extends TestCase
{
    protected UnitTester $tester;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    /**
     *
     */
    public function testElementChipHtml(): void
    {
        /** @var User $user */
        $user = User::findOne(1);
        self::assertInstanceOf(User::class, $user);

        $indexHtml = Cp::elementChipHtml($user);
        $fieldHtml = Cp::elementChipHtml($user, [
            'context' => 'field',
            'inputName' => 'myFieldName[]',
        ]);

        // field
        self::assertStringContainsString('removable', $fieldHtml);
        self::assertStringContainsString('name="myFieldName[]"', $fieldHtml);

        // status
        self::assertStringContainsString('<span class="status', $indexHtml);
        self::assertStringNotContainsString('<span class="status', Cp::elementChipHtml($user, ['showStatus' => false]));

        // thumb
        self::assertStringContainsString('thumb', $indexHtml);
        self::assertStringNotContainsString('thumb', Cp::elementChipHtml($user, ['showThumb' => false]));

        // label
        $labelPattern = '/<craft-element-label id="[^"]+" class="label">/';
        self::assertMatchesRegularExpression($labelPattern, $indexHtml);
        self::assertDoesNotMatchRegularExpression($labelPattern, Cp::elementChipHtml($user, ['showLabel' => false]));

        // errors
        self::assertStringNotContainsString('error', $indexHtml);
        $user->addError('foo', 'bad error');
        self::assertStringContainsString('error', Cp::elementChipHtml($user, [
            'context' => 'field',
        ]));
        $user->clearErrors();

        // trashed
        self::assertStringNotContainsString('data-trashed', $indexHtml);
        $user->trashed = true;
        self::assertStringContainsString('data-trashed', Cp::elementChipHtml($user));
        $user->trashed = false;
    }

    /**
     *
     */
    public function testElementHtml(): void
    {
        /** @var User $user */
        $user = User::findOne(1);
        self::assertInstanceOf(User::class, $user);

        $indexHtml = Cp::elementHtml($user);
        $fieldHtml = Cp::elementHtml($user, 'field', inputName: 'myFieldName');

        // field
        self::assertStringContainsString('removable', $fieldHtml);
        self::assertStringContainsString('name="myFieldName[]"', $fieldHtml);

        // status
        self::assertStringContainsString('<span class="status', $indexHtml);
        self::assertStringNotContainsString('<span class="status', Cp::elementHtml($user, showStatus: false));

        // thumb
        self::assertStringContainsString('thumb', $indexHtml);
        self::assertStringNotContainsString('thumb', Cp::elementHtml($user, showThumb: false));

        // label
        $labelPattern = '/<craft-element-label id="[^"]+" class="label">/';
        self::assertMatchesRegularExpression($labelPattern, $indexHtml);
        self::assertDoesNotMatchRegularExpression($labelPattern, Cp::elementHtml($user, showLabel: false));

        // errors
        self::assertStringNotContainsString('error', $indexHtml);
        $user->addError('foo', 'bad error');
        self::assertStringContainsString('error', Cp::elementHtml($user, 'field'));
        $user->clearErrors();

        // trashed
        self::assertStringNotContainsString('data-trashed', $indexHtml);
        $user->trashed = true;
        self::assertStringContainsString('data-trashed', Cp::elementHtml($user));
        $user->trashed = false;
    }

    /**
     *
     */
    public function testComponentStatusIndicatorHtml(): void
    {
        $component = fn(?string $status): Statusable => new class($status) implements Statusable {
            public function __construct(private readonly ?string $status)
            {
            }

            public static function statuses(): array
            {
                return ['live' => 'Live'];
            }

            public function getStatus(): ?string
            {
                return $this->status;
            }
        };

        self::assertStringContainsString('<span class="status live"', (string) Cp::componentStatusIndicatorHtml($component('live')));
        self::assertNull(Cp::componentStatusIndicatorHtml($component(null)));
    }

    /**
     *
     */
    public function testFieldHtml(): void
    {
        self::assertStringContainsString('<div class="input ltr"><input></div>', Cp::fieldHtml('<input>'));
        self::assertStringContainsString('<label id="id-label" for="id">Label</label>', Cp::fieldHtml('<input>', ['label' => 'Label', 'id' => 'id']));
        self::assertStringNotContainsString('<label', Cp::fieldHtml('<input>', ['label' => '__blank__', ]));
        // invalid site ID
        $this->tester->expectThrowable(InvalidArgumentException::class, function(): void {
            Cp::fieldHtml('<input>', ['siteId' => -1]);
        });
        // fieldset + legend
        $fieldset = Cp::fieldHtml('<input>', ['fieldset' => 'true', 'label' => 'Label']);
        self::assertStringContainsString('aria-labelledby="', $fieldset);
        self::assertStringContainsString('role="group"', $fieldset);
        // translatable
        self::assertStringContainsString('class="t9n-indicator prevent-autofocus"', Cp::fieldHtml('<input>', ['label' => 'Label', 'translatable' => true]));
        // instructions
        $withInstructions = Cp::fieldHtml('<input>', ['instructionsId' => 'inst-id', 'instructions' => '**Test**']);
        self::assertStringContainsString('id="inst-id"', $withInstructions);
        self::assertStringContainsString('<p><strong>Test</strong></p>', $withInstructions);
        // tip
        self::assertStringContainsString('<p id="tip" class="notice has-icon"><span class="icon" aria-hidden="true"></span><span class="visually-hidden">Tip: </span><span><strong>Test</strong></span></p>', Cp::fieldHtml('<input>', [
            'tipId' => 'tip',
            'tip' => '**Test**',
        ]));
        // warning
        self::assertStringContainsString('<p id="warning" class="warning has-icon"><span class="icon" aria-hidden="true"></span><span class="visually-hidden">Warning: </span><span><strong>Test</strong></span></p>', Cp::fieldHtml('<input>', [
            'warningId' => 'warning',
            'warning' => '**Test**',
        ]));
        // errors
        $withErrors = Cp::fieldHtml('<input>', ['errors' => ['Very bad', 'Very, very bad']]);
        self::assertStringContainsString('has-errors', $withErrors);
        self::assertRegExp('/<ul id="[\w\-]+" class="errors">/', $withErrors);
        // invalid template path
        $this->tester->expectThrowable(TemplateLoaderException::class, function(): void {
            Cp::fieldHtml('template:invalid/template.twig', []);
        });
    }

    #[DataProvider('fieldMethodsDataProvider')]
    public function testFieldMethods(string $needle, string $method, array $config = []): void
    {
        self::assertStringContainsString($needle, (string) call_user_func([Cp::class, $method], $config));
    }

    public static function fieldMethodsDataProvider(): array
    {
        return [
            ['type="checkbox"', 'checkboxFieldHtml'],
            ['color-input', 'colorFieldHtml'],
            [
                'editable', 'editableTableFieldHtml', [
                'name' => 'test',
            ],
            ],
            ['lightswitch', 'lightswitchFieldHtml'],
            ['<select', 'selectFieldHtml'],
            ['type="text"', 'textFieldHtml'],
            [
                '<div class="label light" aria-hidden="true">Test unit</div>', 'textFieldHtml', [
                'unit' => 'Test unit',
            ],
            ],
            ['<textarea', 'textareaFieldHtml'],
        ];
    }
}
