<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Users;

use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Concerns\ConfirmsPasswords;
use CraftCms\Cms\Auth\Enums\LoginMethod;
use CraftCms\Cms\Auth\LoginMethods;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Image\ImageHelper;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Events\UserPhotoSaved;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Users;
use CraftCms\Cms\User\Validation\UserRules;
use enshrined\svgSanitize\Sanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @TODO: This is a controller which can be called both with and withoup the cpTrigger. Make sure it is not in the CP folder after we refactor the CP only controllers to be in a CP folder.
 *
 * @since 6.0.0
 */
readonly class SaveUserController
{
    use ConfirmsPasswords;
    use EditUserTrait;
    use PopulatesNames;
    use RespondsWithFlash;

    public function __construct(
        private Elements $elements,
        private GeneralConfig $generalConfig,
        private ProjectConfig $projectConfig,
        private Sites $sites,
        private Users $users,
    ) {}

    /**
     * Provides an endpoint for saving a user account.
     *
     * This action accounts for the following scenarios:
     * - An admin registering a new user account.
     * - An admin editing an existing user account.
     * - A normal user with user-administration permissions registering a new user account.
     * - A normal user with user-administration permissions editing an existing user account.
     * - A guest registering a new user account ("public registration").
     * This action behaves the same regardless of whether it was requested from the control panel or the front-end site.
     */
    public function __invoke(Request $request): Response
    {
        $canAdministrateUsers = Gate::check('administrateUsers');
        $isAdmin = (bool) $request->craftUser()?->isAdmin();

        $userSettings = $this->projectConfig->get('users') ?? [];
        $requireEmailVerification = (
            Edition::isAtLeast(Edition::Pro) &&
            ($userSettings['requireEmailVerification'] ?? true)
        );
        $deactivateByDefault = $userSettings['deactivateByDefault'] ?? false;
        $userVariable = $request->getSigned('userVariable') ?? 'user';
        $returnCsrfToken = false;

        // Get the user being edited
        // ---------------------------------------------------------------------

        $userId = $request->input('userId');
        $isNewUser = ! $userId;
        $newEmail = trim($request->input('email') ?? '') ?: null;

        $isPublicRegistration = false;
        $isInactiveUserRegistration = false;

        // Are we editing an existing user?
        if ($userId) {
            /** @var User $user */
            $user = User::find()
                ->id($userId)
                ->status(null)
                ->addSelect(['users.password', 'users.passwordResetRequired'])
                ->firstOrFail();

            if (! $user->getIsCurrent()) {
                // Make sure they have permission to edit other users
                $this->requirePermission('editUsers');
            }
        } else {
            // Make sure this is Craft Pro, since that's required for having multiple user accounts
            Edition::require(Edition::Team);

            // Is someone logged in?
            if ($request->craftUser()) {
                // Make sure they have permission to register users
                $this->requirePermission('registerUsers');
            } else {
                // Make sure public registration is allowed
                $allowPublicRegistration = $userSettings['allowPublicRegistration'] ?? false;

                abort_if(! $allowPublicRegistration, 403, 'Public registration is not allowed');

                $isPublicRegistration = true;

                // See if there's an inactive (and not suspended) user with the same email
                if ($newEmail) {
                    $user = User::find()
                        ->email(Query::escapeParam($newEmail))
                        ->status(User::STATUS_INACTIVE)
                        ->whereBool('users.suspended', false)
                        ->one();

                    if ($user) {
                        $isInactiveUserRegistration = true;

                        // ignore their previous admin status, if they had it
                        $user->admin = false;
                    }
                }
            }

            $user ??= new User;
        }

        $isCurrentUser = $user->getIsCurrent();

        if ($isCurrentUser) {
            // Remember the old username in case it changes
            $oldUsername = $user->username;
        }

        // Handle secure properties (email and password)
        // ---------------------------------------------------------------------

        $sendActivationEmail = false;

        // Are they allowed to set the email address?
        // (Even if they have administrateUsers permissions, only an admin should be able to change another admin’s email.)
        if ($isNewUser || $isCurrentUser || ($canAdministrateUsers && (! $user->admin || $isAdmin))) {
            // Make sure it actually changed
            if (! $isNewUser && $newEmail && $newEmail === $user->email) {
                $newEmail = null;
            }

            if ($newEmail) {
                // Should we be sending a verification email now?
                // Even if verification isn't required, send one out on account creation if we don't have a password yet
                $sendActivationEmail = (! $isPublicRegistration || ! $deactivateByDefault) && (
                    (
                        $requireEmailVerification && (
                            $isPublicRegistration ||
                            ($isCurrentUser && ! $canAdministrateUsers) ||
                            ($request->input('sendActivationEmail') ?? $request->input('sendVerificationEmail'))
                        )
                    ) ||
                    (
                        ! $requireEmailVerification && $isNewUser && (
                            ($isPublicRegistration && $this->generalConfig->users->deferPublicRegistrationPassword) ||
                            ($request->input('sendActivationEmail') ?? $request->input('sendVerificationEmail'))
                        )
                    )
                );

                if ($sendActivationEmail) {
                    $user->unverifiedEmail = $newEmail;

                    // Mark them as pending
                    if (! $user->active) {
                        $user->pending = true;
                    }
                } else {
                    // Clear out the unverified email if there is one,
                    // so it doesn't overwrite the new email later on
                    $user->unverifiedEmail = null;
                }

                if (! $sendActivationEmail || $isNewUser) {
                    $user->email = $newEmail;
                }
            }
        } else {
            // Discard the new email if it was posted
            $newEmail = null;
        }

        // Are they allowed to set a new password?
        if ($isPublicRegistration) {
            if (! $this->generalConfig->users->deferPublicRegistrationPassword) {
                $user->newPassword = $request->input('password', '');
            }
        } elseif ($isCurrentUser) {
            // If there was a newPassword input but it was empty, pretend it didn't exist
            $user->newPassword = $request->input('newPassword') ?: null;
            $returnCsrfToken = $user->newPassword !== null;
        }

        // If editing an existing user and either of these properties are being changed,
        // require the user’s current password for additional security
        if (
            ! $isNewUser &&
            (! empty($newEmail) || $user->newPassword !== null) &&
            ! ($this->isPasswordConfirmed() || $this->existingPasswordVerified($request))
        ) {
            Log::warning('Tried to change the email or password for userId: '.$user->id.', but the current password does not match what the user supplied.', [__METHOD__]);
            $user->errors()->add('currentPassword', t('Incorrect current password.'));
        }

        // Handle the rest of the user properties
        // ---------------------------------------------------------------------

        // Is the site set to use email addresses as usernames?
        if ($this->generalConfig->users->useEmailAsUsername) {
            $user->username = $user->email;
        } elseif ($isNewUser || $request->craftUser()?->isAdmin() || $isCurrentUser) {
            $user->username = $request->input('username', ($user->username ?: $user->email));
        }

        $this->populateNameAttributes($request, $user);

        // New users should always be initially saved in a pending state,
        // even if an admin is doing this and opted to not send the verification email
        if ($isNewUser && ! $deactivateByDefault) {
            $user->pending = true;
        }

        if ($canAdministrateUsers && (! $user->admin || $isAdmin)) {
            $user->passwordResetRequired = $request->boolean('passwordResetRequired', $user->passwordResetRequired);
        }

        if ($isPublicRegistration) {
            // set the default group on the user, so that any content
            // based on user group condition can be validated and saved against them
            // (an existing inactive user doesn't keep the groups they had before)
            $groups = $this->users->getDefaultUserGroups($user);

            if ($groups !== [] || $isInactiveUserRegistration) {
                $user->setGroups($groups);
            }

            // keep track of which site they registered from
            // (do this even if it's not a multi-site install, in case it becomes one later.)
            $user->affiliatedSiteId = $this->sites->getCurrentSite()->id;
        } elseif ($request->has('affiliatedSiteId')) {
            $affiliatedSiteId = $request->input('affiliatedSiteId');
            $parsedSiteId = is_string($affiliatedSiteId) || is_int($affiliatedSiteId)
                ? filter_var($affiliatedSiteId, FILTER_VALIDATE_INT)
                : false;

            if ($affiliatedSiteId === null || $affiliatedSiteId === '') {
                $user->affiliatedSiteId = null;
            } elseif ($parsedSiteId !== false) {
                $user->affiliatedSiteId = $parsedSiteId;
            } else {
                $user->errors()->add('affiliatedSiteId', t('Invalid value “{value}”.', [
                    'value' => is_string($affiliatedSiteId) ? $affiliatedSiteId : '',
                ]));
            }
        }

        // If this is Craft Pro, grab any profile content from post
        $fieldsLocation = $request->input('fieldsLocation', 'fields');
        $user->setFieldValuesFromRequest($fieldsLocation);

        // Validate and save!
        // ---------------------------------------------------------------------

        $selection = $request->input('photo');
        $selectedPhoto = is_array($selection) && array_is_list($selection)
            ? $this->users->selectedPhoto($user, $selection)
            : null;

        $decodedUserPhoto = $this->validateUploadedPhoto($request, $user);

        // Don't validate required custom fields if it's public registration
        if (! $isPublicRegistration || ($userSettings['validateOnPublicRegistration'] ?? false)) {
            $user->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        } else {
            $user->ruleset->useScenario(UserRules::SCENARIO_REGISTRATION);
        }

        // Don't expose an existing inactive user's data in the response
        $responseUser = $isInactiveUserRegistration
            ? $this->publicRegistrationResponseModel($request, $newEmail, $fieldsLocation)
            : $user;

        // Manually validate the user so we can pass $clearErrors=false
        $success = $user->validate(null, false) && $this->elements->saveElement($user, false);

        if (! $success) {
            Log::info('User not saved due to validation error.', [__METHOD__]);

            if ($isPublicRegistration && $user->errors()->has('newPassword')) {
                // Move any 'newPassword' errors over to 'password'
                $user->errors()->merge(['password' => $user->errors()->get('newPassword')]);
                $user->errors()->forget('newPassword');
            }

            // Copy any 'unverifiedEmail' errors to 'email'
            if (! $user->errors()->has('email') && $user->errors()->has('unverifiedEmail')) {
                $user->errors()->merge(['email' => $user->errors()->get('unverifiedEmail')]);
                $user->errors()->forget('unverifiedEmail');
            }

            if ($responseUser !== $user) {
                $responseUser->errors()->merge($user->errors());
            }

            return $this->asModelFailure(
                $responseUser,
                mb_ucfirst(t('Couldn’t save {type}.', [
                    'type' => User::lowerDisplayName(),
                ])),
                $userVariable,
            );
        }

        // If an existing inactive user was just registered, clear out any permissions and groups they had
        // right away, before anything else can fail and leave the account with them
        if (Edition::isAtLeast(Edition::Pro) && $isInactiveUserRegistration) {
            $this->users->assignUserToGroups($user->id, []);
            UserPermissions::saveUserPermissions($user->id, []);
        }

        // If this is a new user and email verification isn't required,
        // go ahead and activate them now.
        if ($isNewUser && ! $requireEmailVerification && ! $deactivateByDefault) {
            $this->users->activateUser($user);
        }

        // Is this the current user, and did their username just change?
        if ($isCurrentUser && $user->username !== $oldUsername) {
            // Update the username cookie
            app(AuthMethods::class)->setRememberedUsername($user);
        }

        // Save the user’s photo, if it was submitted
        $this->processUserPhoto($request, app(Elements::class), $user, $decodedUserPhoto, $selectedPhoto);

        // If this is public registration, assign the user to the default user group
        if (Edition::isAtLeast(Edition::Pro) && $isPublicRegistration) {
            // Assign them to the default user group
            $this->users->assignUserToDefaultGroup($user);

            // Forget the permissions cached when an existing inactive user's permissions were cleared,
            // so the default group's permissions apply for the rest of the request
            if ($isInactiveUserRegistration) {
                UserPermissions::reset();
            }
        }

        // Do we need to send a verification email out?
        if ($sendActivationEmail) {
            $isNewUser
                ? $this->users->sendActivationEmail($user, $user->unverifiedEmail)
                : $this->users->sendNewEmailVerifyEmail($user);
        }

        // Is this public registration, and was the user going to be activated automatically?
        $publicActivation = $isPublicRegistration && $user->getStatus() === User::STATUS_ACTIVE;
        $loggedIn = $publicActivation && $this->maybeLoginUserAfterAccountActivation($user);
        $returnCsrfToken = $returnCsrfToken || $loggedIn;

        if ($request->wantsJson()) {
            // Report the status the registration left the account in, as a new account's response would
            if ($responseUser !== $user) {
                $responseUser->active = $user->active;
                $responseUser->pending = $user->pending;
            }

            return $this->asModelSuccess(
                $responseUser,
                t('{type} saved.', ['type' => User::displayName()]),
                $userVariable,
                array_filter([
                    'id' => $responseUser->id, // todo: remove
                    'csrfTokenValue' => $returnCsrfToken
                        ? csrf_token()
                        : null,
                ]),
            );
        }

        if ($isPublicRegistration) {
            Flash::success(t('User registered.'));
        } else {
            Flash::success(t('{type} saved.', [
                'type' => User::displayName(),
            ]));
        }

        // Is this public registration, and is the user going to be activated automatically?
        if ($publicActivation) {
            return $this->redirectUserToCp($user) ?? $this->redirectUserAfterAccountActivation($user);
        }

        return $this->redirectToPostedUrl($user, $request->isCpRequest()
            ? Url::cpUrl($user->getIsCurrent() ? 'myaccount' : "users/$user->id")
            : null);
    }

    /**
     * Returns a user model for a public registration response, populated solely from the submitted values.
     */
    private function publicRegistrationResponseModel(Request $request, ?string $email, string $fieldsLocation): User
    {
        $user = new User(['email' => $email]);
        $user->username = $this->generalConfig->users->useEmailAsUsername
            ? $email
            : $request->input('username', $email);
        $this->populateNameAttributes($request, $user);
        $user->setFieldValuesFromRequest($fieldsLocation);

        return $user;
    }

    private function processUserPhoto(Request $request, Elements $elements, User $user, ?string $decodedUserPhoto, ?Asset $selectedPhoto): void
    {
        // Delete their photo?
        if ($user->photoId && ($request->input('deletePhoto') || $request->input('photo') === [])) {
            $this->users->deleteUserPhoto($user);
            $user->photoId = null;
            $elements->saveElement($user);
        }

        $newPhoto = false;
        $fileLocation = null;
        $filename = null;
        $mimeType = null;

        // Did they upload a new one?
        if ($selectedPhoto !== null && $selectedPhoto->id !== $user->photoId) {
            // The selected asset is already in the user’s photo folder, such as one the Photo field just uploaded, so it
            // becomes the photo. The photo is deleted when it’s removed, so assets that are used elsewhere, or that the
            // current user didn’t upload and can’t delete, are copied instead.
            if (
                ($selectedPhoto->uploaderId === currentUser()?->getCraftUserId() || Gate::allows('delete', $selectedPhoto)) &&
                ! $this->isAssetInUse($selectedPhoto, $user)
            ) {
                $user->setPhoto($selectedPhoto);
                $elements->saveElement($user, false);
                event(new UserPhotoSaved($user, $selectedPhoto->id));

                return;
            }

            // Save the copy as a new asset, rather than replacing the current photo’s file, which stays selectable
            $user->setPhoto();
            $fileLocation = $selectedPhoto->getCopyOfFile();
            $filename = $selectedPhoto->getFilename();
            $mimeType = $selectedPhoto->getMimeType();
            $newPhoto = true;
        } elseif ($photo = $request->file('photo')) {
            $fileLocation = AssetsHelper::tempFilePath($photo->extension());
            $photo->move(dirname($fileLocation), basename($fileLocation));
            $filename = $photo->getClientOriginalName();
            $mimeType = $photo->getMimeType();
            $newPhoto = true;
        } elseif ($decodedUserPhoto !== null && ($photo = $request->input('photo')) && is_array($photo)) {
            // base64-encoded photo
            $matches = [];

            if (preg_match('/^data:((?<type>[a-z0-9]+\/[a-z0-9+]+);)?base64,(?<data>.+)/i', $photo['data'] ?? '', $matches)) {
                $filename = $photo['filename'] ?? null;
                $mimeType = $matches['type'] ?: null;
                $extension = $this->base64PhotoExtension($filename, $mimeType);

                if (! $extension) {
                    Log::warning('Could not determine file extension for user photo.', [__METHOD__]);

                    return;
                }

                // Name the photo with the extension that came from its MIME type
                if ($filename !== null && $filename !== '' && ! pathinfo((string) $filename, PATHINFO_EXTENSION)) {
                    $filename = rtrim((string) $filename, '.').".$extension";
                }

                $fileLocation = AssetsHelper::tempFilePath($extension);
                File::writeToFile($fileLocation, $decodedUserPhoto);
                $newPhoto = true;
            }
        }

        if ($newPhoto) {
            try {
                $this->users->saveUserPhoto($fileLocation, $user, $filename, $mimeType);
            } catch (Throwable $e) {
                File::delete($fileLocation);

                throw $e;
            }
        }
    }

    /**
     * Returns whether an asset is another user’s photo, or is related to or referenced by another element, including
     * trashed ones, which could be restored.
     */
    private function isAssetInUse(Asset $asset, User $user): bool
    {
        return DB::table(Table::USERS)->where('photoId', $asset->id)->whereNot('id', $user->id)->exists()
            || DB::table(Table::RELATIONS)->where('targetId', $asset->id)->exists()
            || DB::table(Table::FIELDREFERENCES)->where('targetId', $asset->id)->exists();
    }

    private function validateUploadedPhoto(Request $request, User $user): ?string
    {
        $maxUploadSize = AssetsHelper::getMaxUploadSize();
        $uploadedPhoto = $request->file('photo');

        if ($uploadedPhoto && $uploadedPhoto->getSize() > $maxUploadSize) {
            $user->errors()->add('photo', t('The uploaded file exceeds the maximum allowed size.'));

            return null;
        }

        if (
            $uploadedPhoto && (
                ! ImageHelper::canManipulateAsImage($uploadedPhoto->getClientOriginalExtension()) ||
                ! $this->isImageFile($uploadedPhoto->getRealPath())
            )
        ) {
            $user->errors()->add('photo', t('The user photo provided is not an image.'));

            return null;
        }

        $photo = $request->input('photo');
        if (! is_array($photo) || ! isset($photo['data'])) {
            return null;
        }

        if (! preg_match('/^data:((?<type>[a-z0-9]+\/[a-z0-9+]+);)?base64,(?<data>.+)/i', (string) $photo['data'], $matches)) {
            $user->errors()->add('photo', t('The user photo provided is not valid.'));

            return null;
        }

        $extension = $this->base64PhotoExtension($photo['filename'] ?? null, $matches['type'] ?: null);
        if (! $extension || ! ImageHelper::canManipulateAsImage($extension)) {
            $user->errors()->add('photo', t('The user photo provided is not an image.'));

            return null;
        }

        $maxEncodedSize = 4 * ceil($maxUploadSize / 3);
        if (strlen($matches['data']) > $maxEncodedSize) {
            $user->errors()->add('photo', t('The uploaded file exceeds the maximum allowed size.'));

            return null;
        }

        $data = base64_decode($matches['data'], true);
        if ($data === false) {
            $user->errors()->add('photo', t('The user photo provided is not valid.'));

            return null;
        }

        if (strlen($data) > $maxUploadSize) {
            $user->errors()->add('photo', t('The uploaded file exceeds the maximum allowed size.'));

            return null;
        }

        $tempPath = AssetsHelper::tempFilePath($extension);
        File::writeToFile($tempPath, $data);
        $isImage = $this->isImageFile($tempPath);
        File::delete($tempPath);

        if (! $isImage) {
            $user->errors()->add('photo', t('The user photo provided is not an image.'));

            return null;
        }

        return $data;
    }

    /**
     * Returns whether a file's contents can be loaded as an image, as saving it as the user photo requires.
     */
    private function isImageFile(string $path): bool
    {
        // SVG sizes fall back to 100×100, so check that the contents survive sanitizing, as Images::cleanImage() requires
        if (File::isSvg($path)) {
            return (bool) (new Sanitizer)->sanitize((string) file_get_contents($path));
        }

        return ImageHelper::imageSize($path) !== [0, 0];
    }

    /**
     * Returns the file extension of a base64-encoded photo, from its filename or else its MIME type.
     */
    private function base64PhotoExtension(mixed $filename, ?string $mimeType): ?string
    {
        $extension = $filename ? pathinfo((string) $filename, PATHINFO_EXTENSION) : null;

        if (! $extension && $mimeType) {
            try {
                $extension = File::getExtensionByMimeType($mimeType);
            } catch (InvalidArgumentException) {
            }
        }

        return $extension ?: null;
    }

    /**
     * Possibly log a user in right after they activated their account (not when they reset their password),
     * if Craft is configured to do so.
     *
     * @param  User  $user  The user that was just activated
     * @return bool Whether the user was logged in
     */
    private function maybeLoginUserAfterAccountActivation(User $user): bool
    {
        // Activating an account doesn't count as signing in with a password when passwords aren't allowed
        if (! $this->generalConfig->users->autoLoginAfterAccountActivation || ! app(LoginMethods::class)->allows(LoginMethod::Password)) {
            return false;
        }

        craftAuth()->login(UserModel::findOrFail($user->id));

        return true;
    }

    /**
     * Redirects a user to the `postCpLoginRedirect` location, if they have access to the control panel.
     */
    private function redirectUserToCp(User $user): ?Response
    {
        // Can they access the control panel?
        if (! $user->can('accessCp')) {
            return null;
        }

        $postCpLoginRedirect = $this->generalConfig->routing->getPostCpLoginRedirect();
        $url = Url::cpUrl($postCpLoginRedirect);

        return redirect($url);
    }

    /**
     * Redirect the browser after a user’s account has been activated.
     */
    private function redirectUserAfterAccountActivation(User $user): Response
    {
        $activateAccountSuccessPath = $this->generalConfig->routing->getActivateAccountSuccessPath();
        $url = Url::siteUrl($activateAccountSuccessPath);

        return $this->redirectToPostedUrl($user, $url);
    }
}
