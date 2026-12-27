<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Handlers;

use CraftCms\Cms\Gql\Resolvers\Elements\User as UserResolver;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Gql\Types\Input\Criteria\UserRelation;
use GraphQL\Type\Definition\InputObjectType;
use Override;

/**
 * @since 6.0.0
 */
class RelatedUsers extends RelationArgumentHandler
{
    #[Override]
    protected string $argumentName = 'relatedToUsers';

    #[Override]
    protected function handleArgument(mixed $argumentValue): mixed
    {
        $argumentValue = parent::handleArgument($argumentValue);

        return $this->getIds(User::class, $argumentValue);
    }

    #[Override]
    protected function elementResolverClass(): ?string
    {
        return UserResolver::class;
    }

    #[Override]
    protected function criteriaType(): InputObjectType
    {
        return UserRelation::getType();
    }
}
