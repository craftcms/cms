<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\console;

use CraftCms\Cms\User\Elements\User as UserElement;
use yii\base\Component;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUser;

/**
 * The User component provides APIs for managing the user authentication status.
 * An instance of the User component is globally accessible in Craft via [[\craft\console\Application::getUser()|`Craft::$app->user`]].
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class User extends Component
{
    /**
     * Returns whether the current user is an admin.
     *
     * @return bool Whether the current user is an admin.
     */
    public function getIsAdmin(): bool
    {
        return currentUser()?->isAdmin() ?? false;
    }

    /**
     * Returns whether the current user has a given permission.
     *
     * @param string $permissionName The name of the permission.
     * @return bool Whether the current user has the permission.
     */
    public function checkPermission(string $permissionName): bool
    {
        return currentUser()?->can($permissionName) ?? false;
    }

    /**
     * Returns the current identity object.
     *
     * @param bool $autoRenew
     * @return UserElement|null
     */
    public function getIdentity(bool $autoRenew = true): UserElement|null
    {
        return currentUser()?->asElement();
    }

    /**
     * Sets the user identity object.
     *
     * A console process has no session to log in to, so this makes the user
     * the Craft guard's current user without logging them in, the way Craft 5
     * only set the console identity: no `Login` event, and no login recorded
     * against the user. Clearing it likewise forgets the guard's user without
     * logging them out, so no `Logout` event fires.
     *
     * @param UserElement|null $identity The identity object. If null, it
     * means the current user will be a guest without any associated identity.
     */
    public function setIdentity(?UserElement $identity = null): void
    {
        if ($identity === null) {
            // Logging out would fire `Logout`, whose adapter listener comes back here.
            craftAuth()->forgetUser();

            return;
        }

        // Already the guard's user, which is how setting it on the guard comes
        // back here, through the adapter's `Authenticated` listener.
        if (craftAuth()->id() === $identity->getAuthIdentifier()) {
            return;
        }

        craftAuth()->setUser($identity);
    }

    /**
     * Returns whether the current user is a guest (not authenticated).
     *
     * @return bool Whether the current user is a guest.
     */
    public function getIsGuest(): bool
    {
        return currentUser() === null;
    }

    /**
     * Returns the current user’s ID, if they are logged in.
     *
     * @return int|null
     * @see getIdentity()
     */
    public function getId(): ?int
    {
        return currentUser()?->getCraftUserId();
    }
}
