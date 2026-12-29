<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Input;

use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Addresses as AddressesFacade;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;

/**
 * @since 6.0.0
 */
class Addresses extends InputObjectType
{
    public static function getType(): mixed
    {
        $typeName = 'AddressesInput';

        return GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'fields' => function (): array {
                $fields = [
                    'id' => [
                        'name' => 'id',
                        'type' => Type::id(),
                    ],
                    'title' => [
                        'name' => 'title',
                        'type' => Type::string(),
                        'description' => 'The address label.',
                    ],
                    'fullName' => [
                        'name' => 'fullName',
                        'type' => Type::string(),
                        'description' => 'The full name on the address.',
                    ],
                    'firstName' => [
                        'name' => 'firstName',
                        'type' => Type::string(),
                        'description' => 'The first name on the address.',
                    ],
                    'lastName' => [
                        'name' => 'lastName',
                        'type' => Type::string(),
                        'description' => 'The last name on the address.',
                    ],
                    'countryCode' => [
                        'name' => 'countryCode',
                        'type' => Type::nonNull(Type::string()),
                        'description' => 'Two-letter country code',
                    ],
                    'administrativeArea' => [
                        'name' => 'administrativeArea',
                        'type' => Type::string(),
                        'description' => 'Administrative area.',
                    ],
                    'locality' => [
                        'name' => 'locality',
                        'type' => Type::string(),
                        'description' => 'Locality',
                    ],
                    'dependentLocality' => [
                        'name' => 'dependentLocality',
                        'type' => Type::string(),
                        'description' => 'Dependent locality',
                    ],
                    'postalCode' => [
                        'name' => 'postalCode',
                        'type' => Type::string(),
                        'description' => 'Postal code',
                    ],
                    'sortingCode' => [
                        'name' => 'sortingCode',
                        'type' => Type::string(),
                        'description' => 'Sorting code',
                    ],
                    'addressLine1' => [
                        'name' => 'addressLine1',
                        'type' => Type::string(),
                        'description' => 'First line of the address',
                    ],
                    'addressLine2' => [
                        'name' => 'addressLine2',
                        'type' => Type::string(),
                        'description' => 'Second line of the address',
                    ],
                    'addressLine3' => [
                        'name' => 'addressLine3',
                        'type' => Type::string(),
                        'description' => 'Third line of the address',
                    ],
                    'organization' => [
                        'name' => 'organization',
                        'type' => Type::string(),
                        'description' => 'Organization name',
                    ],
                    'organizationTaxId' => [
                        'name' => 'organizationTaxId',
                        'type' => Type::string(),
                        'description' => 'Organization tax ID',
                    ],
                    'latitude' => [
                        'name' => 'latitude',
                        'type' => Type::float(),
                        'description' => 'Latitude',
                    ],
                    'longitude' => [
                        'name' => 'longitude',
                        'type' => Type::float(),
                        'description' => 'Longitude',
                    ],
                ];

                // Get the field input types, keeping the native `Float` coordinates over custom fields with the same handles
                foreach (GqlHelper::filterMutableFields(AddressesFacade::getFieldLayout()->getCustomFields()) as $field) {
                    /** @var Field $field */
                    if (! in_array($field->handle, ['latitude', 'longitude'], true)) {
                        $fields[$field->handle] = $field->getContentGqlMutationArgumentType();
                    }
                }

                return $fields;
            },
            'normalizeValue' => [self::class, 'normalizeValue'],
        ]));
    }

    public static function normalizeValue(mixed $value): mixed
    {
        $preparedAddresses = [];
        $addressCounter = 1;

        if (empty($value)) {
            return $value;
        }

        $nativeFields = [
            'title',
            'fullName',
            'firstName',
            'lastName',
            'countryCode',
            'administrativeArea',
            'locality',
            'dependentLocality',
            'postalCode',
            'sortingCode',
            'addressLine1',
            'addressLine2',
            'addressLine3',
            'organization',
            'organizationTaxId',
            'latitude',
            'longitude',
        ];

        foreach ($value as $addressData) {
            if (empty($addressData)) {
                continue;
            }

            $addressId = Arr::pull($addressData, 'id', sprintf('new:%s', $addressCounter++));
            $normalized = [];

            // Only given attributes are set, so a partial update keeps the others.
            foreach ($nativeFields as $field) {
                if (array_key_exists($field, $addressData)) {
                    $normalized[$field] = Arr::pull($addressData, $field);
                }
            }

            // Whatever's left must be custom fields
            $normalized['fields'] = $addressData;

            $preparedAddresses[$addressId] = $normalized;
        }

        return $preparedAddresses;
    }
}
