<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Mutations;

use CraftCms\Cms\Gql\Arguments\MutationArguments;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Resolvers\ElementMutationResolver;
use CraftCms\Cms\Gql\Resolvers\Mutations\Address as AddressResolver;
use CraftCms\Cms\Gql\Types\Generators\AddressType;
use CraftCms\Cms\Gql\Types\Input\Addresses;
use CraftCms\Cms\Support\Facades\Addresses as AddressesFacade;
use GraphQL\Type\Definition\Argument;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;

/**
 * Saves and deletes the addresses in users’ address books, for schemas authenticated as a user.
 *
 * @phpstan-import-type UnnamedFieldDefinitionConfig from FieldDefinition
 * @phpstan-import-type ArgumentConfig from Argument
 *
 * @since 6.0.0
 */
class Address extends Mutation
{
    /** @return array<string, UnnamedFieldDefinitionConfig> */
    public static function getMutations(): array
    {
        $mutationList = [];

        if (self::canSchema('save')) {
            $resolver = new AddressResolver;
            // The native `Float` coordinates take the place of custom fields with the same handles, as they do in the
            // Address type
            $customFields = array_values(array_filter(
                AddressesFacade::getFieldLayout()->getCustomFields(),
                fn ($field): bool => ! in_array($field->handle, ['latitude', 'longitude'], true),
            ));
            static::prepareResolver($resolver, $customFields);

            $mutationList['save_Address'] = [
                'name' => 'save_Address',
                'description' => 'Save an address in a user’s address book. New addresses belong to the authenticated user unless `ownerId` is set.',
                'args' => array_merge(
                    MutationArguments::getArguments(),
                    self::attributeArguments(array_map(fn ($field) => $field->handle, $customFields)),
                    $resolver->getResolutionData(ElementMutationResolver::CONTENT_FIELD_KEY),
                ),
                'resolve' => $resolver->saveAddress(...),
                'type' => AddressType::generateType(null),
            ];
        }

        if (self::canSchema('delete')) {
            $mutationList['deleteAddress'] = [
                'name' => 'deleteAddress',
                'description' => 'Delete an address from a user’s address book.',
                'args' => [
                    'id' => Type::nonNull(Type::int()),
                ],
                'resolve' => new AddressResolver()->deleteAddress(...),
                'type' => Type::boolean(),
            ];
        }

        return $mutationList;
    }

    /**
     * Returns whether the active schema can save or delete addresses.
     *
     * Only schemas authenticated as a user can. Which addresses they can change is up to the addresses’ owners.
     *
     * @param  string  $action  `save` or `delete`
     *
     * @internal
     */
    public static function canSchema(string $action): bool
    {
        return GqlHelper::canSchema('addresses.all', $action) && GqlHelper::getSchemaUser() !== null;
    }

    /**
     * Returns the arguments for an address’s own attributes (its custom fields are added separately).
     *
     * They’re the same as the ones for addresses within a user’s `addresses` input, plus the owner.
     *
     * @param  string[]  $customFieldHandles
     * @return array<string, ArgumentConfig>
     */
    private static function attributeArguments(array $customFieldHandles): array
    {
        $arguments = [
            'ownerId' => [
                'name' => 'ownerId',
                'type' => Type::int(),
                'description' => 'The ID of the user the address belongs to. Defaults to the authenticated user, and can’t be changed for existing addresses.',
            ],
        ];

        /** @var InputObjectType $inputType */
        $inputType = Addresses::getType();

        foreach ($inputType->getFields() as $name => $field) {
            if ($name === 'id' || in_array($name, $customFieldHandles, true)) {
                continue;
            }

            $arguments[$name] = $field->config;
        }

        // A country is only required for new addresses, which the resolver checks
        $arguments['countryCode']['type'] = Type::string();

        return $arguments;
    }
}
