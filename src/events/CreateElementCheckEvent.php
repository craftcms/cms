<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\events;

use craft\elements\User;

/**
 * Create Element Check Event
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class CreateElementCheckEvent extends AuthorizationCheckEvent
{
    /**
     * Constructor
     *
     * @param array $attributes The attributes the new element would be created with.
     */
    public function __construct(User $user, public array $attributes, array $config = [])
    {
        parent::__construct($user, $config);
    }
}
