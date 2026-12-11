<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Enums;

/**
 * The spacing sizes, as the `--c-spacing-*` tokens name them.
 *
 * @since 6.0.0
 */
enum Spacing: string
{
    case None = 'none';
    case XSmall = 'xs';
    case Small = 'sm';
    case Medium = 'md';
    case Large = 'lg';
    case XLarge = 'xl';
    case XXLarge = '2xl';

    /**
     * The CSS length, which stays a valid length inside `calc()` when it's zero.
     */
    public function cssValue(): string
    {
        return $this === self::None ? '0px' : "var(--c-spacing-$this->value)";
    }
}
