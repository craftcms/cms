<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use Closure;
use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Database\Table as DbTable;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Enums\ElementIndexViewMode;
use CraftCms\Cms\Element\NestedElementManager;
use CraftCms\Cms\Element\Queries\AddressQuery;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Field\Concerns\ImportableElementContainerField;
use CraftCms\Cms\Field\Conditions\EmptyFieldConditionRule;
use CraftCms\Cms\Field\Contracts\EagerLoadingFieldInterface;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\ImportableElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Exceptions\InvalidFieldException;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\Gql\Arguments\Elements\Address as AddressArguments;
use CraftCms\Cms\Gql\GqlHelper as Gql;
use CraftCms\Cms\Gql\Interfaces\Elements\Address as AddressGqlInterface;
use CraftCms\Cms\Gql\Resolvers\Elements\Address as AddressResolver;
use CraftCms\Cms\Gql\Types\Input\Addresses as AddressesInput;
use CraftCms\Cms\Import\Importers\BaseImporter;
use CraftCms\Cms\Import\ImportHelper;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Elements\User;
use GraphQL\Type\Definition\Type;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as LaravelValidator;
use Override;
use RuntimeException;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Addresses field type.
 *
 * @phpstan-import-type ArgumentConfig from \GraphQL\Type\Definition\Argument
 *
 * @phpstan-type AddressEagerLoadingMap array{
 *     elementType:class-string<Address>,
 *     map:list<array{source:int, target:int}>,
 *     criteria:array{fieldId:int|null, allowOwnerDrafts:true, allowOwnerRevisions:true},
 *     createElement:callable,
 * }
 *
 * @since 6.0.0
 */
class Addresses extends Field implements EagerLoadingFieldInterface, ElementContainerFieldInterface, ImportableElementContainerFieldInterface, MergeableFieldInterface
{
    use ImportableElementContainerField;

    public const string VIEW_MODE_CARDS = 'cards';

    public const string VIEW_MODE_INDEX = 'index';

    /**
     * @var int|null The total entries to display per page within element indexes
     */
    public ?int $pageSize = null;

    #[Override]
    public static function displayName(): string
    {
        return t('Addresses');
    }

    #[Override]
    public static function icon(): string
    {
        return 'map-location';
    }

    #[Override]
    public static function supportedTranslationMethods(): array
    {
        // Don't ever automatically propagate values to other sites.
        return [
            TranslationMethod::Site,
        ];
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%s|\\%s<int, \\%s>', AddressQuery::class, ElementCollection::class, Address::class);
    }

    #[Override]
    public static function dbType(): array|string|null
    {
        return null;
    }

    #[Override]
    public static function modifyQuery(Builder $query, array $instances, mixed $value, ElementQueryInterface $elementQuery): void
    {
        /** @var self $field */
        $field = reset($instances);
        $ns = $field->handle.'_'.Str::random(5);

        $exists = DB::table(DbTable::ADDRESSES, "addresses_$ns")
            ->join(DbTable::ELEMENTS." as elements_$ns", "elements_$ns.id", '=', "addresses_$ns.id")
            ->join(DbTable::ELEMENTS_OWNERS." as elements_owners_$ns", "elements_owners_$ns.elementId", '=', "elements_$ns.id")
            ->where("addresses_$ns.fieldId", $field->id)
            ->where("elements_$ns.enabled", true)
            ->whereNull("elements_$ns.dateDeleted")
            ->whereColumn("elements_owners_$ns.ownerId", 'elements.id');

        // GraphQL arguments and params like `[':notempty:']` arrive as one-item lists
        if (is_array($value) && count($value) === 1) {
            $value = reset($value);
        }

        if ($value === 'not :empty:') {
            $value = ':notempty:';
        }

        if ($value === ':empty:') {
            $query->whereNotExists($exists);

            return;
        }

        if ($value !== ':notempty:') {
            $ids = $value;
            if (! is_array($ids)) {
                $ids = is_string($ids) ? str($ids)->explode(',')->all() : [$ids];
            }

            $ids = array_map(fn ($id): ?int => $id instanceof Address ? $id->id : (int) $id, $ids);

            $exists->whereIn("addresses_$ns.id", $ids);
        }

        $query->whereExists($exists);
    }

