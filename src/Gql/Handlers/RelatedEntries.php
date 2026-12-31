<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Handlers;

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Gql\Resolvers\Elements\Entry as EntryResolver;
use CraftCms\Cms\Gql\Types\Input\Criteria\EntryRelation;
use GraphQL\Type\Definition\InputObjectType;
use Override;

/**
 * @since 6.0.0
 */
class RelatedEntries extends RelationArgumentHandler
{
    #[Override]
    protected string $argumentName = 'relatedToEntries';

    #[Override]
    protected function handleArgument(mixed $argumentValue): mixed
    {
        $argumentValue = parent::handleArgument($argumentValue);

        return $this->getIds(Entry::class, $argumentValue);
    }

    #[Override]
    protected function elementResolverClass(): ?string
    {
        return EntryResolver::class;
    }

    #[Override]
    protected function criteriaType(): InputObjectType
    {
        return EntryRelation::getType();
    }
}
