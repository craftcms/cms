<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\Concerns;

use CraftCms\Cms\Cp\Enums\Size;
use CraftCms\Cms\Support\Facades\Deprecator;

/**
 * Fluent `size` support for components whose custom element accepts the
 * shared sizes. Strings (e.g. from Twig `ui()` config) are validated against
 * the {@see Size} enum.
 */
trait HasSize
{
    protected Size|string|null $size = null;

    public function size(Size|string|null $size): static
    {
        $this->size = $size;

        return $this;
    }

    public function getSize(): ?string
    {
        if ($this->size === null) {
            return null;
        }

        $size = $this->size instanceof Size ? $this->size : Size::from($this->size);

        if ($size === Size::Zero) {
            Deprecator::log('Size::Zero', 'The `zero` size has been deprecated. A `plain` button with `flush()` set should be used instead.');

            return null;
        }

        return $size->value;
    }
}
