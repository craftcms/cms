<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\Html;

use CraftCms\Cms\Component\Contracts\Statusable;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Html;
use Illuminate\Container\Attributes\Singleton;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Singleton]
readonly class StatusHtml
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  string|null  $appearance  The indicator's `appearance` (`solid`, `outline-fill`, or `outline`), or `null` for its default.
     */
    public function statusIndicatorHtml(string $status, array $attributes = [], ?string $appearance = null): ?string
    {
        $label = Arr::get($attributes, 'label', ucfirst($status));

        // An SVG icon rather than the legacy `data-icon` glyph, whose icon font
        // styles only load on legacy-rendered pages.
        if ($status === 'draft') {
            return Html::tag('craft-icon', '', [
                ...Icons::resolveIconData('draft'),
                'label' => sprintf('%s %s',
                    t('Status:'),
                    $label ?? t('Draft'),
                ),
            ]);
        }

        $color = Arr::get($attributes, 'color') ?? $this->indicatorFill($status);
        $attributes = [];

        if ($color instanceof Color) {
            $color = $color->value;
        }

        $attributes['label'] = $label ? sprintf('%s %s', t('Status:'), $label) : null;
        $attributes['fill'] = $color;
        $attributes['appearance'] = $appearance;
        $attributes['shape'] = $this->statusShape($status);

        return Html::tag('craft-indicator', '', $attributes);
    }

    /**
     * Returns the `craft-indicator` fill for a status's dot: its own status colors, or the warning
     * variant for `warning`. Returns `null` for any other status.
     *
     * Mirrors `statusFill()` in `@craftcms/ui`.
     *
     * @return 'live'|'enabled'|'pending'|'expired'|'disabled'|'warning'|null
     */
    public function statusFill(string $status): ?string
    {
        return match ($status) {
            'live' => 'live',
            'on', 'active', 'enabled' => 'enabled',
            'pending' => 'pending',
            'off', 'suspended', 'expired' => 'expired',
            'disabled', 'inactive' => 'disabled',
            'warning' => 'warning',
            default => null,
        };
    }

    /**
     * Returns the `craft-indicator` fill for any status: its {@see statusFill()}, the color it
     * names, or gray.
     */
    public function indicatorFill(string $status): string
    {
        return $this->statusFill($status) ?? match ($status) {
            'turquoise' => Color::Teal->value,
            'grey' => Color::Gray->value,
            default => (Color::tryFrom($status) ?? Color::Gray)->value,
        };
    }

    /**
     * Returns the shape a status's dot takes when the user's “Use shapes to represent statuses”
     * preference is on: a triangle for pending, a square for expired, suspended and off, a
     * diamond for “all” (an empty status), and a circle for everything else.
     *
     * Mirrors `statusShape()` in `@craftcms/ui`.
     *
     * @return 'circle'|'square'|'triangle'|'diamond'
     */
    public function statusShape(string $status): string
    {
        return match ($status) {
            '', 'all' => 'diamond',
            'pending' => 'triangle',
            'off', 'suspended', 'expired' => 'square',
            default => 'circle',
        };
    }

    /**
     * @param  string|null  $appearance  The indicator's `appearance`, or `null` for its default.
     */
    public function componentStatusIndicatorHtml(Statusable $component, ?string $appearance = null): ?string
    {
        $status = $component->getStatus();

        if ($status === null) {
            return null;
        }

        if ($status === 'draft') {
            return $this->statusIndicatorHtml('draft');
        }

        $statusDef = $component::statuses()[$status] ?? [];

        // Just to give the `statusIndicatorHtml` clean types
        if (is_string($statusDef)) {
            $statusDef = ['label' => $statusDef];
        }

        return $this->statusIndicatorHtml($status, $statusDef, $appearance);
    }

    /** @param array<string, mixed> $config */
    public function statusLabelHtml(array $config = []): ?string
    {
        $config += [
            'color' => Color::Gray->value,
            'icon' => null,
            'label' => null,
            'shape' => null,
        ];

        if ($config['color'] instanceof Color) {
            $config['color'] = $config['color']->value;
        }

        // An icon, when supplied, replaces the badge's default indicator dot
        // through the `prefix` slot.
        $contents = '';
        if ($config['icon']) {
            $contents .= Html::tag('craft-icon', '', array_merge(
                Icons::resolveIconData($config['icon']),
                ['slot' => 'prefix'],
            ));
        }

        if ($config['label']) {
            $contents .= Html::encode($config['label']);
        }

        return Html::tag('craft-badge', $contents, [
            'fill' => $config['color'],
            'shape' => $config['shape'],
        ]);
    }

    public function componentStatusLabelHtml(Statusable $component): ?string
    {
        $status = $component->getStatus();

        if (! $status) {
            return null;
        }

        $config = $component::statuses()[$status] ?? [];
        if (is_string($config)) {
            $config = ['label' => $config];
        }
        $config['color'] ??= $this->indicatorFill($status);
        $config['shape'] ??= $this->statusShape($status);
        $config['label'] ??= match ($status) {
            'draft' => t('Draft'),
            default => ucfirst($status),
        };

        return $this->statusLabelHtml($config);
    }

    public function editedStatusLabelHtml(): string
    {
        return $this->statusLabelHtml([
            'color' => Color::Violet,
            'icon' => 'pen-circle',
            'label' => t('Edited'),
        ]);
    }
}
