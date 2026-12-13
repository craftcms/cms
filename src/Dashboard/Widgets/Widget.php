<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard\Widgets;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Component\ComponentHelper;
use CraftCms\Cms\Component\Concerns\ConfigurableComponent;
use CraftCms\Cms\Component\Concerns\SavableComponent;
use CraftCms\Cms\Component\Contracts\ProjectConfigCompatible;
use CraftCms\Cms\Component\Exceptions\MissingComponentException;
use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Dashboard\Models\Widget as WidgetModel;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use Override;

/**
 * Provides a base implementation for dashboard widgets.
 *
 * @since 6.0.0
 */
abstract class Widget extends Component implements WidgetInterface
{
    use ConfigurableComponent;
    use SavableComponent;

    public ?int $colspan = null;

    /**
     * The widget’s color: a {@see Color} value, or `null` for none. Widgets are gray unless given another color.
     */
    public ?string $color = Color::Gray->value;

    /**
     * Whether the widget's settings will be kept in project config, as on the dashboards admins set up in
     * Settings → Dashboard. Only widgets that implement {@see ProjectConfigCompatible} are.
     */
    public bool $forProjectConfig = false;

    abstract public function component(): ?string;

    /** @return array<string, mixed> */
    public function props(): array
    {
        return [];
    }

    #[Override]
    public static function isSelectable(): bool
    {
        if (static::isProjectConfigOnly()) {
            return false;
        }

        if (static::allowMultipleInstances()) {
            return true;
        }

        return ! app(Dashboard::class)->doesUserHaveWidget(static::class);
    }

    /**
     * Returns whether the widget can only be added in Settings → Dashboard, to
     * the dashboards admins set up, and not by users to their own. Such
     * widgets aren't selectable (see {@see isSelectable()}), but users still
     * get the ones admins add.
     */
    public static function isProjectConfigOnly(): bool
    {
        return false;
    }

    /**
     * Returns whether the widget can be selected more than once.
     *
     * @return bool Whether the widget can be selected more than once
     */
    protected static function allowMultipleInstances(): bool
    {
        return true;
    }

    /**
     * Returns the widget’s SVG icon, if it has one.
     *
     * The returned icon can be a system icon’s name (e.g. `'whiskey-glass-ice'`),
     * the path to an SVG file, or raw SVG markup.
     *
     * System icons can be found in `src/icons/solid/`.
     */
    #[Override]
    public static function icon(): ?string
    {
        return null;
    }

    /**
     * Returns the widget’s maximum colspan.
     *
     * @return int|null The widget’s maximum colspan, if it has one
     */
    #[Override]
    public static function maxColspan(): ?int
    {
        return null;
    }

    /**
     * Returns the display name of this class.
     *
     * @return string The display name of this class.
     */
    #[Override]
    public static function displayName(): string
    {
        $classNameParts = explode('\\', static::class);

        return array_pop($classNameParts);
    }

    #[Override]
    public function getType(): string
    {
        return static::class;
    }

    #[Override]
    public function getIcon(): ?string
    {
        return static::icon();
    }

    #[Override]
    public function getDisplayName(): string
    {
        return static::displayName();
    }

    #[Override]
    public function getMaxColspan(): ?int
    {
        return static::maxColspan();
    }

    /**
     * Returns the widget’s title.
     *
     * @return string|null The widget’s title.
     */
    #[Override]
    public function getTitle(): ?string
    {
        // Default to the widget's display name
        return static::displayName();
    }

    /**
     * Returns the widget’s subtitle.
     *
     * @return string|null The widget’s subtitle
     */
    #[Override]
    public function getSubtitle(): ?string
    {
        return null;
    }

    #[Override]
    public function validationData(): array
    {
        return $this->getSettings();
    }

    /** @param array<string, mixed>|WidgetModel $config */
    public static function fromConfig(array|WidgetModel $config): WidgetInterface
    {
        if ($config instanceof WidgetModel) {
            $config = $config->toArray();
        }

        $config = Arr::except($config, ['uid', 'userId', 'inheritedKey', 'sortOrder', 'enabled', 'hidden', 'tab']);

        // Settings can come from users, and settings kept in project config can be templates, so only the caller says
        // whether they are.
        if (is_array($config['settings'] ?? null)) {
            unset($config['settings']['forProjectConfig']);
        }

        // Legacy widgets throw on properties they don't have.
        if (! property_exists((string) ($config['type'] ?? ''), 'forProjectConfig')) {
            unset($config['forProjectConfig']);
        }

        try {
            return ComponentHelper::createComponent($config, WidgetInterface::class);
        } catch (MissingComponentException $e) {
            $config['errorMessage'] = $e->getMessage();
            $config['expectedType'] = $config['type'];
            unset($config['type']);

            return new MissingWidget($config);
        }
    }
}
