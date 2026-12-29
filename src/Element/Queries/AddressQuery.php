<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries;

use CraftCms\Cms\Address\Addresses;
use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Address\Enums\DistanceUnit;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\Concerns\QueriesNestedElements;
use CraftCms\Cms\Element\Queries\Contracts\NestedElementQueryInterface;
use CraftCms\Cms\Element\Queries\Exceptions\QueryAbortedException;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Support\Arr;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Override;
use stdClass;
use Tpetry\QueryExpressions\Language\Alias;

/**
 * @extends ElementQuery<Address>
 *
 * @implements NestedElementQueryInterface<Address>
 *
 * @since 6.0.0
 */
class AddressQuery extends ElementQuery implements NestedElementQueryInterface
{
    use QueriesNestedElements;

    #[Override]
    protected string $table = Table::ADDRESSES;

    /** @var array<string, int> */
    #[Override]
    protected array $defaultOrderBy = [
        'addresses.dateCreated' => SORT_DESC,
        'addresses.id' => SORT_DESC,
    ];

    /**
     * @var mixed The address countryCode(s) that the resulting address must be in.
     *            ---
     *            ```php
     *            // fetch addresses that are located in AU
     *            $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *            ->countryCode('AU')
     *            ->all();
     *            ```
     *            ```twig
     *            {# fetch addresses that are located in AU #}
     *            {% set addresses = addresses()()
     *            .countryCode('AU')
     *            .all() %}
     *            ```
     *
     * @used-by countryCode()
     */
    public mixed $countryCode = null;

    /**
     * @var mixed Narrows the query results based on the administrative areas the addresses belongs to.
     *            ---
     *            ```php
     *            // fetch addresses that are located in Western Australia
     *            $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *            ->administrativeArea('WA')
     *            ->all();
     *            ```
     *            ```twig
     *            {# fetch addresses that are located in Western Australia #}
     *            {% set addresses = addresses()()
     *            .administrativeArea('WA')
     *            .all() %}
     *            ```
     *
     * @used-by administrativeArea()
     */
    public mixed $administrativeArea = null;

    /**
     * @var string[]|string|null Narrows the query results based on the locality the addresses belong to.
     *                           ---
     *                           ```php
     *                           // fetch addresses by locality
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->locality('Perth')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by locality #}
     *                           {% set addresses = addresses()()
     *                           .locality('Perth')
     *                           .all() %}
     *                           ```
     *
     * @used-by locality()
     */
    public array|string|null $locality = null;

    /**
     * @var string[]|string|null Narrows the query results based on the dependent locality the addresses belong to.
     *                           ---
     *                           ```php
     *                           // fetch addresses by dependent locality
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->dependentLocality('Darlington')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by dependent locality #}
     *                           {% set addresses = addresses()()
     *                           .dependentLocality('Darlington')
     *                           .all() %}
     *                           ```
     *
     * @used-by dependentLocality()
     */
    public array|string|null $dependentLocality = null;

    /**
     * @var string[]|string|null Narrows the query results based on the postal code the addresses belong to.
     *                           ---
     *                           ```php
     *                           // fetch addresses by postal code
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->postalCode('10001')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by postal code #}
     *                           {% set addresses = addresses()()
     *                           .postalCode('10001')
     *                           .all() %}
     *                           ```
     *
     * @used-by postalCode()
     */
    public array|string|null $postalCode = null;

    /**
     * @var string[]|string|null Narrows the query results based on the sorting code the addresses have.
     *                           ---
     *                           ```php
     *                           // fetch addresses by sorting code
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->sortingCode('ABCD')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by sorting code #}
     *                           {% set addresses = addresses()()
     *                           .sortingCode('ABCD')
     *                           .all() %}
     *                           ```
     *
     * @used-by sortingCode()
     */
    public array|string|null $sortingCode = null;

