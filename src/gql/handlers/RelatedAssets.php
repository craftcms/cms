<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\handlers;

use craft\elements\Asset;
use craft\gql\base\RelationArgumentHandler;
use craft\gql\resolvers\elements\Asset as AssetResolver;
use craft\gql\types\input\criteria\AssetRelation;
use GraphQL\Type\Definition\InputObjectType;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.6.0
 */
class RelatedAssets extends RelationArgumentHandler
{
    protected string $argumentName = 'relatedToAssets';

    protected function handleArgument($argumentValue): mixed
    {
        $argumentValue = parent::handleArgument($argumentValue);
        return $this->getIds(Asset::class, $argumentValue);
    }

    protected function elementResolverClass(): ?string
    {
        return AssetResolver::class;
    }

    protected function criteriaType(): ?InputObjectType
    {
        return AssetRelation::getType();
    }
}
