<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\OAuth\Exceptions\ProviderConfigurationException;
use CraftCms\Cms\Auth\OAuth\OAuth;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Tests\TestClasses\OAuth\CustomButtonRenderer;
use CraftCms\Cms\Tests\TestClasses\OAuth\CustomUserGroupResolver;
use CraftCms\Cms\Tests\TestClasses\OAuth\FakeOAuthProvider;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\Factory;

use function CraftCms\Cms\site_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\startSession;

beforeEach(function () {
    Edition::set(Edition::Pro);
    ProjectConfig::set('users.allowPublicRegistration', true);

    FakeOAuthProvider::reset();

    app(GeneralConfig::class)->users->oauthProviders([]);
});

function configureOAuthManagerProvider(array $config = []): void
{
    app(GeneralConfig::class)->users->oauthProviders([
        'test' => array_merge([
            'driver' => FakeOAuthProvider::class,
            'clientId' => 'client-id',
            'clientSecret' => 'client-secret',
            'label' => 'Continue with Test OAuth',
        ], $config),
    ]);
}

describe('provider configuration', function () {
    test('provider groups accept ids uids and handles', function () {
        UserGroups::saveGroup($groupById = new UserGroup([
            'name' => 'ID Group',
            'handle' => 'idGroup',
        ]));
        UserGroups::saveGroup($groupByUid = new UserGroup([
            'name' => 'UID Group',
            'handle' => 'uidGroup',
        ]));
        UserGroups::saveGroup($groupByHandle = new UserGroup([
            'name' => 'Handle Group',
            'handle' => 'handleGroup',
        ]));

        configureOAuthManagerProvider([
            'groups' => [
                (string) $groupById->id,
                $groupByUid->uid,
                $groupByHandle->handle,
            ],
        ]);

        $provider = app(OAuth::class)->getProviderDefinition('test');

        expect($provider)->not()->toBeNull()
            ->and($provider->groupIds)->toEqualCanonicalizing([
                $groupById->id,
                $groupByUid->id,
                $groupByHandle->id,
            ]);
    });

    test('provider groups accept a single configured value', function () {
        UserGroups::saveGroup($group = new UserGroup([
            'name' => 'Single Group',
            'handle' => 'singleGroup',
        ]));

        configureOAuthManagerProvider([
            'groups' => $group->handle,
        ]);

        $provider = app(OAuth::class)->getProviderDefinition('test');

        expect($provider)->not()->toBeNull()
            ->and($provider->groupIds)->toBe([$group->id]);
    });

    test('invalid configured groups make the provider unavailable', function () {
        config()->set('app.debug', false);

        configureOAuthManagerProvider([
            'groups' => ['missing-group'],
        ]);

        expect(app(OAuth::class)->getProviderDefinition('test'))->toBeNull()
            ->and(app(OAuth::class)->getLoginButtons())->toBe([]);
    });

    test('providers without credentials are left out with a warning, even in debug mode', function (array $config, string $missing, ?array $services = null) {
        config()->set('app.debug', true);
        Config::set('services.google', $services);
        Log::spy();

        app(GeneralConfig::class)->users->oauthProviders([
            'missing' => $config,
            'test' => [
                'driver' => FakeOAuthProvider::class,
                'clientId' => 'client-id',
                'clientSecret' => 'client-secret',
            ],
        ]);

        expect(app(OAuth::class)->getProviderDefinitions()->keys()->all())->toBe(['test'])
            ->and(app(OAuth::class)->getLoginButtons())->toHaveCount(1);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, "OAuth provider [missing] is missing [$missing]."));
    })->with([
        'named driver with unset env vars' => [['driver' => 'google', 'clientId' => '$OAUTH_UNSET_CLIENT_ID', 'clientSecret' => '$OAUTH_UNSET_CLIENT_SECRET'], 'clientId, clientSecret'],
        'named driver with null env() values' => [['driver' => 'google', 'clientId' => null, 'clientSecret' => 'client-secret'], 'clientId'],
        'named driver with null services credentials' => [['driver' => 'google'], 'clientSecret', ['client_id' => 'client-id', 'client_secret' => null]],
        'named driver without services credentials' => [['driver' => 'google'], 'clientId, clientSecret'],
        'named driver with empty env() values' => [['driver' => 'google', 'clientId' => 'client-id', 'clientSecret' => ''], 'clientSecret'],
        'oauth 1 named driver without credentials' => [['driver' => 'twitter'], 'clientId, clientSecret'],
        'provider class without a secret' => [['driver' => FakeOAuthProvider::class, 'clientId' => 'client-id'], 'clientSecret'],
        'provider class with empty env() values' => [['driver' => FakeOAuthProvider::class, 'clientId' => '', 'clientSecret' => 'client-secret'], 'clientId'],
        'provider class with whitespace credentials' => [['driver' => FakeOAuthProvider::class, 'clientId' => 'client-id', 'clientSecret' => ' '], 'clientSecret'],
    ]);

    test('other configuration errors still throw in debug mode', function (array $config, string $message) {
        config()->set('app.debug', true);

        app(GeneralConfig::class)->users->oauthProviders(['broken' => $config]);

        expect(fn () => app(OAuth::class)->getProviderDefinitions())
            ->toThrow(ProviderConfigurationException::class, $message);
    })->with([
        'unknown driver' => [['driver' => 'gooogle', 'clientId' => 'client-id', 'clientSecret' => 'client-secret'], 'OAuth provider [broken] has an unsupported driver [gooogle].'],
        'unknown driver with blank credentials' => [['driver' => 'gooogle', 'clientId' => null, 'clientSecret' => ''], 'OAuth provider [broken] has an unsupported driver [gooogle].'],
        'invalid groups' => [['driver' => FakeOAuthProvider::class, 'clientId' => 'client-id', 'clientSecret' => 'client-secret', 'groups' => ['missing-group']], 'OAuth provider [broken] references an unknown user group.'],
    ]);

    test('providers do not trust email fallback by default', function () {
        configureOAuthManagerProvider();

        expect(app(OAuth::class)->getProviderDefinition('test')->trustsEmail)->toBeFalse();
    });

    test('providers can trust email fallback when configured', function () {
        configureOAuthManagerProvider([
            'trustsEmail' => true,
        ]);

        expect(app(OAuth::class)->getProviderDefinition('test')->trustsEmail)->toBeTrue();
    });

    test('the deprecated activatesUsers setting still enables controlsAccess', function () {
        configureOAuthManagerProvider([
            'activatesUsers' => true,
        ]);

        expect(app(OAuth::class)->getProviderDefinition('test')->controlsAccess)->toBeTrue();
    });

    test('provider credentials are parsed for environment variables', function () {
        $_SERVER['OAUTH_TEST_CLIENT_ID'] = 'env-client-id';
        $_SERVER['OAUTH_TEST_CLIENT_SECRET'] = 'env-client-secret';

        configureOAuthManagerProvider([
            'clientId' => '$OAUTH_TEST_CLIENT_ID',
            'clientSecret' => '$OAUTH_TEST_CLIENT_SECRET',
        ]);

        $oauth = app(OAuth::class);
        $driver = $oauth->buildProvider($oauth->getProviderDefinition('test'));

        unset($_SERVER['OAUTH_TEST_CLIENT_ID'], $_SERVER['OAUTH_TEST_CLIENT_SECRET']);

        expect(new ReflectionProperty($driver, 'clientId')->getValue($driver))->toBe('env-client-id')
            ->and(new ReflectionProperty($driver, 'clientSecret')->getValue($driver))->toBe('env-client-secret');
    });

    test('named driver shorthands can inherit credentials from services config', function (array $providers) {
        Config::set('services.github', [
            'client_id' => 'services-github-client',
            'client_secret' => 'services-github-secret',
        ]);

        app(GeneralConfig::class)->users->oauthProviders($providers);

        $provider = app(OAuth::class)->getProviderDefinition('github');

        expect($provider)->not()->toBeNull()
            ->and($provider->handle)->toBe('github')
            ->and($provider->driver)->toBe('github');

        startSession();
        request()->setLaravelSession(session()->driver());

        $redirectUrl = app(OAuth::class)
            ->buildProvider($provider)
            ->redirect()
            ->getTargetUrl();

        expect($redirectUrl)->toContain('github.com/login/oauth/authorize');
    })->with([
        'mapped shorthand' => [['github' => 'github']],
        'listed shorthand' => [['github']],
    ]);
});

