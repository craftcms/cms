<?php

/**
 * @link https://craftcms.com/
 *
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\helpers;

use Codeception\Attribute\DataProvider;
use craft\helpers\Cp;
use craft\test\TestCase;
use CraftCms\Cms\Twig\Exceptions\TemplateLoaderException;
use CraftCms\Cms\User\Elements\User;
use crafttests\fixtures\SitesFixture;
use InvalidArgumentException;
use UnitTester;

/**
 * Unit tests for the CP Helper class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 *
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

    public function test_element_chip_html(): void
    {
        /** @var User $user */
        $user = User::findOne(1);
        $this->assertInstanceOf(User::class, $user);

        $indexHtml = Cp::elementChipHtml($user);
        $fieldHtml = Cp::elementChipHtml($user, [
            'context' => 'field',
            'inputName' => 'myFieldName[]',
        ]);

        // field
        $this->assertStringContainsString('removable', $fieldHtml);
        $this->assertStringContainsString('name="myFieldName[]"', $fieldHtml);

        // status
        $this->assertStringContainsString('<craft-indicator', $indexHtml);
        $this->assertStringNotContainsString('<craft-indicator', Cp::elementChipHtml($user, ['showStatus' => false]));

        // thumb
        $this->assertStringContainsString('thumb', $indexHtml);
        $this->assertStringNotContainsString('thumb', Cp::elementChipHtml($user, ['showThumb' => false]));

        // label
        $labelPattern = '/<craft-truncate id="[^"]+" class="label">/';
        $this->assertEquals(1, preg_match($labelPattern, $indexHtml));
        $this->assertEquals(0, preg_match($labelPattern, Cp::elementChipHtml($user, ['showLabel' => false])));

        // errors
        $this->assertStringNotContainsString('error', $indexHtml);
        $user->errors()->add('foo', 'bad error');
        $this->assertStringContainsString('error', Cp::elementChipHtml($user, [
            'context' => 'field',
        ]));
        $user->errors()->forget('foo');

        // trashed
        $this->assertStringNotContainsString('data-trashed', $indexHtml);
        $user->trashed = true;
        $this->assertStringContainsString('data-trashed', Cp::elementChipHtml($user));
        $user->trashed = false;
    }

    public function test_element_html(): void
    {
        /** @var User $user */
        $user = User::findOne(1);
        $this->assertInstanceOf(User::class, $user);

        $indexHtml = Cp::elementHtml($user);
        $fieldHtml = Cp::elementHtml($user, 'field', inputName: 'myFieldName');

        // field
        $this->assertStringContainsString('removable', $fieldHtml);
        $this->assertStringContainsString('name="myFieldName[]"', $fieldHtml);

        // status
        $this->assertStringContainsString('<craft-indicator', $indexHtml);
        $this->assertStringNotContainsString('<craft-indicator', Cp::elementHtml($user, showStatus: false));

        // thumb
        $this->assertStringContainsString('thumb', $indexHtml);
        $this->assertStringNotContainsString('thumb', Cp::elementHtml($user, showThumb: false));

        // label
        $labelPattern = '/<craft-truncate id="[^"]+" class="label">/';
        $this->assertEquals(1, preg_match($labelPattern, $indexHtml));
        $this->assertEquals(0, preg_match($labelPattern, Cp::elementHtml($user, showLabel: false)));

        // errors
        $this->assertStringNotContainsString('error', $indexHtml);
        $user->errors()->add('foo', 'bad error');
        $this->assertStringContainsString('error', Cp::elementHtml($user, 'field'));
        $user->errors()->forget('foo');

        // trashed
        $this->assertStringNotContainsString('data-trashed', $indexHtml);
        $user->trashed = true;
        $this->assertStringContainsString('data-trashed', Cp::elementHtml($user));
        $user->trashed = false;
    }

    public function test_field_html(): void
    {
        $this->assertStringContainsString('<input slot="input"></craft-field>', Cp::fieldHtml('<input>'));
        $withLabel = Cp::fieldHtml('<input>', ['label' => 'Label', 'id' => 'id']);
        $this->assertStringContainsString('id="id-field"', $withLabel);
        $this->assertStringContainsString('label="Label"', $withLabel);
        $this->assertStringNotContainsString('label="', Cp::fieldHtml('<input>', ['label' => '__blank__']));
        // invalid site ID
        $this->tester->expectThrowable(InvalidArgumentException::class, function (): void {
            Cp::fieldHtml('<input>', ['siteId' => -1]);
        });
        // fieldset
        $fieldset = Cp::fieldHtml('<input>', ['fieldset' => 'true', 'label' => 'Label']);
        $this->assertMatchesRegularExpression('/<craft-field [^>]*\bfieldset\b/', $fieldset);
        $this->assertStringContainsString('label="Label"', $fieldset);
        // translatable
        $this->assertMatchesRegularExpression('/<craft-field [^>]*\btranslatable\b/', Cp::fieldHtml('<input>', ['label' => 'Label', 'translatable' => true]));
        // instructions
        $withInstructions = Cp::fieldHtml('<input>', ['instructions' => '**Test**']);
        $this->assertStringContainsString('<div slot="help-text">', $withInstructions);
        $this->assertStringContainsString('<p><strong>Test</strong></p>', $withInstructions);
        // tip
        $this->assertStringContainsString('<span slot="tip"><strong>Test</strong></span>', Cp::fieldHtml('<input>', [
            'tip' => '**Test**',
        ]));
        // warning
        $this->assertStringContainsString('<span slot="warning"><strong>Test</strong></span>', Cp::fieldHtml('<input>', [
            'warning' => '**Test**',
        ]));
        // errors
        $withErrors = Cp::fieldHtml('<input>', ['errors' => ['Very bad', 'Very, very bad']]);
        $this->assertStringContainsString('has-errors', $withErrors);
        $this->assertMatchesRegularExpression('/<ul [^>]*class="error-list"/', $withErrors);
        $this->assertStringContainsString('<li>Very bad</li>', $withErrors);
        // invalid template path
        $this->tester->expectThrowable(TemplateLoaderException::class, function (): void {
            Cp::fieldHtml('template:invalid/template.twig', []);
        });
    }

    #[DataProvider('fieldMethodsDataProvider')]
    public function test_field_methods(string $needle, string $method, array $config = []): void
    {
        $this->assertStringContainsString($needle, call_user_func([Cp::class, $method], $config));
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
                '<div slot="suffix" class="label light" aria-hidden="true">Test unit</div>', 'textFieldHtml', [
                    'unit' => 'Test unit',
                ],
            ],
            ['<textarea', 'textareaFieldHtml'],
        ];
    }
}
