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
 * @deprecated 6.0.0 Use {@see \CraftCms\Cms\Gql\Events\GqlTypesResolving} instead.
 */
class RegisterGqlTypesEvent extends Event
{
    /**
     * @var string[] List of GraphQL Type definition classes
     * @phpstan-var class-string<SingularTypeInterface>[]
     */
    public array $types = [];
}
