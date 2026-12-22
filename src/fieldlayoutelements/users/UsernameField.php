<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\fieldlayoutelements\users;

use Craft;
use craft\base\ElementInterface;
use craft\elements\User;
use craft\fieldlayoutelements\TextField;
use yii\base\InvalidArgumentException;

/**
 * UsernameField represents a Username field that can be included in the user field layout.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.0.0
 */
class UsernameField extends TextField
{
    public bool $mandatory = true;

    public string $attribute = 'username';

    public ?int $maxlength = 255;

    public bool $autofocus = true;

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

    public function defaultLabel(?ElementInterface $element = null, bool $static = false): ?string
    {
        return Craft::t('app', 'Username');
    }

    protected function inputHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if (Craft::$app->getConfig()->getGeneral()->useEmailAsUsername) {
            return null;
        }

        if (!$static && $element instanceof User) {
            // Show the username as read-only if the current user can't change it
            $currentUser = Craft::$app->getUser()->getIdentity();
            $static = !$currentUser || !$element->canChangeUsername($currentUser);
        }

        return parent::inputHtml($element, $static);
    }

    protected function inputAttributes(?ElementInterface $element = null, bool $static = false): array
    {
        if (!$element instanceof User) {
            throw new InvalidArgumentException(sprintf('%s can only be used in user field layouts.', self::class));
        }

        return [
            'autocomplete' => $element->getIsCurrent() ? 'username' : 'off',
        ];
    }
}
