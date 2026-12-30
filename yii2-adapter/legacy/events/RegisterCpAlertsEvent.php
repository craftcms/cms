<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\events;

use craft\base\Event;

/**
 * RegisterCpAlertsEvent class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated 6.0.0 use {@see \CraftCms\Cms\Cp\Events\CpAlertsResolving} instead.
 */
class RegisterCpAlertsEvent extends Event
{
    /**
     * @var array The registered control panel alerts
     */
    public array $alerts = [];
}
