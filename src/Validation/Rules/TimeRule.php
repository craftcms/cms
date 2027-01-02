<?php

declare(strict_types=1);

namespace CraftCms\Cms\Validation\Rules;

use Closure;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Translation\Locale;
use CraftCms\Cms\Validation\Concerns\LabelsAttributes;
use DateTimeInterface;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use RuntimeException;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class TimeRule implements DataAwareRule, ValidationRule, ValidatorAwareRule
{
    /**
     * All of the data under validation.
     *
     * @var array<string, mixed>
     */
    private array $data = [];

    use LabelsAttributes;

    public function __construct(
        /**
         * @var string|null The minimum time allowed. Should be in the format `HH:MM` or reference another attribute under validation.
         *
         * @see $tooEarly for the customized message used when the time is too early
         */
        public ?string $min = null,

        /**
         * @var string|null The maximum time allowed. Should be in the format `HH:MM` or reference another attribute under validation.
         *
         * @see $tooLate for the customized message used when the time is too late
         */
        public ?string $max = null,

        /**
         * @var string|null user-defined error message used when the value is earlier than [[min]]
         */
        public ?string $tooEarly = null,

        /**
         * @var string|null user-defined error message used when the value is later than [[max]]
         */
        public ?string $tooLate = null,

        /**
         * @var string|null user-defined error message used when the value is out of range and [[min]] is greater than [[max]]
         */
        public ?string $outOfRange = null,

        /**
         * @var string|null user-defined error message
         */
        public ?string $message = null,
    ) {
        $this->message ??= t('{attribute} must be a time.');
        $this->tooEarly ??= t('{attribute} must be no earlier than {min}.');
        $this->tooLate ??= t('{attribute} must be no later than {max}.');
        $this->outOfRange ??= t('{attribute} must be between {min} and {max}.');
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $label = $this->attributeLabel($attribute);

        if (! $value instanceof DateTimeInterface) {
            $value = DateTimeHelper::toDateTime(['time' => $value], true);
        }

        if (! $value) {
            $fail(t($this->message, ['attribute' => $label]));

            return;
        }

        $min = null;
        $max = null;

        if (isset($this->min)) {
            $min = $this->data[$this->min] ?? $this->min;
            $min = DateTimeHelper::toDateTime(['time' => $min], true);

            if (! $min) {
                throw new RuntimeException("Invalid minimum time: $min");
            }
        }

        if (isset($this->max)) {
            $max = $this->data[$this->max] ?? $this->max;
            $max = DateTimeHelper::toDateTime(['time' => $max], true);

            if (! $max) {
                throw new RuntimeException("Invalid maximum time: $max");
            }
        }

        $time = DateTimeHelper::timeToSeconds($value);
        $minTime = DateTimeHelper::timeToSeconds($min);
        $maxTime = DateTimeHelper::timeToSeconds($max);

        // Overnight time range? (e.g. 10pm-2am)
        if ($minTime !== null && $maxTime !== null && $minTime > $maxTime) {
            if ($time < $minTime && $time > $maxTime) {
                $fail(t($this->outOfRange, [
                    'attribute' => $label,
                    'min' => I18N::getFormatter()->asTime($min, Locale::LENGTH_SHORT),
                    'max' => I18N::getFormatter()->asTime($max, Locale::LENGTH_SHORT),
                ]));
            }

            return;
        }

        if ($minTime !== null && $time < $minTime) {
            $fail(t($this->tooEarly, [
                'attribute' => $label,
                'min' => I18N::getFormatter()->asTime($min, Locale::LENGTH_SHORT),
            ]));
        }

        if ($maxTime !== null && $time > $maxTime) {
            $fail(t($this->tooLate, [
                'attribute' => $label,
                'max' => I18N::getFormatter()->asTime($max, Locale::LENGTH_SHORT),
            ]));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }
}
