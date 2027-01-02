<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\Events\LoginUserRetrieved;
use CraftCms\Cms\Auth\Events\LoginUserRetrieving;
use CraftCms\Cms\Auth\Events\UserAuthenticating;
use CraftCms\Cms\Auth\LoginMethods;
use CraftCms\Cms\Auth\LoginRateLimiter;
use CraftCms\Cms\Auth\Models\Authenticator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\Auth\LoginController;
use CraftCms\Cms\Http\Controllers\Auth\SessionInfoController;
use CraftCms\Cms\Http\Controllers\Users\PasswordController;
use CraftCms\Cms\Route\Routes;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Tests\TestClasses\OAuth\EmptyButtonRenderer;
use CraftCms\Cms\Tests\TestClasses\OAuth\FailingButtonRenderer;
use CraftCms\Cms\Tests\TestClasses\OAuth\FakeOAuthProvider;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Auth\Events\Failed;
use Illuminate\Hashing\HashManager;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Inertia\Middleware;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\site_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function () {
    Sleep::fake();
});

test('showLogin redirects already authenticated users', function () {
    actingAs(User::findOne());

    get(action([LoginController::class, 'showLogin']))
        ->assertRedirect();
});

test('showLogin shows the CP login form for guests with site Inertia middleware', function () {
    app()->bind('site.inertia', fn () => new class extends Middleware
    {
        protected $rootView = 'site-app';
    });
    app(Router::class)->pushMiddlewareToGroup('craft.web', 'site.inertia');

    get(cp_url(CpAuthPath::Login->value))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/Login')
            ->has('craft'));
});

test('showLogin includes configured OAuth buttons', function (bool $cp) {
    Edition::set(Edition::Pro);
    Cms::config()->routing->loginPath = 'login';

    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

    app(GeneralConfig::class)->users->oauthProviders([
        'test' => [
            'driver' => FakeOAuthProvider::class,
            'clientId' => 'client-id',
            'clientSecret' => 'client-secret',
            'label' => 'Continue with Test OAuth',
        ],
    ]);

    // Without a site template, the front-end login page is Craft's own, which loads web components
    get($cp ? cp_url(CpAuthPath::Login->value) : '/login')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/Login')
            ->where('oauthLoginButtons.0', fn (string $button) => str_starts_with($button, '<craft-button href="'.($cp ? cp_url('oauth/test/redirect') : site_url('oauth/test/redirect')).'"') &&
                str_contains($button, 'Continue with Test OAuth')));
})->with([
    'site' => false,
    'control panel' => true,
]);

test('showLogin passes OAuth buttons to a site template, which prints them without the raw filter', function () {
    Edition::set(Edition::Pro);
    Cms::config()->routing->loginPath = 'login';

    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

    app(GeneralConfig::class)->users->oauthProviders([
        'test' => [
            'driver' => FakeOAuthProvider::class,
            'clientId' => 'client-id',
            'clientSecret' => 'client-secret',
            'label' => 'Continue with Test OAuth',
        ],
    ]);

    $templatesDir = sys_get_temp_dir().'/craft-login-oauth-test-'.uniqid();
    File::ensureDirectoryExists($templatesDir);
    File::put($templatesDir.'/login.twig', '{% for button in oauthLoginButtons %}{{ button }}{% endfor %}');
    $originalTemplatesPath = Aliases::getAll()['@templates'] ?? null;
    Aliases::set('@templates', $templatesDir);
    TemplateMode::set(TemplateMode::Site);

    try {
        get('/login')
            ->assertOk()
            ->assertSee('<craft-button href="'.site_url('oauth/test/redirect').'" variant="outline" class="w-full" data-provider="test">Continue with Test OAuth</craft-button>', escape: false);
    } finally {
        File::deleteDirectory($templatesDir);
        $originalTemplatesPath === null
            ? Aliases::remove('@templates')
            : Aliases::set('@templates', $originalTemplatesPath);
    }
});