    /**
     * @var string[]|string|null Narrows the query results based on the organization the addresses have.
     *                           ---
     *                           ```php
     *                           // fetch addresses by organization
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->organization('Pixel & Tonic')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by organization #}
     *                           {% set addresses = addresses()()
     *                           .organization('Pixel & Tonic')
     *                           .all() %}
     *                           ```
     *
     * @used-by organization()
     */
    public array|string|null $organization = null;

    /**
     * @var string[]|string|null Narrows the query results based on the tax ID the addresses have.
     *                           ---
     *                           ```php
     *                           // fetch addresses by organization tax ID
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->organizationTaxId('123-456-789')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by organization tax ID #}
     *                           {% set addresses = addresses()()
     *                           .organizationTaxId('123-456-789')
     *                           .all() %}
     *                           ```
     *
     * @used-by organizationTaxId()
     */
    public array|string|null $organizationTaxId = null;

    /**
     * @var string[]|string|null Narrows the query results based on the first address line the addresses have.
     *                           ---
     *                           ```php
     *                           // fetch addresses by address line 1
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->addressLine1('23 Craft st')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by address line 1 #}
     *                           {% set addresses = addresses()()
     *                           .addressLine1('23 Craft st')
     *                           .all() %}
     *                           ```
     *
     * @used-by addressLine1()
     */
    public array|string|null $addressLine1 = null;

    /**
     * @var string[]|string|null Narrows the query results based on the second address line the addresses have.
     *                           ---
     *                           ```php
     *                           // fetch addresses by address line 2
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->addressLine2('Apt 5B')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by address line 2 #}
     *                           {% set addresses = addresses()()
     *                           .addressLine2('Apt 5B')
     *                           .all() %}
     *                           ```
     *
     * @used-by addressLine2()
     */
    public array|string|null $addressLine2 = null;

    /**
     * @var string[]|string|null Narrows the query results based on the third address line the addresses have.
     *                           ---
     *                           ```php
     *                           // fetch addresses by address line 3
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->addressLine3('Suite 212')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by address line 3 #}
     *                           {% set addresses = addresses()()
     *                           .addressLine3('Suite 212')
     *                           .all() %}
     *                           ```
     *
     * @used-by addressLine3()
     */
    public array|string|null $addressLine3 = null;

    /**
     * @var string[]|string|null Narrows the query results based on the full name the addresses have.
     *                           ---
     *                           ```php
     *                           // fetch addresses by full name
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->fullName('John Doe')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by full name #}
     *                           {% set addresses = addresses()()
     *                           .fullName('John Doe')
     *                           .all() %}
     *                           ```
     *
     * @used-by fullName()
     */
    public array|string|null $fullName = null;

    /**
     * @var string[]|string|null Narrows the query results based on the first name the addresses have.
     *                           ---
     *                           ```php
     *                           // fetch addresses by first name
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->firstName('Doe')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by first name #}
     *                           {% set addresses = addresses()()
     *                           .firstName('Doe')
     *                           .all() %}
     *                           ```
     *
     * @used-by firstName()
     */
    public array|string|null $firstName = null;

    /**
     * @var string[]|string|null Narrows the query results based on the last name the addresses have.
     *                           ---
     *                           ```php
     *                           // fetch addresses by last name
     *                           $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                           ->lastName('Doe')
     *                           ->all();
     *                           ```
     *                           ```twig
     *                           {# fetch addresses by last name #}
     *                           {% set addresses = addresses()()
     *                           .lastName('Doe')
     *                           .all() %}
     *                           ```
     *
     * @used-by lastName()
     */
    public array|string|null $lastName = null;

    /**
     * @var array<string, mixed>|null The point to measure each address’s distance from, the minimum and maximum
     *                                distances to narrow the results by, and the unit those distances are in.
     *                                ---
     *                                ```php
     *                                // fetch addresses within 25 km of a point, nearest first
     *                                $addresses = \CraftCms\Cms\Address\Elements\Address::find()
     *                                ->distanceTo(['latitude' => 44.0473, 'longitude' => -121.3338, 'max' => 25, 'unit' => 'km'])
     *                                ->orderBy('distance')
     *                                ->all();
     *                                ```
     *                                ```twig
     *                                {# fetch addresses within 25 km of a point, nearest first #}
     *                                {% set addresses = addresses()
     *                                .distanceTo({latitude: 44.0473, longitude: -121.3338, max: 25, unit: 'km'})
     *                                .orderBy('distance')
     *                                .all() %}
     *                                ```
     *
     * @used-by distanceTo()
     */
    public ?array $distanceTo = null;

