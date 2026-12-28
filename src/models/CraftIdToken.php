<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\models;

use craft\base\Model;
use DateTime;

/**
 * Class CraftIdToken model.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class CraftIdToken extends Model
{
    public ?int $id = null;

    public ?int $userId = null;

    public ?string $accessToken = null;

    public ?DateTime $expiryDate = null;

    public ?DateTime $dateCreated = null;

    public ?DateTime $dateUpdated = null;

    public ?string $uid = null;

    /**
     * Has token expired.
     */
    public function hasExpired(): bool
    {
        $now = new DateTime();

        return $now->getTimestamp() > $this->expiryDate->getTimestamp();
    }

    /**
     * Remaining seconds before token expiry.
     */
    public function getRemainingSeconds(): int
    {
        $now = new DateTime();

        return $this->expiryDate->getTimestamp() - $now->getTimestamp();
    }
}