test('showLogin redirects to the 2fa form with the return URL when verify parameter is present', function (bool $cp) {
    Cms::config()->routing->loginPath = 'login';

    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

    $params = ['returnUrl' => 'https://localhost/account'];

    $response = $cp
        ? get(cp_url(CpAuthPath::Login->value, ['verify' => 1, ...$params]))
        : get('/login?'.http_build_query(['verify' => 1, ...$params]));

    $response->assertRedirect($cp
        ? cp_url(CpAuthPath::TwoFactorChallenge->value, $params)
        : site_url(CpAuthPath::TwoFactorChallenge->value, $params));
})->with([
    'site' => false,
    'control panel' => true,
]);

test('control panel sign-in keeps two-step verification in the control panel with a custom site login path', function () {
    Cms::config()->routing->loginPath = 'member/login';
    Route::setRoutes(new RouteCollection);
    require dirname(__DIR__, 5).'/routes/routes.php';

    $user = User::findOne();
    Authenticator::create(['userId' => $user->id, 'auth2faSecret' => 'secret']);

    post(cp_url(CpAuthPath::Login->value), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])->assertRedirect(cp_url(CpAuthPath::TwoFactorChallenge->value));
});

test('attemptLogin validates required fields', function () {
    postJson(action([LoginController::class, 'attemptLogin']), [])
        ->assertJsonValidationErrors(['loginName', 'password']);

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => 'admin',
    ])->assertJsonValidationErrors(['password']);

    postJson(action([LoginController::class, 'attemptLogin']), [
        'password' => 'secret',
    ])->assertJsonValidationErrors(['loginName']);

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => ['admin'],
        'password' => 'secret',
    ])->assertJsonValidationErrors(['loginName']);
});

test('attemptLogin counts a wrong password once', function () {
    Cms::config()->security->maxInvalidLogins = 10;

    $user = User::findOne();

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'wrongpassword',
    ])->assertBadRequest();

    expect(UserModel::findOrFail($user->id)->invalidLoginCount)->toBe(1);
});

test('attemptLogin is limited to five failed attempts per minute', function () {
    $user = User::findOne();

    foreach (range(1, 5) as $attempt) {
        postJson(action([LoginController::class, 'attemptLogin']), [
            'loginName' => $attempt % 2 === 0 ? mb_strtoupper($user->email) : $user->email,
            'password' => 'wrongpassword',
        ])->assertBadRequest();
    }

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'wrongpassword',
    ])->assertTooManyRequests();
});

test('attemptLogin limits full-page login failures', function () {
    $user = User::findOne();

    foreach (range(1, 5) as $attempt) {
        post(action([LoginController::class, 'attemptLogin']), [
            'loginName' => $user->email,
            'password' => 'wrongpassword',
        ])->assertRedirect();
    }

    post(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'wrongpassword',
    ])->assertTooManyRequests();
});

test('attemptLogin limits each IP address across accounts to the default rate limit', function () {
    foreach (range(1, 10) as $attempt) {
        postJson(action([LoginController::class, 'attemptLogin']), [
            'loginName' => "user$attempt@example.com",
            'password' => 'wrongpassword',
        ])->assertBadRequest();
    }

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => 'user11@example.com',
        'password' => 'wrongpassword',
    ])->assertTooManyRequests();
});

test('attemptLogin only limits attempts per account when defaultRateLimit is disabled', function () {
    Cms::config()->security->defaultRateLimit = false;

    foreach (range(1, 11) as $attempt) {
        postJson(action([LoginController::class, 'attemptLogin']), [
            'loginName' => "user$attempt@example.com",
            'password' => 'wrongpassword',
        ])->assertBadRequest();
    }
});

test('attemptLogin clears failed attempts after valid credentials', function () {
    $user = User::findOne();

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'wrongpassword',
    ])->assertBadRequest();

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])->assertOk();

    Auth::logout();

    foreach (range(1, 5) as $attempt) {
        postJson(action([LoginController::class, 'attemptLogin']), [
            'loginName' => $user->email,
            'password' => 'wrongpassword',
        ])->assertBadRequest();
    }
});