    /** Earth’s mean radius in meters, used to calculate distances */
    private const float EARTH_RADIUS = 6371008.8;

    public static function getFieldIdColumn(): string
    {
        return 'addresses.fieldId';
    }

    public static function getPrimaryOwnerIdColumn(): string
    {
        return 'addresses.primaryOwnerId';
    }

    public function shouldApplyNestedElementParams(): bool
    {
        // `fieldId(false)` asks for addresses outside any field, i.e. user addresses
        return isset($this->fieldId) && $this->fieldId !== false;
    }

    public static function mustHaveField(): bool
    {
        return false;
    }

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        parent::__construct(Address::class, $config);

        $this->query->addSelect([
            'addresses.fieldId as fieldId',
            'addresses.primaryOwnerId as primaryOwnerId',
            'addresses.countryCode as countryCode',
            'addresses.administrativeArea as administrativeArea',
            'addresses.locality as locality',
            'addresses.dependentLocality as dependentLocality',
            'addresses.postalCode as postalCode',
            'addresses.sortingCode as sortingCode',
            'addresses.addressLine1 as addressLine1',
            'addresses.addressLine2 as addressLine2',
            'addresses.addressLine3 as addressLine3',
            'addresses.organization as organization',
            'addresses.organizationTaxId as organizationTaxId',
            'addresses.fullName as fullName',
            'addresses.firstName as firstName',
            'addresses.lastName as lastName',
            'addresses.latitude as latitude',
            'addresses.longitude as longitude',
        ]);

