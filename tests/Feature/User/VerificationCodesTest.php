<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Enums\VerificationPurpose;
use CraftCms\Cms\User\Enums\VerificationResult;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\VerificationCode;
use CraftCms\Cms\User\Users;
use CraftCms\Cms\User\VerificationCodes;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    $this->codes = app(VerificationCodes::class);
    $this->user = UserModel::factory()->createElement(['email' => 'ada@example.com', 'username' => 'ada']);
});

test('a code is accepted however it is typed, only for its purpose, until it is revoked', function () {
    $code = $this->codes->issue($this->user, VerificationPurpose::SetPassword);

    expect($code)->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/');

    $typed = ' '.strtolower(str_replace(['-', '0', '1'], ['', 'o', 'l'], $code)).' ';

    expect($this->codes->attempt('ADA@example.com', VerificationPurpose::VerifyEmail, $code))->toBe(VerificationResult::Invalid);

    expect($this->codes->attempt('ADA@example.com', VerificationPurpose::SetPassword, $typed))
        ->toBeInstanceOf(User::class)
        ->id->toBe($this->user->id);

    // Checking a code doesn't use it up; whatever it unlocked revokes it once that's done
    expect($this->codes->attempt('ada', VerificationPurpose::SetPassword, $code))->toBeInstanceOf(User::class);

    $this->codes->revoke($this->user, VerificationPurpose::SetPassword);

    expect($this->codes->attempt('ada', VerificationPurpose::SetPassword, $code))->toBe(VerificationResult::Invalid);
});

test('issuing a code replaces the previous one for the same purpose only', function () {
    $first = $this->codes->issue($this->user, VerificationPurpose::SetPassword);
    $other = $this->codes->issue($this->user, VerificationPurpose::VerifyEmail);
    $second = $this->codes->issue($this->user, VerificationPurpose::SetPassword);

    expect($this->codes->attemptForUser($this->user, VerificationPurpose::SetPassword, $first))->toBe(VerificationResult::Invalid);
    expect($this->codes->attemptForUser($this->user, VerificationPurpose::SetPassword, $second))->toBeInstanceOf(User::class);
    expect($this->codes->attemptForUser($this->user, VerificationPurpose::VerifyEmail, $other))->toBeInstanceOf(User::class);
});

test('a code expires', function (int $minutes, bool $accepted) {
    $code = $this->codes->issue($this->user, VerificationPurpose::SetPassword);

    $this->travel($minutes)->minutes();

    expect($this->codes->attemptForUser($this->user, VerificationPurpose::SetPassword, $code) instanceof User)->toBe($accepted);
})->with([
    'just before' => [14, true],
    'just after' => [16, false],
]);

test('a code stops working after five wrong guesses', function () {
    $code = $this->codes->issue($this->user, VerificationPurpose::SetPassword);

    foreach (range(1, VerificationCodes::MAX_ATTEMPTS_PER_CODE) as $_) {
        $this->codes->attemptForUser($this->user, VerificationPurpose::SetPassword, 'AAAA-AAAA');
    }

    expect($this->codes->attemptForUser($this->user, VerificationPurpose::SetPassword, $code))->toBe(VerificationResult::Invalid);
});

test('failed guesses are capped per IP address and login name', function () {
    $code = $this->codes->issue($this->user, VerificationPurpose::SetPassword);
    $request = app('request');
    $request->server->set('REMOTE_ADDR', '192.0.2.1');

    foreach (range(1, VerificationCodes::MAX_FAILURES) as $_) {
        expect($this->codes->attempt('ada', VerificationPurpose::SetPassword, 'AAAA-AAAA'))->toBe(VerificationResult::Invalid);
    }

    expect($this->codes->attempt('ada', VerificationPurpose::SetPassword, $code))->toBe(VerificationResult::TooManyAttempts);

    // Neither other people on the same address nor this login name from another address are locked out
    expect($this->codes->attempt('nobody@example.com', VerificationPurpose::SetPassword, 'AAAA-AAAA'))->toBe(VerificationResult::Invalid);
    $request->server->set('REMOTE_ADDR', '198.51.100.1');
    $code = $this->codes->issue($this->user, VerificationPurpose::SetPassword);
    expect($this->codes->attempt('ada', VerificationPurpose::SetPassword, $code))->toBeInstanceOf(User::class);
});

