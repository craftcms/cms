<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\auth\passkeys;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\records\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialUserEntity;
use yii\base\InvalidArgumentException;

/**
 * Passkey credential repository.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.0.0
 */
class CredentialRepository
{
    /**
     * Finds a webauthn record in the database for given id and returns the CredentialRecord for its credential value.
     */
    public function findOneByCredentialId(string $publicKeyCredentialId): ?CredentialRecord
    {
        $record = $this->_findByCredentialId($publicKeyCredentialId);

        if ($record) {
            $serializer = Craft::$app->getAuth()->webauthnServer()->getSerializer();

            return $serializer->deserialize(
                $record->credential,
                CredentialRecord::class,
                'json',
            );
        }

        return null;
    }

    /**
     * Finds all webauthn records for given user and returns an array of CredentialRecords for their credential values.
     */
    public function findAllForUserEntity(PublicKeyCredentialUserEntity $publicKeyCredentialUserEntity): array
    {
        // The user entity’s ID is the user’s base64url-encoded UID, though it can also be the raw UID
        $uid = $publicKeyCredentialUserEntity->id;
        if (!StringHelper::isUUID($uid)) {
            $uid = Base64UrlSafe::decodeNoPadding($uid);
        }
        $user = Craft::$app->getUsers()->getUserByUid($uid);

        $keySources = [];
        if ($user && $user->id) {
            $records = WebAuthn::findAll(['userId' => $user->id]);
            $serializer = Craft::$app->getAuth()->webauthnServer()->getSerializer();
            foreach ($records as $record) {
                $keySources[] = $serializer->deserialize(
                    $record->credential,
                    CredentialRecord::class,
                    'json',
                );
            }
        }

        return $keySources;
    }

    /**
     * Saves a newly registered credential source for the current user.
     *
     * @throws InvalidArgumentException if a credential with the same ID is already registered, to any user
     */
    public function savedNamedCredentialSource(CredentialRecord $credentialRecord, ?string $credentialName = null): void
    {
        $publicKeyCredentialId = $credentialRecord->publicKeyCredentialId;

        if ($this->_findByCredentialId($publicKeyCredentialId)) {
            throw new InvalidArgumentException('A passkey with this credential ID is already registered.');
        }

        $record = new WebAuthn();
        $record->userId = Craft::$app->getUser()->getIdentity()?->id;
        $record->credentialName = !empty($credentialName) ? $credentialName : Craft::t('app', 'Secure credential');
        $record->credentialId = Base64UrlSafe::encodeUnpadded($publicKeyCredentialId);

        $this->_saveCredential($record, $credentialRecord);
    }

    /**
     * Updates a stored credential source after it’s been used to sign in, or saves it if it’s new.
     */
    public function saveCredentialSource(CredentialRecord $credentialRecord): void
    {
        $record = $this->_findByCredentialId($credentialRecord->publicKeyCredentialId);

        if (!$record) {
            $this->savedNamedCredentialSource($credentialRecord);
            return;
        }

        $this->_saveCredential($record, $credentialRecord);
    }

    private function _saveCredential(WebAuthn $record, CredentialRecord $credentialRecord): void
    {
        $record->dateLastUsed = Db::prepareDateForDb(DateTimeHelper::currentTimeStamp());
        $record->credential = Craft::$app->getAuth()->webauthnServer()->getSerializer()->serialize($credentialRecord, 'json');
        $record->save();
    }

    /**
     * Find user by public key credential id
     */
    private function _findByCredentialId(string $publicKeyCredentialId): ?WebAuthn
    {
        return WebAuthn::findOne(['credentialId' => Base64UrlSafe::encodeUnpadded($publicKeyCredentialId)]);
    }
}
