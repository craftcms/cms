<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Ai\Tasks\Assistant;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\AboutCraft;
use CraftCms\Cms\Cp\Alerts;
use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Cp\Enums\Theme;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Cp\Navigation;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Cp\SiteSwitcher;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\ElementIndexViewStates;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Queue\QueueState;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Facades\Assets;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Update\Updates;
use CraftCms\Cms\User\EditUserScreens;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\AiGuidance;
use CraftCms\Cms\View\HtmlStack;
use CraftCms\Cms\View\LegacyAssets\CpAsset;
use CraftCms\Cms\View\LegacyAssets\InternalAssetRegistry;
use CraftCms\Cms\View\ViewServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Inertia\DeferProp;
use Inertia\Inertia;
use Inertia\Middleware;
use Inertia\OnceProp;
use Inertia\Support\Header;
use Override;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUserElement;

/**
 * @since 6.0.0
 */
class HandleInertiaRequests extends Middleware
{
    /**
     * Marks a request whose `app` root view should receive the HTML stack.
     *
     * @see self::compose()
     */
    private const string RENDERS_ROOT_VIEW = '_craft_renders_root_view';

    #[Override]
    public function handle(Request $request, Closure $next)
    {
        $htmlStack = app(HtmlStack::class);

        app(InternalAssetRegistry::class)->register(CpAsset::class);

        foreach (Cp::sharedModules() as $specifier => $url) {
            $htmlStack->jsImport($specifier, $url);
        }

        /**
         * The flag lives on the request because the Yii2 adapter's legacy action
         * bridge re-dispatches a duplicate of this request, which inherits its
         * attributes.
         */
        $request->attributes->set(self::RENDERS_ROOT_VIEW, true);

        $response = parent::handle($request, $next);

        /*
         * Because we have both inertia and non-inertia pages we have a bit of
         * code in cp.ts that figures out when we need a full refresh or not.
         * That check relies on `x-redirect` which is usually set by Yii, but
         * sometimes we need to redirect from within laravel. This adds the
         * header so our cp.ts code still works.
         *
         * Once everything is inertia, this should be able to be removed.
         */
        if (
            $request->isMethod('GET') &&
            $request->inertia() &&
            ! $response->headers->has(Header::INERTIA) &&
            str_contains((string) $response->headers->get('Content-Type'), 'text/html')
        ) {
            $response->headers->set('X-Redirect', $request->fullUrl());
        }

        return $response;
    }

    /**
     * Passes the request's head and body HTML to the `app` root view.
     *
     * Registered once at boot by {@see ViewServiceProvider}, rather than per request: a
     * long-lived worker such as Laravel Octane keeps the view factory between requests, so per-request
     * composers would pile up, and earlier requests' composers would drain their stale stacks first.
     * `headHtml()` and `bodyHtml()` drain as they render, so a second composer would also overwrite the
     * assets with empty strings.
     */
    public function compose(View $view): void
    {
        if (! request()->attributes->getBoolean(self::RENDERS_ROOT_VIEW)) {
            return;
        }

        $htmlStack = app(HtmlStack::class);

        $view->with([
            'headHtml' => $htmlStack->headHtml(),
            'bodyHtml' => $htmlStack->bodyHtml(),
        ]);
    }

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    #[Override]
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * It covers plugins' Vite builds as well as the control panel's, so an open tab reloads to pick up a republished
     * plugin build rather than keep running the old one.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    #[Override]
    public function version(Request $request): ?string
    {
        $version = Cp::vite()->manifestHash();
        $pluginsHash = app(Plugins::class)->getViteManifestHash();

        return $pluginsHash === null ? $version : md5($version.$pluginsHash);
    }

