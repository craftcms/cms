<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Closure;
use craft\db\Command;

/**
 * A [[Command]] that calls [[$callback]] with each query’s SQL once the query has run.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class AfterQueryCommand extends Command
{
    public static ?Closure $callback = null;

    protected function queryInternal($method, $fetchMode = null)
    {
        $result = parent::queryInternal($method, $fetchMode);
        if (self::$callback) {
            (self::$callback)($this->getSql());
        }
        return $result;
    }
}
