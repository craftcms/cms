<?php

declare(strict_types=1);

namespace CraftCms\Cms\User;

use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Enums\VerificationPurpose;
use CraftCms\Cms\User\Enums\VerificationResult;
use CraftCms\Cms\User\Models\VerificationCode;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Timebox;
use RuntimeException;
use SensitiveParameter;

/**
 * Issues and checks the short codes Craft emails next to its password reset, activation and email verification links.
 *
 * A user has at most one code for each purpose, and issuing a new one replaces it. Checking a code doesn’t use it up:
 * it stays valid until it expires or runs out of attempts, or until whatever it unlocked is done and
 * Users::revokeVerification() deletes it. Codes are short enough to type, so this service enforces every attempt
 * limit itself; callers don't need their own.
 *
 * @since 6.0.0
 */
#[Singleton]
class VerificationCodes
{
    /**
     * Crockford Base32: digits and uppercase letters without I, L, O and U.
     */
    public const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const int LENGTH = 8;

    /**
     * How long a code stays valid, in seconds. The default email messages say “15 minutes”, so change them too.
     */
    public const int DURATION = 900;

    /**
     * Failed attempts a single code allows before it's deleted.
     */
    public const int MAX_ATTEMPTS_PER_CODE = 5;

    /**
     * Failed attempts an IP address gets for each purpose and login name within FAILURE_WINDOW.
     *
     * Keying on the IP address means nobody elsewhere can lock someone out of their codes, and keying on the login name
     * as typed means known and unknown names run out at the same rate and people sharing an address don’t share this
     * limit. They do share MAX_FAILURES_PER_IP, which stops one address spraying guesses across many names.
     */
    public const int MAX_FAILURES = 20;

    /**
     * Failed attempts an IP address gets for each purpose within FAILURE_WINDOW, whichever login names it tries.
     */
    public const int MAX_FAILURES_PER_IP = 200;

    public const int FAILURE_WINDOW = 3600;

    /**
     * The minimum time attempt() takes, in microseconds, so unknown users can't be told apart by timing.
     */
    public const int TIMEBOX = 200_000;

