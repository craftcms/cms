<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\types\input;

use craft\gql\GqlEntityRegistry;
use craft\gql\types\Number;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class NumberData extends InputObjectType
{
    public static function getType(): mixed
    {
        $typeName = 'NumberDataInput';

        return GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'fields' => [
                'value' => Number::getType(),
                'unit' => [
                    'name' => 'unit',
                    'type' => Type::string(),
                    'description' => 'The unit’s CLDR name, such as `kilometer`. Defaults to the field’s first unit.',
                ],
            ],
        ]));
    }
}
