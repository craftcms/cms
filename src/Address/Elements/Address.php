<?php

declare(strict_types=1);

namespace CraftCms\Cms\Address\Elements;

use CommerceGuys\Addressing\AddressFormat\AddressField;
use CommerceGuys\Addressing\AddressInterface;
use CommerceGuys\Addressing\Country\Country;
use CommerceGuys\Addressing\Subdivision\SubdivisionUpdater;
use CraftCms\Cms\Address\Addresses;
use CraftCms\Cms\Address\Concerns\LegacyConstants;
use CraftCms\Cms\Address\Conditions\AddressCondition;
use CraftCms\Cms\Address\Enums\DistanceUnit;
use CraftCms\Cms\Address\Models\Address as AddressModel;
use CraftCms\Cms\Address\Validation\AddressRules;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Actions\ClientAction;
use CraftCms\Cms\Element\Attributes\ElementProperty;
use CraftCms\Cms\Element\Concerns\NestedElement;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Enums\ElementActionContext;
use CraftCms\Cms\Element\Enums\ElementPropertyType;
use CraftCms\Cms\Element\Enums\MenuItemType;
use CraftCms\Cms\Element\Queries\AddressQuery;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Gql\Attributes\Gql;
use CraftCms\Cms\Http\Requests\ElementRequest;
use CraftCms\Cms\Shared\Concerns\HasNames;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Twig\Attributes\AllowedInSandbox;
use CraftCms\Cms\User\Elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use InvalidArgumentException;
use Override;
use RuntimeException;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @property AddressRules $ruleset
 *
 * @since 6.0.0
 */
#[Ruleset(AddressRules::class)]
class Address extends Element implements AddressInterface, NestedElementInterface
{
    use HasNames;
    use LegacyConstants;
    use NestedElement;

    public const string GQL_TYPE_NAME = 'Address';

    /**
     * @var string Two-letter country code
     *
     * @see https://en.wikipedia.org/wiki/ISO_3166-1_alpha-2
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s ISO 3166-1 alpha-2 country code.', readable: true, nonNull: true)]
    public string $countryCode;

    /**
     * @var string|null Administrative area
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s state, province, region, or administrative area.', nullable: true, readable: true)]
    public ?string $administrativeArea = null;

    /**
     * @var string|null Locality
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s city, town, or locality.', nullable: true, readable: true)]
    public ?string $locality = null;

    /**
     * @var string|null Dependent locality
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s district, neighborhood, or suburb.', nullable: true, readable: true)]
    public ?string $dependentLocality = null;

    /**
     * @var string|null Postal code
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s postal or ZIP code.', nullable: true, readable: true)]
    public ?string $postalCode = null;

    /**
     * @var string|null Sorting code
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s sorting code.', nullable: true, readable: true)]
    public ?string $sortingCode = null;

    /**
     * @var string|null First line of the address
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s first street address line.', nullable: true, readable: true)]
    public ?string $addressLine1 = null;

    /**
     * @var string|null Second line of the address
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s second street address line.', nullable: true, readable: true)]
    public ?string $addressLine2 = null;

    /**
     * @var string|null Third line of the address
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s third street address line.', nullable: true, readable: true)]
    public ?string $addressLine3 = null;

    /**
     * @var string|null Organization name
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s organization or company name.', nullable: true, readable: true)]
    public ?string $organization = null;

    /**
     * @var string|null Organization tax ID
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::String, 'The address’s organization tax or VAT ID.', nullable: true, readable: true)]
    public ?string $organizationTaxId = null;

    /**
     * @var float|null Latitude
     *
     * Numeric strings are converted to numbers, and blank strings to `null`. Other values fail validation.
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::Float, 'The address’s latitude coordinate.', nullable: true, readable: true)]
    #[Gql(exclude: true)]
    public ?float $latitude = null {
        set(mixed $value) => $this->normalizeCoordinate('latitude', $value);
    }

    /**
     * @var float|null Longitude
     *
     * Numeric strings are converted to numbers, and blank strings to `null`. Other values fail validation.
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::Float, 'The address’s longitude coordinate.', nullable: true, readable: true)]
    #[Gql(exclude: true)]
    public ?float $longitude = null {
        set(mixed $value) => $this->normalizeCoordinate('longitude', $value);
    }

    /**
     * @var float|null The distance in meters from the point passed to {@see AddressQuery::distanceTo()}, if the
     *                 address was fetched by a query that set it
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::Float, 'The address’s distance in meters from the point passed to the `distanceTo` query param.', nullable: true, readable: true, writable: false)]
    public ?float $distance = null;

    /**
     * @var array<string, mixed> Coordinate values that aren’t numbers, indexed by attribute, so validation can report them
     */
    private array $invalidCoordinates = [];

