<?php

declare(strict_types=1);

namespace CraftCms\Cms\Validation\Rules;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Validation\Concerns\LabelsAttributes;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class UriFormatRule implements ValidationRule, ValidatorAwareRule
{
    use LabelsAttributes;

    public function __construct(
        /**
         * @var bool Whether we should ensure that "{slug}" is used within the URI format.
         */
        public bool $requireSlug = false,

        /**
         * @var bool Whether to ensure that the URI format doesn’t begin with the `routing.actionTrigger` or `routing.cpTrigger` config setting.
         */
        public bool $disallowTriggers = true,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->requireSlug && ! ElementHelper::doesUriFormatHaveSlugTag($value)) {
            $fail(t('{attribute} must contain “{slug}”', [
                'attribute' => $this->attributeLabel($attribute),
            ]));

            return;
        }

        if ($this->disallowTriggers && ($setting = self::conflictingTrigger((string) $value)) !== null) {
            $fail(t('{attribute} cannot start with the {setting} config setting.', [
                'attribute' => $this->attributeLabel($attribute),
                'setting' => $setting,
            ]));
        }
    }

    /** @internal */
    public static function conflictingTrigger(string $uri): ?string
    {
        $routing = Cms::config()->routing;
        $firstSegment = explode('/', trim($uri, '/'), 2)[0];

        if ($firstSegment === $routing->actionTrigger) {
            return 'routing.actionTrigger';
        }

        return $routing->cpTrigger && $firstSegment === $routing->cpTrigger ? 'routing.cpTrigger' : null;
    }
}
