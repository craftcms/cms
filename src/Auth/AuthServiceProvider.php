<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth;

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Address\Policies\AddressPolicy;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Policies\AssetPolicy;
use CraftCms\Cms\Asset\Policies\VolumeFolderPolicy;
use CraftCms\Cms\Auth\OAuthServer\Http\Controllers\ApproveAuthorizationController;
use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Auth\PersonalAccessTokens\PersonalAccessTokens;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Enums\Theme;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Policies\ElementPolicy;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Policies\EntryPolicy;
use CraftCms\Cms\Field\Elements\ContentBlock;
use CraftCms\Cms\Field\Policies\ContentBlockPolicy;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Release\Models\Release;
use CraftCms\Cms\Release\Policies\ReleasePolicy;
use CraftCms\Cms\Structure\Data\Structure;
use CraftCms\Cms\Structure\Policies\StructurePolicy;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Users as UsersFacade;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\User\Notifications\SendQueuedUserNotifications;
use CraftCms\Cms\User\Policies\UserPolicy;
use CraftCms\Cms\User\UserPermissions;
use DateInterval;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Exceptions\OAuthServerException;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController as PassportApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException as LeagueException;
use Override;

use function CraftCms\Cms\craftAuth;

/**
 * @since 6.0.0
 */
class AuthServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $config = $this->app->make(Repository::class);

        if (! class_exists($config->get('auth.providers.users.model'))) {
            $config->set('auth.providers.users.model', User::class);
        }

        $config->set('auth.providers.craft', array_replace([
            'driver' => 'eloquent',
            'model' => User::class,
        ], $config->get('auth.providers.craft', [])));
        $config->set('auth.guards.craft', array_replace([
            'driver' => 'session',
            'provider' => 'craft',
            'remember' => 20160,
        ], $config->get('auth.guards.craft', [])));
        $config->set('auth.guards.craft-mcp', array_replace([
            'driver' => 'passport',
            'provider' => 'craft',
        ], $config->get('auth.guards.craft-mcp', [])));
        $config->set('auth.guards.'.Gql::AUTH_GUARD, array_replace([
            'driver' => 'passport',
            'provider' => 'craft',
        ], $config->get('auth.guards.'.Gql::AUTH_GUARD, [])));

        $this->app->bind(SendQueuedNotifications::class, SendQueuedUserNotifications::class);

        // Passport’s own approval route can complete any authorization request in the session, including one started
        // on an OAuth resource’s route, so Craft’s controller checks it doesn’t grant resources’ scopes
        $this->app->bindIf(PassportApproveAuthorizationController::class, ApproveAuthorizationController::class);

        // Passport enables the device authorization grant by default, but Craft has no views for it. Apps that want it
        // can set this back to `true` from a service provider's `register()` method, and register the device views.
        Passport::$deviceCodeGrantEnabled = false;

        $this->registerPermissions();
        $this->registerEvents();
    }

    public function boot(): void
    {
        $this->bootRedirects();
        $this->registerElementPolicies();

        // Passport defaults to one-year access and refresh tokens. `??=` keeps lifetimes the app sets itself.
        Passport::$tokensExpireIn ??= new DateInterval('PT1H');
        Passport::$refreshTokensExpireIn ??= new DateInterval('P30D');

        $this->app->booted(fn () => $this->app->make(PersonalAccessTokens::class)->registerPassportScopes());
    }

    private function bootRedirects(): void
    {
        Authenticate::redirectUsing(function (Request $request): ?string {
            if ($request->isCpRequest()) {
                return Cms::config()->routing->cpTrigger.'/login';
            }

            // The `AuthenticationException` redirect callback resolves the current site's login URL
            return null;
        });

        RedirectIfAuthenticated::redirectUsing(fn (Request $request) => URL::defaultReturnUrl());
    }

    private function registerPermissions(): void
    {
        /**
         * This hooks our permission system into
         * Laravel's Gate authorization system
         */
        Gate::after(function (Authenticatable $user, string $ability, ?bool $result): ?bool {
            if (! $user instanceof CraftUser) {
                return null;
            }

            /**
             * Only check our permissions when the
             * result was not explicitly set.
             */
            if ($result !== null) {
                return $result;
            }

            if (
                $user->isAdmin() ||
                Edition::get() === Edition::Solo
            ) {
                return true;
            }

            $userId = $user->getCraftUserId();

            if (! $userId) {
                return null;
            }

            if (! app(UserPermissions::class)->doesUserHavePermission($userId, $ability)) {
                return null;
            }

            return true;
        });
    }

    private function registerEvents(): void
    {
        // Clients registered through an OAuth resource have no `updated_at` value until they’re authorized, so garbage
        // collection can delete the ones that never are.
        Event::listen(fn (AccessTokenCreated $event) => Passport::client()->newQuery()
            ->whereKey($event->clientId)
            ->whereNull('updated_at')
            ->toBase()
            ->update(['updated_at' => Passport::client()->freshTimestampString()]));

        // League only requires a PKCE challenge from public clients and accepts the plain method, but every client needs
        // an S256 challenge. Checking matched routes covers Passport’s own authorization route as well as Craft’s, which
        // extend its controller. League trims the challenge and treats a blank one as missing.
        Event::listen(function (RouteMatched $event): void {
            $controller = (string) $event->route->getControllerClass();
            $authorizes = is_a($controller, PassportAuthorizationController::class, true);

            if (! $authorizes && ! is_a($controller, PassportApproveAuthorizationController::class, true)) {
                return;
            }

            $resources = $this->app->make(OAuthResources::class);
            $handle = $event->route->defaults['oauthResource'] ?? null;

            // A resource’s routes can outlive it, such as in a long-lived worker after it’s turned off. Passport could
            // still reuse an earlier approval there, or approve a consent screen shown before, without the resource’s
            // checks.
            if (is_string($handle) && ! $resources->get($handle)) {
                abort(404);
            }

            if (! $authorizes) {
                return;
            }

            $challenge = $event->request->query('code_challenge');

            if ($event->request->query('code_challenge_method') !== 'S256' || ! is_string($challenge) || trim($challenge) === '') {
                throw new OAuthServerException(LeagueException::invalidRequest('code_challenge', 'Only S256 PKCE is supported.'));
            }

            // Passport’s own authorization route can’t grant an OAuth resource’s scopes. Only the resource’s route
            // checks its permissions and access levels, and keeps its tokens from carrying other resources’ scopes.
            // League grants the default scopes when the request’s scope is missing or blank.
            if ($handle === null) {
                $scope = $event->request->query('scope');
                $scope = is_scalar($scope) ? trim((string) $scope) : '';
                $scope = $scope !== '' ? $scope : trim(Passport::$defaultScope);

                foreach (explode(' ', $scope) as $identifier) {
                    if ($identifier !== '' && $resources->reserves($identifier)) {
                        throw new OAuthServerException(LeagueException::invalidScope($identifier));
                    }
                }
            }
        });

        Event::listen(function (Authenticated $event): void {
            if ($event->guard !== Cms::config()->security->getAuthGuard()) {
                return;
            }

            Sites::refreshSites();
            app(RequestedSite::class)->reset();
            Cms::forgetTimezone();
        });

        Event::listen(Login::class, function (Login $event): void {
            if ($event->guard !== Cms::config()->security->getAuthGuard()) {
                return;
            }

            $user = $event->user instanceof CraftUser ? $event->user->asElement() : null;

            if (! $user) {
                return;
            }

            UsersFacade::handleValidLogin($user);

            app(AuthMethods::class)->setRememberedUsername($user);

            // A remember cookie doesn't prove the user knows their password, so it can't start an elevated session
            $passwordConfirmationKey = Cms::config()->security->getPasswordConfirmationKey();
            $guard = craftAuth();

            if ($guard instanceof SessionGuard && $guard->viaRemember()) {
                Session::forget($passwordConfirmationKey);
            } else {
                Session::put($passwordConfirmationKey, now()->unix());
            }

            Theme::rememberPreference($user);
        });

        Event::listen(Failed::class, function (Failed $event): void {
            if ($event->guard !== Cms::config()->security->getAuthGuard()) {
                return;
            }

            $user = $event->user instanceof CraftUser ? $event->user->asElement() : null;

            if (! $user) {
                return;
            }

            UsersFacade::handleInvalidLogin($user);
        });

        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->guard !== Cms::config()->security->getAuthGuard()) {
                return;
            }

            app(Impersonation::class)->setImpersonatorId(null);
            Cms::forgetTimezone();

            if ($event->user instanceof CraftUser) {
                Theme::rememberPreference($event->user->asElement());
            }
        });
    }

    private function registerElementPolicies(): void
    {
        Gate::policy(Address::class, AddressPolicy::class);
        Gate::policy(Asset::class, AssetPolicy::class);
        Gate::policy(VolumeFolder::class, VolumeFolderPolicy::class);
        Gate::policy(ContentBlock::class, ContentBlockPolicy::class);
        Gate::policy(Entry::class, EntryPolicy::class);
        Gate::policy(Structure::class, StructurePolicy::class);
        Gate::policy(Release::class, ReleasePolicy::class);
        Gate::policy(UserElement::class, UserPolicy::class);

        // Laravel uses the first registered parent class's policy for subclasses, so this must come last.
        Gate::policy(Element::class, ElementPolicy::class);
    }
}
