<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Elements;

use CraftCms\Cms\Address\Elements\Address as AddressElement;
use CraftCms\Cms\Gql\Interfaces\Elements\Address as AddressInterface;
use GraphQL\Type\Definition\ResolveInfo;
use Override;

/**
 * @since 6.0.0
 */
class Address extends Element
{
    public function __construct(array $config)
    {
        $config['interfaces'] = [
            AddressInterface::getType(),
        ];

        parent::__construct($config);
    }

    #[Override]
    protected function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        if ($resolveInfo->fieldName === 'distance' && $source instanceof AddressElement) {
            return $source->getDistance($arguments['unit'] ?? 'm');
        }

        return parent::resolve($source, $arguments, $context, $resolveInfo);
    }
}
