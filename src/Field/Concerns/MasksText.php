<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Concerns;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Field\Contracts\MaskableFieldInterface;
use CraftCms\Cms\Support\Facades\Security;

/**
 * Implements {@see MaskableFieldInterface} for text fields with `$charLimit` and
 * `$byteLimit` settings. Values that don’t fit `[REDACTED]` are redacted to `X`s, and hashes are cut to fit.
 *
 * @property ?int $charLimit
 * @property ?int $byteLimit
 *
 * @since 6.0.0
 */
trait MasksText
{
    public function redactValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($this->isEmptyForMask($value, $element)) {
            return $value;
        }

        $limit = $this->maskLimit();

        return $limit !== null && $limit < strlen('[REDACTED]') ? str_repeat('X', $limit) : '[REDACTED]';
    }

    public function hashValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($this->isEmptyForMask($value, $element)) {
            return $value;
        }

        $limit = $this->maskLimit();
        $hash = Security::exportHash($this->serializeValue($value, $element));

        return $limit !== null ? substr($hash, 0, $limit) : $hash;
    }

    private function isEmptyForMask(mixed $value, ?ElementInterface $element): bool
    {
        return in_array($this->serializeValue($value, $element), [null, ''], true);
    }

    /**
     * Returns the smaller of the field’s character and byte limits. Masked values are ASCII, so the two are the same.
     */
    protected function maskLimit(): ?int
    {
        $limits = array_filter([$this->charLimit, $this->byteLimit]);

        return $limits ? min($limits) : null;
    }
}
