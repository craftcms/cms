<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Navigation;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\Updates;
use CraftCms\Cms\Utility\Utility;
use CraftCms\Cms\View\HtmlStack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

use function CraftCms\Cms\cp_redirect;
use function CraftCms\Cms\t;
use function CraftCms\Cms\template;

/**
 * @since 6.0.0
 */
readonly class UtilitiesController
{
    public function __construct(
        private Utilities $utilitiesService,
    ) {}

    /**
     * The nav's badge counts, keyed by nav item id, so the control panel can
     * refresh them without a visit — each utility's as well as the Utilities
     * item's.
     */
    public function badgeCount(Navigation $navigation): JsonResponse
    {
        return new JsonResponse([
            'badgeCounts' => (object) $navigation->getBadgeCounts(),
        ]);
    }

    public function index(): RedirectResponse
    {
        $utilities = $this->utilitiesService->getAuthorizedUtilityTypes();

        if ($utilities->isEmpty()) {
            abort(403, 'User not permitted to view Utilities');
        }

        // Don’t go to the Updates or Upgrade utilities by default if there are any others
        $firstUtility = $utilities->first(fn (string $utility): bool => $utility !== Updates::class) ?? $utilities->first();

        /** @var class-string<Utility> $firstUtility */
        return cp_redirect('utilities/'.$firstUtility::id());
    }

    public function show(string $id, HtmlStack $htmlStack, UiResolver $uiResolver): RedirectResponse|Response
    {
        $class = $this->utilitiesService->getUtilityTypeById($id);

        if ($class === null) {
            return $this->index();
        }

        if ($this->utilitiesService->checkAuthorization($class) === false) {
            abort(403, sprintf('User not permitted to access the “%s” utility.', $class::displayName()));
        }

        // Capture each chunk so only the assets the utility itself registers
        // end up on the page props. Draining the whole stack here would also
        // swallow the global CP asset bundle (jQuery, Garnish, legacy cp.js,
        // the `window.Craft` config) that `HandleInertiaRequests` registers for
        // every CP request, leaving `app.blade.php`'s `<head>` empty on the
        // initial page load.
        $ui = $class::ui();
        $form = $ui === null ? null : $class::form();
        $content = $htmlStack->capture(fn (): string => $ui === null ? $class::contentHtml() : '');
        $toolbar = $htmlStack->capture(fn (): string => $class::toolbarHtml());
        $footer = $htmlStack->capture(fn (): string => $class::footerHtml());

        $subpageTitle = $class::subpageTitle();

        return Inertia::render('utilities/Show', [
            'crumbs' => array_filter([
                new ActionItem()->label(t('Utilities'))->href(Url::cpUrl('utilities')),
                new ActionItem()->label($class::displayName())
                    ->href($subpageTitle !== null ? Url::cpUrl("utilities/$id") : null),
                $subpageTitle !== null ? new ActionItem()->label($subpageTitle) : null,
            ]),
            'id' => $id,
            'title' => $subpageTitle ?? $class::displayName(),
            'ui' => $ui === null ? null : $uiResolver->resolve($ui, new UiContext),
            'submit' => $form === null ? null : ['url' => $form->action, 'method' => 'post'],
            'submitButtonLabel' => $form?->submitButtonLabel,
            'resetOnSuccess' => $form->resetOnSuccess ?? false,
            // The HTML itself still renders through `DynamicHtmlRenderer`,
            // which compiles it as a Vue template — utility content can
            // reference Vue components (e.g. `<ProjectConfig>`).
            'contentHtml' => $content->html,
            'toolbarHtml' => $toolbar->html,
            'footerHtml' => $footer->html,
            'contentMaxWidth' => $class::contentMaxWidth(),
            // Picked up by `AppLayout`'s `useAppendHtml()`, which appends and
            // executes these against the document on mount and on subsequent
            // Inertia visits.
            'headHtml' => self::join($content->headHtml, $toolbar->headHtml, $footer->headHtml),
            'bodyHtml' => self::join($content->bodyHtml, $toolbar->bodyHtml, $footer->bodyHtml),
        ]);
    }

    /**
     * Joins the non-empty asset chunks captured for a utility.
     */
    private static function join(string ...$parts): string
    {
        return implode(PHP_EOL, array_filter($parts, fn (string $part): bool => $part !== ''));
    }
}
