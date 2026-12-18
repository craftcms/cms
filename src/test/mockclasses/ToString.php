<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\test\mockclasses;

use Stringable;

/**
 * Class ToString.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class ToString implements Stringable
{
    private readonly string $_string;

    /**
     * ToString constructor.
     */
    public function __construct(string $string)
    {
        $this->_string = $string;
    }

    public function __toString(): string
    {
        return $this->_string;
    }
}