test('attemptLogin succeeds with valid credentials', function () {
    $user = User::findOne();

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])->assertOk();

    expect(Auth::check())->toBeTrue();
    expect(Auth::id())->toBe($user->id);
});

test('attemptLogin rehashes a verified password when needed', function () {
    config(['hashing.rehash_on_login' => true]);
    $hash = Hash::make('password', ['rounds' => 5]);
    $user = UserModel::factory()->admin()->create(['password' => $hash]);

    expect(Hash::needsRehash($user->getAuthPassword()))->toBeTrue();

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'password',
    ])->assertOk();

    $storedHash = $user->refresh()->getAuthPassword();
    expect(Hash::needsRehash($storedHash))->toBeFalse()
        ->and(Hash::check('password', $storedHash))->toBeTrue();
});

test('attemptLogin does not ask the password provider to rehash after delegated authentication', function () {
    config(['hashing.rehash_on_login' => true]);
    $user = UserModel::factory()->admin()->create();

    $provider = Mockery::mock(EloquentUserProvider::class, [app(HashManager::class), UserModel::class])->makePartial();
    $provider->shouldNotReceive('rehashPasswordIfRequired');
    craftAuth()->setProvider($provider);

    Event::listen(UserAuthenticating::class, function (UserAuthenticating $event) {
        $event->performAuthentication = false;
    });

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'password',
    ])->assertOk();

    expect(Auth::id())->toBe($user->id);
});

test('attemptLogin does not expose the password hash or remember token in its JSON response', function () {
    $user = User::findOne();

    $json = postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])->assertOk()->json('user');

    $secrets = ['password', 'newPassword', 'currentPassword', 'remember_token'];

    expect($json)->toHaveKey('id', $user->id)->not->toHaveKeys($secrets)
        // Twig’s `json_encode` filter encodes the user element directly
        ->and(Json::decode(Json::encode(currentUserElement())))->toHaveKey('id', $user->id)->not->toHaveKeys($secrets);
});

test('control panel logins post to the control panel and redirect to the post-CP-login redirect', function () {
    // A front-end login path is another route to the same action, so URLs generated from the action could point there.
    Route::post('logmein', [LoginController::class, 'attemptLogin']);
    Route::getRoutes()->refreshActionLookups();
    Cms::config()->routing->postCpLoginRedirect = 'entries';

    get(cp_url(CpAuthPath::Login->value))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('action', cp_url(CpAuthPath::Login->value)));

    post(cp_url(CpAuthPath::Login->value), [
        'loginName' => User::findOne()->email,
        'password' => 'craftcms2018!!',
    ])->assertRedirect(cp_url('entries'));
});

test('front-end logins posted from a subpath site redirect within that site', function (string $url, array $params, string $redirect, string $expected) {
    // A configured post-login redirect must not override an explicitly posted redirect.
    Cms::config()->routing->postLoginRedirect = 'welcome';
    Site::factory()->create(['baseUrl' => 'https://localhost/fr']);
    Sites::refreshSites();

    post($url, [
        ...$params,
        'redirect' => Crypt::encrypt($redirect),
        'loginName' => User::findOne()->email,
        'password' => 'craftcms2018!!',
    ])->assertRedirect($expected);
})->with([
    'action param' => ['https://localhost/fr/login', ['action' => 'users/login']],
    'action URL' => ['https://localhost/fr/actions/users/login', []],
])->with([
    'empty redirect' => ['', 'https://localhost/fr'],
    'relative redirect' => ['account', 'https://localhost/fr/account'],
]);

