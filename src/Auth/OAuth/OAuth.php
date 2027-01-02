<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\OAuth;

use Composer\InstalledVersions;
use CraftCms\Cms\Auth\Models\SsoIdentity;
use CraftCms\Cms\Auth\OAuth\Actions\ButtonRenderer;
use CraftCms\Cms\Auth\OAuth\Actions\IdentityResolver;
use CraftCms\Cms\Auth\OAuth\Actions\UserGroupResolver;
use CraftCms\Cms\Auth\OAuth\Actions\UserPopulator;
use CraftCms\Cms\Auth\OAuth\Actions\UserResolver;
use CraftCms\Cms\Auth\OAuth\Contracts\PopulatesOAuthUser;
use CraftCms\Cms\Auth\OAuth\Contracts\RendersOAuthButton;
use CraftCms\Cms\Auth\OAuth\Contracts\ResolvesOAuthIdentity;
use CraftCms\Cms\Auth\OAuth\Contracts\ResolvesOAuthUser;
use CraftCms\Cms\Auth\OAuth\Contracts\ResolvesOAuthUserGroups;
use CraftCms\Cms\Auth\OAuth\Data\ButtonData;
use CraftCms\Cms\Auth\OAuth\Data\ProviderDefinition;
use CraftCms\Cms\Auth\OAuth\Exceptions\MissingProviderCredentialsException;
use CraftCms\Cms\Auth\OAuth\Exceptions\ProviderConfigurationException;
use CraftCms\Cms\Auth\Passkeys\Passkeys;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\UserGroups;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\Contracts\Provider as SocialiteProvider;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\SocialiteManager;
use Laravel\Socialite\Two\AbstractProvider;
use RuntimeException;
use Throwable;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Scoped]
class OAuth
{
    public const string CONNECT_SESSION_KEY = 'craft.oauth.connect';

    public const array DRIVER_ICONS = [
        'apple' => 'apple',
        'azure' => 'microsoft',
        'azure-ad' => 'microsoft',
        'bitbucket' => 'bitbucket',
        'discord' => 'discord',
        'facebook' => 'facebook',
        'github' => 'github',
        'gitlab' => 'gitlab',
        'google' => 'google',
        'linkedin' => 'linkedin',
        'linkedin-openid' => 'linkedin',
        'microsoft' => 'microsoft',
        'slack' => 'slack',
        'slack-openid' => 'slack',
        'twitter' => 'twitter',
        'twitter-oauth-2' => 'x-twitter',
        'x' => 'x-twitter',
        'x-twitter' => 'x-twitter',
    ];

    /** @var Collection<string, ProviderDefinition>|null */
    private ?Collection $providerDefinitions = null;

    private readonly ?SocialiteFactory $socialite;

    public function __construct(
        private readonly GeneralConfig $generalConfig,
        private readonly ProjectConfig $projectConfig,
        private readonly UserGroups $userGroups,
    ) {
        $this->socialite = self::isAvailable()
            ? app(SocialiteFactory::class)
            : null;
    }

    public static function isAvailable(): bool
    {
        return Edition::get()->supportsOAuth() && InstalledVersions::isInstalled('laravel/socialite');
    }

    /**
     * @return Collection<string, ProviderDefinition>
     */
    public function getProviderDefinitions(): Collection
    {
        if ($this->providerDefinitions !== null) {
            return $this->providerDefinitions;
        }

        if (! self::isAvailable()) {
            return $this->providerDefinitions = collect();
        }

        return $this->providerDefinitions = collect($this->generalConfig->users->oauthProviders)
            ->mapWithKeys(function (mixed $config, int|string $handle): array {
                try {
                    [$handle, $config] = $this->normalizeProviderConfigEntry($handle, $config);
                    $definition = $this->normalizeProvider($handle, $config);
                } catch (MissingProviderCredentialsException $e) {
                    // Unset credentials are an environment matter, so even in debug mode
                    // the site keeps working without the provider.
                    Log::warning($e->getMessage().' The provider is unavailable until it has a client ID and client secret.');

                    return [];
                } catch (ProviderConfigurationException $e) {
                    if (app()->hasDebugModeEnabled()) {
                        throw $e;
                    }

                    report($e);

                    return [];
                }

                return $definition !== null ? [$handle => $definition] : [];
            });
    }

