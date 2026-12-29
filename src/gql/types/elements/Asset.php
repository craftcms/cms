<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\types\elements;

use craft\elements\Asset as AssetElement;
use craft\gql\interfaces\elements\Asset as AssetInterface;
use craft\gql\resolvers\elements\Asset as AssetResolver;
use craft\helpers\Gql;
use GraphQL\Executor\Values;
use GraphQL\Type\Definition\ResolveInfo;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.0
 */
class Asset extends Element
{
    public function __construct(array $config)
    {
        $config['interfaces'] = [
            AssetInterface::getType(),
        ];

        parent::__construct($config);
    }

    protected function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        /** @var AssetElement $source */
        $fieldName = $resolveInfo->fieldName;

        // Apply generation timing before resolving the URL so we don't queue a temporary transform first.
        if ($fieldName === 'url' && isset($resolveInfo->fieldNodes[0]) && ($directive = $resolveInfo->schema->getDirective('transform'))) {
            $options = Values::getDirectiveValues($directive, $resolveInfo->fieldNodes[0], $resolveInfo->variableValues);
            if (isset($options['immediately']) && Gql::prepareTransformArguments($options) === []) {
                $arguments['immediately'] = $options['immediately'];
            }
        }

        if ($arguments !== [] && in_array($fieldName, ['url', 'width', 'height'], true)) {
            $transform = Gql::prepareTransformArguments($arguments);
            if ($transform === []) {
                $transform = null;
            }

            switch ($fieldName) {
                case 'url':
                    $immediately = $arguments['immediately'] ?? null;
                    return $source->getUrl($transform, $immediately);
                case 'width':
                    return $source->getWidth($transform);
                case 'height':
                    return $source->getHeight($transform);
            }
        }

        if ($fieldName === 'volume') {
            return $source->getVolume();
        }

        if ($fieldName === 'srcset') {
            return $source->getSrcset($arguments['sizes']);
        }

        return parent::resolve($source, $arguments, $context, $resolveInfo);
    }

    protected static function elementResolverClass(): ?string
    {
        return AssetResolver::class;
    }
}
