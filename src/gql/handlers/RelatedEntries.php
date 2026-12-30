<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\handlers;

use craft\elements\Entry;
use craft\gql\base\RelationArgumentHandler;
use craft\gql\resolvers\elements\Entry as EntryResolver;
use craft\gql\types\input\criteria\EntryRelation;
use GraphQL\Type\Definition\InputObjectType;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.6.0
 */
class RelatedEntries extends RelationArgumentHandler
{
    protected string $argumentName = 'relatedToEntries';

    protected function handleArgument($argumentValue): mixed
    {
        $argumentValue = parent::handleArgument($argumentValue);
        return $this->getIds(Entry::class, $argumentValue);
    }

    protected function elementResolverClass(): ?string
    {
        return EntryResolver::class;
    }

    protected function criteriaType(): ?InputObjectType
    {
        return EntryRelation::getType();
    }
}
