<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\types\elements;

use craft\elements\Category as CategoryElement;
use craft\gql\interfaces\elements\Category as CategoryInterface;
use craft\gql\resolvers\elements\Category as CategoryResolver;
use GraphQL\Type\Definition\ResolveInfo;

/**
 * Class Category
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.0
 */
class Category extends Element
{
    /**
     */
    public function __construct(array $config)
    {
        $config['interfaces'] = [
            CategoryInterface::getType(),
        ];

        parent::__construct($config);
    }

    /**
     */
    protected function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        /** @var CategoryElement $source */
        $fieldName = $resolveInfo->fieldName;

        return match ($fieldName) {
            'group' => $source->getGroup(),
            'groupHandle' => $source->getGroup()->handle,
            default => parent::resolve($source, $arguments, $context, $resolveInfo),
        };
    }

    /**
     */
    protected static function elementResolverClass(): ?string
    {
        return CategoryResolver::class;
    }
}
