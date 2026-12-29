<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\validators;

use Craft;
use CraftCms\Cms\Support\Facades\I18N;
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\IntlMoneyFormatter;
use Money\Money;
use NumberFormatter;
use yii\validators\Validator;
use function CraftCms\Cms\t;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class MoneyValidator extends Validator
{
    public int|null|float $max = null;

    public int|null|float $min = null;

    public function validateAttribute($model, $attribute): void
    {
        $currencies = new ISOCurrencies();
        $numberFormatter = new NumberFormatter(I18N::getFormattingLocale()->id, NumberFormatter::CURRENCY);
        $moneyFormatter = new IntlMoneyFormatter($numberFormatter, $currencies);
        $value = $model->{$attribute};

        if (!$value instanceof Money && !is_array($value)) {
            $this->addError($model, $attribute, Craft::t('yii', '{attribute} must be a number.', [
                'attribute' => $model->getAttributeLabel($attribute),
            ]));
            return;
        }

        if ($normalized = (!$value instanceof Money)) {
            $currency = !$value['currency'] instanceof Currency ? new Currency($value['currency']) : $value['currency'];
            $value = new Money($value['value'], $currency);
        }

        if ($this->max !== null) {
            $max = new Money($this->max, $value->getCurrency());

            if ($value->greaterThan($max)) {
                $this->addError($model, $attribute, t('{attribute} must be no greater than {max}.', [
                    'attribute' => $model->getAttributeLabel($attribute),
                    'max' => $moneyFormatter->format($max),
                ]));
            }
        }

        if ($this->min !== null) {
            $min = new Money($this->min, $value->getCurrency());

            if ($value->lessThan($min)) {
                $this->addError($model, $attribute, t('{attribute} must be no less than {min}.', [
                    'attribute' => $model->getAttributeLabel($attribute),
                    'min' => $moneyFormatter->format($min),
                ]));
            }
        }

        if ($normalized) {
            // Update the value on the model to the Money object
            $model->{$attribute} = $value;
        }
    }
}
