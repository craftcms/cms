<?php

namespace craft\elements\conditions\assets;

use Craft;
use craft\base\conditions\BaseNumberConditionRule;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\AssetQuery;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Cp;
use craft\helpers\Html;
use craft\helpers\Json;
use yii\base\InvalidValueException;

/**
 * File Size condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class FileSizeConditionRule extends BaseNumberConditionRule implements ElementConditionRuleInterface
{
    public const UNIT_B = 'B';
    public const UNIT_KB = 'KB';
    public const UNIT_MB = 'MB';
    public const UNIT_GB = 'GB';

    /**
     * @var string The size unit
     * @phpstan-var self::UNIT_B|self::UNIT_KB|self::UNIT_MB|self::UNIT_GB
     */
    public string $unit = self::UNIT_B;

    /**
     * @inheritdoc
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'File Size');
    }

    /**
     * @inheritdoc
     */
    protected function inputHtml(): string
    {
        $unitId = 'unit';
        return Html::tag('div',
            parent::inputHtml() .
            Html::hiddenLabel(Craft::t('app', 'Unit'), $unitId) .
            Cp::selectHtml([
                'name' => 'unit',
                'id' => $unitId,
                'options' => [
                    ['value' => self::UNIT_B, 'label' => self::UNIT_B],
                    ['value' => self::UNIT_KB, 'label' => self::UNIT_KB],
                    ['value' => self::UNIT_MB, 'label' => self::UNIT_MB],
                    ['value' => self::UNIT_GB, 'label' => self::UNIT_GB],
                ],
                'value' => $this->unit,
            ]),
            [
                'class' => ['flex', 'flex-nowrap'],
            ]
        );
    }

    /**
     * @inheritdoc
     */
    public function getExclusiveQueryParams(): array
    {
        return ['size'];
    }

    /**
     * @inheritdoc
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        /** @var AssetQuery $query */
        if (in_array($this->operator, [self::OPERATOR_EMPTY, self::OPERATOR_NOT_EMPTY], true)) {
            $query->size($this->paramValue());
            return;
        }

        $ranges = $this->_byteRanges();

        if (empty($ranges)) {
            return;
        }

        $exclude = $this->_excludesRanges();
        $size = [$exclude ? 'and' : 'or'];

        foreach ($ranges as [$minBytes, $maxBytes]) {
            $range = [$exclude ? 'or' : 'and'];

            if ($minBytes !== null) {
                $range[] = ($exclude ? '< ' : '>= ') . $minBytes;
            }

            if ($maxBytes !== null) {
                $range[] = ($exclude ? '> ' : '<= ') . $maxBytes;
            }

            $size[] = $range;
        }

        $query->size($size);
    }

    /**
     * @inheritdoc
     */
    public function matchElement(ElementInterface $element): bool
    {
        /** @var Asset $element */
        $size = $element->size;

        if ($this->operator === self::OPERATOR_EMPTY) {
            return $size === null;
        }

        if ($this->operator === self::OPERATOR_NOT_EMPTY) {
            return $size !== null;
        }

        $ranges = $this->_byteRanges();

        if (empty($ranges)) {
            return true;
        }

        if ($size === null) {
            return false;
        }

        $inRange = false;

        foreach ($ranges as [$minBytes, $maxBytes]) {
            if (($minBytes === null || $size >= $minBytes) && ($maxBytes === null || $size <= $maxBytes)) {
                $inRange = true;
                break;
            }
        }

        return $this->_excludesRanges() ? !$inRange : $inRange;
    }

    /**
     * Returns the inclusive byte ranges that sizes must fall within, or outside of when [[_excludesRanges()]] is true.
     *
     * A `null` end leaves that side of the range open.
     *
     * @return array{int|null,int|null}[]
     */
    private function _byteRanges(): array
    {
        if ($this->operator === self::OPERATOR_BETWEEN) {
            if ($this->value === '' && $this->maxValue === '') {
                return [];
            }

            return [[
                $this->value !== '' ? $this->_byteRange($this->value)[0] : null,
                $this->maxValue !== '' ? $this->_byteRange($this->maxValue)[1] : null,
            ]];
        }

        if (in_array($this->operator, [self::OPERATOR_IN, self::OPERATOR_NOT_IN], true)) {
            $values = Json::decodeIfJson($this->value);

            if (!is_array($values)) {
                return [];
            }

            // Nonnumeric values get a range that no size falls within
            return array_values(array_map(fn(mixed $value) => is_numeric($value) ? $this->_byteRange((string)$value) : [1, 0], $values));
        }

        if ($this->value === '') {
            return [];
        }

        [$minBytes, $maxBytes] = $this->_byteRange($this->value);

        return [ match ($this->operator) {
            self::OPERATOR_EQ, self::OPERATOR_NE => [$minBytes, $maxBytes],
            // Strict bounds at the integer limits get a range that no size falls within
            self::OPERATOR_LT => $minBytes === PHP_INT_MIN ? [1, 0] : [null, $minBytes - 1],
            self::OPERATOR_LTE => [null, $maxBytes],
            self::OPERATOR_GT => $maxBytes === PHP_INT_MAX ? [1, 0] : [$maxBytes + 1, null],
            self::OPERATOR_GTE => [$minBytes, null],
            default => throw new InvalidValueException("Invalid file size operator: $this->operator"),
        }];
    }

    private function _excludesRanges(): bool
    {
        return in_array($this->operator, [self::OPERATOR_NE, self::OPERATOR_NOT_IN], true);
    }

    /**
     * @inheritdoc
     */
    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [
            ['unit'], 'in', 'range' => [
                self::UNIT_B,
                self::UNIT_KB,
                self::UNIT_MB,
                self::UNIT_GB,
            ],
        ];
        return $rules;
    }

    /**
     * Returns the min and max bytes that a value should actually represent, when the actual value is rounded to [[unit]].
     *
     * @phpstan-return array{int,int}
     */
    private function _byteRange(string $value): array
    {
        $isInteger = (bool)preg_match('/^\s*-?\d+\s*$/', $value);

        if ($this->unit === self::UNIT_B) {
            return $isInteger ? [(int)$value, (int)$value] : [(int)ceil((float)$value), (int)floor((float)$value)];
        }

        $multiplier = 1;

        switch ($this->unit) {
            case self::UNIT_GB:
                $multiplier *= 1000;
            // no break
            case self::UNIT_MB:
                $multiplier *= 1000;
            // no break
            case self::UNIT_KB:
                $multiplier *= 1000;
                break;
            default:
                throw new InvalidValueException("Invalid file size unit: $this->unit");
        }

        // 1 KB == 500 - 1,499 B
        $maxDiff = intdiv($multiplier, 2);

        if ($isInteger && abs((int)$value) < intdiv(PHP_INT_MAX, $multiplier)) {
            $bytes = (int)$value * $multiplier;
            return [$bytes - $maxDiff, $bytes + $maxDiff - 1];
        }

        // Round off floating-point error, such as 2.007 * 1000 = 2007.0000000000002
        $bytes = round((float)$value * $multiplier, 6);

        return [$this->_clampBytes(ceil($bytes - $maxDiff)), $this->_clampBytes(ceil($bytes + $maxDiff) - 1)];
    }

    /**
     * Converts a byte count to an integer, clamped to the integer limits.
     */
    private function _clampBytes(float $bytes): int
    {
        if ($bytes >= PHP_INT_MAX) {
            return PHP_INT_MAX;
        }

        if ($bytes <= PHP_INT_MIN) {
            return PHP_INT_MIN;
        }

        return (int)$bytes;
    }

    /**
     * @inheritdoc
     */
    public function getConfig(): array
    {
        return array_merge(parent::getConfig(), [
            'unit' => $this->unit,
        ]);
    }
}