    public function getProviderDefinition(string $handle): ?ProviderDefinition
    {
        return $this->getProviderDefinitions()->get($handle);
    }

    /**
     * @param  bool|null  $isCpRequest  Whether the buttons link to the control panel’s redirect routes. Defaults to
     *                                  whether this is a control panel request. The `context` query param doesn't
     *                                  count, so a site page can’t be made to reveal control panel URLs.
     * @return HtmlString[]
     */
    public function getLoginButtons(?bool $isCpRequest = null): array
    {
        $isCpRequest ??= request()->isCpRequest();

        return $this->getProviderDefinitions()
            ->map(function (ProviderDefinition $provider) use ($isCpRequest): ?HtmlString {
                try {
                    return $this->renderButton($provider, $isCpRequest);
                } catch (RuntimeException $e) {
                    report($e);
                    Log::error($e->getMessage(), [__METHOD__]);

                    return null;
                }
            })
            ->filter()
            ->values()
            ->all();
    }

    public function buildProvider(ProviderDefinition $provider, ?bool $isCpRequest = null): SocialiteProvider
    {
        $isCpRequest ??= request()->isCpRequest();

        $driver = $provider->providerClass !== null
            ? $this->buildProviderInstance($provider->providerClass, $provider, $isCpRequest)
            : $this->resolveNamedDriver($provider, $isCpRequest);

        if ($provider->scopes !== [] && method_exists($driver, 'scopes')) {
            $driver->scopes($provider->scopes);
        }

        if ($provider->with !== [] && method_exists($driver, 'with')) {
            $driver->with($provider->with);
        }

        if ($provider->stateless && method_exists($driver, 'stateless')) {
            $driver->stateless();
        }

        return $driver;
    }

    public function redirectPath(ProviderDefinition $provider, bool $isCpRequest = false): string
    {
        $path = sprintf('oauth/%s/redirect', $provider->handle);

        return $isCpRequest ? Url::cpUrl($path) : Url::siteUrl($path);
    }

    /**
     * Control panel callbacks use the control panel’s URL, which may be on another domain.
     * They leave out the `site` param, so they match the registered URL.
     * The trigger is prepended here, since `cpUrl()` skips it when it's `oauth`.
     */
    public function callbackPath(ProviderDefinition $provider, bool $isCpRequest = false): string
    {
        $path = sprintf('oauth/%s/callback', $provider->handle);

        if (! $isCpRequest) {
            return Url::siteUrl($path);
        }

        $cpTrigger = trim((string) $this->generalConfig->routing->cpTrigger, '/');

        return Url::removeParam(Url::cpUrl($cpTrigger === '' ? $path : "$cpTrigger/$path"), 'site');
    }

    public function resolveIdentity(ProviderDefinition $provider, SocialiteUser $socialiteUser): string
    {
        $resolver = $this->resolveStrategy($provider->identityResolver, ResolvesOAuthIdentity::class);

        return $resolver->handle($provider, $socialiteUser);
    }

    public function resolveUser(ProviderDefinition $provider, SocialiteUser $socialiteUser, string $identity): ?User
    {
        $resolver = $this->resolveStrategy($provider->userResolver, ResolvesOAuthUser::class);

        return $resolver->handle($provider, $socialiteUser, $identity);
    }

    public function populateUser(
        ProviderDefinition $provider,
        SocialiteUser $socialiteUser,
        User $user,
        string $identity,
        bool $isNew,
    ): User {
        $populator = $this->resolveStrategy($provider->userPopulator, PopulatesOAuthUser::class);

        return $populator->handle($provider, $socialiteUser, $user, $identity, $isNew);
    }

    /**
     * @return int[]
     */
    public function resolveGroupIds(
        ProviderDefinition $provider,
        SocialiteUser $socialiteUser,
        User $user,
        string $identity,
    ): array {
        $resolver = $this->resolveStrategy($provider->groupResolver, ResolvesOAuthUserGroups::class);

        return collect($resolver->handle($provider, $socialiteUser, $user, $identity))
            ->map(fn (mixed $group): int => $this->resolveGroupReference($group, fn (): RuntimeException => new RuntimeException(
                sprintf('OAuth provider [%s] returned an unknown user group.', $provider->handle),
            )))
            ->unique()
            ->values()
            ->all();
    }

