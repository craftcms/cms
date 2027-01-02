<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth;

use CraftCms\Cms\Auth\Enums\LoginMethod;
use CraftCms\Cms\Auth\OAuth\OAuth;
use CraftCms\Cms\Config\GeneralConfig;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * The ways users can sign in, per the `users.loginMethods` setting.
 *
 * @since 6.0.0
 */
#[Scoped]
class LoginMethods
{
    /** @var array<string, list<LoginMethod>> */
    private array $methods = [];

    public function __construct(
        private readonly GeneralConfig $generalConfig,
        private readonly Container $container,
    ) {}

    /**
     * Returns the methods users can sign in with.
     *
     * @param  bool|null  $isCpRequest  Whether to check the control panel’s methods rather than the front end’s.
     *                                  Defaults to whether this is a control panel request.
     * @return list<LoginMethod>
     */
    public function get(?bool $isCpRequest = null): array
    {
        $isCpRequest ??= request()->isCpRequest();
        $context = $isCpRequest ? 'cp' : 'site';

        return $this->methods[$context] ??= $this->resolve($context, $isCpRequest);
    }

    /**
     * Returns whether users can sign in with a method.
     *
     * @param  bool|null  $isCpRequest  Whether to check the control panel’s methods rather than the front end’s.
     *                                  Defaults to whether this is a control panel request.
     */
    public function allows(LoginMethod $method, ?bool $isCpRequest = null): bool
    {
        return in_array($method, $this->get($isCpRequest), true);
    }

    /**
     * @return list<LoginMethod>
     */
    private function resolve(string $context, bool $isCpRequest): array
    {
        $setting = $this->generalConfig->users->loginMethods;

        if ($setting !== null && ! array_is_list($setting)) {
            if ($unknown = array_diff(array_keys($setting), ['cp', 'site'])) {
                throw new InvalidArgumentException(sprintf('The `users.loginMethods` setting can only be keyed by `cp` and `site`, not `%s`.', implode('`, `', $unknown)));
            }

            $setting = $setting[$context] ?? null;
        }

        if ($setting === null) {
            return LoginMethod::cases();
        }

        $methods = collect($setting)
            ->map(fn (mixed $method): LoginMethod => $method instanceof LoginMethod
                ? $method
                : (is_string($method) ? LoginMethod::tryFrom($method) : null)
                    ?? throw new InvalidArgumentException(sprintf('`%s` isn’t a valid login method for the `users.loginMethods` setting. Use `password`, `passkey`, or `oauth`.', get_debug_type($method) === 'string' ? $method : get_debug_type($method))))
            ->unique(fn (LoginMethod $method): string => $method->value)
            // OAuth needs a provider whose sign-in button renders
            ->reject(fn (LoginMethod $method): bool => $method === LoginMethod::OAuth
                && $this->container->make(OAuth::class)->getLoginButtons($isCpRequest) === [])
            ->values()
            ->all();

        if ($methods === []) {
            Log::warning("None of the `users.loginMethods` allowed for $context requests are available, so users can sign in with a password.");

            return [LoginMethod::Password];
        }

        return $methods;
    }
}