    /**
     * @var int|null Min addresses
     */
    public ?int $minAddresses = null;

    /**
     * @var int|null Max addresses
     */
    public ?int $maxAddresses = null;

    /**
     * @var string The view mode
     *
     * @phpstan-var self::VIEW_MODE_*
     */
    public string $viewMode = self::VIEW_MODE_CARDS;

    /**
     * @see addressManager()
     */
    private NestedElementManager $_addressManager;

    public function __construct($config = [])
    {
        parent::__construct($config);

        if ($this->minAddresses === 0) {
            $this->minAddresses = null;
        }
        if ($this->maxAddresses === 0) {
            $this->maxAddresses = null;
        }
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return Ui::make([
            UiField::make(t('Min {type}', ['type' => t('Addresses')]))
                ->instructions(t('The minimum number of {type} the field is allowed to have.', ['type' => t('addresses')]))
                ->control(Number::make('minAddresses')->min(0)->value($this->minAddresses)),
            UiField::make(t('Max {type}', ['type' => t('Addresses')]))
                ->instructions(t('The maximum number of {type} the field is allowed to have.', ['type' => t('addresses')]))
                ->control(Number::make('maxAddresses')->min(0)->value($this->maxAddresses)),
            UiField::make(t('View Mode'))
                ->instructions(t('Choose how nested {type} should be presented to authors.', ['type' => t('addresses')]))
                ->control(Choice::make('viewMode')
                    ->presentation(ChoicePresentation::Radios)
                    ->options(array_map(fn (array $mode): array => [
                        ...$mode,
                        'thumbnail' => Cp::viewModeThumbnail($mode['value']),
                    ], [
                        ['label' => t('Cards'), 'value' => self::VIEW_MODE_CARDS],
                        ['label' => t('Index'), 'value' => self::VIEW_MODE_INDEX],
                    ]))
                    ->value($this->viewMode)),
        ]);
    }

    #[Override]
    public function getRules(): array
    {
        $rules = parent::getRules();

        $rules['minAddresses'] = ['nullable', 'integer', 'min:0'];
        $rules['maxAddresses'] = ['nullable', 'integer', 'min:0'];
        $rules['viewMode'] = [Rule::in([self::VIEW_MODE_CARDS, self::VIEW_MODE_INDEX])];

        return $rules;
    }

    private function addressManager(): NestedElementManager
    {
        $this->_addressManager ??= new NestedElementManager(
            Address::class,
            fn (ElementInterface $owner): AddressQuery => $this->createAddressQuery($owner),
            [
                'field' => $this,
                'criteria' => [
                    'fieldId' => $this->id,
                ],
            ],
        );

        return $this->_addressManager;
    }

    public function getFieldLayoutProviders(): array
    {
        return [
            app(\CraftCms\Cms\Address\Addresses::class),
        ];
    }

    public function getUriFormatForElement(NestedElementInterface $element): ?string
    {
        return null;
    }

    public function getRouteForElement(NestedElementInterface $element): mixed
    {
        return null;
    }

    /** @return list<int> */
    public function getSupportedSitesForElement(NestedElementInterface $element): array
    {
        try {
            $owner = $element->getOwner();
        } catch (RuntimeException) {
            $owner = $element->duplicateOf;
        }

        if (! $owner) {
            return [Sites::getPrimarySite()->id];
        }

        return $this->addressManager()->getSupportedSiteIds($owner);
    }

    public function canViewElement(NestedElementInterface $element, User $user): bool
    {
        return $user->can('view', $element->getOwner());
    }

    public function canSaveElement(NestedElementInterface $element, User $user): bool
    {
        if (! $owner = $element->getOwner()) {
            return false;
        }

        // The user may not be able to save this owner, but can save another one, such as a draft of it
        if (! $user->can('save', $owner)) {
            if ($owner->getIsRevision()) {
                return false;
            }
            $authorized = array_any($element->getOwners(['revisions' => false]), fn ($otherOwner): bool => $otherOwner->id !== $owner->id && $user->can('save', $otherOwner));

            if (! $authorized) {
                return false;
            }
        }

        // If this is a new address, make sure we aren't hitting the Max Addresses limit
        if (! $element->id && $element->getIsCanonical() && $this->maxAddressesReached($owner)) {
            return false;
        }

        return true;
    }

