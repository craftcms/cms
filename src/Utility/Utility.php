<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility;

use CraftCms\Cms\Component\Contracts\ComponentInterface;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Form;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use LogicException;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
abstract class Utility implements ComponentInterface
{
    /**
     * Returns the utility’s unique identifier.
     *
     * The ID should be in `kebab-case`, as it will be visible in the URL (`admin/utilities/the-handle`).
     */
    abstract public static function id(): string;

    /**
     * Returns the utility’s SVG icon if it has one.
     *
     * The returned icon can be a system icon’s name (e.g. `'whiskey-glass-ice'`),
     * the path to an SVG file, or raw SVG markup.
     *
     * System icons can be found in `src/icons/solid/`.
     */
    public static function icon(): ?string
    {
        return null;
    }

    /**
     * Returns the number that should be shown in the utility’s nav item badge.
     *
     * If `0` is returned, no badge will be shown
     */
    public static function badgeCount(): int
    {
        return 0;
    }

    /**
     * Returns the utility’s content as UI nodes.
     *
     * When this returns a UI, it’s shown in place of {@see contentHtml()}, and
     * {@see contentHtml()} renders it as HTML for code that still asks for HTML.
     */
    public static function ui(): ?Ui
    {
        return null;
    }

    /**
     * Returns where the utility’s {@see self::ui()} is submitted, if it’s a form.
     *
     * The submit button sits in the page footer.
     */
    public static function form(): ?UtilityForm
    {
        return null;
    }

    /**
     * Returns the utility's content HTML.
     *
     * By default, this renders {@see self::ui()} as HTML, inside a form with a
     * submit button when {@see self::form()} returns one. HTML can't nest
     * forms, so a UI with both {@see self::form()} and a {@see Form} node
     * throws a {@see LogicException}.
     */
    public static function contentHtml(): string
    {
        $ui = static::ui();

        if ($ui === null) {
            return '';
        }

        $form = static::form();

        if ($form !== null) {
            // HTML can't nest forms: the browser drops an inner form's tag, so
            // its controls would post to the utility's action.
            if (self::containsForm($ui->nodes())) {
                throw new LogicException(sprintf('%s can’t render its UI as HTML, as it has a form() and a Form node.', static::class));
            }

            $ui = Ui::make([
                Form::make('utility-form', [
                    ...$ui->nodes(),
                    Button::make('utility-form-submit', $form->submitButtonLabel ?? t('Save'))
                        ->submit()
                        ->variant('primary'),
                ])->action($form->action),
            ])->gap($ui->getGap());
        }

        return app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve($ui, new UiContext));
    }

    /** @param list<Node> $nodes */
    private static function containsForm(array $nodes): bool
    {
        return array_any($nodes, fn (Node $node): bool => $node instanceof Form || self::containsForm($node->children()));
    }

    /**
     * Returns the utility's content HTML.
     */
    public static function toolbarHtml(): string
    {
        return '';
    }

    /**
     * Returns the utility’s toolbar HTML.
     */
    public static function footerHtml(): string
    {
        return '';
    }

    /**
     * Returns the title of the utility page being shown, when it's a subpage
     * of the utility (`admin/utilities/the-handle/…`), such as one of its
     * items.
     *
     * A subpage takes this title, and gets a breadcrumb of its own after a
     * link back to the utility.
     */
    public static function subpageTitle(): ?string
    {
        return null;
    }

    /**
     * Returns whether the utility’s page should cap its content at the control
     * panel’s readable width and center it, as settings pages do.
     *
     * Return a CSS length, such as `'40rem'`, to cap it at that width instead.
     */
    public static function contentMaxWidth(): bool|string
    {
        return false;
    }

    #[\Override]
    public static function isSelectable(): bool
    {
        return true;
    }
}
