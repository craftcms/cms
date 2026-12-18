<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\test\mockclasses\models;

use craft\base\Model;
use DateTime;

/**
 * Class ExampleModel.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class ExampleModel extends Model
{
    public mixed $exampleParam = null;

    public DateTime|string|null $exampleDateParam = null;

    public ?DateTime $dateCreated = null;

    public ?DateTime $dateUpdated = null;

    public ?string $nullableStringParam = null;

    public string $stringParam;

    public ?int $nullableIntParam = null;

    public int $intParam;

    public ?float $nullableFloatParam = null;

    public float $floatParam;

    public int|float|null $nullableNumericParam = null;

    public int|float $numericParam;

    public ?bool $nullableBoolParam = null;

    public bool $boolParam;

    /**
     * @inheritdoc
     */
    public function datetimeAttributes(): array
    {
        $attr = parent::datetimeAttributes();
        $attr[] = 'exampleDateParam';

        return $attr;
    }

    public function fields(): array
    {
        $fields = parent::fields();
        $resolveNotNullableProperty = fn(self $model, string $field) => $this->$field ?? null;
        $fields['stringParam'] = $resolveNotNullableProperty;
        $fields['intParam'] = $resolveNotNullableProperty;
        $fields['floatParam'] = $resolveNotNullableProperty;
        $fields['numericParam'] = $resolveNotNullableProperty;
        $fields['boolParam'] = $resolveNotNullableProperty;
        return $fields;
    }
}
