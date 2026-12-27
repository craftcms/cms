<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Conditions;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Condition\BaseNumberConditionRule;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Nodes\Field;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;
use Override;
use UnexpectedValueException;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class FileSizeConditionRule extends BaseNumberConditionRule implements ElementConditionRuleInterface, ElementQueryConditionRuleInterface
{
    public static function isSelectableForCondition(ConditionInterface $condition): bool
    {
        if (! $condition instanceof AssetCondition) {
            return false;
        }

        return true;
    }

    public const string UNIT_B = 'B';

    public const string UNIT_KB = 'KB';

    public const string UNIT_MB = 'MB';

    public const string UNIT_GB = 'GB';

    /**
     * @var string The size unit
     *
     * @phpstan-var self::UNIT_B|self::UNIT_KB|self::UNIT_MB|self::UNIT_GB
     */
    public string $unit = self::UNIT_B;

    public function getLabel(): string
    {
        return t('File Size');
    }

    /** @return list<Node> */
    #[Override]
    protected function inputNodes(): array
    {
        return [
            ...parent::inputNodes(),
            Field::make(t('Unit'), Choice::make('unit')
                ->options(array_map(
                    fn (string $unit): array => ['value' => $unit, 'label' => $unit],
                    [self::UNIT_B, self::UNIT_KB, self::UNIT_MB, self::UNIT_GB],
                ))
                ->withoutPlaceholder()
                ->value($this->unit)),
        ];
    }

    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        if (in_array($this->operator, [self::OPERATOR_EMPTY, self::OPERATOR_NOT_EMPTY], true)) {
            AssetQuery::applySize($query, $this->paramValue());

            return;
        }

        $ranges = $this->_byteRanges();

        if ($ranges === []) {
            return;
        }

        $exclude = $this->_excludesRanges();
        $size = [$exclude ? 'and' : 'or'];

        foreach ($ranges as [$minBytes, $maxBytes]) {
            $range = [$exclude ? 'or' : 'and'];

            if ($minBytes !== null) {
                $range[] = ($exclude ? '< ' : '>= ').$minBytes;
            }

            if ($maxBytes !== null) {
                $range[] = ($exclude ? '> ' : '<= ').$maxBytes;
            }

            $size[] = $range;
        }

        AssetQuery::applySize($query, $size);
    }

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

        if ($ranges === []) {
            return true;
        }

        if ($size === null) {
            return false;
        }

        $inRange = array_any(
            $ranges,
            fn (array $range): bool => ($range[0] === null || $size >= $range[0]) && ($range[1] === null || $size <= $range[1]),
        );

        return $this->_excludesRanges() ? ! $inRange : $inRange;
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'unit' => ['required', 'string', Rule::in([
                self::UNIT_B,
                self::UNIT_KB,
                self::UNIT_MB,
                self::UNIT_GB,
            ])],
        ]);
    }

    /**
     * Returns the inclusive byte ranges that sizes must fall within, or outside of when {@see _excludesRanges()} is true.
     *
     * A `null` end leaves that side of the range open.
     *
     * @return list<array{int|null, int|null}>
     */
    private function _byteRanges(): array
    {
        return array_map(fn (array $range): array => $this->_intRange(...$range), $this->_unboundedByteRanges());
    }

    /**
     * Returns the byte ranges before they’re limited to integers, so bounds beyond the integer limits keep their meaning.
     *
     * @return list<array{int|float|null, int|float|null}>
     */
    private function _unboundedByteRanges(): array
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

            if (! is_array($values)) {
                return [];
            }

            // Nonnumeric values get a range that no size falls within
            return array_values(array_map(
                fn (mixed $value): array => is_numeric($value) ? $this->_byteRange((string) $value) : [1, 0],
                $values,
            ));
        }

        if ($this->value === '') {
            return [];
        }

        [$minBytes, $maxBytes] = $this->_byteRange($this->value);

        return [match ($this->operator) {
            self::OPERATOR_EQ, self::OPERATOR_NE => [$minBytes, $maxBytes],
            self::OPERATOR_LT => [null, $minBytes - 1],
            self::OPERATOR_LTE => [null, $maxBytes],
            self::OPERATOR_GT => [$maxBytes + 1, null],
            self::OPERATOR_GTE => [$minBytes, null],
            default => throw new UnexpectedValueException("Invalid file size operator: $this->operator"),
        }];
    }

    private function _excludesRanges(): bool
    {
        return in_array($this->operator, [self::OPERATOR_NE, self::OPERATOR_NOT_IN], true);
    }

    /**
     * Returns the min and max bytes that a value should actually represent, when the actual value is rounded to [[unit]].
     *
     * Bounds that don’t fit in an integer are returned as floats.
     *
     * @return array{int|float, int|float}
     */
    private function _byteRange(string $value): array
    {
        $int = filter_var($value, FILTER_VALIDATE_INT);

        if ($this->unit === self::UNIT_B) {
            return $int !== false ? [$int, $int] : [ceil((float) $value), floor((float) $value)];
        }

        $multiplier = match ($this->unit) {
            self::UNIT_GB => 1000 * 1000 * 1000,
            self::UNIT_MB => 1000 * 1000,
            self::UNIT_KB => 1000,
            default => throw new UnexpectedValueException("Invalid file size unit: $this->unit"),
        };

        // 1 KB == 500 - 1,499 B
        $maxDiff = intdiv($multiplier, 2);

        if ($int !== false && abs($int) < intdiv(PHP_INT_MAX, $multiplier)) {
            $bytes = $int * $multiplier;

            return [$bytes - $maxDiff, $bytes + $maxDiff - 1];
        }

        // Round off floating-point error, such as 2.007 * 1000 = 2007.0000000000002
        $bytes = round((float) $value * $multiplier, 6);

        return [ceil($bytes - $maxDiff), ceil($bytes + $maxDiff) - 1];
    }

    /**
     * Limits a byte range to integers.
     *
     * Bounds beyond the integer limits are clamped to them, or give a range that no size falls within.
     *
     * @return array{int|null, int|null}
     */
    private function _intRange(int|float|null $minBytes, int|float|null $maxBytes): array
    {
        if (is_float($minBytes)) {
            if ($minBytes >= (float) PHP_INT_MAX) {
                return [1, 0];
            }

            $minBytes = $minBytes <= (float) PHP_INT_MIN ? PHP_INT_MIN : (int) $minBytes;
        }

        if (is_float($maxBytes)) {
            if ($maxBytes <= (float) PHP_INT_MIN) {
                return [1, 0];
            }

            $maxBytes = $maxBytes >= (float) PHP_INT_MAX ? PHP_INT_MAX : (int) $maxBytes;
        }

        return [$minBytes, $maxBytes];
    }

    /** @return array<string, bool|float|int|string|null> */
    #[Override]
    public function getConfig(): array
    {
        return array_merge(parent::getConfig(), [
            'unit' => $this->unit,
        ]);
    }
}
