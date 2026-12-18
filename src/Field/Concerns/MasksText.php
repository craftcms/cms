<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Concerns;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Field\Contracts\MaskableFieldInterface;
use CraftCms\Cms\Support\Facades\Security;

/**
 * Implements {@see MaskableFieldInterface} for text fields with `$charLimit` and
 * `$byteLimit` settings, cutting redacted and hashed values to fit them.
 *
 * @property ?int $charLimit
 * @property ?int $byteLimit
 *
 * @since 6.0.0
 */
trait MasksText
{
    public function redactValue(mixed $value, ?ElementInterface $element): string
    {
        return $this->fitToLimit('[redacted]');
    }

    public function hashValue(mixed $value, ?ElementInterface $element): string
    {
        return $this->fitToLimit(Security::exportHash($this->serializeValue($value, $element)));
    }

    /**
     * Cuts an ASCII string to the field’s character or byte limit.
     */
    private function fitToLimit(string $value): string
    {
        $limit = $this->byteLimit ?? $this->charLimit;

        return $limit ? substr($value, 0, $limit) : $value;
    }
}
