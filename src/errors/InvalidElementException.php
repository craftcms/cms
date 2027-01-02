<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\errors;

use Craft;
use craft\base\ElementInterface;
use craft\helpers\ArrayHelper;
use Throwable;

/**
 * InvalidElementException represents an exception caused by setting an invalid element.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class InvalidElementException extends ElementException
{
    public function __construct(ElementInterface $element, ?string $message = null, int $code = 0, ?Throwable $previous = null)
    {
        if ($message === null) {
            $error = ArrayHelper::firstValue($element->getFirstErrors());
            $message = $error
                ? str_replace('*', '', $error)
                : Craft::t('app', 'The {type} is invalid.', [
                    'type' => $element::lowerDisplayName(),
                ]);
        }

        parent::__construct($element, $message, $code, $previous);
    }

    /**
     * @return string the user-friendly name of this exception
     */
    public function getName(): string
    {
        return 'Invalid element';
    }
}
