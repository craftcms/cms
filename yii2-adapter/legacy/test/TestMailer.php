<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\test;

use craft\mail\Mailer;
use craft\mail\Message;
use CraftCms\Cms\User\Elements\User;
use Override;

/**
 * Exactly the same as Codeception\Lib\Connector\Yii2\TestMailer except that we override based on Crafts own mailer class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2.0
 */
class TestMailer extends Mailer
{
    /**
     * @var string
     */
    #[Override]
    public $messageClass = Message::class;

    /**
     * @var callable
     */
    public $callback;

    #[Override]
    public User|string|array|null $from = 'test@test.craft';

    protected function sendMessage($message): bool
    {
        call_user_func($this->callback, $message);
        return true;
    }

    protected function saveMessage($message): bool
    {
        call_user_func($this->callback, $message);
        return true;
    }
}
