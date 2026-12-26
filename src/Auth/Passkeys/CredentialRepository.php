<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\Passkeys;

use CraftCms\Cms\Auth\Models\WebAuthn;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Str;
use InvalidArgumentException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialUserEntity;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class CredentialRepository
{
    public function __construct(
        private Passkeys $passkeys,
    ) {}

    /**
     * Finds a webauthn record in the database for given id and returns the CredentialRecord for its credential value.
     */
    public function findOneByCredentialId(string $publicKeyCredentialId): ?CredentialRecord
    {
        $model = $this->findByCredentialId($publicKeyCredentialId);

        if (! $model) {
            return null;
        }

        $serializer = $this->passkeys->webauthnServer()->getSerializer();

        return $serializer->deserialize(
            $model->credential,
            CredentialRecord::class,
            'json',
        );
    }

    /**
     * Finds all webauthn records for given user and returns an array of CredentialRecords for their credential values.
     *
     * @return list<CredentialRecord>
     */
    public function findAllForUserEntity(PublicKeyCredentialUserEntity $publicKeyCredentialUserEntity): array
    {
        // The user entity’s ID is the user’s base64url-encoded UID, though it can also be the raw UID
        $uid = $publicKeyCredentialUserEntity->id;
        if (! Str::isUuid($uid)) {
            $uid = Base64UrlSafe::decodeNoPadding($uid);
        }
        $user = Users::getUserByUid($uid);

        if (! $user?->id) {
            return [];
        }

        $serializer = $this->passkeys->webauthnServer()->getSerializer();

        return WebAuthn::query()
            ->where('userId', $user->id)
            ->get()
            ->map(fn (WebAuthn $record): mixed => $serializer->deserialize(
                $record->credential,
                CredentialRecord::class,
                'json',
            ))
            ->all();
    }

    /**
     * Stores a newly registered credential for the current user.
     *
     * @throws InvalidArgumentException if a credential with the same ID is already registered, to any user
     */
    public function savedNamedCredentialSource(CredentialRecord $credentialRecord, ?string $credentialName = null): void
    {
        $publicKeyCredentialId = $credentialRecord->publicKeyCredentialId;

        if ($this->findByCredentialId($publicKeyCredentialId)) {
            throw new InvalidArgumentException('A passkey with this credential ID is already registered.');
        }

        $model = new WebAuthn;
        $model->userId = currentUser()?->getCraftUserId();
        $model->credentialName = ! empty($credentialName) ? $credentialName : t('Secure credential');
        $model->credentialId = Base64UrlSafe::encodeUnpadded($publicKeyCredentialId);

        $this->saveCredential($model, $credentialRecord);
    }

    /**
     * Updates a stored credential after it’s been used to sign in, or stores it if it’s new.
     */
    public function saveCredentialSource(CredentialRecord $credentialRecord): void
    {
        $model = $this->findByCredentialId($credentialRecord->publicKeyCredentialId);

        if (! $model) {
            $this->savedNamedCredentialSource($credentialRecord);

            return;
        }

        $this->saveCredential($model, $credentialRecord);
    }

    private function saveCredential(WebAuthn $model, CredentialRecord $credentialRecord): void
    {
        $model->dateLastUsed = now();
        $model->credential = $this->passkeys->webauthnServer()->getSerializer()->serialize($credentialRecord, 'json');
        $model->save();
    }

    private function findByCredentialId(string $publicKeyCredentialId): ?WebAuthn
    {
        return WebAuthn::query()
            ->where('credentialId', Base64UrlSafe::encodeUnpadded($publicKeyCredentialId))
            ->first();
    }
}