    public function renderButton(ProviderDefinition $provider, bool $isCpRequest): HtmlString
    {
        $renderer = $this->resolveStrategy($provider->buttonRenderer, RendersOAuthButton::class);

        return $renderer->handle(new ButtonData(
            provider: $provider,
            isCpRequest: $isCpRequest,
            url: $this->redirectPath($provider, $isCpRequest),
            label: $provider->label,
        ));
    }

    public function findLinkedUser(ProviderDefinition $provider, string $identity): ?User
    {
        $userId = SsoIdentity::query()
            ->where('provider', $provider->handle)
            ->where('identityId', $identity)
            ->orderByDesc('dateUpdated')
            ->value('userId');

        return $userId ? User::findOne($userId) : null;
    }

    public function linkedUserId(ProviderDefinition $provider, string $identity): ?int
    {
        $userId = SsoIdentity::query()
            ->where('provider', $provider->handle)
            ->where('identityId', $identity)
            ->orderByDesc('dateUpdated')
            ->value('userId');

        return is_numeric($userId) ? (int) $userId : null;
    }

    public function identityFor(User $user, ProviderDefinition $provider): ?string
    {
        $identity = SsoIdentity::query()
            ->where('userId', $user->id)
            ->where('provider', $provider->handle)
            ->orderByDesc('dateUpdated')
            ->value('identityId');

        return is_string($identity) ? $identity : null;
    }

    public function findUserByEmail(string $email): ?User
    {
        $email = trim($email);

        if ($email === '') {
            return null;
        }

        return User::find()
            ->addSelect([
                'users.password as password',
                'users.passwordResetRequired as passwordResetRequired',
            ])
            ->email(Query::escapeParam($email))
            ->status(null)
            ->first();
    }

    public function hasIdentity(int $userId): bool
    {
        return SsoIdentity::query()->where('userId', $userId)->exists();
    }

    /**
     * Returns whether the user can still sign in without the given provider:
     * with a password, a passkey, or another configured provider.
     */
    public function canUnlinkIdentity(User $user, ProviderDefinition $provider): bool
    {
        return $user->getHasPassword()
            || app(Passkeys::class)->hasPasskeys($user)
            || $this->getProviderDefinitions()->contains(
                fn (ProviderDefinition $other): bool => $other->handle !== $provider->handle
                    && $this->identityFor($user, $other) !== null,
            );
    }

    /**
     * Returns the configured providers, and whether the user has connected each one.
     *
     * The URLs are form actions for the site’s `users/connect-sign-in-provider`
     * and `users/disconnect-sign-in-provider` actions, which need a `POST`
     * request with a CSRF token. They’re `null` when the action isn’t possible.
     *
     * @param  User|null  $user  The user, or `null` for the signed-in user.
     * @return list<array{
     *     handle: string,
     *     name: string,
     *     icon: string|null,
     *     connected: bool,
     *     canConnect: bool,
     *     canDisconnect: bool,
     *     disabledReason: string|null,
     *     connectUrl: string|null,
     *     disconnectUrl: string|null,
     * }>
     */
    public function getSignInProviders(?User $user = null): array
    {
        $user ??= currentUserElement();

        if (! $user) {
            return [];
        }

        return $this->getProviderDefinitions()
            ->map(function (ProviderDefinition $provider) use ($user): array {
                $connected = $this->identityFor($user, $provider) !== null;
                $canConnect = ! $connected && ! $provider->stateless;
                $canDisconnect = $connected && $this->canUnlinkIdentity($user, $provider);

                return [
                    'handle' => $provider->handle,
                    'name' => $provider->name,
                    'icon' => $provider->icon,
                    'connected' => $connected,
                    'canConnect' => $canConnect,
                    'canDisconnect' => $canDisconnect,
                    'disabledReason' => match (true) {
                        $connected && ! $canDisconnect => t('You can’t disconnect {provider} because it’s the only way to sign in to your account.', [
                            'provider' => $provider->name,
                        ]),
                        ! $connected && ! $canConnect => t('This provider can’t be connected because it is configured to use stateless OAuth.'),
                        default => null,
                    },
                    'connectUrl' => $canConnect ? action_url('users/connect-sign-in-provider', ['provider' => $provider->handle]) : null,
                    'disconnectUrl' => $canDisconnect ? action_url('users/disconnect-sign-in-provider', ['provider' => $provider->handle]) : null,
                ];
            })
            ->values()
            ->all();
    }