        $this->beforeQuery(static function (self $addressQuery): void {
            self::normalizeNestedElementParams($addressQuery);

            $outsideFields = ! isset($addressQuery->fieldId) || $addressQuery->fieldId === false;

            if ($outsideFields && (isset($addressQuery->primaryOwnerId) || isset($addressQuery->ownerId))) {
                // User addresses don't get rows in the elements_owners table
                if (! $addressQuery->primaryOwnerId && ! $addressQuery->ownerId) {
                    throw new QueryAbortedException;
                }

                $addressQuery->whereIn('addresses.primaryOwnerId', Arr::wrap($addressQuery->primaryOwnerId ?? $addressQuery->ownerId));
            }

            if ($addressQuery->fieldId === false) {
                $addressQuery->whereNull('addresses.fieldId');
            }

            static::applyCountryCode($addressQuery, $addressQuery->countryCode);
            static::applyAdministrativeArea($addressQuery, $addressQuery->administrativeArea);
            static::applyLocality($addressQuery, $addressQuery->locality);
            static::applyDependentLocality($addressQuery, $addressQuery->dependentLocality);
            static::applyPostalCode($addressQuery, $addressQuery->postalCode);
            static::applySortingCode($addressQuery, $addressQuery->sortingCode);
            static::applyOrganization($addressQuery, $addressQuery->organization);
            static::applyOrganizationTaxId($addressQuery, $addressQuery->organizationTaxId);
            static::applyAddressLine1($addressQuery, $addressQuery->addressLine1);
            static::applyAddressLine2($addressQuery, $addressQuery->addressLine2);
            static::applyAddressLine3($addressQuery, $addressQuery->addressLine3);
            static::applyLastName($addressQuery, $addressQuery->lastName);
            static::applyFirstName($addressQuery, $addressQuery->firstName);
            static::applyFullName($addressQuery, $addressQuery->fullName);

            if ($addressQuery->distanceTo !== null) {
                $addressQuery->applyDistanceTo($addressQuery->distanceTo);
            }
        });
    }

    public static function applyCountryCode(Builder $query, mixed $value): void
    {
        $query->whereParam('addresses.countryCode', $value);
    }

    public static function applyAdministrativeArea(Builder $query, mixed $value): void
    {
        $query->whereParam('addresses.administrativeArea', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyLocality(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.locality', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyDependentLocality(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.dependentLocality', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyPostalCode(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.postalCode', $value);
    }

    /** @param string[]|string|null $value */
    public static function applySortingCode(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.sortingCode', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyOrganization(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.organization', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyOrganizationTaxId(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.organizationTaxId', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyAddressLine1(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.addressLine1', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyAddressLine2(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.addressLine2', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyAddressLine3(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.addressLine3', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyLastName(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.lastName', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyFirstName(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.firstName', $value);
    }

    /** @param string[]|string|null $value */
    public static function applyFullName(Builder $query, array|string|null $value): void
    {
        $query->whereParam('addresses.fullName', $value);
    }

    /**
     * Narrows the query results based on the country the addresses belong to.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'AU'` | with a countryCode of `AU`.
     * | `'not US'` | not in a countryCode of `US`.
     * | `['AU', 'US']` | in a countryCode of `AU` or `US`.
     * | `['not', 'AU', 'US']` | not in a countryCode of `AU` or `US`.
     *
     * ---
     *
     * ```twig
     * {# Fetch Australian addresses #}
     * {% set {elements-var} = {twig-method}
     *   .countryCode('AU')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch Australian addresses
     * ${elements-var} = {php-method}
     *     ->countryCode('AU')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $countryCode
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ country codes.')]
    public function countryCode(array|string|null $value): self
    {
        $this->countryCode = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the administrative areas the addresses belongs to.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'WA'` | with a administrative area of `WA`.
     * | `'not WA'` | not in a administrative area of `WA`.
     * | `['WA', 'SA']` | in a administrative area of `WA` or `SA`.
     * | `['not', 'WA', 'SA']` | not in a administrative area of `WA` or `SA`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses in Western Australia #}
     * {% set {elements-var} = {twig-method}
     *   .administrativeArea('WA')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses in Western Australia
     * ${elements-var} = {php-method}
     *     ->administrativeArea('WA')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $administrativeArea
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ administrative areas.')]
    public function administrativeArea(array|string|null $value): self
    {
        $this->administrativeArea = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the locality the addresses belong to.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'Perth'` | with a locality of `Perth`.
     * | `'*Perth*'` | with a locality containing `Perth`.
     * | `'Ner*'` | with a locality beginning with `Per`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses in Perth #}
     * {% set {elements-var} = {twig-method}
     *   .locality('Perth')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses in Perth
     * ${elements-var} = {php-method}
     *     ->locality('Perth')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $locality
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ localities.')]
    public function locality(array|string|null $value): self
    {
        $this->locality = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the dependent locality the addresses belong to.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'Darlington'` | with a dependentLocality of `Darlington`.
     * | `'*Darling*'` | with a dependentLocality containing `Darling`.
     * | `'Dar*'` | with a dependentLocality beginning with `Dar`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses in Darlington #}
     * {% set {elements-var} = {twig-method}
     *   .dependentLocality('Darlington')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses in Darlington
     * ${elements-var} = {php-method}
     *     ->dependentLocality('Darlington')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $dependentLocality
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ dependent localities.')]
    public function dependentLocality(array|string|null $value): self
    {
        $this->dependentLocality = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the postal code the addresses belong to.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'10001'` | with a postalCode of `10001`.
     * | `'*001*'` | with a postalCode containing `001`.
     * | `'100*'` | with a postalCode beginning with `100`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses with postal code 10001 #}
     * {% set {elements-var} = {twig-method}
     *   .postalCode('10001')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses with postal code 10001
     * ${elements-var} = {php-method}
     *     ->postalCode('10001')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $postalCode
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ postal codes.')]
    public function postalCode(array|string|null $value): self
    {
        $this->postalCode = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the sorting code the addresses have.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'ABCD'` | with a sortingCode of `ABCD`.
     * | `'*BC*'` | with a sortingCode containing `BC`.
     * | `'AB*'` | with a sortingCode beginning with `AB`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses with sorting code ABCD #}
     * {% set {elements-var} = {twig-method}
     *   .sortingCode('ABCD')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses with sorting code ABCD
     * ${elements-var} = {php-method}
     *     ->sortingCode('ABCD')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $sortingCode
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ sorting codes.')]
    public function sortingCode(array|string|null $value): self
    {
        $this->sortingCode = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the organization the addresses have.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'Pixel & Tonic'` | with an organization of `Pixel & Tonic`.
     * | `'*Pixel*'` | with an organization containing `Pixel`.
     * | `'Pixel*'` | with an organization beginning with `Pixel`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses for Pixel & Tonic #}
     * {% set {elements-var} = {twig-method}
     *   .organization('Pixel & Tonic')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses for Pixel & Tonic
     * ${elements-var} = {php-method}
     *     ->organization('Pixel & Tonic')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $organization
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ organizations.')]
    public function organization(array|string|null $value): self
    {
        $this->organization = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the tax ID the addresses have.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'123-456-789'` | with an organizationTaxId of `123-456-789`.
     * | `'*456*'` | with an organizationTaxId containing `456`.
     * | `'123*'` | with an organizationTaxId beginning with `123`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses with tax ID 123-456-789 #}
     * {% set {elements-var} = {twig-method}
     *   .organizationTaxId('123-456-789')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses with tax ID 123-456-789
     * ${elements-var} = {php-method}
     *     ->organizationTaxId('123-456-789')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $organizationTaxId
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ organization tax IDs.')]
    public function organizationTaxId(array|string|null $value): self
    {
        $this->organizationTaxId = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the first address line the addresses have.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'23 Craft st'` | with a addressLine1 of `23 Craft st`.
     * | `'*23*'` | with a addressLine1 containing `23`.
     * | `'23*'` | with a addressLine1 beginning with `23`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses at 23 Craft st #}
     * {% set {elements-var} = {twig-method}
     *   .addressLine1('23 Craft st')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses at 23 Craft st
     * ${elements-var} = {php-method}
     *     ->addressLine1('23 Craft st')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $addressLine1
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ first address lines.')]
    public function addressLine1(array|string|null $value): self
    {
        $this->addressLine1 = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the second address line the addresses have.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'Apt 5B'` | with an addressLine2 of `Apt 5B`.
     * | `'*5B*'` | with an addressLine2 containing `5B`.
     * | `'5B*'` | with an addressLine2 beginning with `5B`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses at Apt 5B #}
     * {% set {elements-var} = {twig-method}
     *   .addressLine2('Apt 5B')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses at Apt 5B
     * ${elements-var} = {php-method}
     *     ->addressLine2('Apt 5B')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $addressLine2
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ second address lines.')]
    public function addressLine2(array|string|null $value): self
    {
        $this->addressLine2 = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the third address line the addresses have.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'Suite 212'` | with an addressLine3 of `Suite 212`.
     * | `'*Suite*'` | with an addressLine3 containing `Suite`.
     * | `'Suite*'` | with an addressLine3 beginning with `Suite`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses at Suite 212 #}
     * {% set {elements-var} = {twig-method}
     *   .addressLine3('Suite 212')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses at Suite 212
     * ${elements-var} = {php-method}
     *     ->addressLine3('Suite 212')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $addressLine3
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ third address lines.')]
    public function addressLine3(array|string|null $value): self
    {
        $this->addressLine3 = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the full name the addresses have.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'John Doe'` | with a fullName of `John Doe`.
     * | `'*Doe*'` | with a fullName containing `Doe`.
     * | `'John*'` | with a fullName beginning with `John`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses for John Doe #}
     * {% set {elements-var} = {twig-method}
     *   .fullName('John Doe')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses for John Doe
     * ${elements-var} = {php-method}
     *     ->fullName('John Doe')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $fullName
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ full names.')]
    public function fullName(array|string|null $value): self
    {
        $this->fullName = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the first name the addresses have.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'John'` | with a firstName of `John`.
     * | `'*Joh*'` | with a firstName containing `Joh`.
     * | `'Joh*'` | with a firstName beginning with `Joh`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses with first name John #}
     * {% set {elements-var} = {twig-method}
     *   .firstName('John')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses with first name John
     * ${elements-var} = {php-method}
     *     ->firstName('John')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $firstName
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ first names.')]
    public function firstName(array|string|null $value): self
    {
        $this->firstName = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the last name the addresses have.
     *
     * Possible values include:
     *
     * | Value | Fetches addresses…
     * | - | -
     * | `'Doe'` | with a lastName of `Doe`.
     * | `'*Do*'` | with a lastName containing `Do`.
     * | `'Do*'` | with a lastName beginning with `Do`.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses with last name Doe #}
     * {% set {elements-var} = {twig-method}
     *   .lastName('Doe')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses with last name Doe
     * ${elements-var} = {php-method}
     *     ->lastName('Doe')
     *     ->all();
     * ```
     *
     * @param  string[]|string|null  $value
     *
     * @phpstan-return static
     *
     * @uses $lastName
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the addresses’ last names.')]
    public function lastName(array|string|null $value): self
    {
        $this->lastName = $value;

        return $this;
    }

    /**
     * Sets each address’s `distance` to its distance in meters from a point, and optionally narrows the query results
     * by minimum and maximum distance.
     *
     * Addresses without coordinates are excluded. Distances are measured along a sphere with Earth’s mean radius,
     * which can differ from the distance on Earth’s actual shape by up to 0.6%.
     *
     * The value should be an array with these keys:
     *
     * | Key | Value
     * | - | -
     * | `latitude` | The point’s latitude, from `-90` to `90`. (Required.)
     * | `longitude` | The point’s longitude, from `-180` to `180`. (Required.)
     * | `min` | The minimum distance.
     * | `max` | The maximum distance.
     * | `unit` | The unit `min` and `max` are in: `m` (the default), `km`, `mi`, `ft`, `yd`, or `nmi`.
     *
     * Each address’s `distance` is in meters. Call `getDistance()` with a unit to get it in another unit.
     *
     * Order the results by distance with `orderBy('distance')`. Set `max` on large sites, so only addresses near the
     * point are checked.
     *
     * ---
     *
     * ```twig
     * {# Fetch addresses within 25 km of a point, nearest first #}
     * {% set {elements-var} = {twig-method}
     *   .distanceTo({latitude: 44.0473, longitude: -121.3338, max: 25, unit: 'km'})
     *   .orderBy('distance')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch addresses within 25 km of a point, nearest first
     * ${elements-var} = {php-method}
     *     ->distanceTo(['latitude' => 44.0473, 'longitude' => -121.3338, 'max' => 25, 'unit' => 'km'])
     *     ->orderBy('distance')
     *     ->all();
     * ```
     *
     * @param  array<string, mixed>|null  $value
     *
     * @phpstan-return static
     *
     * @uses $distanceTo
     */
    #[ElementQueryParam(ElementQueryParamType::Distance, 'Sets each address’s `distance` to its distance in meters from a point, and narrows the results by `min` and `max` distances, in meters unless `unit` is `km`, `mi`, `ft`, `yd`, or `nmi`.')]
    public function distanceTo(?array $value): self
    {
        $this->distanceTo = $value;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $value
     *
     * @throws InvalidArgumentException
     */
    private function applyDistanceTo(array $value): void
    {
        $invalidKeys = array_diff(array_keys($value), ['latitude', 'longitude', 'min', 'max', 'unit']);

        if ($invalidKeys !== []) {
            throw new InvalidArgumentException(sprintf('Invalid distanceTo key: %s', implode(', ', $invalidKeys)));
        }

        $latitude = $value['latitude'] ?? null;
        $longitude = $value['longitude'] ?? null;

        if (
            ! is_numeric($latitude) || ! is_numeric($longitude) ||
            ! (abs((float) $latitude) <= 90) || ! (abs((float) $longitude) <= 180)
        ) {
            throw new InvalidArgumentException('distanceTo needs a latitude from -90 to 90 and a longitude from -180 to 180.');
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;
        $unit = $value['unit'] ?? null;

        if ($unit !== null && $unit !== '' && ! $unit instanceof DistanceUnit && ! is_string($unit)) {
            throw new InvalidArgumentException('distanceTo’s unit must be a distance unit, such as km or mi.');
        }

        $unit = $unit === null || $unit === '' ? DistanceUnit::Meters : DistanceUnit::fromValue($unit);
        $limits = [];

        foreach (['min', 'max'] as $key) {
            $limit = $value[$key] ?? null;

            if ($limit !== null && $limit !== '' && (! is_numeric($limit) || ! is_finite((float) $limit) || $limit < 0)) {
                throw new InvalidArgumentException("distanceTo’s $key must be a number, 0 or greater.");
            }

            $limits[$key] = $limit === null || $limit === '' ? null : (float) $limit * $unit->meters();

            if ($limits[$key] !== null && ! is_finite($limits[$key])) {
                throw new InvalidArgumentException("distanceTo’s $key is too large.");
            }
        }

        $distance = $this->distanceSql($latitude, $longitude);

        // Select the distance with the default columns, and wherever the query's own select names it, so selects of
        // other columns, such as ID subqueries, stay as they are
        $this->query->columns = array_merge(...array_map(fn (mixed $column): array => match (true) {
            $column === '**' => [$column, new Alias(DB::raw($distance), 'distance')],
            is_string($column) && preg_match('/^distance(?: as (.+))?$/', $column, $matches) === 1 => [
                new Alias(DB::raw($distance), $matches[1] ?? 'distance'),
            ],
            default => [$column],
        }, $this->query->columns ?? []));

        // Leave out addresses without coordinates, and coordinates written outside Craft that are out of range
        $this->query
            ->whereBetween('addresses.latitude', [-90, 90])
            ->whereBetween('addresses.longitude', [-180, 180]);

        if ($limits['min'] !== null) {
            $this->query->whereRaw(sprintf('%s >= %s', $distance, self::sqlNumber($limits['min'])));
        }

        if ($limits['max'] !== null) {
            // Allow a micrometer for rounding, which keeps a point written two ways, such as at longitude 180 and -180
            // or at a pole, within a `max` of 0 of itself
            $max = $limits['max'] + 1e-6;
            $this->whereDistanceBoundingBox($latitude, $longitude, $max);
            $this->query->whereRaw(sprintf('%s <= %s', $distance, self::sqlNumber($max)));
        }

        // Order by the expression rather than its alias, so it works in counts and with a custom field named `distance`.
        // Orders by expressions aren't reversed by inReverse(), so reverse this one here.
        foreach ($this->query->orders ?? [] as $i => $order) {
            if (($order['column'] ?? null) === 'distance') {
                $this->query->orders[$i]['column'] = DB::raw($distance);

                if ($this->inReverse) {
                    $this->query->orders[$i]['direction'] = $order['direction'] === 'asc' ? 'desc' : 'asc';
                }
            }
        }
    }

    /**
     * Returns SQL for the haversine distance in meters between each address and a point.
     */
    private function distanceSql(float $latitude, float $longitude): string
    {
        $grammar = $this->query->getGrammar();
        $lat = 'RADIANS('.$grammar->wrap('addresses.latitude').')';
        $lng = 'RADIANS('.$grammar->wrap('addresses.longitude').')';

        // The database converts the point to radians the same way as the addresses' coordinates, so an address at
        // the point is exactly 0 meters away
        $pointLat = 'RADIANS('.self::sqlNumber($latitude).')';
        $pointLng = 'RADIANS('.self::sqlNumber($longitude).')';

        $a = sprintf(
            'POWER(SIN((%s - %s) / 2), 2) + COS(%s) * COS(%s) * POWER(SIN((%s - %s) / 2), 2)',
            $lat, $pointLat, $pointLat, $lat, $lng, $pointLng,
        );

        // Keep rounding errors and coordinates written outside Craft from taking a square root or arcsine out of range
        $a = DB::isSqlite() ? "MIN(1, MAX(0, $a))" : "LEAST(1, GREATEST(0, $a))";

        return sprintf('%s * ASIN(SQRT(%s))', self::sqlNumber(2 * self::EARTH_RADIUS), $a);
    }

    /**
     * Returns a finite float as an SQL literal that reads back as the same float. Numbers are inlined rather than
     * bound, since SQLite compares bound floats as text.
     */
    private static function sqlNumber(float $value): string
    {
        return var_export($value, true);
    }

    /**
     * Narrows the query to a box around every point within a distance of a latitude and longitude, so the
     * `latitude`/`longitude` index can be used.
     *
     * @see http://janmatuschek.de/LatitudeLongitudeBoundingCoordinates
     */
    private function whereDistanceBoundingBox(float $latitude, float $longitude, float $distance): void
    {
        // Pad the angle a bit so rounding can't exclude points right on the edge
        $angle = $distance / self::EARTH_RADIUS * 1.000001;

        if ($angle >= M_PI) {
            return;
        }

        $minLatitude = $latitude - rad2deg($angle);
        $maxLatitude = $latitude + rad2deg($angle);
        $this->query->whereBetween('addresses.latitude', [max($minLatitude, -90), min($maxLatitude, 90)]);

        // Every longitude is in range when the circle covers a pole
        if ($minLatitude <= -90 || $maxLatitude >= 90) {
            return;
        }

        $deltaLongitude = rad2deg(asin(min(1, sin($angle) / cos(deg2rad($latitude)))));
        $minLongitude = $longitude - $deltaLongitude;
        $maxLongitude = $longitude + $deltaLongitude;

        // Split the longitude range where it crosses the antimeridian
        match (true) {
            $minLongitude < -180 => $this->query->where(fn (Builder $query) => $query
                ->where('addresses.longitude', '>=', $minLongitude + 360)
                ->orWhere('addresses.longitude', '<=', $maxLongitude)),
            $maxLongitude > 180 => $this->query->where(fn (Builder $query) => $query
                ->where('addresses.longitude', '>=', $minLongitude)
                ->orWhere('addresses.longitude', '<=', $maxLongitude - 360)),
            default => $this->query->whereBetween('addresses.longitude', [$minLongitude, $maxLongitude]),
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    #[Override]
    public function createElement(array $row): ElementInterface
    {
        $element = parent::createElement($this->addOwnersToRow($row));

        // Placeholder elements are returned as they are, so give them the distance this query calculated, too
        if ($element instanceof Address && array_key_exists('distance', $row)) {
            $element->distance = $row['distance'] === null ? null : (float) $row['distance'];
        }

        return $element;
    }

    /**
     * @param  stdClass[]  $items
     * @return Address[]|array<array<string, mixed>>
     */
    #[Override]
    public function hydrate(array $items): array
    {
        $elements = parent::hydrate($items);

        if ($this->distanceTo === null || $this->asArray || ! $this->withProvisionalDrafts) {
            return $elements;
        }

        // Provisional drafts replace their canonical addresses after createElement(), so give them the canonical
        // address’s distance
        $distances = [];

        foreach ($items as $row) {
            if (isset($row->id, $row->siteId) && property_exists($row, 'distance')) {
                $distances["$row->id-$row->siteId"] = $row->distance === null ? null : (float) $row->distance;
            }
        }

        foreach ($elements as $element) {
            if ($element instanceof Address && array_key_exists($key = "{$element->getCanonicalId()}-$element->siteId", $distances)) {
                $element->distance = $distances[$key];
            }
        }

        return $elements;
    }

    /** @return Collection<int, FieldLayout> */
    #[Override]
    protected function fieldLayouts(): Collection
    {
        return new Collection([
            app(Addresses::class)->getFieldLayout(),
        ]);
    }
}