    public function canDuplicateElement(NestedElementInterface $element, User $user): bool
    {
        $owner = $element->getOwner();

        if (! $user->can('save', $owner)) {
            return false;
        }

        // Make sure we aren't hitting the Max Addresses limit
        return ! $this->maxAddressesReached($owner);
    }

    public function canDeleteElement(NestedElementInterface $element, User $user): bool
    {
        $owner = $element->getOwner();

        if (! $user->can('save', $element->getOwner())) {
            return false;
        }

        // Make sure we aren't hitting the Min Addresses limit
        return ! $this->minAddressesReached($owner);
    }

    public function canDeleteElementForSite(NestedElementInterface $element, User $user): bool
    {
        return false;
    }

    private function minAddressesReached(ElementInterface $owner): bool
    {
        return
            $this->minAddresses &&
            $this->minAddresses >= $this->totalAddresses($owner);
    }

    private function maxAddressesReached(ElementInterface $owner): bool
    {
        return
            $this->maxAddresses &&
            $this->maxAddresses <= $this->totalAddresses($owner);
    }

    private function totalAddresses(ElementInterface $owner): int
    {
        /** @var AddressQuery|ElementCollection<int, Address> $value */
        $value = $owner->getFieldValue($this->handle);

        if ($value instanceof AddressQuery) {
            return (clone $value)
                ->drafts(null)
                ->status(null)
                ->siteId($owner->siteId)
                ->getCountForPagination();
        }

        return $value->count();
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        $owner = $context->element;
        $static = $context->mode !== ControlMode::Editable
            || $context->ui->mode !== ControlMode::Editable
            || ($owner?->getIsRevision() ?? false);

        return $this->addressManager()->uiControl(
            $context->path,
            $owner,
            $this->viewMode === self::VIEW_MODE_INDEX ? self::VIEW_MODE_INDEX : 'cards-grid',
            $this->nestedElementManagerConfig($static),
        );
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        return $this->normalizeValueInternal($value, $element, false);
    }

