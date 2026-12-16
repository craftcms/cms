<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\handlers;

use craft\elements\Category;
use craft\gql\base\RelationArgumentHandler;
use craft\gql\resolvers\elements\Category as CategoryResolver;

/**
 * Class RelatedCategories
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.6.0
 * @deprecated in 6.0.0
 */
class RelatedCategories extends RelationArgumentHandler
{
    protected string $argumentName = 'relatedToCategories';

    /**
     * @inheritdoc
     */
    protected function handleArgument($argumentValue): mixed
    {
        $argumentValue = parent::handleArgument($argumentValue);
        return $this->getIds(Category::class, $argumentValue);
    }

    /**
     * @inheritdoc
     */
    protected function elementResolverClass(): ?string
    {
        return CategoryResolver::class;
    }
}
