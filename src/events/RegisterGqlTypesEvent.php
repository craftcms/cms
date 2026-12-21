<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\events;

use craft\base\Event;
use craft\gql\base\SingularTypeInterface;

/**
 * RegisterGqlTypesEvent class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.0
 */
class RegisterGqlTypesEvent extends Event
{
    /**
     * @var class-string<SingularTypeInterface>[] List of GraphQL Type definition classes
     */
    public array $types = [];
}