    #[Override]
    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        return $this->normalizeValueInternal($value, $element, true);
    }

    private function normalizeValueInternal(mixed $value, ?ElementInterface $element, bool $fromRequest): mixed
    {
        if ($value instanceof ElementQueryInterface) {
            return $value;
        }

        $query = $this->createAddressQuery($element);

        // Set the initially matched elements if $value is already set, which is the case if there was a validation
        // error or we're loading an entry revision.
        // An empty POST value means every address was removed. It arrives as
        // null rather than '' because of Laravel's ConvertEmptyStringsToNull
        // middleware — and delta ensures the value is only applied from the
        // request when the field was actually modified.
        if ($value === '' || ($fromRequest && $value === null)) {
            $query->setResultOverride([]);
        } elseif ($value === '*') {
            // preload the nested entries so NestedElementManager::saveNestedElements() doesn't resave them all
            $query->drafts(null)->savedDraftsOnly()->status(null)->limit(null);
            $query->setResultOverride($query->all());
        } elseif ($element && is_array($value)) {
            $query->setResultOverride($this->createAddressesFromSerializedData($value, $element, $fromRequest));
        } elseif (request()->isPreview()) {
            $query->withProvisionalDrafts();
        }

        return $query;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $value
     * @return list<Address>
     */
    public function createAddressesFromSerializedData(array $value, ElementInterface $element, bool $fromRequest): array
    {
        // Was the value posted in the new (delta) format, and by UUID or ID?
        ['delta' => $delta, 'uids' => $uids, 'entries' => $newAddressData, 'sortOrder' => $newSortOrder] =
            ElementHelper::nestedElementDelta($value);

        if (! $delta) {
            $newSortOrder = array_keys($newAddressData);
        }

        // Get the old addresses
        if ($element->id) {
            /** @var Address[] $oldAddressesById */
            $oldAddressesById = Address::find()
                ->fieldId($this->id)
                ->owner($element)
                ->drafts(null)
                ->revisions(null)
                ->status(null)
                ->get()
                ->keyBy($uids ? 'uid' : 'id')
                ->all();
        } else {
            $oldAddressesById = [];
        }

        // Fall back to the addresses' current order if only their data was posted
        $newSortOrder ??= array_keys($oldAddressesById);

        // Map the canonical addresses' UUIDs to the derivatives', in case the data was posted
        // with them (which is the case for the first save after a draft was created)
        $canonicalUidMap = [];

        if ($uids) {
            $derivativeIds = [];

            foreach ($oldAddressesById as $uid => $address) {
                if ($address->getIsDerivative()) {
                    $derivativeIds[$address->getCanonicalId()] = $uid;
                }
            }

            if ($derivativeIds !== []) {
                $canonicalUids = DB::table(DbTable::ELEMENTS)
                    ->whereIn('id', array_keys($derivativeIds))
                    ->pluck('uid', 'id');

                foreach ($canonicalUids as $canonicalId => $canonicalUid) {
                    $canonicalUidMap[$canonicalUid] = $derivativeIds[$canonicalId];
                }
            }
        }

        $addresses = [];
        $prevAddress = null;

        $fieldNamespace = $element->getFieldParamNamespace();
        $baseAddressFieldNamespace = $fieldNamespace ? "$fieldNamespace.$this->handle" : null;

        if ($delta && $baseAddressFieldNamespace) {
            $baseAddressFieldNamespace .= '.entries';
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

        foreach ($newSortOrder as $addressId) {
            // nestedElementDelta() stripped the `uid:` prefix off the identity, but the
            // POST keys still carry it — and this is the identity as posted, before the
            // canonical/derivative remap below.
            $postedAddressId = $uids
                ? ElementHelper::NESTED_ELEMENT_UID_PREFIX.$addressId
                : $addressId;
            $addressData = $newAddressData[$addressId] ?? [];

            // If this is a preexisting address but we don't have a record of it,
            // check to see if it was recently duplicated for a draft.
            if (! isset($oldAddressesById[$addressId]) && isset($canonicalUidMap[$addressId])) {
                $addressId = $canonicalUidMap[$addressId];
            }

            // Existing address?
            if (isset($oldAddressesById[$addressId])) {
                /** @var Address $address */
                $address = $oldAddressesById[$addressId];

                // Is this a derivative element, and does the entry primarily belong to the canonical?
                if (
                    $element->getIsDerivative() &&
                    ! $address->getIsDraft() &&
                    $address->getPrimaryOwnerId() === $element->getCanonicalId()
                ) {
                    // Duplicate it as a draft. (We'll drop its draft status from NestedElementManager::saveNestedElements().)
                    $address = app(Drafts::class)->createDraft($address, currentUser()?->getCraftUserId(), null, null, [
                        'canonicalId' => $address->id,
                        'primaryOwnerId' => $element->id,
                        'owner' => $element,
                        'siteId' => $element->siteId,
                        'propagating' => false,
                        'markAsSaved' => false,
                    ]);
                }

                $address->forceSave = true;
            } else {
                $address = new Address;
                $address->fieldId = $this->id;
                $address->setPrimaryOwner($element);
                $address->setOwner($element);
                $address->siteId = $element->siteId;

                // Use the provided UUID, so the address can persist across future autosaves
                if ($uids) {
                    $address->uid = $addressId;
                }
            }

            if (isset($addressData['enabled'])) {
                $address->enabled = (bool) $addressData['enabled'];
            }

            // The Address UI control nests the address format fields under an `address` key
            if (isset($addressData['address']) && is_array($addressData['address'])) {
                $addressData += $addressData['address'];
            }

            // Import data may nest latitude & longitude under a `latLong` key (the name of the
            // layout element); the Lat/Long control itself posts them as flat inputs
            if (isset($addressData['latLong']) && is_array($addressData['latLong'])) {
                $addressData += $addressData['latLong'];
            }

            foreach ($nativeFields as $field) {
                if (array_key_exists($field, $addressData)) {
                    $address->$field = $addressData[$field];
                }
            }

            $address->setOwner($element);

            // Set the content post location on the entry if we can
            if ($baseAddressFieldNamespace) {
                $address->setFieldParamNamespace("$baseAddressFieldNamespace.$postedAddressId.fields");
            }

            if (isset($addressData['fields'])) {
                if ($fromRequest) {
                    // Respect field layout conditions
                    ElementHelper::setNestedFieldValuesFromRequest($address, $addressData['fields']);
                } else {
                    foreach ($addressData['fields'] as $fieldHandle => $fieldValue) {
                        try {
                            $address->setFieldValue($fieldHandle, $fieldValue);
                        } catch (InvalidFieldException) {
                        }
                    }
                }
            }

            // Set the prev/next entries
            if ($prevAddress) {
                /** @var ElementInterface $prevAddress */
                $prevAddress->setNext($address);
                /** @var ElementInterface $address */
                $address->setPrev($prevAddress);
            }
            $prevAddress = $address;

            $addresses[] = $address;
        }

        /** @var Address[] $addresses */
        return $addresses;
    }

    private function createAddressQuery(?ElementInterface $owner = null): AddressQuery
    {
        $query = Address::find();

        // Existing element?
        if ($owner && $owner->id) {
            $query
                ->owner($owner)
                ->excludeEagerLoadCriteria(['ownerId', 'primaryOwnerId']);

            // If the owner is a revision, allow revision addresses to be returned as well. (Set before the query is
            // prepared, as its revision and trashed conditions are in place by the time beforeQuery() callbacks run.)
            if ($owner->getIsRevision()) {
                $query
                    ->revisions(null)
                    ->trashed(null);
            }

            $query->beforeQuery(function (AddressQuery $query): void {
                // Clear out id=false if this query was populated previously
                if ($query->id === false) {
                    $query->id = null;
                }
            });

            // Prepare the query for lazy eager loading
            $query->prepForEagerLoading($this->handle, $owner);
        } else {
            $query->id = false;
        }

        $query
            ->fieldId($this->id)
            ->siteId($owner->siteId ?? null);

        return $query;
    }

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        /** @var AddressQuery|ElementCollection<int, Address> $value */
        $serialized = [];
        $new = 0;

        foreach ($value->all() as $address) {
            /** @var Address $address */
            $addressId = $address->id ?? 'new'.++$new;
            $serialized[$addressId] = [
                'title' => $address->title,
                'countryCode' => $address->countryCode,
                'administrativeArea' => $address->administrativeArea,
                'locality' => $address->locality,
                'dependentLocality' => $address->dependentLocality,
                'postalCode' => $address->postalCode,
                'sortingCode' => $address->sortingCode,
                'addressLine1' => $address->addressLine1,
                'addressLine2' => $address->addressLine2,
                'addressLine3' => $address->addressLine3,
                'organization' => $address->organization,
                'organizationTaxId' => $address->organizationTaxId,
                'fullName' => $address->fullName,
                'enabled' => $address->enabled,
                'fields' => $address->getSerializedFieldValues(),
            ];
        }

        return $serialized;
    }

    /**
     * Exports the addresses as a list in the shape Import reads.
     *
     * @return list<array<string, mixed>>
     */
    #[Override]
    public function serializeValueForExport(mixed $value, ElementInterface $element, array $settings = []): array
    {
        /** @var AddressQuery|ElementCollection<int, Address> $value */
        return self::exportAddresses($value->all(), ExportColumn::personalDataMask($settings));
    }

    /**
     * Returns addresses as a list in the shape Import reads: their attributes, with custom field values under
     * `fields`. Users export their own addresses with this too. With a mask, the personal data the address field
     * layout marks is masked.
     *
     * @param  iterable<Address>  $addresses
     * @return list<array<string, mixed>>
     */
    public static function exportAddresses(iterable $addresses, ?ExportMask $personalDataMask = null): array
    {
        $exported = [];

        foreach ($addresses as $address) {
            $exported[] = ElementExportSource::maskAttributes($address, [
                'title' => $address->title,
                'countryCode' => $address->countryCode,
                'administrativeArea' => $address->administrativeArea,
                'locality' => $address->locality,
                'dependentLocality' => $address->dependentLocality,
                'postalCode' => $address->postalCode,
                'sortingCode' => $address->sortingCode,
                'addressLine1' => $address->addressLine1,
                'addressLine2' => $address->addressLine2,
                'addressLine3' => $address->addressLine3,
                'organization' => $address->organization,
                'organizationTaxId' => $address->organizationTaxId,
                'fullName' => $address->fullName,
                'latitude' => $address->latitude,
                'longitude' => $address->longitude,
                'enabled' => $address->enabled,
                'fields' => ElementExportSource::fieldValues($address, $personalDataMask),
            ], $personalDataMask);
        }

        return $exported;
    }

    #[Override]
    public function copyValue(ElementInterface $from, ElementInterface $to): void
    {
        // We'll do it later from afterElementPropagate()
    }

    public function getElementConditionRuleType(): string
    {
        return EmptyFieldConditionRule::class;
    }

    #[Override]
    public function getIsTranslatable(?ElementInterface $element): bool
    {
        return $this->addressManager()->getIsTranslatable($element);
    }

    #[Override]
    public function getTranslationDescription(?ElementInterface $element): ?string
    {
        return $this->addressManager()->getTranslationDescription($element);
    }

    /** @return list<array<string, mixed>> */
    #[Override]
    protected function fieldLayoutActionMenuItems(FieldLayoutElementContext $context): array
    {
        $items = [];

        if ($this->viewMode !== self::VIEW_MODE_INDEX && $this->maxAddresses !== 1) {
            $items[] = $this->copyAction();
        }

        $parentItems = parent::fieldLayoutActionMenuItems($context);

        if (! empty($items) && ! empty($parentItems)) {
            return [
                ...$items,
                ['type' => 'hr'],
                ...$parentItems,
            ];
        }

        return [...$items, ...$parentItems];
    }

    /** @return array{id:string, icon:string, color:Color, label:string, showInChips:false, action:array<string, mixed>} */
    private function copyAction(): array
    {
        return [
            'id' => sprintf('action-copy-%s', mt_rand()),
            'icon' => 'clone-dashed',
            'color' => Color::Fuchsia,
            'label' => mb_ucfirst(t('Copy all {type}', [
                'type' => Address::pluralLowerDisplayName(),
            ])),
            // Operates on the field's input, which isn't present where chips render
            'showInChips' => false,
            // Behavior travels with the item as a declarative action, handled
            // by the field action listeners in `resources/js/modules/fields`.
            'action' => [
                'type' => 'event',
                'name' => 'craft:copy-nested-elements',
                'detail' => [
                    'selector' => '.nested-element-cards .elements > li > .element, [data-nested-id] > craft-card[data-copyable]',
                    'elementType' => Address::class,
                    'fieldId' => $this->id,
                ],
            ],
        ];
    }

    /**
     * The nested element manager config for the Cards and Index view modes.
     *
     * @return array<string, mixed>
     */
    private function nestedElementManagerConfig(bool $static): array
    {
        $config = [
            'showInGrid' => true,
        ];

        // Left unset otherwise, so revisions keep their static default.
        if ($static) {
            $config['static'] = true;
        } else {
            $config += [
                'sortable' => true,
                'canCreate' => true,
                'canPaste' => true,
                'minElements' => $this->minAddresses,
                'maxElements' => $this->maxAddresses,
            ];
        }

        if ($this->viewMode !== self::VIEW_MODE_INDEX) {
            return $config;
        }

        return $config + [
            'allowedViewModes' => [ElementIndexViewMode::Cards],
            'pageSize' => $this->pageSize ?? 50,
        ];
    }

    /** @return list<Closure> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        if (! $element->ruleset->inScenarios(ElementRules::SCENARIO_ESSENTIALS, ElementRules::SCENARIO_DEFAULT, ElementRules::SCENARIO_LIVE)) {
            return [];
        }

        return [
            fn (string $attribute, AddressQuery|ElementCollection $value, Closure $fail, LaravelValidator $validator) => $this->validateAddresses($element, $value, $fail, $validator->getDisplayableAttribute($attribute)),
        ];
    }

    #[Override]
    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        /** @var AddressQuery|ElementCollection<int, Address> $value */
        return $value->count() === 0;
    }

    /** @param ElementCollection<int, Address>|AddressQuery $value */
    private function validateAddresses(ElementInterface $element, AddressQuery|ElementCollection $value, Closure $fail, string $label): void
    {
        if ($value instanceof AddressQuery) {
            $addresses = $value->getResultOverride() ?? (clone $value)
                ->drafts(null)
                ->savedDraftsOnly()
                ->status(null)
                ->limit(null)
                ->all();

            $invalidAddressIds = [];
            $scenario = $element->ruleset->getScenario();

            foreach ($addresses as $address) {
                /** @var Address $address */
                if (
                    $scenario === ElementRules::SCENARIO_ESSENTIALS ||
                    ($address->enabled && $scenario === ElementRules::SCENARIO_LIVE)
                ) {
                    $address->ruleset->useScenario($scenario);
                }

                if (! $address->validate()) {
                    $invalidAddressIds[] = $address->id;
                }
            }

            if (! empty($invalidAddressIds)) {
                // Just in case the addresses weren't already cached
                $value->setResultOverride($addresses);
                $element->addInvalidNestedElementIds($invalidAddressIds);

                // show a top level error to let users know that there are validation errors in the nested entries
                $fail(t('Validation errors found in {count, plural, =1{one address} other{{count, spellout} addresses}} within the *{fieldName}* field; please fix them.', [
                    'count' => count($invalidAddressIds),
                    'fieldName' => $this->getUiLabel(),
                ]));
            }
        } else {
            $addresses = $value->all();
        }

        if (
            $element->ruleset->inScenarios(ElementRules::SCENARIO_LIVE) &&
            ($this->minAddresses || $this->maxAddresses)
        ) {
            $rules = [
                $this->handle => array_filter([
                    $this->minAddresses ? "min:{$this->minAddresses}" : null,
                    $this->maxAddresses ? "max:{$this->maxAddresses}" : null,
                ]),
            ];

            $messages = array_filter([
                $this->handle.'.min' => $this->minAddresses ? t('{attribute} should contain at least {min, number} {min, plural, one{address} other{addresses}}.', [
                    'attribute' => $label,
                    'min' => $this->minAddresses,
                ]) : null,
                $this->handle.'.max' => $this->maxAddresses ? t('{attribute} should contain at most {max, number} {max, plural, one{address} other{addresses}}.', [
                    'attribute' => $label,
                    'max' => $this->maxAddresses, // Need to pass this in now
                ]) : null,
            ]);

            $validator = Validator::make([$this->handle => $addresses], $rules, $messages);

            if ($validator->fails()) {
                $fail($validator->errors()->first());
            }
        }
    }

    #[Override]
    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        return $this->addressManager()->getSearchKeywords($element);
    }

    /**
     * @param  list<ElementInterface>  $sourceElements
     * @return AddressEagerLoadingMap|list<AddressEagerLoadingMap>
     */
    public function getEagerLoadingMap(array $sourceElements): array
    {
        // Get the source element IDs
        $sourceElementIds = [];

        foreach ($sourceElements as $sourceElement) {
            $sourceElementIds[] = $sourceElement->id;
        }

        // Return any relation data on these elements, defined with this field
        $map = DB::table(DbTable::ADDRESSES, 'addresses')
            ->select([
                'elements_owners.ownerId as source',
                'addresses.id as target',
            ])
            ->join(DbTable::ELEMENTS_OWNERS.' as elements_owners', function (JoinClause $join) use ($sourceElementIds): void {
                $join->whereColumn('elements_owners.elementId', 'addresses.id')
                    ->whereIn('elements_owners.ownerId', $sourceElementIds);
            })
            ->where('addresses.fieldId', $this->id)
            ->orderBy('elements_owners.sortOrder')
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();

        return [
            'elementType' => Address::class,
            'map' => $map,
            'criteria' => [
                'fieldId' => $this->id,
                'allowOwnerDrafts' => true,
                'allowOwnerRevisions' => true,
            ],
            'createElement' => fn (AddressQuery $query, array $result, ElementInterface $sourceElement): ElementInterface => $query
                ->owner($sourceElement)
                ->createElement($result),
        ];
    }

    #[Override]
    public function afterMergeFrom(FieldInterface $outgoingField): void
    {
        DB::table(DbTable::ADDRESSES)
            ->where('fieldId', $outgoingField->id)
            ->update(['fieldId' => $this->id]);

        parent::afterMergeFrom($outgoingField);
    }

    /**
     * @return array{
     *     name: string|null,
     *     type: Type,
     *     args: array<string, ArgumentConfig>,
     *     resolve: string,
     *     complexity: callable,
     * }
     */
    #[Override]
    public function getContentGqlType(): array
    {
        return [
            'name' => $this->handle,
            'type' => Type::listOf(AddressGqlInterface::getType()),
            'args' => AddressArguments::getArguments(),
            'resolve' => AddressResolver::class.'::resolve',
            'complexity' => Gql::eagerLoadComplexity(),
        ];
    }

    /** @return array{withProvisionalDrafts:bool} */
    #[Override]
    public function getEagerLoadingGqlConditions(): array
    {
        return [
            'withProvisionalDrafts' => request()->isPreview(),
        ];
    }

    #[Override]
    public function getContentGqlMutationArgumentType(): Type
    {
        $type = AddressesInput::getType();

        if (! $type instanceof Type) {
            throw new RuntimeException('AddressesInput::getType() must return a GraphQL type.');
        }

        return Type::listOf($type);
    }

    #[Override]
    public function afterElementPropagate(ElementInterface $element, bool $isNew): void
    {
        $this->addressManager()->maintainNestedElements($element, $isNew);
        parent::afterElementPropagate($element, $isNew);
    }

    #[Override]
    public function canKeepMissingNestedElements(): bool
    {
        return true;
    }

    #[Override]
    public function setKeepMissingNestedElements(bool $keep): void
    {
        $this->addressManager()->keepOtherNestedElements = $keep;
    }

    #[Override]
    public function beforeElementDelete(ElementInterface $element): bool
    {
        if (! parent::beforeElementDelete($element)) {
            return false;
        }

        // Delete any addresses that primarily belong to this element
        $this->addressManager()->deleteNestedElements($element, $element->hardDelete);

        return true;
    }

    #[Override]
    public function afterElementRestore(ElementInterface $element): void
    {
        // Also restore any addresses for this element
        $this->addressManager()->restoreNestedElements($element);

        parent::afterElementRestore($element);
    }

    /**
     * Normalizes value so that it can be imported into an Addresses-type field.
     *
     * The value has to be an array of addresses, either as a list or in the nested element
     * `{entries, sortOrder}` format. An address's custom field values can be given loose or under a "fields" key.
     *
     * @return array<int|string, array<string, mixed>>
     */
    #[Override]
    public function normalizeValueForImport(mixed $value, BaseImporter $importer, ?ElementInterface $rootOwner = null, array $importSettings = []): array
    {
        if (! is_array($value)) {
            return [];
        }

        $normalizedValue = [];
        $fieldLayout = app(\CraftCms\Cms\Address\Addresses::class)->getFieldLayout();
        $i = 0;

        $delta = ElementHelper::nestedElementDelta($value);
        // if there's only one address, and it's not wrapped in its own array, do that
        // this will happen with csv or json where we have "addresses": {"title": ...}
        if (isset($delta['entries']['countryCode'])) {
            $addresses = [$delta['entries']];
        } else {
            $addresses = $delta['entries'];
        }

        foreach ($addresses as $address) {
            if (! is_array($address)) {
                continue;
            }

            // skip this row if everything other than the reserved matchCriteria key is empty
            if (ImportHelper::isEmptyImportEntryData(Arr::except($address, ['matchCriteria']))) {
                continue;
            }

            $addressElement = null;

            // try to match existing address entries,
            // but only if owner already has an ID; no point trying to match nested entry for a brand new owner element
            if (($rootOwner?->id)) {
                $criteria = [];

                if (! empty($address['matchCriteria'])) {
                    $criteria = $address['matchCriteria'];
                }

                if (! empty($criteria)) {
                    $query = Address::find()
                        ->fieldId($this->id)
                        ->ownerId($rootOwner->id);

                    Typecast::configure($query, $criteria);
                    $addressElement = $query->one();
                }
            }

            // use the matched address's ID, or generate a new key
            $newKey = $addressElement->id ?? 'new:'.++$i;

            Arr::forget($address, ['matchCriteria']);

            $data = $this->normalizeNestedEntryForImport($address, $importer, $fieldLayout, $addressElement, $importSettings['fields'] ?? []);
            Typecast::properties(Address::class, $data);
            $normalizedValue[$newKey] = $data;
        }

        return $normalizedValue;
    }
}
