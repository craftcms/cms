<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\queue\jobs;

use Craft;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use yii\base\Exception;

/**
 * SendAccountLockedEmail job
 *
 * Sends the `account_locked` system message to a user, if they’re still locked from the same lockout or a later one,
 * and at least two minutes of their cooldown are left.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class SendAccountLockedEmail extends BaseJob
{
    /**
     * @var int The minimum number of seconds that must be left in the user’s cooldown for the email to be sent
     */
    private const MIN_REMAINING_COOLDOWN = 120;

    /**
     * @var int The user’s ID
     */
    public int $userId;

    /**
     * @var string The user’s lockout date when the job was queued, formatted for the database
     */
    public string $lockoutDate;

    /**
     * @var int|null The ID of the site to send the email from and link to
     */
    public ?int $siteId = null;

    /**
     * @inheritdoc
     */
    public function execute($queue): void
    {
        $user = User::find()
            ->id($this->userId)
            ->status(null)
            ->one();

        // Skip it if the user was unlocked since then, including after their cooldown ended.
        // A newer lockout date means more failed logins extended the lockout, which doesn't
        // queue another job, so still send it. (Database dates compare correctly as strings.)
        if (
            !$user?->locked ||
            !$user->lockoutDate ||
            Db::prepareDateForDb($user->lockoutDate) < $this->lockoutDate
        ) {
            return;
        }

        // Skip it if their cooldown is nearly over anyway
        $remainingCooldownTime = $user->getRemainingCooldownTime();
        if ($remainingCooldownTime && DateTimeHelper::intervalToSeconds($remainingCooldownTime) < self::MIN_REMAINING_COOLDOWN) {
            return;
        }

        if (!Craft::$app->getUsers()->sendAccountLockedEmail($user, $this->siteId)) {
            throw new Exception("Unable to send the account locked email to user $user->id.");
        }
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string
    {
        return Translation::prep('app', 'Sending account locked email');
    }
}