    /**
     * Issues a new code, replacing the user’s current code for the purpose.
     *
     * @param  string|null  $email  The address the code is sent to. Defaults to the user’s email.
     * @return string The code, formatted as `XXXX-XXXX`.
     */
    public function issue(User $user, VerificationPurpose $purpose, ?string $email = null): string
    {
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        VerificationCode::query()->updateOrCreate(
            ['userId' => $user->id, 'purpose' => $purpose],
            [
                'codeHash' => $this->hash($user, $purpose, $code),
                'email' => $email ?? $user->email,
                'attempts' => 0,
                'dateExpires' => now()->addSeconds(self::DURATION),
            ],
        );

        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    /**
     * Checks a code typed by someone who identified themselves by username or email address.
     *
     * Unknown login names, wrong codes and expired codes return the same result in the same time.
     *
     * @return User|VerificationResult The user, or why the code wasn’t accepted.
     */
    public function attempt(string $loginName, VerificationPurpose $purpose, #[SensitiveParameter] string $code): User|VerificationResult
    {
        return new Timebox()->call(fn (): User|VerificationResult => $this->check($this->findUser($loginName, $purpose), 'name:'.hash('sha256', mb_strtolower($loginName)), $purpose, $code), self::TIMEBOX);
    }

    /**
     * Checks a code for a user who is already known, such as the signed-in user.
     *
     * @return User|VerificationResult The user, or why the code wasn’t accepted.
     */
    public function attemptForUser(User $user, VerificationPurpose $purpose, #[SensitiveParameter] string $code): User|VerificationResult
    {
        return $this->check($user, "user:{$user->id}", $purpose, $code);
    }

    /**
     * Deletes the user’s code for a purpose.
     *
     * @see Users::revokeVerification() to also delete the matching link token
     */
    public function revoke(User $user, VerificationPurpose $purpose): void
    {
        VerificationCode::query()
            ->where('userId', $user->id)
            ->where('purpose', $purpose)
            ->delete();
    }

    /**
     * @param  string  $subject  What the attempt names: the login name as typed, or the signed-in user.
     */
    private function check(?User $user, string $subject, VerificationPurpose $purpose, #[SensitiveParameter] string $code): User|VerificationResult
    {
        $ipKey = "verification-code:{$purpose->value}:ip:{$this->clientAddress()}";
        $subjectKey = "{$ipKey}:{$subject}";

        if (
            RateLimiter::tooManyAttempts($subjectKey, self::MAX_FAILURES) ||
            RateLimiter::tooManyAttempts($ipKey, self::MAX_FAILURES_PER_IP)
        ) {
            return VerificationResult::TooManyAttempts;
        }

        if ($user && $this->matches($user, $purpose, $code)) {
            return $user;
        }

        RateLimiter::hit($subjectKey, self::FAILURE_WINDOW);
        RateLimiter::hit($ipKey, self::FAILURE_WINDOW);
        Log::info(sprintf('Invalid %s verification code for %s.', $purpose->value, $user ? "user {$user->id}" : 'an unknown user'));

        return VerificationResult::Invalid;
    }

    private function matches(User $user, VerificationPurpose $purpose, #[SensitiveParameter] string $code): bool
    {
        $record = VerificationCode::query()
            ->where('userId', $user->id)
            ->where('purpose', $purpose)
            ->first();

        if (! $record) {
            return false;
        }

        // A code dies when it expires, or when the address it was sent to is no longer the user’s
        if ($record->dateExpires->isPast() || ! in_array(mb_strtolower((string) $record->email), $this->emails($user), true)) {
            $record->delete();

            return false;
        }

        // Claim an attempt before comparing, so concurrent guesses can't exceed the limit
        $claimed = VerificationCode::query()
            ->whereKey($record->id)
            ->where('attempts', '<', self::MAX_ATTEMPTS_PER_CODE)
            ->increment('attempts');

        if ($claimed === 0) {
            $record->delete();

            return false;
        }

        $normalized = $this->normalize($code);

        if ($normalized === null || ! hash_equals($record->codeHash, $this->hash($user, $purpose, $normalized))) {
            if ($record->attempts + 1 >= self::MAX_ATTEMPTS_PER_CODE) {
                $record->delete();
            }

            return false;
        }

        // Give back the attempt claimed above, which had to be claimed before comparing; only wrong guesses count
        // against the code, so it survives a save that fails after it was checked
        VerificationCode::query()->whereKey($record->id)->where('attempts', '>', 0)->decrement('attempts');

        return true;
    }

    /**
     * Returns the client’s IP address, with IPv6 addresses reduced to their /64 network, which one client usually
     * controls all of. IPv4 addresses that a dual-stack server reports in IPv6 form (`::ffff:192.0.2.1`) stay whole.
     */
    private function clientAddress(): string
    {
        $ip = (string) request()->ip();

        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $ip;
        }

        $packed = (string) inet_pton($ip);

        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /**
     * Finds the user a login name belongs to. A code sent to a new, unverified address can be claimed with that
     * address, so this also looks it up in the codes table, inside the timebox.
     */
    private function findUser(string $loginName, VerificationPurpose $purpose): ?User
    {
        $user = app(Users::class)->getUserByUsernameOrEmail($loginName);

        if ($user) {
            return $user;
        }

        $userId = VerificationCode::query()
            ->where('purpose', $purpose)
            ->whereRaw('LOWER(email) = ?', [mb_strtolower($loginName)])
            ->value('userId');

        return $userId ? app(Users::class)->getUserById($userId) : null;
    }

    /**
     * @return list<string>
     */
    private function emails(User $user): array
    {
        return array_values(array_map(
            mb_strtolower(...),
            array_filter([$user->email, $user->unverifiedEmail]),
        ));
    }

    /**
     * Uppercases a typed code, drops separators and spaces, and maps the letters Crockford Base32 leaves out to the
     * digits they look like.
     */
    private function normalize(#[SensitiveParameter] string $code): ?string
    {
        $code = strtr(strtoupper((string) preg_replace('/[\s\-]+/', '', $code)), ['O' => '0', 'I' => '1', 'L' => '1']);

        if (strlen($code) !== self::LENGTH || strspn($code, self::ALPHABET) !== self::LENGTH) {
            return null;
        }

        return $code;
    }

    private function hash(User $user, VerificationPurpose $purpose, #[SensitiveParameter] string $code): string
    {
        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Verification codes need an application key (APP_KEY).');
        }

        return hash_hmac('sha256', "{$purpose->value}|{$user->id}|{$code}", $key);
    }
}
