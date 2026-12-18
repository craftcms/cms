<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Contracts;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Support\Security;

/**
 * A field type whose values exports can redact or hash, as well as remove.
 *
 * The values these methods return must pass the field’s own validation, so a redacted or hashed export can be
 * imported again. Empty values are returned unchanged.
 *
 * @since 6.0.0
 */
interface MaskableFieldInterface extends FieldInterface
{
    /**
     * Returns what exports replace a value with when the field’s export mask is Redact.
     */
    public function redactValue(mixed $value, ?ElementInterface $element): mixed;

    /**
     * Returns what exports replace a value with when the field’s export mask is Hash. The same value must hash the
     * same way every time, so hashed rows can still be matched up. Hash the field’s serialized value with
     * `Security::exportHash()`, so it matches exports of the same value elsewhere.
     *
     * A hash cut to fit a short length limit can match other values’ hashes.
     *
     * @see Security::exportHash()
     */
    public function hashValue(mixed $value, ?ElementInterface $element): mixed;
}
