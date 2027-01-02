<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\TestClasses\OAuth;

use Illuminate\Http\RedirectResponse;
use Laravel\Socialite\Contracts\User as SocialiteUserContract;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Override;

/**
 * A fake provider that keeps Socialite’s own state handling.
 */
class StatefulOAuthProvider extends FakeOAuthProvider
{
    #[Override]
    public function redirect(): RedirectResponse
    {
        return AbstractProvider::redirect();
    }

    #[Override]
    public function user(): SocialiteUserContract
    {
        if ($this->hasInvalidState()) {
            throw new InvalidStateException;
        }

        return parent::user();
    }

    #[Override]
    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase('https://provider.test/oauth/authorize', $state);
    }
}