test('spraying guesses across login names is capped per IP address, and per IPv6 network', function () {
    $code = $this->codes->issue($this->user, VerificationPurpose::SetPassword);
    $request = app('request');

    // The signed-in path skips the timebox, so this stays fast
    $users = array_map(
        fn () => UserModel::factory()->createElement(),
        range(1, intdiv(VerificationCodes::MAX_FAILURES_PER_IP, VerificationCodes::MAX_FAILURES)),
    );

    foreach ($users as $i => $user) {
        foreach (range(1, VerificationCodes::MAX_FAILURES) as $j) {
            // Each guess comes from another address in the same /64
            $request->server->set('REMOTE_ADDR', sprintf('2001:db8::%x:%x', $i + 1, $j));
            $this->codes->attemptForUser($user, VerificationPurpose::SetPassword, 'AAAA-AAAA');
        }
    }

    $request->server->set('REMOTE_ADDR', '2001:db8::ffff');
    expect($this->codes->attempt('ada', VerificationPurpose::SetPassword, $code))->toBe(VerificationResult::TooManyAttempts);

    $request->server->set('REMOTE_ADDR', '2001:db8:1::1');
    expect($this->codes->attempt('ada', VerificationPurpose::SetPassword, $code))->toBeInstanceOf(User::class);
});

test('IPv4 clients reported in IPv6 form get their own limits', function () {
    $request = app('request');
    $request->server->set('REMOTE_ADDR', '::ffff:192.0.2.1');

    foreach (range(1, VerificationCodes::MAX_FAILURES) as $_) {
        $this->codes->attempt('ada', VerificationPurpose::SetPassword, 'AAAA-AAAA');
    }

    $request->server->set('REMOTE_ADDR', '::ffff:198.51.100.7');
    $code = $this->codes->issue($this->user, VerificationPurpose::SetPassword);
    expect($this->codes->attempt('ada', VerificationPurpose::SetPassword, $code))->toBeInstanceOf(User::class);
});

test('checking the right code doesn’t use up its tries', function () {
    $code = $this->codes->issue($this->user, VerificationPurpose::SetPassword);

    foreach (range(1, VerificationCodes::MAX_ATTEMPTS_PER_CODE + 1) as $_) {
        expect($this->codes->attemptForUser($this->user, VerificationPurpose::SetPassword, $code))->toBeInstanceOf(User::class);
    }
});

test('an email verification code works for the address it was sent to, and not after that address changes', function () {
    UserModel::whereKey($this->user->id)->update(['unverifiedEmail' => 'new@example.com']);
    $user = User::find()->id($this->user->id)->status(null)->one();
    $code = $this->codes->issue($user, VerificationPurpose::VerifyEmail, 'new@example.com');

    expect($this->codes->attempt('new@example.com', VerificationPurpose::VerifyEmail, $code))
        ->toBeInstanceOf(User::class)
        ->id->toBe($user->id);

    $code = $this->codes->issue($user, VerificationPurpose::VerifyEmail, 'new@example.com');
    UserModel::whereKey($user->id)->update(['unverifiedEmail' => 'other@example.com']);
    $user = User::find()->id($user->id)->status(null)->one();

    expect($this->codes->attemptForUser($user, VerificationPurpose::VerifyEmail, $code))->toBe(VerificationResult::Invalid);
});

test('pruning keeps codes that haven’t expired, whatever the system time zone', function () {
    $timeZone = date_default_timezone_get();
    date_default_timezone_set('Australia/Sydney');

    try {
        $code = $this->codes->issue($this->user, VerificationPurpose::SetPassword);
        Artisan::call('model:prune', ['--model' => [VerificationCode::class]]);
    } finally {
        date_default_timezone_set($timeZone);
    }

    expect($this->codes->attemptForUser($this->user, VerificationPurpose::SetPassword, $code))->toBeInstanceOf(User::class);
});

test('activating through a link revokes the user’s email verification code', function () {
    $user = UserModel::factory()->createElement(['active' => false, 'pending' => true]);
    $code = $this->codes->issue($user, VerificationPurpose::VerifyEmail);

    app(Users::class)->activateUser($user);

    expect($this->codes->attemptForUser($user, VerificationPurpose::VerifyEmail, $code))->toBe(VerificationResult::Invalid);
});

test('changing the password revokes set-password codes', function () {
    $code = $this->codes->issue($this->user, VerificationPurpose::SetPassword);

    $this->user->newPassword = 'a-new-password-123';
    expect(app(Elements::class)->saveElement($this->user, false))->toBeTrue();

    expect($this->codes->attemptForUser($this->user, VerificationPurpose::SetPassword, $code))->toBe(VerificationResult::Invalid);
});
