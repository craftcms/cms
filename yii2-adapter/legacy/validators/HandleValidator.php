<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\validators;

use yii\validators\Validator;
use function CraftCms\Cms\t;

/**
 * Class HandleValidator.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class HandleValidator extends Validator
{
    public static string $handlePattern = '[a-zA-Z][a-zA-Z0-9_]*';

    public static array $baseReservedWords = [
        'attribute',
        'attributeLabels',
        'attributeNames',
        'attributes',
        'dateCreated',
        'dateUpdated',
        'errors',
        'false',
        'fields',
        'handle',
        'id',
        'n',
        'name',
        'no',
        'rules',
        'this',
        'true',
        'uid',
        'y',
        'yes',
    ];

    public array $reservedWords = [];

    /**
     * @inheritdoc
     */
    protected function validateValue($value): ?array
    {
        $message = null;

        if (!preg_match(sprintf('/^%s$/', static::$handlePattern), $value)) {
            $message = $this->message ?? t('“{handle}” isn’t a valid handle.', ['handle' => $value]);
        } else {
            $reservedWords = array_merge($this->reservedWords, static::$baseReservedWords);
            $reservedWords = array_map('strtolower', $reservedWords);
            if (in_array(strtolower($value), $reservedWords, true)) {
                $message = t('“{handle}” is a reserved word.', ['handle' => $value]);
            }
        }

        return $message ? [$message, ['handle' => $value]] : null;
    }
}