test('named aliases keep credentials scopes and cached drivers isolated', function (bool $reverse) {
    $baseline = ['client_id' => 'base-id', 'client_secret' => 'base-secret', 'redirect' => 'https://example.test/callback'];
    Config::set('services.github', $baseline);
    $socialite = app(Factory::class);
    $cached = $socialite->driver('github');
    $providers = [
        'first' => ['driver' => 'github', 'clientId' => 'first-id', 'scopes' => ['repo']],
        'second' => ['driver' => 'github', 'clientSecret' => 'second-secret', 'scopes' => []],
    ];
    app(GeneralConfig::class)->users->oauthProviders($reverse ? array_reverse($providers, true) : $providers);
    $oauth = app(OAuth::class);

    foreach ([false, true, false] as $cp) {
        $oauth->getLoginButtons($cp);

        foreach ($oauth->getProviderDefinitions() as $definition) {
            $driver = $oauth->buildProvider($definition, $cp);

            expect(new ReflectionProperty($driver, 'clientId')->getValue($driver))->toBe($definition->handle === 'first' ? 'first-id' : 'base-id')
                ->and(new ReflectionProperty($driver, 'clientSecret')->getValue($driver))->toBe($definition->handle === 'first' ? 'base-secret' : 'second-secret')
                ->and(new ReflectionProperty($driver, 'redirectUrl')->getValue($driver))->toBe($oauth->callbackPath($definition, $cp))
                ->and(in_array('repo', $driver->getScopes(), true))->toBe($definition->handle === 'first')
                ->and(Config::get('services.github'))->toBe($baseline)
                ->and($socialite->driver('github'))->toBe($cached);
        }
    }

    $socialite->extend('github', fn () => throw new RuntimeException('Construction failed'));
    expect(fn () => $oauth->buildProvider($oauth->getProviderDefinition('first')))
        ->toThrow(RuntimeException::class, 'Construction failed');
    expect(Config::get('services.github'))->toBe($baseline);
})->with([false, true]);

