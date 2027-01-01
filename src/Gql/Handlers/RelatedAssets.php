<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Handlers;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Gql\Resolvers\Elements\Asset as AssetResolver;
use CraftCms\Cms\Gql\Types\Input\Criteria\AssetRelation;
use GraphQL\Type\Definition\InputObjectType;
use Override;

/**
 * @since 6.0.0
 */
class RelatedAssets extends RelationArgumentHandler
{
    #[Override]
    protected string $argumentName = 'relatedToAssets';

    #[Override]
    protected function handleArgument(mixed $argumentValue): mixed
    {
        $argumentValue = parent::handleArgument($argumentValue);

        return $this->getIds(Asset::class, $argumentValue);
    }

    #[Override]
    protected function elementResolverClass(): ?string
    {
        return AssetResolver::class;
    }

    #[Override]
    protected function criteriaType(): InputObjectType
    {
        return AssetRelation::getType();
    }
}