    public function unlinkIdentity(User $user, ProviderDefinition $provider): void
    {
        SsoIdentity::query()
            ->where('userId', $user->id)
            ->where('provider', $provider->handle)
            ->delete();

        $user->setHasSsoIdentity(null);
    }

    /**
     * @return array{0: string, 1: mixed}
     */
    private function normalizeProviderConfigEntry(int|string $handle, mixed $config): array
    {
        if (is_int($handle)) {
            if (! is_string($config) || $config === '') {
                throw new ProviderConfigurationException('OAuth providers configured without an explicit handle must be non-empty driver strings.');
            }

            return [$config, $config];
        }

        return [$handle, $config];
    }

    public function canCreateUsers(ProviderDefinition $provider): bool
    {
        if ($provider->createsUsers === false) {
            return false;
        }

        if ($provider->createsUsers === true) {
            return true;
        }

        return $this->publicRegistrationIsAllowed();
    }

    public function publicRegistrationIsAllowed(): bool
    {
        return (bool) $this->projectConfig->get(sprintf('%s.allowPublicRegistration', ProjectConfig::PATH_USERS));
    }

    public function linkIdentity(User $user, ProviderDefinition $provider, string $identity): void
    {
        DB::transaction(function () use ($user, $provider, $identity): void {
            DB::table(Table::SSO_IDENTITIES)
                ->where('provider', $provider->handle)
                ->where(function (Builder $query) use ($user, $identity): void {
                    $query
                        ->where('userId', $user->id)
                        ->orWhere('identityId', $identity);
                })
                ->delete();

            DB::table(Table::SSO_IDENTITIES)->insert([
                'provider' => $provider->handle,
                'identityId' => $identity,
                'userId' => $user->id,
                'dateCreated' => $now = now('UTC'),
                'dateUpdated' => $now,
            ]);
        });

        $user->setHasSsoIdentity(null);
    }

