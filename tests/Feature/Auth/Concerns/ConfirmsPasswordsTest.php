<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Concerns\ConfirmsPasswords;
use CraftCms\Cms\Cms;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;

class TestConfirmsPasswords
{
    use ConfirmsPasswords;

    public function __call(string $name, array $arguments)
    {
        return $this->{$name}(...$arguments);
    }
}

beforeEach(function (): void {
    Date::setTestNow(now());
    actingAs(User::find()->first());
});

test('it can mark a password as confirmed', function (): void {
    expect(Session::get('auth.password_confirmed_at'))->toBeNull();
    expect(new TestConfirmsPasswords()->isPasswordConfirmed())->toBeFalse();

    new TestConfirmsPasswords()->confirmPassword();

    expect(Session::get('auth.password_confirmed_at'))->toBe(now()->unix());
    expect(new TestConfirmsPasswords()->isPasswordConfirmed())->toBeTrue();
});

test('it can require password to be confirmed', function (): void {
    try {
        new TestConfirmsPasswords()->requireConfirmedPassword();
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(423);

        return;
    }

    $this->fail('Password confirmation should have been required.');
});

test('password confirmation uses the same default duration everywhere', function (): void {
    $authConfig = config('auth');
    unset($authConfig['password_timeout']);
    config()->set('auth', $authConfig);

    new TestConfirmsPasswords()->confirmPassword();

    expect(new TestConfirmsPasswords()->confirmedPasswordTimeout())->toBe(300)
        ->and(new TestConfirmsPasswords()->isPasswordConfirmed())->toBeTrue();
});

test('timeout returns seconds until confirmation is required', function (): void {
    $timeout = config('auth.password_timeout');

    expect(new TestConfirmsPasswords()->confirmedPasswordTimeout())->toBe(0);

    new TestConfirmsPasswords()->confirmPassword();

    expect(new TestConfirmsPasswords()->confirmedPasswordTimeout())->toBe($timeout);

    travel(5)->seconds();

    expect(new TestConfirmsPasswords()->confirmedPasswordTimeout())->toBe($timeout - 5);
});

test('password confirmation can be disabled', function (): void {
    expect(new TestConfirmsPasswords()->confirmedPasswordTimeout())->toBe(0);
    expect(new TestConfirmsPasswords()->isPasswordConfirmed())->toBeFalse();

    config()->set('auth.password_timeout', -1);

    expect(new TestConfirmsPasswords()->confirmedPasswordTimeout())->toBeFalse();
    expect(new TestConfirmsPasswords()->isPasswordConfirmed())->toBeTrue();
});

test('password confirmation is isolated for a configured Craft guard', function (): void {
    Cms::config()->security->authGuard = 'craft';
    Auth::guard('craft')->login(User::find()->first());
    Session::forget('auth.craft.password_confirmed_at');
    Session::put('auth.password_confirmed_at', now()->unix());

    expect(new TestConfirmsPasswords()->isPasswordConfirmed())->toBeFalse();

    new TestConfirmsPasswords()->confirmPassword();

    expect(Session::get('auth.craft.password_confirmed_at'))->toBe(now()->unix())
        ->and(new TestConfirmsPasswords()->isPasswordConfirmed())->toBeTrue();
});
