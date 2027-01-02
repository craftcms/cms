<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\fields;

use Craft;
use craft\base\CrossSiteCopyableFieldInterface;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\base\MergeableFieldInterface;
use craft\fields\data\JsonData;
use craft\helpers\Cp;
use craft\helpers\Html;
use craft\helpers\Json as JsonHelper;
use craft\web\assets\codemirror\CodeMirrorAsset;
use yii\base\InvalidArgumentException;
use yii\db\Schema;

/**
 * Icon represents an icon picker field.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.0
 */
class Json extends Field implements MergeableFieldInterface, CrossSiteCopyableFieldInterface
{
    public static function displayName(): string
    {
        return 'JSON';
    }

    public static function icon(): string
    {
        return 'brackets-curly';
    }

    public static function phpType(): string
    {
        return 'array|null';
    }

    public static function dbType(): string
    {
        return Schema::TYPE_JSON;
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof JsonData) {
            return $value;
        }

        return new JsonData($value);
    }

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            try {
                $value = JsonHelper::decode($value);
            } catch (InvalidArgumentException $e) {
                $value = [
                    '__ERROR__' => $e->getMessage(),
                    '__VALUE__' => $value,
                ];
            }
        }

        return new JsonData($value);
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        if ($value instanceof JsonData) {
            return $value->getValue() === null;
        }

        return parent::isValueEmpty($value, $element);
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        return $this->_inputHtml($value, false);
    }

    public function getStaticHtml(mixed $value, ElementInterface $element): string
    {
        return $this->_inputHtml($value, true);
    }

    private function _inputHtml(?JsonData $value, bool $static): string
    {
        $id = $this->getInputId();

        $view = Craft::$app->getView();
        $view->registerAssetBundle(CodeMirrorAsset::class);
        $view->registerJsWithVars(fn ($id, $static): string => <<<JS
(() => {
  const textarea = document.getElementById($id);
  const init = () => {
    new Craft.CodeEditor(textarea, {
      language: 'json',
      readOnly: $static,
      maxHeight: '550px',
    });
  };

  const intersectionObserver = new IntersectionObserver((entries) => {
    // was the field just made visible?
    if (entries[0].intersectionRatio !== 0) {
      intersectionObserver.disconnect();
      init();
    }
  });
  // The textarea is hidden behind a loading skeleton, so watch its container
  intersectionObserver.observe(textarea.parentNode);
})();
JS, [
            $view->namespaceInputId($id),
            $static,
        ]);

        return Html::beginTag('div', ['class' => 'json-field']) .
            Cp::textareaHtml([
                'id' => $id,
                'name' => $this->handle,
                'value' => $value?->getJson(true),
                'codeEditor' => ['language' => 'json', 'maxHeight' => '550px'],
                'readonly' => $static,
            ]) .
            Html::endTag('div');
    }

    public function getElementValidationRules(): array
    {
        return [
            [
                function (ElementInterface $element): void {
                    /** @var JsonData|null $value */
                    $value = $element->getFieldValue($this->handle);
                    if (isset($value['__ERROR__'])) {
                        $element->addError("field:$this->handle", Craft::t('app', '{attribute} must be valid JSON.', [
                            'attribute' => $this->getUiLabel(),
                        ]));
                    }
                },
            ],
        ];
    }

    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        if ($value === null) {
            return '';
        }
        /** @var JsonData $value */
        return Html::tag('code', Html::encode($value->getJson()));
    }

    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        return Html::tag('code', '{foo:"bar"}');
    }
}
