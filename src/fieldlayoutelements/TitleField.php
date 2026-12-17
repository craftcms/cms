<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\fieldlayoutelements;

use Craft;
use craft\base\ElementInterface;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;

/**
 * TitleField represents a Title field that can be included in field layouts.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.5.0
 */
class TitleField extends TextField
{
    /**
     */
    public bool $mandatory = true;

    /**
     */
    public string $attribute = 'title';

    /**
     */
    public bool $translatable = true;

    /**
     */
    public ?int $maxlength = 255;

    /**
     */
    public bool $required = true;

    /**
     */
    public bool $autofocus = true;

    /**
     */
    public function __construct($config = [])
    {
        // We didn't start removing autofocus from fields() until 3.5.6
        unset(
            $config['mandatory'],
            $config['attribute'],
            $config['translatable'],
            $config['maxlength'],
            $config['required'],
            $config['autofocus']
        );

        parent::__construct($config);
    }

    /**
     */
    public function fields(): array
    {
        $fields = parent::fields();
        unset(
            $fields['mandatory'],
            $fields['attribute'],
            $fields['translatable'],
            $fields['maxlength'],
            $fields['required'],
            $fields['autofocus']
        );
        return $fields;
    }

    /**
     */
    public function defaultLabel(?ElementInterface $element = null, bool $static = false): ?string
    {
        return Craft::t('app', 'Title');
    }

    /**
     */
    public function formHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if (
            $element &&
            !$static &&
            (!isset($element->slug) || ElementHelper::isTempSlug($element->slug))
        ) {
            $view = Craft::$app->getView();

            $language = $element->getSite()->language;
            $charMap = $language !== Craft::$app->language
                ? StringHelper::asciiCharMap(true, $language)
                : null;

            $view->registerJsWithVars(fn($titleId, $slugId, $charMap): string => <<<JS
(() => {
  const slugInput = $('#' + $slugId);
  if (slugInput.length && !slugInput.val().length) {
    new Craft.SlugGenerator($('#' + $titleId), slugInput, {
        charMap: $charMap,
    });
  }
})();
JS, [
                $view->namespaceInputId($this->id()),
                $view->namespaceInputId('slug'),
                $charMap,
            ]);
        }

        return parent::formHtml($element, $static);
    }

    /**
     */
    public function isCrossSiteCopyable(ElementInterface $element): bool
    {
        return true;
    }

    /**
     */
    protected function actionMenuItems(?ElementInterface $element = null, bool $static = false): array
    {
        $items = [];

        if (Craft::$app->getUser()->getIsAdmin()) {
            $items[] = $this->copyAttributeAction();
        }

        return $items;
    }
}
