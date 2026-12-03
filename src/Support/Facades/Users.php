<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static \CraftCms\Cms\User\Elements\User ensureUserByEmail(string $email)
 * @method static \CraftCms\Cms\User\Elements\User|null getUserById(int $userId)
 * @method static \CraftCms\Cms\User\Elements\User|null getUserByUsernameOrEmail(string $usernameOrEmail)
 * @method static \CraftCms\Cms\User\Elements\User|null getUserByUid(string $uid)
 * @method static array getUserPreferences(int $userId)
 * @method static void saveUserPreferences(\CraftCms\Cms\User\Contracts\CraftUser $user, array $preferences)
 * @method static mixed getUserPreference(int $userId, string $key, mixed $default = null)
 * @method static bool sendPasswordResetEmail(\CraftCms\Cms\User\Elements\User $user)
 * @method static bool sendActivationEmail(\CraftCms\Cms\User\Elements\User $user, string|null $recipient = null)
 * @method static bool sendNewEmailVerifyEmail(\CraftCms\Cms\User\Elements\User $user)
 * @method static string getActivationUrl(\CraftCms\Cms\User\Elements\User $user, string|null $token = null)
 * @method static string getEmailVerifyUrl(\CraftCms\Cms\User\Elements\User $user, string|null $token = null)
 * @method static string getPasswordResetUrl(\CraftCms\Cms\User\Elements\User $user, string|null $token = null)
 * @method static void removeCredentials(\CraftCms\Cms\User\Elements\User $user)
 * @method static void saveUserPhoto(string $fileLocation, \CraftCms\Cms\User\Elements\User $user, string|null $filename = null, string|null $mimeType = null)
 * @method static void relocateUserPhoto(\CraftCms\Cms\User\Elements\User $user)
 * @method static \CraftCms\Cms\FieldLayout\FieldLayout getFieldLayout()
 * @method static \CraftCms\Cms\Asset\Data\VolumeFolder userPhotoFolder(\CraftCms\Cms\User\Elements\User $user)
 * @method static bool deleteUserPhoto(\CraftCms\Cms\User\Elements\User $user)
 * @method static void handleValidLogin(\CraftCms\Cms\User\Elements\User $user)
 * @method static void handleInvalidLogin(\CraftCms\Cms\User\Elements\User $user)
 * @method static void activateUser(\CraftCms\Cms\User\Elements\User $user)
 * @method static void deactivateUser(\CraftCms\Cms\User\Elements\User $user)
 * @method static void verifyEmailForUser(\CraftCms\Cms\User\Elements\User $user)
 * @method static void unverifyEmailForUser(\CraftCms\Cms\User\Elements\User $user)
 * @method static void unlockUser(\CraftCms\Cms\User\Elements\User $user)
 * @method static void suspendUser(\CraftCms\Cms\User\Elements\User $user)
 * @method static void destroyOtherSessions(\CraftCms\Cms\User\Elements\User $user)
 * @method static void invalidateUserSessions(\CraftCms\Cms\User\Elements\User $user)
 * @method static void unsuspendUser(\CraftCms\Cms\User\Elements\User $user)
 * @method static void shunMessageForUser(int $userId, string $message, \DateTimeInterface|null $expiryDate = null)
 * @method static void unshunMessageForUser(int $userId, string $message)
 * @method static bool hasUserShunnedMessage(int $userId, string $message)
 * @method static string setVerificationCodeOnUser(\CraftCms\Cms\User\Elements\User $user)
 * @method static string setEmailVerificationCodeOnUser(\CraftCms\Cms\User\Elements\User $user)
 * @method static bool isVerificationTokenValid(\CraftCms\Cms\User\Elements\User $user, \CraftCms\Cms\User\Enums\VerificationPurpose $purpose, string $token)
 * @method static \CraftCms\Cms\User\Enums\VerificationPurpose activationPurpose(\CraftCms\Cms\User\Elements\User $user)
 * @method static void revokeVerification(\CraftCms\Cms\User\Elements\User $user, \CraftCms\Cms\User\Enums\VerificationPurpose $purpose)
 * @method static void purgeExpiredPendingUsers()
 * @method static bool assignUserToGroups(int $userId, int[] $groupIds)
 * @method static \CraftCms\Cms\User\Data\UserGroup[] getDefaultUserGroups(\CraftCms\Cms\User\Elements\User $user)
 * @method static bool assignUserToDefaultGroup(\CraftCms\Cms\User\Elements\User $user)
 * @method static void handleChangedUserFieldLayout(\CraftCms\Cms\ProjectConfig\Events\ConfigEvent $event)
 * @method static bool saveLayout(\CraftCms\Cms\FieldLayout\FieldLayout $layout, bool $runValidation = true)
 * @method static bool canImpersonate(\CraftCms\Cms\User\Contracts\CraftUser $impersonator, \CraftCms\Cms\User\Elements\User $impersonatee)
 * @method static bool canSuspend(\CraftCms\Cms\User\Contracts\CraftUser $suspender, \CraftCms\Cms\User\Elements\User $suspendee)
 * @method static int|null getMaxUsers(\CraftCms\Cms\Edition $edition)
 * @method static bool canCreateUsers()
 *
 * @see \CraftCms\Cms\User\Users
 */
class Users extends Facade
{
    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\User\Users::class;
    }
}
