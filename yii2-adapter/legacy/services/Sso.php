<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\services;

use Craft;
use craft\auth\sso\ProviderInterface;
use craft\errors\AuthProviderNotFoundException;
use craft\errors\SsoFailedException;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Models\SsoIdentity;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\MemoizableArray;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Auth\SessionGuard;
use Throwable;
use yii\base\Component;
use yii\base\InvalidConfigException;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\t;

/**
 * SSO service.
 *
 * An instance of the service is available via [[\craft\base\ApplicationTrait::getSso()|`Craft::$app->getSso()`]].
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @internal
 * @since 5.3.0
 * @deprecated 6.0.0 use the Laravel Socialite {@see \CraftCms\Cms\Auth\OAuth\OAuth} implementation instead.
 */
class Sso extends Component
{
    /**
     * @event UserEvent The event that is triggered when populating user groups from an SSO provider.
     *
     * ---
     * ```php
     * use craft\events\UserGroupsAssignEvent;
     * use craft\services\Sso;
     * use yii\base\Event;
     *
     * Event::on(
     *     \some\provider\Type::class,
     *     Sso::EVENT_POPULATE_USER_GROUPS,
     *     function(UserGroupsAssignEvent $event) {
     *         $providerData = $event->sender;
     *
     *         // Assign to group 4?
     *         if ($providerData->some_attribute === 'some_value') {
     *             $event->groupIds[] = 4;
     *             $event->newGroupIds[] = 4;
     *         }
     *     }
     * );
     * ```
     */
    public const EVENT_POPULATE_USER_GROUPS = 'populateUserGroups';

    /**
     * @event UserEvent The event that is triggered when populating a user from an SSO provider.
     *
     * ---
     * ```php
     * use craft\events\UserEvent;
     * use craft\services\Sso;
     * use yii\base\Event;
     *
     * Event::on(
     *     \some\provider\Type::class,
     *     Sso::EVENT_POPULATE_USER,
     *     function(UserEvent $event) {
     *         $providerData = $event->sender;
     *
     *         $event->user->firstName = $providerData->some_attribute;
     *     }
     * );
     * ```
     */
    public const EVENT_POPULATE_USER = 'populateUser';

    /**
     * @var MemoizableArray<ProviderInterface>|null
     * @see _providers()
     */
    private ?MemoizableArray $_providers = null;

    /**
     * Constructor
     */
    public function __construct(array $config = [])
    {
        Edition::require(Edition::Enterprise);
        parent::__construct($config);
    }

    /**
     * Serializer
     */
    public function __serialize(): array
    {
        $vars = get_object_vars($this);
        unset($vars['_providers']);
        return $vars;
    }

    /**
     * @param ProviderInterface[] $providers list of Authorization Providers
     */
    protected function setProviders(array $providers)
    {
        $this->_providers = $this->initProviders($providers);
    }

    /**
     * Returns a memoizable array of all providers.
     *
     * @return MemoizableArray<ProviderInterface>
     */
    private function _providers(): MemoizableArray
    {
        if (!isset($this->_providers)) {
            $this->_providers = $this->initProviders();
        }

        return $this->_providers;
    }

    /**
     * @return MemoizableArray<ProviderInterface>
     * @throws InvalidConfigException
     */
    private function initProviders(array $configs = []): MemoizableArray
    {
        $providers = array_map(function (string $handle, array $config): ProviderInterface {
            $config['handle'] = $handle;
            return $this->createAuthProvider($config);
        }, array_keys($configs), $configs);

        return new MemoizableArray($providers);
    }

    /**
     * Creates an auth provider from a given config.
     *
     * @throws InvalidConfigException
     */
    public function createAuthProvider(mixed $config): ProviderInterface
    {
        if ($config instanceof ProviderInterface) {
            return $config;
        }

        if (is_string($config)) {
            $config = ['class' => $config];
        }

        $provider = Craft::createObject($config);

        // Verify the created object instance
        if ($provider instanceof ProviderInterface) {
            return $provider;
        }

        throw new InvalidConfigException('Provider must implement "ProviderInterface"');
    }

    /**
     * Return a list of all auth providers
     *
     * @return ProviderInterface[]
     */
    public function getProviders(): array
    {
        return $this->_providers()->all();
    }

    /**
     * Returns an auth provider by its handle.
     */
    public function findProviderByHandle(string $handle): ?ProviderInterface
    {
        return $this->_providers()->firstWhere('handle', $handle, true);
    }

    /**
     * Returns an auth provider by its handle.
     *
     * @throws AuthProviderNotFoundException
     */
    public function getProviderByHandle(string $handle): ProviderInterface
    {
        $provider = $this->findProviderByHandle($handle);
        if (!$provider) {
            throw new AuthProviderNotFoundException();
        }

        return $provider;
    }

    /**
     * Find a user based on the identity provider and identity id
     */
    public function findUser(ProviderInterface $provider, string $idpIdentifier): ?User
    {
        return User::find()
            ->join(Table::SSO_IDENTITIES . ' as s_i', 's_i.userId', '=', 'users.id')
            ->where('s_i.provider', $provider->getHandle())
            ->where('s_i.identityId', $idpIdentifier)
            ->first();
    }

    /**
     * Assigns a user to an identity
     */
    public function linkUserToIdentity(User $user, ProviderInterface $provider, string $idpIdentifier): bool
    {
        $ssoIdentity = SsoIdentity::firstOrNew([
            'provider' => $provider->getHandle(),
            'identityId' => $idpIdentifier,
            'userId' => $user->getId(),
        ]);

        return $ssoIdentity->save();
    }

    /**
     * @throws SsoFailedException
     */
    public function loginUser(ProviderInterface $provider, User $user, ?int $sessionDuration = null, bool $rememberMe = false): bool
    {
        if (craftAuth()->check()) {
            return true;
        }

        $authError = app(AuthMethods::class)->getAuthError($user);

        if ($authError !== null) {
            throw new SsoFailedException($provider, $user, $authError->value);
        }

        // Try logging them in
        try {
            /** @var SessionGuard $guard */
            $guard = craftAuth();
            $guard->setRememberDuration($sessionDuration ?? config(sprintf('auth.guards.%s.remember', Cms::config()->security->getAuthGuard()), 576000))->login($user, $rememberMe);
        } catch (Throwable $e) {
            throw new SsoFailedException($provider, $user, t("Unable to login", category: 'auth'), previous: $e);
        }

        return true;
    }

    /**
     * Returns whether the given user ID has an associated SSO identity.
     *
     * @since 5.7.8
     */
    public function identityExists(int $userId): bool
    {
        return SsoIdentity::where('userId', $userId)->exists();
    }
}