describe('button rendering', function () {
    test('cp callback url uses the control panel url without a site param', function (string $cpTrigger) {
        Cms::config()->routing->cpTrigger = $cpTrigger;
        Site::factory()->create(['handle' => 'french', 'baseUrl' => 'https://localhost/fr']);
        Cms::config()->routing->baseCpUrl = 'https://cp.example.test/';
        actingAs(UserModel::first());
        configureOAuthManagerProvider();

        $manager = app(OAuth::class);
        $provider = $manager->getProviderDefinition('test');

        expect(Url::cpUrl('foo'))->toContain('site=')
            ->and($manager->callbackPath($provider, true))->toBe("https://cp.example.test/$cpTrigger/oauth/test/callback");
    })->with(['admin', 'oauth']);

    test('default login button uses a single cp trigger', function () {
        configureOAuthManagerProvider();

        $manager = app(OAuth::class);
        $provider = $manager->getProviderDefinition('test');

        expect($provider)->not()->toBeNull()
            ->and($manager->redirectPath($provider, true))
            ->toContain('/admin/oauth/test/redirect')
            ->not->toContain('/actions/auth/oauth/test')
            ->and($manager->callbackPath($provider, true))
            ->toEndWith('/admin/oauth/test/callback')
            ->and($manager->getLoginButtons(true)[0]->toHtml())
            ->toContain('Continue with Test OAuth')
            ->toContain('/admin/oauth/test/redirect');
    });

    test('site templates render login buttons that link to site URLs', function () {
        configureOAuthManagerProvider();

        // A visitor-supplied `context=cp` must not reveal the control panel URL
        $this->app->instance('request', Request::create('/?context=cp'));

        $html = CraftCms\Cms\renderString('{% for button in OAuth.getLoginButtons() %}{{ button }}{% endfor %}', escapeHtml: true);

        expect($html)->toBe('<craft-button href="'.site_url('oauth/test/redirect').'" variant="outline" class="w-full" data-provider="test">Continue with Test OAuth</craft-button>');
    });

    test('custom button renderer is used', function () {
        configureOAuthManagerProvider([
            'buttonRenderer' => CustomButtonRenderer::class,
        ]);

        $buttons = app(OAuth::class)->getLoginButtons(true);

        expect($buttons)->toHaveCount(1)
            ->and($buttons[0]->toHtml())->toContain('oauth-custom');
    });

    test('custom group resolvers may return ids uids and handles', function () {
        UserGroups::saveGroup($groupById = new UserGroup([
            'name' => 'ID Group',
            'handle' => 'idGroupRuntime',
        ]));
        UserGroups::saveGroup($groupByUid = new UserGroup([
            'name' => 'UID Group',
            'handle' => 'uidGroupRuntime',
        ]));
        UserGroups::saveGroup($groupByHandle = new UserGroup([
            'name' => 'Handle Group',
            'handle' => 'handleGroupRuntime',
        ]));

        CustomUserGroupResolver::$groups = [
            $groupById->id,
            $groupByUid->uid,
            $groupByHandle->handle,
        ];

        configureOAuthManagerProvider([
            'groupResolver' => CustomUserGroupResolver::class,
        ]);

        $manager = app(OAuth::class);
        $provider = $manager->getProviderDefinition('test');

        $groupIds = $manager->resolveGroupIds(
            $provider,
            FakeOAuthProvider::fakeUser([
                'id' => 'provider-user-groups',
            ]),
            User::findOne(),
            'provider-user-groups',
        );

        expect($groupIds)->toEqualCanonicalizing([
            $groupById->id,
            $groupByUid->id,
            $groupByHandle->id,
        ]);
    });
});
