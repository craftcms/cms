<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\handlers;

use craft\elements\User;
use craft\gql\base\RelationArgumentHandler;
use craft\gql\resolvers\elements\User as UserResolver;
use craft\gql\types\input\criteria\UserRelation;
use GraphQL\Type\Definition\InputObjectType;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.6.0
 */
class RelatedUsers extends RelationArgumentHandler
{
    protected string $argumentName = 'relatedToUsers';

    protected function handleArgument($argumentValue): mixed
    {
        $argumentValue = parent::handleArgument($argumentValue);
        return $this->getIds(User::class, $argumentValue);
    }

    protected function elementResolverClass(): ?string
    {
        return UserResolver::class;
    }

    protected function criteriaType(): ?InputObjectType
    {
        return UserRelation::getType();
    }
}
