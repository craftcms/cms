<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility;

/**
 * Where a utility’s UI posts its values, and the label of the button that submits them.
 *
 * @since 6.0.0
 */
final readonly class UtilityForm
{
    public function __construct(
        public string $action,
        public ?string $submitButtonLabel = null,
        /** Whether the fields are cleared after a successful submission, rather than keeping what was submitted. */
        public bool $resetOnSuccess = false,
    ) {}

    public static function make(string $action, ?string $submitButtonLabel = null, bool $resetOnSuccess = false): self
    {
        return new self($action, $submitButtonLabel, $resetOnSuccess);
    }
}