test('modal login requires refreshing the token before resubmitting a form', function (bool $authenticated) {
    // Laravel skips CSRF verification in the testing environment.
    $this->app->instance('env', 'local');
    $user = User::findOne();
    if ($authenticated) {
        actingAs($user);
    }

    $this->withSession(['_token' => 'before-login']);

    postJson(action([LoginController::class, 'attemptLogin']), [
        '_token' => 'before-login',
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])->assertOk();

    $confirmationUrl = action([SessionInfoController::class, 'confirmPassword']);
    postJson($confirmationUrl, ['_token' => 'before-login'])
        ->assertStatus(419);

    $token = get(action([SessionInfoController::class, 'show']))
        ->assertOk()->json('csrfTokenValue');

    postJson($confirmationUrl, ['_token' => $token])
        ->assertOk()->assertJson(['confirmed' => true]);
})->with(['elevated session' => true, 'expired session' => false]);

test('attemptLogin returns returnUrl on success', function () {
    $user = User::findOne();

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])
        ->assertOk()
        ->assertJsonStructure(['returnUrl']);
});

test('attemptLogin fails for user without password', function () {
    $user = User::findOne();

    DB::table(Table::USERS)->where('id', $user->id)->update(['password' => null]);

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])->assertBadRequest();

    expect(Auth::check())->toBeFalse();
});

test('logout logs the user out and redirects', function (string $method) {
    actingAs(User::findOne());

    expect(Auth::check())->toBeTrue();

    $this->{$method}(action([LoginController::class, 'logout']))
        ->assertRedirect();

    expect(Auth::check())->toBeFalse();
})->with(['get', 'post']);

test('the users/logout action logs the user out', function () {
    actingAs(User::findOne());

    postJson('/actions/users/logout')->assertOk();

    expect(Auth::check())->toBeFalse();

    actingAs(User::findOne());

    get('/actions/users/logout')->assertRedirect('https://localhost');

    expect(Auth::check())->toBeFalse();
});

test('logout redirects to the post-logout redirect, not back to the previous page', function () {
    Cms::config()->routing->postLogoutRedirect = '';

    actingAs(User::findOne());

    // Even when arriving from a page, logout must not fall through to back().
    $response = $this->from('https://localhost/members/dashboard')
        ->post('/'.Cms::config()->routing->getLogoutPath())
        ->assertRedirect();

    expect($response->headers->get('Location'))->toBe('https://localhost');
});

test('logout honors a configured post-logout redirect', function () {
    Cms::config()->routing->postLogoutRedirect = 'goodbye';

    actingAs(User::findOne());

    $this->post('/'.Cms::config()->routing->getLogoutPath())
        ->assertRedirect('https://localhost/goodbye');
});

test('logout clears itself as the post-login return URL', function (Closure $url) {
    session(['url.intended' => $url()]);

    get($url())
        ->assertRedirect();

    expect(session('url.intended'))->toBeNull();
})->with([
    'control panel' => fn (): string => cp_url(CpAuthPath::Logout->value),
    'site' => fn (): string => '/'.Cms::config()->routing->getLogoutPath(),
]);

test('attemptLogin sets the remember cookie only when rememberMe is requested', function (bool $remember) {
    $user = User::findOne();

    $response = postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
        'rememberMe' => $remember,
    ])->assertOk();

    $remember
        ? $response->assertCookie(Auth::guard()->getRecallerName())
        : $response->assertCookieMissing(Auth::guard()->getRecallerName());
})->with([
    'remembered' => true,
    'not remembered' => false,
]);

test('signing in with the remember cookie doesn’t start an elevated session', function () {
    $user = User::findOne();
    $confirmationKey = Cms::config()->security->getPasswordConfirmationKey();

    $recaller = postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
        'rememberMe' => true,
    ])->assertOk()->getCookie(craftAuth()->getRecallerName())->getValue();

    expect(session()->has($confirmationKey))->toBeTrue();

    // The session cookie is gone, so the next request starts a fresh session and only has the remember cookie
    session()->flush();
    Auth::forgetGuards();

    $this->withCredentials()
        ->withCookie(craftAuth()->getRecallerName(), $recaller)
        ->postJson(action([PasswordController::class, 'store']), [
            'newPassword' => 'new-password-123',
        ])
        ->assertStatus(423);

    expect(craftAuth()->id())->toBe($user->id)
        ->and(session()->has($confirmationKey))->toBeFalse();
});