    /**
     * The page URL exactly as requested. Inertia only carries a link's `#fragment` over to the page when the URL
     * matches, and the default resolver re-sorts and re-encodes the query string.
     */
    #[Override]
    public function urlResolver(): Closure
    {
        return fn (Request $request): string => $request->getRequestUri();
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function share(Request $request): array
    {
        $isInstalled = Cms::isInstalled();

        if (! $isInstalled) {
            return [
                ...parent::share($request),
                // The CP boot reads its config from here, as it does once Craft is installed.
                'craft' => fn (): array => ['general' => Cp::inertiaConfig()],
            ];
        }

        // The site the CP is working with, not the request's: `getCurrentSite()`
        // is documented to always be the primary site on a CP request, so
        // sharing it would have every screen read the primary site's content
        // no matter which one `?site=` names.
        $currentSite = app(RequestedSite::class)->get() ?? Sites::getCurrentSite();
        $updates = app(Updates::class);
        $nav = app(Navigation::class);
        $progressService = app(JobProgress::class);
        $currentUser = null;
        $generalConfig = app(GeneralConfig::class);

        $updatePending = $updates->isCraftUpdatePending();

        if (! $updatePending) {
            $currentUser = currentUserElement();
        }

        return [
            ...parent::share($request),
            // Always included, so a partial reload can't consume the flashed
            // messages without delivering them.
            'messages' => Inertia::always(fn (): array => Flash::all()),
            // Messages for the page to broadcast to every open control panel
            // tab, such as an element save. Always included for the same reason.
            'broadcasts' => Inertia::always(fn () => session()->getBroadcasts()),
            // @deprecated Read `messages`, which also carries notices, message
            // settings and ids.
            'flash' => fn (): array => [
                'success' => Flash::getSuccess(),
                'error' => Flash::getError(),
            ],
            'queue' => fn (): QueueState|array => Schema::hasTable(Table::JOBPROGRESS) ? new QueueState($progressService) : [
                'displayedJob' => null,
                'hasReservedJobs' => false,
                'hasWaitingJobs' => false,
            ],
            'isMultiSite' => fn () => Sites::isMultiSite(),
            // Disabling admin changes locks settings, not content, so only
            // settings screens are read-only for it. Other screens that can be
            // read-only, such as releases, pass their own `readOnly` prop.
            'readOnly' => function () use ($request, $generalConfig): bool {
                $settingsPath = ltrim(trim((string) $generalConfig->routing->cpTrigger, '/').'/settings', '/');

                return ! $generalConfig->allowAdminChanges && $request->is($settingsPath, "$settingsPath/*");
            },
            'locale' => fn () => app()->getLocale(),
            // Alerts link to control panel pages, which site pages mustn't reveal.
            ...($currentUser !== null && $request->isCpRequest() ? [
                'alerts' => $this->alertsProp($request),
            ] : []),
            ...($currentUser !== null && $nav->hasSourceBadges() ? [
                'navSourceBadges' => Inertia::defer(fn (): object => (object) $nav->getSourceBadgeCounts()),
            ] : []),
            'craft' => fn (): array => [
                'csrfTokenValue' => csrf_token(),
                'csrfTokenName' => '_token',
                'general' => Cp::inertiaConfig(),
                'system' => [
                    'name' => Cms::systemName(),
                    'icon' => (Edition::isAtLeast(Edition::Pro) ? Cp::iconHtml() : null) ?? Icons::svg('c-outline'),
                    // Only the login and other auth pages show it, so it's sent once rather than with every visit.
                    'logo' => Inertia::once(Cp::logoHtml(...)),
                ],
                'app' => [
                    'version' => Cms::VERSION,
                    'edition' => Edition::get()->toArray(),
                    'needsAttention' => app(AboutCraft::class)->needsAttention(),
                ],
                'site' => $currentSite ? [
                    'id' => $currentSite->id,
                    'handle' => $currentSite->handle,
                    'url' => $currentSite->getBaseUrl(),
                ] : null,
                'currentUser' => $currentUser ? [
                    'id' => $currentUser->id,
                    'username' => $currentUser->username,
                    'email' => $currentUser->email,
                    // Not `->name`, which would load the user's field layout to check that `name` isn't a field
                    'name' => $currentUser->getName(),
                    ...$this->thumbProps($currentUser),
                    // The colors of the user’s default photo, which their own messages and comments are tinted with.
                    'photoColors' => $currentUser->photoColors(),
                    'admin' => $currentUser->admin,
                    'useShapes' => (bool) ($currentUser->getPreference('useShapes')
                        ?? $generalConfig->cp->accessibilityDefaults['useShapes']
                        ?? false),
                    'underlineLinks' => (bool) ($currentUser->getPreference('underlineLinks')
                        ?? $generalConfig->cp->accessibilityDefaults['underlineLinks']
                        ?? false),
                    'aiAssistant' => Assistant::isAvailable(),
                    // Whether the browser has pushed its element index view states this session (see `view-state-sync.ts`).
                    'elementIndexViewStatesSynced' => app(ElementIndexViewStates::class)->synced(),
                    'showPermissions' => app(EditUserScreens::class)->showPermissionsScreen(),
                    'showTokens' => app(EditUserScreens::class)->showTokensScreen($currentUser),
                    // Where the AI assistant’s guidance and skills are edited, for its chat to link to. Only on
                    // control panel requests, since they're control panel URLs.
                    'personalGuidanceUrl' => $request->isCpRequest() && Assistant::isAvailable() ? Url::cpUrl('myaccount/'.EditUserScreens::AI_ASSISTANT) : null,
                    ...$request->isCpRequest() && app(Utilities::class)->checkAuthorization(AiGuidance::class) ? [
                        'aiGuidanceUrl' => Url::cpUrl('utilities/'.AiGuidance::id()),
                        'aiSkillsUrl' => AiGuidance::skillsUrl(),
                    ] : ['aiGuidanceUrl' => null, 'aiSkillsUrl' => null],
                ] : null,
                // Outside `currentUser`, so logged-out pages (login, the
                // updater) follow the system theme too.
                'theme' => Theme::forUser($currentUser)->value,
                'readOnly' => ! $generalConfig->allowAdminChanges,
                'maintenanceMode' => app()->isDownForMaintenance(),
                'devMode' => app()->hasDebugModeEnabled(),
                'allowAdminChanges' => $generalConfig->allowAdminChanges,
                'orientation' => I18N::getLocale()->getOrientation(),
                // Site pages, such as the front-end login fallback, mustn't reveal the `cpTrigger`.
                'baseCpUrl' => $request->isCpRequest() ? cp_url() : null,
                'actionUrl' => action_url(),
                'baseApiUrl' => Api::craftApiEndpoint(),
                'nav' => $request->isCpRequest() ? $this->navProp($nav, $updatePending) : [],
                // The site switcher that leads the breadcrumbs. Per-request
                // rather than `once`, since its links point at whichever page
                // you're currently on.
                'siteCrumb' => fn () => app(SiteSwitcher::class)->crumb(),
                'navBadges' => fn (): object => $updatePending
                    ? (object) []
                    : (object) $nav->getBadgeCounts(),
            ],
        ];
    }

    /**
     * The control panel alerts: resolved with the page once what they come from is cached, and otherwise deferred,
     * so fetching it from Craft Console doesn't hold up the page.
     */
    private function alertsProp(Request $request): Closure|DeferProp
    {
        $path = $request->craftPath();

        if (app(Alerts::class)->areCached()) {
            return fn (): array => app(Alerts::class)->get($path);
        }

        return Inertia::defer(fn (): array => app(Alerts::class)->get($path, fetch: true));
    }

    /**
     * The nav tree, rebuilt on each visit so plugins and nav listeners can respond to the current request, but sent
     * only when it differs from the tree the client holds: the once prop's key is a hash of the tree, so a client that
     * names it in `X-Inertia-Except-Once-Props` keeps its copy, and gets the new tree as soon as anything in it changes.
     */
    private function navProp(Navigation $nav, bool $updatePending): OnceProp
    {
        // Keep the updater independent of tables or columns that pending migrations may add.
        $tree = $updatePending ? [] : array_map(fn (NavItem $item): array => $item->toArray(), $nav->getTree());

        return Inertia::once(fn (): array => $tree)->as('craft.nav.'.md5(Json::encode($tree)));
    }

    /**
     * The user's thumbnail, for the account menu:
     *
     * - `thumbHtml`: the thumbnail's HTML.
     * - `avatar`: the image the thumbnail shows, for `<craft-avatar>`, or `null` to draw the user's initials.
     * - `customThumb`: whether the thumbnail comes from the user field layout's thumb sources but isn't an image the
     *   avatar can show, such as an Icon field's icon, so `thumbHtml` should be shown instead.
     *
     * @return array{thumbHtml: string|null, avatar: array{src: string, srcset: string, animated: bool}|null, customThumb: bool}
     */
    private function thumbProps(User $user): array
    {
        $thumb = $user->getThumb();
        $asset = $thumb?->getAsset();
        $avatar = $asset ? $this->avatarImage($asset) : null;

        return [
            'thumbHtml' => $thumb?->getHtml(30),
            'avatar' => $avatar,
            'customThumb' => $avatar === null && $this->hasLayoutThumb($user),
        ];
    }

    /**
     * Whether one of the user field layout's thumb sources provides the user's thumbnail.
     */
    private function hasLayoutThumb(User $user): bool
    {
        $fieldLayout = $user->getFieldLayout();

        return array_any($fieldLayout->thumbSources ?? [], fn (string $key): bool => $fieldLayout->getThumbForElement($key, $user) !== null);
    }

    /**
     * An asset's image as square crops for `<craft-avatar>`, sized for the account menu's 28px button and 40px menu
     * item at up to twice their pixel density, or `null` if the asset can't be transformed. `animated` says whether the
     * image may be animated, so the avatar shows only its first frame.
     *
     * @return array{src: string, srcset: string, animated: bool}|null
     */
    private function avatarImage(Asset $asset): ?array
    {
        $urls = [];

        foreach ([40, 80] as $width) {
            $urls[$width] = Assets::getThumbUrl($asset, $width, iconFallback: false, mode: ImageTransformMode::Crop);

            if ($urls[$width] === null) {
                return null;
            }
        }

        return [
            'src' => $urls[40],
            'animated' => in_array(strtolower($asset->getExtension()), ['gif', 'webp'], true),
            'srcset' => implode(', ', array_map(fn (int $width, string $url): string => "$url {$width}w", array_keys($urls), $urls)),
        ];
    }
}