    private function normalizeProvider(string $handle, mixed $config): ?ProviderDefinition
    {
        if (is_string($config)) {
            $config = ['driver' => $config];
        }

        if (! is_array($config)) {
            throw new ProviderConfigurationException(sprintf(
                'OAuth provider [%s] must be configured as a driver string or an array.',
                $handle,
            ));
        }

        $config = $this->validateProviderConfig($handle, $config);

        if (array_key_exists('activatesUsers', $config)) {
            Deprecator::log("oauthProviders.$handle.activatesUsers", "The `activatesUsers` setting for the `$handle` OAuth provider has been renamed to `controlsAccess`.");
        }

        $enabled = (bool) ($config['enabled'] ?? true);

        if (! $enabled) {
            return null;
        }

        $driver = $config['driver'];
        $clientId = Env::parse($config['clientId'] ?? null);
        $clientSecret = Env::parse($config['clientSecret'] ?? null);
        $providerClass = $this->resolveProviderClass($handle, $driver);
        $name = ($config['name'] ?? null) ?: Str::headline($handle);
        $label = ($config['label'] ?? null) ?: t('Sign in with {name}', ['name' => $name]);
        $icon = $config['icon'] ?? self::DRIVER_ICONS[$driver] ?? null;

        $definition = new ProviderDefinition(
            handle: $handle,
            driver: $driver,
            providerClass: $providerClass,
            name: $name,
            label: $label,
            clientId: $clientId,
            clientSecret: $clientSecret,
            icon: $icon,
            stateless: (bool) ($config['stateless'] ?? false),
            createsUsers: array_key_exists('createsUsers', $config)
                ? ($config['createsUsers'] === null ? null : (bool) $config['createsUsers'])
                : null,
            controlsAccess: (bool) ($config['controlsAccess'] ?? $config['activatesUsers'] ?? false),
            trustsEmail: array_key_exists('trustsEmail', $config) && (bool) $config['trustsEmail'],
            scopes: array_values($config['scopes'] ?? []),
            with: $config['with'] ?? [],
            groupIds: $this->resolveConfiguredGroups($handle, $config['groups'] ?? []),
            identityResolver: $this->resolveStrategyClass($handle, $config['identityResolver'] ?? IdentityResolver::class, ResolvesOAuthIdentity::class),
            userResolver: $this->resolveStrategyClass($handle, $config['userResolver'] ?? UserResolver::class, ResolvesOAuthUser::class),
            userPopulator: $this->resolveStrategyClass($handle, $config['userPopulator'] ?? UserPopulator::class, PopulatesOAuthUser::class),
            groupResolver: $this->resolveStrategyClass($handle, $config['groupResolver'] ?? UserGroupResolver::class, ResolvesOAuthUserGroups::class),
            buttonRenderer: $this->resolveStrategyClass($handle, $config['buttonRenderer'] ?? ButtonRenderer::class, RendersOAuthButton::class),
        );

        if ($definition->providerClass === null) {
            $this->assertNamedDriverSupported($definition);
        } else {
            $this->assertDirectProviderCredentials($definition);
        }

        return $definition;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function validateProviderConfig(string $handle, array $config): array
    {
        try {
            return Validator::make($config, [
                'enabled' => ['sometimes', 'boolean'],
                'driver' => ['required', 'string', 'filled'],
                // Not `filled`, so a blank `env()` value reaches the missing credentials check
                'clientId' => ['sometimes', 'nullable', 'string'],
                'clientSecret' => ['sometimes', 'nullable', 'string'],
                'name' => ['sometimes', 'nullable', 'string', 'filled'],
                'label' => ['sometimes', 'nullable', 'string', 'filled'],
                'icon' => ['sometimes', 'nullable', 'string', 'filled'],
                'scopes' => ['sometimes', 'array'],
                'scopes.*' => ['string', 'filled'],
                'with' => ['sometimes', 'array'],
                'stateless' => ['sometimes', 'boolean'],
                'groups' => ['sometimes'],
                'createsUsers' => ['sometimes', 'nullable', 'boolean'],
                'controlsAccess' => ['sometimes', 'boolean'],
                'activatesUsers' => ['sometimes', 'boolean'],
                'trustsEmail' => ['sometimes', 'boolean'],
                'identityResolver' => ['sometimes', 'string'],
                'userResolver' => ['sometimes', 'string'],
                'userPopulator' => ['sometimes', 'string'],
                'groupResolver' => ['sometimes', 'string'],
                'buttonRenderer' => ['sometimes', 'string'],
            ])->validate();
        } catch (ValidationException $e) {
            throw new ProviderConfigurationException(sprintf(
                'OAuth provider [%s] has invalid configuration: %s',
                $handle,
                $e->validator->errors()->first(),
            ), previous: $e);
        }
    }

    /**
     * @return int[]
     */
    private function resolveConfiguredGroups(string $handle, mixed $value): array
    {
        return collect(Arr::wrap($value))
            ->map(fn (mixed $group): int => $this->resolveGroupReference($group, fn (): ProviderConfigurationException => new ProviderConfigurationException(
                sprintf('OAuth provider [%s] references an unknown user group.', $handle),
            )))
            ->unique()
            ->values()
            ->all();
    }

    private function resolveGroupReference(mixed $group, callable $onFailure): int
    {
        $resolved = $this->userGroups->resolveGroup($group);

        if (! $resolved?->id) {
            throw $onFailure();
        }

        return $resolved->id;
    }

    private function resolveProviderClass(string $handle, string $driver): ?string
    {
        if (! class_exists($driver)) {
            return null;
        }

        if (! is_subclass_of($driver, AbstractProvider::class)) {
            throw new ProviderConfigurationException(sprintf('OAuth provider [%s] has an unsupported driver [%s].', $handle, $driver));
        }

        return $driver;
    }

    private function buildProviderInstance(string $providerClass, ProviderDefinition $provider, bool $isCpRequest): AbstractProvider
    {
        $this->assertDirectProviderCredentials($provider);

        return new $providerClass(
            request(),
            $provider->clientId,
            $provider->clientSecret,
            $this->callbackPath($provider, $isCpRequest),
            [],
        );
    }

    /**
     * @param  array<string, string>  $overrides  Settings to replace in the driver’s config, such as `client_id`.
     */
    private function resolveNamedDriver(ProviderDefinition $provider, bool $isCpRequest, array $overrides = []): SocialiteProvider
    {
        $key = "services.{$provider->driver}";
        $exists = Config::has($key);
        $original = Config::get($key);
        $config = array_merge($this->resolveNamedDriverConfig($provider, $isCpRequest), $overrides);
        $socialite = $this->socialite;

        if ($socialite instanceof SocialiteManager) {
            $socialite = clone $socialite;
            $socialite->forgetDrivers();
        }

        try {
            Config::set($key, $config);

            return $socialite->driver($provider->driver);
        } finally {
            if ($exists) {
                Config::set($key, $original);
            } else {
                Config::set('services', Arr::except(Config::get('services', []), $provider->driver));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveNamedDriverConfig(ProviderDefinition $provider, bool $isCpRequest): array
    {
        $config = Config::get("services.{$provider->driver}", []);

        if (! is_array($config)) {
            $config = [];
        }

        if ($provider->clientId !== null) {
            $config['client_id'] = $provider->clientId;
        }

        if ($provider->clientSecret !== null) {
            $config['client_secret'] = $provider->clientSecret;
        }

        $config['redirect'] = $this->callbackPath($provider, $isCpRequest);

        if ($provider->scopes !== []) {
            $config['scopes'] = $provider->scopes;
        }

        return $config;
    }

    private function assertNamedDriverSupported(ProviderDefinition $provider): void
    {
        // Credentials can also come from `services.{driver}`, where an unset env var leaves them `null`
        $config = $this->resolveNamedDriverConfig($provider, false);
        $credentialKeys = ['clientId' => 'client_id', 'clientSecret' => 'client_secret'];
        $blank = array_filter($credentialKeys, fn (string $key): bool => array_key_exists($key, $config) && blank($config[$key]));
        $absent = array_filter($credentialKeys, fn (string $key): bool => ! array_key_exists($key, $config));
        $placeholders = fn (array $keys): array => array_fill_keys($keys, 'placeholder');

        // Resolve with placeholder credentials first, so an unknown driver isn’t mistaken for missing credentials
        try {
            $this->resolveNamedDriver($provider, false, $placeholders($blank + $absent));
        } catch (Throwable $e) {
            throw new ProviderConfigurationException(sprintf(
                'OAuth provider [%s] has an unsupported driver [%s].',
                $provider->handle,
                $provider->driver,
            ), previous: $e);
        }

        $missing = $blank;
        $previous = null;

        // An absent credential is only missing if the driver needs it, which some (such as `twitter`) report with an `ErrorException`
        if ($absent !== []) {
            try {
                $this->resolveNamedDriver($provider, false, $placeholders($blank));
            } catch (Throwable $e) {
                $missing += $absent;
                $previous = $e;
            }
        }

        if ($missing !== []) {
            throw MissingProviderCredentialsException::forProvider(
                $provider,
                array_keys(array_intersect_key($credentialKeys, $missing)),
                $previous,
            );
        }
    }

    private function assertDirectProviderCredentials(ProviderDefinition $provider): void
    {
        $missing = array_keys(array_filter([
            'clientId' => $provider->clientId,
            'clientSecret' => $provider->clientSecret,
        ], blank(...)));

        if ($missing !== []) {
            throw MissingProviderCredentialsException::forProvider($provider, $missing);
        }
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $interface
     * @return class-string<T>
     */
    private function resolveStrategyClass(string $handle, mixed $class, string $interface): string
    {
        if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, $interface)) {
            throw new ProviderConfigurationException(sprintf(
                'OAuth provider [%s] has an invalid strategy class [%s]; expected implementation of [%s].',
                $handle,
                (string) $class,
                $interface,
            ));
        }

        return $class;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $interface
     * @return T
     */
    private function resolveStrategy(string $class, string $interface): object
    {
        $strategy = app($class);

        if (! $strategy instanceof $interface) {
            throw new RuntimeException(sprintf('OAuth strategy [%s] must implement [%s].', $class, $interface));
        }

        return $strategy;
    }
}