test('attemptLogin returns user model on success', function () {
    $user = User::findOne();

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])
        ->assertOk()
        ->assertJsonPath('modelName', 'user');
});

test('attemptLogin only rehashes passwords it verified', function (string $password, bool $rehashed) {
    $user = User::findOne();
    $outdatedHash = Hash::make('craftcms2018!!', ['rounds' => 5]);
    UserModel::whereKey($user->id)->update(['password' => $outdatedHash]);

    Event::listen(UserAuthenticating::class, function (UserAuthenticating $event) {
        $event->performAuthentication = false;
    });

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => $password,
    ])->assertOk();

    $storedHash = UserModel::findOrFail($user->id)->password;

    expect($storedHash !== $outdatedHash)->toBe($rehashed)
        ->and(Hash::check('craftcms2018!!', $storedHash))->toBeTrue()
        ->and(Hash::check('wrongpassword', $storedHash))->toBeFalse();
})->with([
    'correct password' => ['craftcms2018!!', true],
    'unchecked wrong password' => ['wrongpassword', false],
]);

test('attemptLogin rehashes legacy $2a$ bcrypt hashes', function () {
    $user = User::findOne();
    $legacyHash = '$2a$'.substr(Hash::make('craftcms2018!!'), 4);
    UserModel::whereKey($user->id)->update(['password' => $legacyHash]);

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])->assertOk();

    $storedHash = UserModel::findOrFail($user->id)->password;

    expect($storedHash)->toStartWith('$2y$')
        ->and(Hash::check('craftcms2018!!', $storedHash))->toBeTrue();
});

test('attemptLogin keeps hashes from another algorithm when a listener skipped the password check', function () {
    $user = User::findOne();
    $argonHash = Hash::driver('argon2id')->make('craftcms2018!!');
    UserModel::whereKey($user->id)->update(['password' => $argonHash]);

    Event::listen(UserAuthenticating::class, function (UserAuthenticating $event) {
        $event->performAuthentication = false;
    });

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])->assertOk();

    expect(UserModel::findOrFail($user->id)->password)->toBe($argonHash);
});

test('attemptLogin dispatches Failed event on wrong credentials', function () {
    Event::fake([Failed::class]);

    $user = User::findOne();

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'wrongpassword',
    ])->assertBadRequest();

    Event::assertDispatched(fn (Failed $event) => $event->user?->getAuthIdentifier() === $user->id
        && $event->credentials['loginName'] === $user->email);
});

test('attemptLogin validates loginName as email when useEmailAsUsername is true', function () {
    Cms::config()->users->useEmailAsUsername = true;

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => 'not-an-email',
        'password' => 'craftcms2018!!',
    ])->assertJsonValidationErrors(['loginName']);
});

test('attemptLogin accepts username when useEmailAsUsername is false', function () {
    Cms::config()->users->useEmailAsUsername = false;

    $user = User::findOne();

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->username,
        'password' => 'craftcms2018!!',
    ])->assertOk();

    expect(Auth::check())->toBeTrue();
});

test('login routes are registered for localized loginPath values', function () {
    Cms::config()->routing->loginPath = ['siteWithCustomPath' => 'aanmelden'];

    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

    $route = Route::getRoutes()->match(Request::create('/aanmelden', 'POST'));
    $user = User::findOne();

    expect($route->middleware())->toContain('throttle:'.LoginRateLimiter::NAME);

    postJson('/aanmelden', [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
    ])->assertOk();

    expect(Auth::check())->toBeTrue();
});

test('login and logout routes are registered under site base paths', function () {
    Cms::config()->routing->loginPath = 'member/login';
    Cms::config()->routing->logoutPath = 'member/logout';
    Site::factory()->create(['baseUrl' => 'https://localhost/fr']);
    Sites::refreshSites();

    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

    get('https://localhost/fr/member/login')->assertOk();

    postJson('https://localhost/fr/member/login', [
        'loginName' => User::findOne()->email,
        'password' => 'craftcms2018!!',
    ])->assertOk();

    expect(Auth::check())->toBeTrue();

    get('https://localhost/fr/member/logout')->assertRedirect('https://localhost/fr');

    expect(Auth::check())->toBeFalse();
});

