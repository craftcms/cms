<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Sanitize;

use CraftCms\Cms\Database\Sanitize\Contracts\SanitizerInterface;
use CraftCms\Cms\Database\Table;
use Override;

/**
 * Replaces names and street addresses.
 *
 * The country, administrative area, locality, and postal code stay, because tax and shipping rules
 * depend on them.
 *
 * @since 6.0.0
 */
class AddressesSanitizer implements SanitizerInterface
{
    #[Override]
    public static function displayName(): string
    {
        return 'Addresses';
    }

    #[Override]
    public function operations(SanitizeContext $context): array
    {
        if (! $context->hasTable(Table::ADDRESSES)) {
            return [];
        }

        return [
            'Replace names, organizations, and first address lines',
            'Clear first and last names, other address lines, tax IDs, and coordinates',
        ];
    }

    #[Override]
    public function sanitize(SanitizeContext $context): void
    {
        $context->replaceValues(Table::ADDRESSES, [
            'fullName' => $context->withId('Address '),
            'organization' => $context->withId('Organization '),
            'addressLine1' => $context->withId('', ' Example Street'),
        ]);

        $context->clearColumns(
            Table::ADDRESSES,
            'firstName',
            'lastName',
            'addressLine2',
            'addressLine3',
            'organizationTaxId',
            'latitude',
            'longitude',
        );
    }
}
