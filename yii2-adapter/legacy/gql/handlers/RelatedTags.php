<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\handlers;

use craft\elements\Tag;
use craft\gql\base\RelationArgumentHandler;
use craft\gql\resolvers\elements\Tag as TagResolver;
use craft\gql\types\input\criteria\TagRelation;
use GraphQL\Type\Definition\InputObjectType;

/**
 * Class RelatedTags
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.6.0
 * @deprecated in 6.0.0
 */
class RelatedTags extends RelationArgumentHandler
{
    protected string $argumentName = 'relatedToTags';

    protected function handleArgument($argumentValue): mixed
    {
        $argumentValue = parent::handleArgument($argumentValue);
        return $this->getIds(Tag::class, $argumentValue);
    }

    /**
     * @inheritdoc
     */
    protected function elementResolverClass(): ?string
    {
        return TagResolver::class;
    }

    /**
     * @inheritdoc
     */
    protected function criteriaType(): ?InputObjectType
    {
        return TagRelation::getType();
    }
}