test('auth middleware redirects guests to the current site’s login path', function () {
    Cms::config()->routing->loginPath = ['defaultSite' => 'login', 'fr' => 'connexion'];
    Site::factory()->create(['handle' => 'fr', 'baseUrl' => 'https://localhost/fr']);
    Sites::refreshSites();

    Route::middleware(['web', 'craft', 'craft.web', 'auth'])->get('fr/account', fn () => 'ok');

    get('https://localhost/fr/account')->assertRedirect('https://localhost/fr/connexion');
});

test('attemptLogin respects LoginUserRetrieving event', function () {
    $user = UserModel::factory()->admin()->create([
        'email' => 'event-user@example.com',
    ]);

    Event::listen(LoginUserRetrieving::class, function (LoginUserRetrieving $event) use ($user) {
        $event->user = $user;
    });

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => 'some-other-user',
        'password' => 'password',
    ])->assertOk();

    expect(Auth::id())->toBe($user->id);
});

test('attemptLogin respects LoginUserRetrieved event', function () {
    $original = UserModel::factory()->admin()->create([
        'email' => 'original@example.com',
    ]);
    $replacement = UserModel::factory()->admin()->create([
        'email' => 'replacement@example.com',
    ]);

    Event::listen(LoginUserRetrieved::class, function (LoginUserRetrieved $event) use ($replacement) {
        $event->user = $replacement;
    });

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $original->email,
        'password' => 'password',
    ])->assertOk();

    expect(Auth::id())->toBe($replacement->id);
});

test('attemptLogin pads failed logins to a random total time with preventUserEnumeration', function (bool $userExists) {
    Cms::config()->security->preventUserEnumeration = true;
    $padding = fakeResponsePadding();
    $start = microtime(true) - 0.5;

    $this->withServerVariables(['REQUEST_TIME_FLOAT' => $start])
        ->postJson(action([LoginController::class, 'attemptLogin']), [
            'loginName' => $userExists ? User::findOne()->email : 'nobody@example.com',
            'password' => 'wrongpassword',
        ])->assertBadRequest();

    expect($padding->respondedAt - $start)->toBeGreaterThanOrEqual(1.0)->toBeLessThanOrEqual(2.0);
})->with(['existing user' => true, 'unknown user' => false]);

test('attemptLogin does not pad failed logins without preventUserEnumeration', function () {
    Cms::config()->security->preventUserEnumeration = false;
    $padding = fakeResponsePadding();
    $start = microtime(true);

    $this->withServerVariables(['REQUEST_TIME_FLOAT' => $start])
        ->postJson(action([LoginController::class, 'attemptLogin']), [
            'loginName' => User::findOne()->email,
            'password' => 'wrongpassword',
        ])->assertBadRequest();

    expect(($padding->respondedAt ?? microtime(true)) - $start)->toBeLessThan(0.5);
});

test('showLogin opens the Forgot Password form when asked to', function (array $query, bool $expected) {
    get(cp_url(CpAuthPath::Login->value, $query))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/Login')
            ->where('showResetPasswordForm', $expected));
})->with([
    'resetPassword param' => [['resetPassword' => 1], true],
    'no param' => [[], false],
]);

function configureLoginMethodsProvider(array $config = []): void
{
    Edition::set(Edition::Pro);
    Cms::config()->users->oauthProviders([
        'test' => [
            'driver' => FakeOAuthProvider::class,
            'clientId' => 'client-id',
            'clientSecret' => 'client-secret',
            ...$config,
        ],
    ]);
}