    /** @param array<string, mixed>|object $config */
    public function __construct(object|array $config = [])
    {
        parent::__construct($config);

        if (! isset($this->countryCode)) {
            $this->countryCode = Cms::config()->defaultCountryCode;
        }

        $this->normalizeNames();
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Address');
    }

    #[Override]
    public static function objectTemplateSuggestions(): array
    {
        return [
            ...parent::objectTemplateSuggestions(),
            'fullName' => t('Full Name'),
            'organization' => t('Organization'),
            'organizationTaxId' => t('Organization Tax ID'),
            'countryCode' => t('Country Code'),
            'administrativeArea' => t('Administrative Area'),
            'locality' => t('Locality'),
            'dependentLocality' => t('Dependent Locality'),
            'postalCode' => t('Postal Code'),
            'addressLine1' => t('Address Line 1'),
            'addressLine2' => t('Address Line 2'),
            'latitude' => t('Latitude'),
            'longitude' => t('Longitude'),
        ];
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('address');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Addresses');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('addresses');
    }

    #[Override]
    public static function trackChanges(): bool
    {
        return true;
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return true;
    }

    #[Override]
    public static function hasDrafts(): bool
    {
        return true;
    }

    #[Override]
    public static function hasStatuses(): bool
    {
        return false;
    }

    #[Override]
    public static function createCondition(): ElementConditionInterface
    {
        return new AddressCondition(self::class);
    }

    /** @return list<ClientAction> */
    #[Override]
    protected static function defineActions(string $source): array
    {
        return [
            ClientAction::copy(),
        ];
    }

    /** @return array<string, array{label: string}> */
    #[Override]
    protected static function defineTableAttributes(): array
    {
        return array_merge(parent::defineTableAttributes(), [
            'country' => ['label' => t('Country')],
        ]);
    }

    #[Override]
    protected static function defineDefaultCardAttributes(): array
    {
        return [
            'address',
        ];
    }

