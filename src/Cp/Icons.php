<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\CmsAssets;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Html;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

use function CraftCms\Cms\template;

/**
 * @since 6.0.0
 */
readonly class Icons
{
    private const array LEGACY_ICON_MAP = [
        'alert' => 'triangle-exclamation',
        'asc' => 'arrow-down-short-wide',
        'asset' => 'image',
        'assets' => 'image',
        'circleuarr' => 'circle-arrow-up',
        'collapse' => 'down-left-and-up-right-to-center',
        'condition' => 'diamond',
        'darr' => 'arrow-down',
        'date' => 'calendar',
        'desc' => 'arrow-down-wide-short',
        'disabled' => 'circle-dashed',
        'done' => 'circle-check',
        'downangle' => 'chevron-down',
        'draft' => 'scribble',
        'edit' => 'pencil',
        'enabled' => 'circle',
        'expand' => 'up-right-and-down-left-from-center',
        'external' => 'arrow-up-right-from-square',
        'field' => 'pen-to-square',
        'help' => 'circle-question',
        'home' => 'house',
        'info' => 'circle-info',
        'insecure' => 'unlock',
        'larr' => 'arrow-left',
        'layout' => 'table-layout',
        'leftangle' => 'chevron-left',
        'listrtl' => 'list-flip',
        'location' => 'location-dot',
        'mail' => 'envelope',
        'menu' => 'bars',
        'move' => 'grip-dots',
        'newstamp' => 'certificate',
        'paperplane' => 'paper-plane',
        'plugin' => 'plug',
        'rarr' => 'arrow-right',
        'refresh' => 'arrows-rotate',
        'remove' => 'xmark',
        'rightangle' => 'chevron-right',
        'rotate' => 'rotate-left',
        'routes' => 'signs-post',
        'search' => 'magnifying-glass',
        'secure' => 'lock',
        'settings' => 'gear',
        'shareleft' => 'share-flip',
        'shuteye' => 'eye-slash',
        'sidebar-left' => 'sidebar',
        'sidebar-right' => 'sidebar-flip',
        'structure' => 'list-tree',
        'structurertl' => 'list-tree-flip',
        'template' => 'file-code',
        'time' => 'clock',
        'tool' => 'wrench',
        'uarr' => 'arrow-up',
        'upangle' => 'chevron-up',
        'view' => 'eye',
        'wand' => 'wand-magic-sparkles',
    ];

    private const array ORIENTATION_DEPENDENT_ICONS = [
        'sidebar-start' => ['ltr' => 'sidebar', 'rtl' => 'sidebar-flip'],
        'sidebar-end' => ['ltr' => 'sidebar-flip', 'rtl' => 'sidebar'],
    ];

    private const array EARTH_ALIASES = ['world', 'earth'];

    /**
     * Custom icons drawn by mirroring another icon, mapped to the icon they mirror.
     * `resources/js/bootstrap/icons.ts` lists them too.
     */
    private const array FLIPPED_ICONS = [
        'list-flip' => 'list',
        'list-tree-flip' => 'list-tree',
        'share-flip' => 'share',
        'sidebar-nav-flip' => 'sidebar-nav',
        'sidebar-nav-flip-light' => 'sidebar-nav-light',
    ];

    public static function resolveIconName(string $icon): string
    {
        if (isset(self::LEGACY_ICON_MAP[$icon])) {
            return self::LEGACY_ICON_MAP[$icon];
        }

        if (in_array($icon, self::EARTH_ALIASES)) {
            return self::earth();
        }

        if (isset(self::ORIENTATION_DEPENDENT_ICONS[$icon])) {
            $orientation = I18N::getLocale()->getOrientation();

            return self::ORIENTATION_DEPENDENT_ICONS[$icon][$orientation];
        }

        return $icon;
    }

    public static function resolveIconFamily(string $icon): string
    {
        // Every action menu item on every Matrix block resolves its icon's family, so cache it to check the files once
        // per icon.
        static $families = [];

        if (isset($families[$icon])) {
            return $families[$icon];
        }

        foreach (['custom-icons', 'solid', 'brands', 'regular'] as $family) {
            if (is_file(CmsAssets::resourcesPath("icons/$family/$icon.svg"))) {
                return $families[$icon] = $family;
            }
        }

        return $families[$icon] = 'solid';
    }

    /** @return array{name: string, family: string} */
    public static function resolveIconData(string $icon): array
    {
        // Resolve the family from the resolved name, not the raw one.
        $name = self::resolveIconName($icon);

        return [
            'name' => $name,
            'family' => self::resolveIconFamily($name),
        ];
    }

    /**
     * Returns whether an icon is one of Craft’s own icons, which `<craft-icon>` can fetch by name, rather than a
     * custom icon, the path to an SVG file, or SVG markup, which have to be inlined with {@see self::svg()}.
     *
     * @since 6.0.0
     */
    public static function isSystemIcon(string $icon): bool
    {
        return preg_match('/^([a-z\-]+\/)?[\da-z\-]+$/', $icon) === 1;
    }

    public static function resolveIconPath(string $icon): string
    {
        $icon = self::resolveIconName($icon);

        // A name can include its folder, as in `custom-icons/craft-cms`, as `<craft-icon>` names do.
        if (str_contains($icon, '/')) {
            return CmsAssets::resourcesPath("icons/$icon.svg");
        }

        return CmsAssets::resourcesPath(sprintf('icons/%s/%s.svg', self::resolveIconFamily($icon), $icon));
    }

    public static function svg(?string $icon, ?string $fallbackLabel = null, ?string $altText = null): ?string
    {
        if ($icon === null) {
            return null;
        }

        static $cache = [];

        $cacheKey = md5(serialize([$icon, $fallbackLabel, $altText]));

        if (array_key_exists($cacheKey, $cache)) {
            return $cache[$cacheKey];
        }

        $attributes = [
            'focusable' => 'false',
        ];

        $icon = self::resolveIconName($icon);

        if (isset(self::FLIPPED_ICONS[$icon])) {
            $icon = self::FLIPPED_ICONS[$icon];
            $attributes['style'] = ['scale' => '-1 1'];
        }

        try {
            if ($customIcon = IconSets::parse($icon)) {
                [$setHandle, $name] = $customIcon;
                $svg = app(IconSets::class)->getIconSetByHandle($setHandle)?->getSvg($name);

                // Html::svg() treats anything without an <svg> tag as a file path
                if ($svg === null || stripos($svg, '<svg') === false) {
                    throw new InvalidArgumentException("Invalid custom icon: $icon");
                }

                $svg = Html::svg($svg, throwException: true);
            } elseif (self::isSystemIcon($icon)) {
                $path = self::resolveIconPath($icon);

                if (! file_exists($path)) {
                    throw new InvalidArgumentException("Invalid system icon: $icon");
                }

                $svg = file_get_contents($path);
            } else {
                $svg = Html::svg($icon, true, throwException: true);
            }
        } catch (InvalidArgumentException $e) {
            Log::warning("Could not load icon: {$e->getMessage()}", [__METHOD__]);

            if (! $fallbackLabel) {
                return $cache[$cacheKey] = '';
            }

            return $cache[$cacheKey] = self::fallbackSvg($fallbackLabel);
        }

        if ($altText !== null) {
            $attributes['aria'] = ['label' => $altText];
            $attributes['role'] = 'img';
        } else {
            $attributes['aria'] = [
                'hidden' => 'true',
                'labelledby' => false,
            ];
        }

        // The branch above reads system icons straight off disk rather than
        // going through Html::svg(), so anything that helper normalizes has to
        // be repeated here. The XML declaration matters most: several of the
        // bundled custom icons carry one, and it reaches the CP as unparsable
        // markup. Harmless for icons that never had one.
        $svg = preg_replace(Html::XML_DECLARATION_RE, '', $svg);
        $svg = preg_replace(Html::TITLE_TAG_RE, '', $svg);

        try {
            $svg = Html::modifyTagAttributes($svg, $attributes);
        } catch (InvalidArgumentException) {
        }

        return $cache[$cacheKey] = $svg;
    }

    /**
     * Returns the HTML for a thumbnail that shows an icon, such as an entry type’s icon or an Icon field’s value,
     * small within a box that fills the thumbnail’s space.
     *
     * @param  string|null  $color  The color to give the thumbnail, such as an entry type’s.
     */
    public static function thumbHtml(string $icon, ?string $color = null): string
    {
        return Html::tag('div', self::svg($icon), [
            'class' => ['thumb', 'icon-thumb', 'w-[var(--c-thumb-icon-size,24px)] h-[var(--c-thumb-icon-size,24px)]'],
            'data-color' => $color,
        ]);
    }

    public static function fallbackSvg(string $label): string
    {
        static $cache = [];

        return $cache[$label] ??= template('_includes/fallback-icon-svg', [
            'label' => $label,
        ]);
    }

    public static function earth(): string
    {
        $tzGroup = explode('/', Cms::timezone(), 2)[0];

        return match ($tzGroup) {
            'Africa' => 'earth-africa',
            'Asia' => 'earth-asia',
            'Australia' => 'earth-oceania',
            'Europe', 'GMT', 'UTC' => 'earth-europe',
            default => 'earth-americas',
        };
    }
}