test('login pages offer only the allowed login methods', function (?array $setting, bool $cp, array $expected, array $providerConfig = []) {
    configureLoginMethodsProvider($providerConfig);
    Cms::config()->routing->loginPath = 'login';
    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');
    Cms::config()->users->loginMethods($setting);

    get($cp ? cp_url(CpAuthPath::Login->value, ['resetPassword' => 1]) : '/login?resetPassword=1')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/Login')
            ->where('loginMethods', $expected)
            ->where('showResetPasswordForm', in_array('password', $expected, true))
            ->where('oauthLoginButtons', fn ($buttons) => count($buttons) === (in_array('oauth', $expected, true) ? 1 : 0)));
})->with([
    'default' => [null, false, ['password', 'passkey', 'oauth']],
    'one list, site' => [['oauth'], false, ['oauth']],
    'one list, control panel' => [['oauth'], true, ['oauth']],
    'keyed, site' => [['cp' => ['oauth'], 'site' => ['password', 'oauth']], false, ['password', 'oauth']],
    'keyed, control panel' => [['cp' => ['oauth'], 'site' => ['password', 'oauth']], true, ['oauth']],
    'other context left out' => [['site' => ['oauth']], true, ['password', 'passkey', 'oauth']],
    'passkeys only' => [['passkey'], false, ['passkey']],
    'no provider button renders' => [['oauth'], false, ['password'], ['buttonRenderer' => FailingButtonRenderer::class]],
    'provider button is empty' => [['oauth'], false, ['password'], ['buttonRenderer' => EmptyButtonRenderer::class]],
]);

test('disallowed login methods are refused', function (bool $cp) {
    configureLoginMethodsProvider();
    Cms::config()->users->loginMethods([$cp ? 'cp' : 'site' => ['oauth']]);
    $user = User::findOne();
    $siteLoginUrl = action_url('users/login');
    $actionUrl = fn (string $action): string => $cp
        ? '/'.app(Routes::class)->cpActionTriggerUriPrefix()."/$action"
        : action_url($action);

    postJson($actionUrl('users/login'), ['loginName' => $user->email, 'password' => 'craftcms2018!!'])->assertForbidden();
    postJson($actionUrl('users/login-with-passkey'), ['requestOptions' => '{}', 'authResponse' => '{"id":"x"}'])->assertForbidden();
    postJson($actionUrl('users/send-password-reset-email'), ['loginName' => $user->email])->assertForbidden();
    expect(Auth::check())->toBeFalse();

    // The other context still allows passwords
    post($cp ? $siteLoginUrl : cp_url(CpAuthPath::Login->value), ['loginName' => $user->email, 'password' => 'craftcms2018!!'])->assertRedirect();
    expect(Auth::check())->toBeTrue();
})->with([
    'site' => false,
    'control panel' => true,
]);

test('custom login templates can list the allowed login methods', function (?array $setting, string $expected) {
    $templates = sys_get_temp_dir().'/craft-login-template-'.uniqid();
    File::ensureDirectoryExists($templates);
    File::put($templates.'/login.twig', 'methods: {{ craft.loginMethods()|join(",") }}');
    $originalTemplatesPath = Aliases::getAll()['@templates'] ?? null;
    Aliases::set('@templates', $templates);
    TemplateMode::set(TemplateMode::Site);
    configureLoginMethodsProvider();
    Cms::config()->routing->loginPath = 'login';
    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');
    Cms::config()->users->loginMethods($setting);

    try {
        get('/login')->assertOk()->assertSeeText("methods: $expected");
    } finally {
        File::deleteDirectory($templates);
        $originalTemplatesPath === null
            ? Aliases::remove('@templates')
            : Aliases::set('@templates', $originalTemplatesPath);
    }
})->with([
    'default' => [null, 'password,passkey,oauth'],
    'site methods' => [['cp' => ['password'], 'site' => ['oauth']], 'oauth'],
]);

test('loginMethods rejects unknown methods and contexts', function (array $setting) {
    Cms::config()->users->loginMethods($setting);

    expect(fn () => app(LoginMethods::class)->get(false))->toThrow(InvalidArgumentException::class);
})->with([
    'unknown method' => [['password', 'magic-link']],
    'unknown context' => [['frontend' => ['password']]],
]);
