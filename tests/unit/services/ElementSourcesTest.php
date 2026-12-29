<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\test\TestCase;
use RuntimeException;
use yii\i18n\MessageSource;
use yii\i18n\MissingTranslationEvent;

/**
 * Unit tests for the ElementSources service.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class ElementSourcesTest extends TestCase
{
    private FieldInterface $field;

    public function testHiddenLabelsFallBackToTheFieldName(): void
    {
        $elementSources = Craft::$app->getElementSources();
        $hidden = $this->fieldLayout('__blank__');
        $labeled = $this->fieldLayout('Summary');

        $sortOption = $elementSources->getSortOptionsForFieldLayouts([$hidden])[0];
        self::assertSame('Plain Text', $sortOption['label']);

        // The layouts label the field differently, so its column goes by the field's name
        $attributes = $elementSources->getTableAttributesForFieldLayouts([$hidden, $labeled]);
        self::assertSame('Plain Text', $attributes["field:{$this->field->uid}"]['label']);
    }

    public function testRenamedInstancesStayApartWhenTheirLabelsTranslateTheSame(): void
    {
        $i18n = Craft::$app->getI18n();
        $siteTranslations = $i18n->translations['site'] ?? null;
        $language = Craft::$app->language;
        $i18n->translations['site'] = new MessageSource([
            'forceTranslation' => true,
            'on missingTranslation' => function (MissingTranslationEvent $event): void {
                $event->translatedMessage = ['Headline' => 'Titel', 'Title' => 'Titel'][$event->message] ?? $event->message;
            },
        ]);
        Craft::$app->language = 'de';

        try {
            $attributes = Craft::$app->getElementSources()->getTableAttributesForFieldLayouts([
                $this->fieldLayout('Headline', 'plainText2'),
                $this->fieldLayout('Title', 'plainText2'),
            ]);
            self::assertSame(['Titel', 'Titel'], array_column($attributes, 'label'));
        } finally {
            $i18n->translations['site'] = $siteTranslations;
            Craft::$app->language = $language;
        }
    }

    protected function _before(): void
    {
        parent::_before();

        $this->field = new PlainText([
            'name' => 'Plain Text',
            'handle' => 'elementSourcesPlainText',
        ]);

        if (!Craft::$app->getFields()->saveField($this->field)) {
            throw new RuntimeException('Could not save the field.');
        }
    }

    protected function _after(): void
    {
        Craft::$app->getFields()->deleteField($this->field);

        parent::_after();
    }

    private function fieldLayout(string $label, ?string $handle = null): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new CustomField($this->field, [
            'label' => $label,
            'handle' => $handle,
            'uid' => StringHelper::UUID(),
        ])]);
        $fieldLayout->setTabs([$tab]);

        return $fieldLayout;
    }
}