    #[Override]
    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'address' => Html::tag('div', app(Addresses::class)->formatAddress($this), [
                'class' => 'no-truncate',
            ]),
            'country' => $this->getCountry()->getName(),
            default => parent::attributeHtml($attribute),
        };
    }

    /** @return list<array{label: string, orderBy: string, attribute?: string, defaultDir?: 'asc'|'desc'}> */
    #[Override]
    protected static function defineSortOptions(): array
    {
        return [
            [
                'label' => t('Label'),
                'orderBy' => 'title',
                'attribute' => 'title',
            ],
            [
                'label' => t('Country'),
                'orderBy' => 'countryCode',
                'attribute' => 'country',
            ],
            [
                'label' => t('Date Created'),
                'orderBy' => 'dateCreated',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Date Updated'),
                'orderBy' => 'dateUpdated',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('ID'),
                'orderBy' => 'id',
            ],
        ];
    }

    /**
     * @return AddressQuery The newly created [[AddressQuery]] instance.
     */
    #[Override]
    public static function find(): AddressQuery
    {
        return new AddressQuery;
    }

    #[Override]
    protected static function defineSearchableAttributes(): array
    {
        return self::addressAttributes();
    }

    /**
     * Returns all attributes
     *
     * @return string[]
     */
    public static function addressAttributes(): array
    {
        return [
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
            'fullName',
        ];
    }

    /** @return list<string> */
    #[Override]
    public function safeAttributes(): array
    {
        return array_values(array_diff(parent::safeAttributes(), [
            'fieldId',
            'ownerId',
            'primaryOwnerId',
        ]));
    }

    #[Override]
    public function setAttributes($values): void
    {
        // Don't even allow setting a blank country code
        if (array_key_exists('countryCode', $values) && empty($values['countryCode'])) {
            unset($values['countryCode']);
        }

        if (array_key_exists('firstName', $values) || array_key_exists('lastName', $values)) {
            // Unset fullName so NameTrait::prepareNamesForSave() can set it
            $this->fullName = null;
        } elseif (array_key_exists('fullName', $values)) {
            // Unset firstName and lastName so NameTrait::prepareNamesForSave() can set them
            $this->firstName = $this->lastName = null;
        }

        parent::setAttributes($values);
    }

    /**
     * Returns a coordinate as a number, or `null` if it’s blank or isn’t numeric. Values that aren’t numeric are kept
     * for validation.
     */
    private function normalizeCoordinate(string $attribute, mixed $value): ?float
    {
        unset($this->invalidCoordinates[$attribute]);

        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            $this->invalidCoordinates[$attribute] = $value;

            return null;
        }

        return (float) $value;
    }

    /** @return array<string, mixed> */
    #[Override]
    public function validationData(): array
    {
        // Validate coordinates that weren’t numbers as they were given, so they fail the `numeric` rule
        return [...parent::validationData(), ...$this->invalidCoordinates];
    }

    #[Override]
    public function getAttributeLabel(string $attribute): string
    {
        if (AddressField::exists($attribute)) {
            /** @phpstan-var AddressField::* $attribute */
            return app(Addresses::class)->getFieldLabel($attribute, $this->countryCode);
        }

        return match ($attribute) {
            'title' => t('Label'),
            'organizationTaxId' => t('Organization Tax ID'),
            'fullName' => t('Full Name'),
            'firstName' => t('First Name'),
            'lastName' => t('Last Name'),
            'latitude' => t('Latitude'),
            'longitude' => t('Longitude'),
            default => parent::getAttributeLabel($attribute),
        };
    }

    /**
     * Returns whether the address belongs to the currently logged-in user.
     */
    #[AllowedInSandbox]
    public function getBelongsToCurrentUser(): bool
    {
        $owner = $this->getOwner();

        return $owner instanceof User && $owner->getIsCurrent();
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Override]
    protected function extraActionMenuDescriptors(
        ElementActionContext $context = ElementActionContext::Editor,
    ): array {
        if (empty($this->fieldId) || ! currentUser()?->isAdmin() || ! Cms::config()->allowAdminChanges) {
            return [];
        }

        return [
            [
                'label' => t('Field settings'),
                'icon' => 'gear',
                'behavior' => [
                    'type' => 'slideout',
                    'url' => Url::cpUrl("settings/fields/edit/$this->fieldId"),
                ],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    #[Override]
    protected function safeActionMenuItems(): array
    {
        $items = parent::safeActionMenuItems();

        if (
            app(ElementRequest::class)->element === $this &&
            currentUser()->isAdmin() &&
            Cms::config()->allowAdminChanges &&
            ! empty($this->fieldId)
        ) {
            $items[] = ['type' => MenuItemType::HR];

            $items[] = [
                'icon' => 'gear',
                'label' => t('Field settings'),
                'action' => [
                    'type' => 'event',
                    'name' => 'craft:edit-field',
                    'detail' => ['fieldId' => $this->fieldId],
                ],
            ];
        }

        return $items;
    }

    /**
     * Returns the address’s distance from the point passed to {@see AddressQuery::distanceTo()} in the given unit, if
     * the address was fetched by a query that set it.
     *
     * ```twig
     * {{ address.getDistance('mi')|number_format(1) }} mi
     * ```
     *
     * @param  DistanceUnit|string  $unit  The unit or its abbreviation: `m`, `km`, `mi`, `ft`, `yd`, or `nmi`
     *
     * @throws InvalidArgumentException if the unit isn’t valid
     */
    #[AllowedInSandbox]
    public function getDistance(DistanceUnit|string $unit = DistanceUnit::Meters): ?float
    {
        $unit = DistanceUnit::fromValue($unit);

        return $this->distance === null ? null : $this->distance / $unit->meters();
    }

    #[AllowedInSandbox]
    public function getCountryCode(): string
    {
        return $this->countryCode;
    }

    /**
     * Returns a [[Country]] object representing the address’ country.
     */
    #[AllowedInSandbox]
    public function getCountry(): Country
    {
        return app(Addresses::class)->getCountryRepository()->get($this->countryCode, app()->getLocale());
    }

    #[AllowedInSandbox]
    public function getAdministrativeArea(): ?string
    {
        return $this->administrativeArea;
    }

    #[AllowedInSandbox]
    public function getLocality(): ?string
    {
        return $this->locality;
    }

    #[AllowedInSandbox]
    public function getDependentLocality(): ?string
    {
        return $this->dependentLocality;
    }

    #[AllowedInSandbox]
    public function getPostalCode(): ?string
    {
        return $this->postalCode;
    }

    #[AllowedInSandbox]
    public function getSortingCode(): ?string
    {
        return $this->sortingCode;
    }

    #[AllowedInSandbox]
    public function getAddressLine1(): ?string
    {
        return $this->addressLine1;
    }

    #[AllowedInSandbox]
    public function getAddressLine2(): ?string
    {
        return $this->addressLine2;
    }

    #[AllowedInSandbox]
    public function getAddressLine3(): ?string
    {
        return $this->addressLine3;
    }

    #[AllowedInSandbox]
    public function getOrganization(): ?string
    {
        return $this->organization;
    }

    #[AllowedInSandbox]
    public function getGivenName(): ?string
    {
        return $this->firstName;
    }

    #[AllowedInSandbox]
    public function getAdditionalName(): ?string
    {
        return null;
    }

    #[AllowedInSandbox]
    public function getFamilyName(): ?string
    {
        return $this->lastName;
    }

    #[AllowedInSandbox]
    public function getLocale(): string
    {
        return app()->getLocale();
    }

    #[Override]
    public function getGqlTypeName(): string
    {
        return self::GQL_TYPE_NAME;
    }

    /**
     * Returns whether the element's `title` attribute should be validated
     */
    #[Override]
    public function shouldValidateTitle(): bool
    {
        $titleField = $this->getFieldLayout()->getField('title');

        return $titleField->required && $titleField->showInForm($this);
    }

    #[Override]
    public function prepareForValidation(): void
    {
        $usedFields = array_unique([
            ...app(Addresses::class)->getUsedFields($this->countryCode),
            'fullName',
            'latLong',
            'organizationTaxId',
            'organization',
            'countryCode',
        ]);
        $nullFields = array_filter(
            array_diff(self::addressAttributes(), $usedFields),
            fn (string $attribute): bool => ! in_array($attribute, ['givenName', 'familyName', 'additionalName'], true),
        );

        foreach ($nullFields as $field) {
            $this->{$field} = null;
        }

        parent::prepareForValidation();
    }

    #[Override]
    public function getUiLabel(): string
    {
        return $this->title ?? '';
    }

    #[Override]
    public function getChipLabelHtml(): string
    {
        $html = (string) parent::getChipLabelHtml();

        if ($html !== '') {
            return $html;
        }

        return t('Untitled {type}', [
            'type' => self::lowerDisplayName(),
        ]);
    }

    #[Override]
    protected function cacheTags(): array
    {
        $tags = [];

        if (isset($this->fieldId)) {
            $tags[] = "field:$this->fieldId";
        }

        return $tags;
    }

    #[Override]
    public function beforeSave(bool $isNew): bool
    {
        // commerceguys/addressing 2.0.x - remap changed subdivision IDs
        // update the subdivision ID to its ISO code where available
        if (isset($this->countryCode)) {
            if (isset($this->administrativeArea)) {
                $this->administrativeArea = SubdivisionUpdater::updateValue(
                    $this->countryCode,
                    $this->administrativeArea,
                );
            }
            // Andorra is the only country with remapped localities.
            if ($this->countryCode === 'AD' && isset($this->locality)) {
                $this->locality = SubdivisionUpdater::updateValue(
                    $this->countryCode,
                    $this->locality,
                );
            }
        }

        // Never save coordinates that aren’t numbers as null, even when validation is skipped
        if ($this->invalidCoordinates !== []) {
            foreach (array_keys($this->invalidCoordinates) as $attribute) {
                $this->errors()->add($attribute, __('validation.numeric', ['attribute' => $this->getAttributeLabel($attribute)]));
            }

            return false;
        }

        return parent::beforeSave($isNew);
    }

    /**
     * @throws RuntimeException
     */
    #[Override]
    public function afterSave(bool $isNew): void
    {
        if (! $isNew) {
            $model = AddressModel::find($this->id);

            if (! $model) {
                throw new RuntimeException("Invalid address ID: $this->id");
            }
        } else {
            $model = new AddressModel;
            $model->id = $this->id;
        }

        $this->prepareNamesForSave();

        $model->fieldId = $this->fieldId;
        $model->primaryOwnerId = $this->getPrimaryOwnerId();
        $model->countryCode = $this->countryCode;
        $model->administrativeArea = $this->administrativeArea;
        $model->locality = $this->locality;
        $model->dependentLocality = $this->dependentLocality;
        $model->postalCode = $this->postalCode;
        $model->sortingCode = $this->sortingCode;
        $model->addressLine1 = $this->addressLine1;
        $model->addressLine2 = $this->addressLine2;
        $model->addressLine3 = $this->addressLine3;
        $model->organization = $this->organization;
        $model->organizationTaxId = $this->organizationTaxId;
        $model->fullName = $this->fullName;
        $model->firstName = $this->firstName;
        $model->lastName = $this->lastName;
        $model->latitude = $this->latitude;
        $model->longitude = $this->longitude;

        // Capture the dirty attributes from the record
        $dirtyAttributes = array_keys($model->getDirty());
        $model->save();
        $this->setDirtyAttributes($dirtyAttributes);

        $this->saveOwnership($isNew, Table::ADDRESSES);

        parent::afterSave($isNew);
    }

    /**
     * The address UI control posts its fields under `address`.
     *
     * When the country changes, an administrative area that isn’t one of the new country’s is dropped. Autofill
     * can post a new country along with an administrative area chosen from the previous country’s list, and
     * keeping it would add it to the new country’s options, where autofill selects it again. An unrecognized
     * administrative area is kept when the country doesn’t change or is cleared, or when neither country lists it.
     * Surrounding whitespace is ignored when matching, as `AddressRules` trims it during validation.
     *
     * @param  array<string,mixed>  $values
     */
    #[Override]
    public function setAttributesFromRequest(array $values): void
    {
        if (isset($values['address']) && is_array($values['address'])) {
            $values = [...$values['address'], ...$values];
            unset($values['address']);
        }

        $previousCountryCode = $this->countryCode ?? null;
        $countryCode = $values['countryCode'] ?? null;
        if (
            is_string($countryCode) && $countryCode !== '' &&
            is_string($values['administrativeArea'] ?? null) &&
            $countryCode !== $previousCountryCode
        ) {
            $subdivisions = app(Addresses::class)->getSubdivisionRepository();
            $administrativeAreas = $subdivisions->getList([$countryCode]);
            $previousAdministrativeAreas = $previousCountryCode ? $subdivisions->getList([$previousCountryCode]) : [];
            $value = trim($values['administrativeArea']);

            if (
                ! isset($administrativeAreas[$value]) &&
                ($administrativeAreas !== [] || isset($previousAdministrativeAreas[$value]))
            ) {
                $values['administrativeArea'] = null;
            }
        }

        parent::setAttributesFromRequest($values);
    }

    #[Override]
    public function getFieldLayout(): FieldLayout
    {
        return app(Addresses::class)->getFieldLayout();
    }
}
