<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\queue;

use Override;
use yii\helpers\Console;
use yii\queue\cli\Action;

/**
 * Info about queue status.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 * @since 3.0.0
 * @deprecated 6.0.0
 */
class InfoAction extends Action
{
    /**
     * @var Queue
     */
    #[Override]
    public $queue;

    /**
     * Info about queue status.
     */
    public function run(): void
    {
        Console::output($this->format('Jobs', Console::FG_GREEN));

        Console::stdout($this->format('- waiting: ', Console::FG_YELLOW));
        Console::output((string)$this->queue->getTotalWaiting());

        Console::stdout($this->format('- delayed: ', Console::FG_YELLOW));
        Console::output((string)$this->queue->getTotalDelayed());

        Console::stdout($this->format('- reserved: ', Console::FG_YELLOW));
        Console::output((string)$this->queue->getTotalReserved());

        Console::stdout($this->format('- failed: ', Console::FG_YELLOW));
        Console::output((string)$this->queue->getTotalFailed());
    }
}
