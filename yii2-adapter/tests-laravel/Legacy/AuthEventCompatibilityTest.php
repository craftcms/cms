<?php

declare(strict_types=1);

use craft\base\Event as YiiEvent;
use craft\console\User as ConsoleUser;
use craft\elements\User as UserElement;
use craft\events\AuthenticateUserEvent;
use craft\services\Users as LegacyUsers;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Cms;
use CraftCms\Yii2Adapter\IdentityWrapper;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\GenericUser;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use yii\web\IdentityInterface;

use function CraftCms\Cms\craftAuth;

beforeEach(function(): void {
    Cms::config()->security->authGuard = 'craft';
    Cms::config()->security->authPasswordBroker = 'craft';

    $this->legacyUser = app('Craft')->getUser();
    $this->authUser = new GenericUser(['id' => 42, 'password' => '']);
});

it('passes the passkey user as the legacy before-authenticate sender', function(): void {
    $user = new UserElement(['id' => 42]);
    $listener = function(AuthenticateUserEvent $event) use ($user): void {
        expect($event->sender)->toBe($user)
            ->and($event->password)->toBeNull();
        $event->performAuthentication = false;
    };

    YiiEvent::on(UserElement::class, UserElement::EVENT_BEFORE_AUTHENTICATE, $listener);

    try {
        expect(app(AuthMethods::class)->authenticateWithPasskey($user, '{}', '{"id":"unused"}'))->toBeTrue();
    } finally {
        YiiEvent::off(UserElement::class, UserElement::EVENT_BEFORE_AUTHENTICATE, $listener);
    }
});

it('ignores authentication events from other guards', function(): void {
    $identity = Mockery::mock(IdentityInterface::class);
    $this->legacyUser->setIdentity($identity);

    Event::dispatch(new Authenticated('host', $this->authUser));
    Event::dispatch(new Login('host', $this->authUser, false));
    Event::dispatch(new Logout('host', $this->authUser));

    expect($this->legacyUser->getIdentity())->toBe($identity);
});

it('synchronizes authentication events from the Craft guard', function(): void {
    Event::dispatch(new Authenticated('craft', $this->authUser));

    expect($this->legacyUser->getIdentity())->toBeInstanceOf(IdentityWrapper::class);

    $this->legacyUser->setIdentity(null);
    Event::dispatch(new Login('craft', $this->authUser, false));

    expect($this->legacyUser->getIdentity())->toBeInstanceOf(IdentityWrapper::class);

    Event::dispatch(new Logout('craft', $this->authUser));

    expect($this->legacyUser->getIdentity())->toBeNull();
});

it('reads the current identity from the Craft guard', function(): void {
    $guard = Mockery::mock(StatefulGuard::class);
    $guard->shouldReceive('user')->once()->andReturnNull();
    Auth::shouldReceive('guard')->once()->with('craft')->andReturn($guard);

    expect($this->legacyUser->getIdentity())->toBeNull();
});

it('switches identity through the Craft guard', function(): void {
    $identity = Mockery::mock(IdentityInterface::class);
    $identity->shouldReceive('getId')->once()->andReturn(42);

    $guard = Mockery::mock(StatefulGuard::class);
    $guard->shouldReceive('loginUsingId')->once()->with(42, false);
    $guard->shouldReceive('logout')->once();
    Auth::shouldReceive('guard')->twice()->with('craft')->andReturn($guard);

    $this->legacyUser->switchIdentity($identity);
    $this->legacyUser->switchIdentity(null);
});

it('sets a user element as the web identity and the Craft guard user', function(): void {
    $user = new UserElement(['id' => 42]);

    $this->legacyUser->setIdentity($user);

    expect($this->legacyUser->getIdentity())->toBeInstanceOf(IdentityWrapper::class)
        ->and($this->legacyUser->getId())->toBe(42)
        ->and(craftAuth()->user())->toBe($user);
});

it('takes a user it set off the Craft guard when the web identity is cleared', function(): void {
    $this->legacyUser->setIdentity(new UserElement(['id' => 42]));
    $this->legacyUser->setIdentity(null);

    expect($this->legacyUser->getIdentity())->toBeNull()
        ->and(craftAuth()->user())->toBeNull();
});

it('leaves a user that replaced the one it set on the Craft guard when the web identity is cleared', function(): void {
    $this->legacyUser->setIdentity(new UserElement(['id' => 42]));
    $user = new UserElement(['id' => 43]);
    craftAuth()->setUser($user);

    $this->legacyUser->setIdentity(null);

    expect($this->legacyUser->getIdentity())->toBeNull()
        ->and(craftAuth()->user())->toBe($user);
});

it('leaves a user it did not set on the Craft guard when the web identity is cleared', function(): void {
    $user = new UserElement(['id' => 42]);
    craftAuth()->setUser($user);

    $this->legacyUser->setIdentity(null);

    expect($this->legacyUser->getIdentity())->toBeNull()
        ->and(craftAuth()->user())->toBe($user);
});

it('clears the console identity on the Craft guard without logging out', function(): void {
    $guard = Mockery::mock(StatefulGuard::class);
    $guard->shouldReceive('forgetUser')->once();
    $guard->shouldNotReceive('logout');
    Auth::shouldReceive('guard')->once()->with('craft')->andReturn($guard);

    new ConsoleUser()->setIdentity();
});

it('sets the console identity on the Craft guard without logging in', function(): void {
    $identity = Mockery::mock(UserElement::class);
    $identity->shouldReceive('getAuthIdentifier')->andReturn(42);

    $guard = Mockery::mock(StatefulGuard::class);
    $guard->shouldReceive('id')->once()->andReturnNull();
    $guard->shouldReceive('setUser')->once()->with($identity);
    $guard->shouldNotReceive('login');
    Auth::shouldReceive('guard')->with('craft')->andReturn($guard);

    new ConsoleUser()->setIdentity($identity);
});

// Setting the guard's user fires `Authenticated`, which sets the console identity again.
it('leaves the console identity alone when the guard already has that user', function(): void {
    $identity = Mockery::mock(UserElement::class);
    $identity->shouldReceive('getAuthIdentifier')->andReturn(42);

    $guard = Mockery::mock(StatefulGuard::class);
    $guard->shouldReceive('id')->once()->andReturn(42);
    $guard->shouldNotReceive('setUser');
    $guard->shouldNotReceive('login');
    Auth::shouldReceive('guard')->with('craft')->andReturn($guard);

    new ConsoleUser()->setIdentity($identity);
});

it('checks legacy verification codes through the Craft password broker', function(): void {
    $user = Mockery::mock(UserElement::class);
    $broker = Mockery::mock(PasswordBroker::class);
    $broker->shouldReceive('tokenExists')->once()->with($user, 'code')->andReturnTrue();
    Password::shouldReceive('broker')->once()->with('craft')->andReturn($broker);

    expect(new LegacyUsers()->isVerificationCodeValidForUser($user, 'code'))->toBeTrue();
});
