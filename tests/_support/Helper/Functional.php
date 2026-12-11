<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace Helper;

use Codeception\Module;

/**
 * Class Functional
 *
 * Here you can define custom actions.
 * All public methods declared in helper class will be available in $I
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class Functional extends Module
{
    /**
     * Returns a header from the last response.
     */
    public function grabResponseHeader(string $name): ?string
    {
        /** @var \Codeception\Module\Yii2 $craft */
        $craft = $this->getModule('\craft\test\Craft');
        return $craft->client->getInternalResponse()->getHeader($name);
    }
}
