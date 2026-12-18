<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Data\EagerLoadPlan;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\NestedElementManager;
use CraftCms\Cms\Element\Queries\ContentBlockQuery;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Field\Concerns\ImportableElementContainerField;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\ImportableElementContainerFieldInterface;
use CraftCms\Cms\Field\Elements\ContentBlock as ContentBlockElement;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Exceptions\FieldNotFoundException;
use CraftCms\Cms\Field\Exceptions\InvalidFieldException;
use CraftCms\Cms\FieldLayout\Contracts\FieldLayoutProviderInterface;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutCompiler;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField as CustomFieldElement;
use CraftCms\Cms\Gql\GqlHelper as Gql;
use CraftCms\Cms\Gql\Resolvers\Elements\ContentBlock as ContentBlockResolver;
use CraftCms\Cms\Gql\Types\Generators\ContentBlock as ContentBlockGenerator;
use CraftCms\Cms\Gql\Types\Input\ContentBlock as ContentBlockInputType;
use CraftCms\Cms\Import\Importers\BaseImporter;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json as JsonHelper;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ContentBlock as ContentBlockControl;
use CraftCms\Cms\Ui\Controls\FieldLayoutDesigner;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Elements\User;
use GraphQL\Type\Definition\Type;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;
use InvalidArgumentException;
use Override;
use RuntimeException;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\t;

/**
 * Content Block field type
 *
 * @since 6.0.0
 */
class ContentBlock extends Field implements ElementContainerFieldInterface, FieldLayoutProviderInterface, ImportableElementContainerFieldInterface
{
    use ImportableElementContainerField;

    private const string VIEW_MODE_GROUPED = 'grouped';

    private const string VIEW_MODE_PANE = 'pane';

    private const string VIEW_MODE_INLINE = 'inline';

    #[Override]
    public static function displayName(): string
    {
        return t('Content Block');
    }

    #[Override]
    public static function icon(): string
    {
        return 'block';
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
        return sprintf('\\%s', ContentBlockElement::class);
    }

    #[Override]
    public static function dbType(): array|string|null
    {
        return null;
    }

    /**
     * Supports the `:empty:` and `:notempty:` params. A content block counts as not empty when any of its
     * fields matches `:notempty:`.
     */
    #[Override]
    public static function modifyQuery(Builder $query, array $instances, mixed $value, ElementQueryInterface $elementQuery): void
    {
        // GraphQL arguments and params like `[':notempty:']` arrive as one-item lists
        if (is_array($value) && count($value) === 1) {
            $value = reset($value);
        }

        if ($value === 'not :empty:') {
            $value = ':notempty:';
        }

        if (! in_array($value, [':empty:', ':notempty:'], true)) {
            return;
        }

        /** @var self $field */
        $field = reset($instances);
        $ns = $field->handle.'_'.Str::random(5);

        // Alias the block's own rows as `elements` and `elements_sites`, which is where its fields look
        // for their values and the element they belong to.
        $blockHasContent = DB::table(Table::ELEMENTS, 'elements')
            ->join(Table::ELEMENTS_SITES.' as elements_sites', 'elements_sites.elementId', '=', 'elements.id')
            ->whereColumn('elements_sites.id', "elements_sites_$ns.id")
            ->where(function (Builder $query) use ($field, $elementQuery): void {
                $query->whereRaw('1 = 0');

                foreach ($field->getFieldLayout()->getCustomFields() as $blockField) {
                    $query->orWhere(function (Builder $query) use ($blockField, $elementQuery): void {
                        $blockField::modifyQuery($query, [$blockField], ':notempty:', $elementQuery);
                    });
                }
            });

        $exists = DB::table(Table::CONTENTBLOCKS, "contentblocks_$ns")
            ->join(Table::ELEMENTS." as elements_$ns", "elements_$ns.id", '=', "contentblocks_$ns.id")
            ->join(Table::ELEMENTS_OWNERS." as elements_owners_$ns", "elements_owners_$ns.elementId", '=', "contentblocks_$ns.id")
            ->join(Table::ELEMENTS_SITES." as elements_sites_$ns", function (JoinClause $join) use ($ns): void {
                $join->on("elements_sites_$ns.elementId", '=', "contentblocks_$ns.id")
                    ->on("elements_sites_$ns.siteId", '=', 'elements_sites.siteId');
            })
            ->where("contentblocks_$ns.fieldId", $field->id)
            ->whereNull("elements_$ns.draftId")
            // Revisions can still own content blocks that were trashed since
            ->where(fn (Builder $query) => $query
                ->whereNull("elements_$ns.dateDeleted")
                ->orWhereNotNull('elements.revisionId'))
            ->whereColumn("elements_owners_$ns.ownerId", 'elements.id')
            ->whereExists($blockHasContent);

        if ($value === ':empty:') {
            $query->whereNotExists($exists);
        } else {
            $query->whereExists($exists);
        }
    }

    /**
     * @var string The field’s view mode
     *
     * @phpstan-var self::VIEW_MODE_*
     */
    public string $viewMode = self::VIEW_MODE_GROUPED;

    private FieldLayout $_fieldLayout;

    /**
     * @see contentBlockManager()
     */
    private NestedElementManager $_contentBlockManager;

    private function contentBlockManager(): NestedElementManager
    {
        $this->_contentBlockManager ??= new NestedElementManager(
            ContentBlockElement::class,
            fn (ElementInterface $owner): ContentBlockQuery => $this->createContentBlockQuery($owner),
            [
                'field' => $this,
                'criteria' => [
                    'fieldId' => $this->id,
                ],
                'propagationMethod' => PropagationMethod::All,
                'valueGetter' => fn (ElementInterface $owner) => ElementCollection::make([
                    $owner->getFieldValue($this->handle),
                ]),
            ],
        );

        return $this->_contentBlockManager;
    }

    #[Override]
    public function getSettings(): array
    {
        $fieldLayout = $this->getFieldLayout();

        return [
            ...parent::getSettings(),
            'fieldLayouts' => [
                $fieldLayout->uid => $fieldLayout->getConfig(),
            ],
        ];
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $layout = $this->getFieldLayout();

        return Ui::make([
            UiField::make(t('Field Layout'))
                ->control(FieldLayoutDesigner::make('fieldLayout')
                    ->elementType(ContentBlockElement::class)
                    ->customizableTabs(false)
                    ->value([
                        'uid' => $layout->uid,
                        'type' => $layout->type,
                        ...($layout->getConfig() ?? []),
                    ])),
            UiField::make(t('View Mode'))
                ->control(Choice::make('viewMode')
                    ->presentation(ChoicePresentation::Radios)
                    ->options(array_map(fn (array $mode): array => [
                        ...$mode,
                        'thumbnail' => Cp::illustration("images/content-block/{$mode['value']}.svg"),
                    ], [
                        ['label' => t('Grouped'), 'value' => self::VIEW_MODE_GROUPED],
                        ['label' => t('In a pane'), 'value' => self::VIEW_MODE_PANE],
                        ['label' => t('Inline'), 'value' => self::VIEW_MODE_INLINE],
                    ]))
                    ->value($this->viewMode)),
        ]);
    }

    public function afterValidate(?Validator $validator = null): void
    {
        $fieldLayout = $this->getFieldLayout();
        $fieldLayout->validate();

        if (! $this->ensureNoRecursion($this)) {
            $validator?->errors()->add('fieldLayout', t('Including a Content Block field recursively is not allowed.'));
        }
    }

    /** @param list<string> $ancestorUids */
    private function ensureNoRecursion(self $field, array $ancestorUids = []): bool
    {
        if ($field->uid !== null) {
            $ancestorUids[] = $field->uid;
        }

        /** @var CustomFieldElement $layoutElement */
        foreach ($field->getFieldLayout()->getElementsByType(CustomFieldElement::class) as $layoutElement) {
            try {
                $customField = $layoutElement->getField();
            } catch (FieldNotFoundException) {
                // The referenced field may not be saved yet (e.g. this field's own first save),
                // so the raw UUID is all there is to compare against
                if (in_array($layoutElement->getFieldUid(), $ancestorUids, true)) {
                    return false;
                }

                continue;
            }

            if (! $customField instanceof self) {
                continue;
            }

            if (
                ($customField->id !== null && $customField->id === $this->id) ||
                in_array($customField->uid, $ancestorUids, true)
            ) {
                return false;
            }

            if (! $this->ensureNoRecursion($customField, $ancestorUids)) {
                return false;
            }
        }

        return true;
    }

    public function getFieldLayoutProviders(): array
    {
        return [$this];
    }

    public function getUriFormatForElement(NestedElementInterface $element): ?string
    {
        return null;
    }

    public function getRouteForElement(NestedElementInterface $element): mixed
    {
        return null;
    }

    public function getFieldLayout(): FieldLayout
    {
        $this->_fieldLayout ??= new FieldLayout([
            'type' => ContentBlockElement::class,
            'provider' => $this,
        ]);

        return $this->_fieldLayout;
    }

    /**
     * Sets the field layout.
     *
     * @param  FieldLayout|array<string, mixed>|string  $layout
     */
    public function setFieldLayout(FieldLayout|array|string $layout): void
    {
        if (is_string($layout)) {
            $layout = JsonHelper::decode($layout);
        }

        if (is_array($layout)) {
            $layout = Fields::createLayout($layout);
            $layout->type = ContentBlockElement::class;

            // Make sure all the elements have a dateAdded value set
            foreach ($layout->getTabs() as $tab) {
                foreach ($tab->getElements() as $layoutElement) {
                    $layoutElement->dateAdded ??= now();
                }
            }
        }

        $layout->provider = $this;
        $this->_fieldLayout = $layout;
    }

    /**
     * Sets the field layouts.
     *
     * @param  array<string, array<string, mixed>>  $layouts
     */
    public function setFieldLayouts(array $layouts): void
    {
        $config = reset($layouts);
        $layout = Fields::createLayout($config ?: []);
        $layout->uid = array_key_first($layouts);
        $layout->type = ContentBlockElement::class;

        // Make sure all the elements have a dateAdded value set
        foreach ($layout->getTabs() as $tab) {
            foreach ($tab->getElements() as $layoutElement) {
                $layoutElement->dateAdded ??= now();
            }
        }

        $this->setFieldLayout($layout);
    }

    /**
     * Sets the generated fields on the field layout.
     */
    public function setGeneratedFields(mixed $fields): void
    {
        if (! is_array($fields)) {
            $fields = null;
        }

        $this->getFieldLayout()->setGeneratedFields($fields);
    }

    /**
     * Returns the field layout’s UUID.
     */
    public function getFieldLayoutUid(): string
    {
        return $this->getFieldLayout()->uid;
    }

    /**
     * Sets the field layout based on its UUID.
     */
    public function setFieldLayoutUid(string $uid): void
    {
        $layout = Fields::getLayoutByUid($uid);
        if (! $layout) {
            throw new InvalidArgumentException("Invalid field layout UUID: $uid");
        }
        $layout->provider = $this;
        $this->_fieldLayout = $layout;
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

        return $this->contentBlockManager()->getSupportedSiteIds($owner);
    }

    public function canViewElement(NestedElementInterface $element, User $user): bool
    {
        $owner = $element->getOwner();

        return $owner && $user->can('view', $owner);
    }

    public function canSaveElement(NestedElementInterface $element, User $user): bool
    {
        $owner = $element->getOwner();

        if (! $owner) {
            return false;
        }

        if ($user->can('save', $owner)) {
            return true;
        }

        // Check all the owners. Maybe the user can save one of the other ones?
        if (! $owner->getIsRevision()) {
            foreach ($element->getOwners(['revisions' => false]) as $o) {
                if ($o->id !== $owner->id && $user->can('save', $o)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function canDuplicateElement(NestedElementInterface $element, User $user): bool
    {
        return false;
    }

    public function canDeleteElement(NestedElementInterface $element, User $user): bool
    {
        return false;
    }

    public function canDeleteElementForSite(NestedElementInterface $element, User $user): bool
    {
        return false;
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        $control = ContentBlockControl::make($context->path)
            ->viewMode($this->viewMode)
            ->clearable(false);

        if (! $context->value instanceof ContentBlockElement) {
            return $control;
        }

        return $control
            ->ui(app(FieldLayoutCompiler::class)->ui(
                $context->value->getFieldLayout(),
                $context->value,
                $context->ui->nested($context->resolvedPath()),
            ))
            ->value([]);
    }

    /**
     * Moves the errors validation copied from an invalid block, keyed `handle.attribute`, onto the controls the block
     * shows them on.
     */
    #[Override]
    public function uiErrors(ElementInterface $element, array $errors): array
    {
        $blockErrors = [];
        $prefix = "{$this->handle}.";

        foreach ($errors as $key => $messages) {
            if (str_starts_with((string) $key, $prefix)) {
                $blockErrors[substr((string) $key, strlen($prefix))] = $messages;
            }
        }

        if ($blockErrors === [] || ! ($block = $element->getFieldValue($this->handle)) instanceof ContentBlockElement) {
            return $errors;
        }

        foreach (array_keys($blockErrors) as $attribute) {
            unset($errors[$prefix.$attribute]);
        }

        return $this->addNestedUiErrors($errors, $block, $blockErrors, $this->handle);
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        return $this->_normalizeValueInternal($value, $element, false);
    }

    #[Override]
    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        return $this->_normalizeValueInternal($value, $element, true);
    }

    private function _normalizeValueInternal(
        mixed $value,
        ?ElementInterface $element,
        bool $fromRequest,
    ): ContentBlockElement {
        if ($value instanceof ContentBlockElement) {
            if ($element) {
                $this->setOwnerOnContentBlockElement($element, $value);
            }

            return $value;
        }

        if ($value instanceof ElementQueryInterface) {
            /** @var ?ContentBlockElement $contentBlock */
            $contentBlock = $value->one();

            if ($contentBlock) {
                $this->setOwnerOnContentBlockElement($element, $contentBlock);

                return $contentBlock;
            }

            return $this->createContentBlockElement($element);
        }

        if ($value === '') {
            return $this->createContentBlockElement($element);
        }

        // Set the initially matched elements if $value is already set, which is the case if there was a validation
        // error or we're loading a revision.
        if ($value === '*') {
            $contentBlock = $this->createContentBlockQuery($element)
                ->drafts(null)
                ->savedDraftsOnly()
                ->status(null)
                ->one();

            if ($contentBlock) {
                $this->setOwnerOnContentBlockElement($element, $contentBlock);

                return $contentBlock;
            }

            return $this->createContentBlockElement($element);
        }

        if ($element && is_array($value)) {
            return $this->_createContentBlockFromSerializedData($value, $element, $fromRequest);
        }

        if (request()->isPreview()) {
            $contentBlock = $this->createContentBlockQuery($element)
                ->withProvisionalDrafts()
                ->one();

            if ($contentBlock) {
                $this->setOwnerOnContentBlockElement($element, $contentBlock);

                return $contentBlock;
            }

            return $this->createContentBlockElement($element);
        }

        $handle = sprintf('content-block:%s', $this->layoutElement?->getOriginalHandle() ?? $this->handle);
        if ($element->hasEagerLoadedElements($handle)) {
            /** @phpstan-ignore-next-line */
            return $element->getEagerLoadedElements($handle)->first() ?? $this->createContentBlockElement($element);
        }

        if (isset($element->elementQueryResult) && count($element->elementQueryResult) > 1) {
            /** @var ElementInterface[] $sameSiteElements */
            $sameSiteElements = Collection::make($element->elementQueryResult)
                ->filter(fn (ElementInterface $e): bool => $e->siteId === $element->siteId)
                ->all();

            if (count($sameSiteElements) > 1) {
                $query = ContentBlockElement::find()
                    ->fieldId($this->id)
                    ->owner($sameSiteElements)
                    ->indexBy('ownerId');

                // If the owner element is a revision, allow revision content blocks to be returned as
                // well (see https://github.com/craftcms/cms/pull/18161) -- as well as trashed/canonical
                // ones, since a nested content block isn't necessarily forked into its own revision row
                // just because its owner was revisioned (it may still be the canonical row, merely
                // relinked to the revision-owned owner). This mirrors the single-owner code path in
                // createContentBlockQuery(). (see https://github.com/craftcms/cms/issues/19543)
                if ($element->getIsRevision()) {
                    $query->revisions(null)->trashed(null);
                }

                $contentBlocks = $query->get();

                foreach ($sameSiteElements as $e) {
                    $contentBlock = $contentBlocks[$e->id] ?? null;
                    $e->setEagerLoadedElements($handle, $contentBlock ? [$contentBlock] : [], new EagerLoadPlan(
                        handle: $handle,
                    ));
                }

                // a clone isn't among the queried elements, so the batch load won't have set its content block
                $eagerLoadedContentBlocks = $element->getEagerLoadedElements($handle);
                if ($eagerLoadedContentBlocks !== null) {
                    /** @phpstan-ignore-next-line */
                    return $eagerLoadedContentBlocks->first() ?? $this->createContentBlockElement($element);
                }
            }
        }

        $contentBlock = $this->createContentBlockQuery($element)->one();

        if ($contentBlock) {
            $this->setOwnerOnContentBlockElement($element, $contentBlock);

            return $contentBlock;
        }

        return $this->createContentBlockElement($element);
    }

    private function createContentBlockElement(?ElementInterface $owner): ContentBlockElement
    {
        /** @var ContentBlockElement */
        return Elements::createElement([
            'type' => ContentBlockElement::class,
            'siteId' => $owner->siteId,
            'owner' => $owner,
            'fieldId' => $this->id,
        ]);
    }

    private function createContentBlockQuery(?ElementInterface $owner): ContentBlockQuery
    {
        $query = ContentBlockElement::find();

        // Existing element?
        if ($owner?->id) {
            $query
                ->owner($owner)
                ->excludeEagerLoadCriteria(['ownerId', 'primaryOwnerId']);

            // If the owner is a revision, allow revision elements to be returned as well. (Set before the query is
            // prepared, as its revision and trashed conditions are in place by the time beforeQuery() callbacks run.)
            if ($owner->getIsRevision()) {
                $query
                    ->revisions(null)
                    ->trashed(null);
            }

            $query->beforeQuery(function (ContentBlockQuery $query): void {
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

    private function setOwnerOnContentBlockElement(ElementInterface $owner, ContentBlockElement $contentBlock): void
    {
        $contentBlock->setOwner($owner);
        if ($owner->id === $contentBlock->getPrimaryOwnerId()) {
            $contentBlock->setPrimaryOwner($owner);
        }
    }

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        /** @var ContentBlockElement $value */
        if (! $value->id) {
            return null;
        }

        return [
            'fields' => $value->getSerializedFieldValues(),
        ];
    }

    /**
     * Exports the block's custom field values under `fields`, the shape Import reads.
     *
     * @return array{fields: array<string, mixed>}|null
     */
    #[Override]
    public function serializeValueForExport(mixed $value, ElementInterface $element, array $settings = []): ?array
    {
        /** @var ContentBlockElement $value */
        if (! $value->id) {
            return null;
        }

        return ['fields' => ElementExportSource::fieldValues($value, ExportColumn::sensitiveDataMask($settings), ExportColumn::isCraftFormat($settings))];
    }

    #[Override]
    public function serializeValueForDb(mixed $value, ElementInterface $element): mixed
    {
        /** @var ContentBlockElement $value */
        if (! $value->id) {
            return null;
        }

        return [
            'fields' => $value->getSerializedFieldValuesForDb(),
        ];
    }

    #[Override]
    public function copyValue(ElementInterface $from, ElementInterface $to): void
    {
        // We'll do it later from afterElementPropagate()
    }

    #[Override]
    public function getIsTranslatable(?ElementInterface $element): bool
    {
        return $this->contentBlockManager()->getIsTranslatable($element);
    }

    #[Override]
    public function showStatus(): bool
    {
        return false;
    }

    #[Override]
    public function useFieldset(): bool
    {
        return $this->viewMode !== self::VIEW_MODE_INLINE;
    }

    /** @return list<\Closure> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        if (! $element->ruleset->inScenarios(ElementRules::SCENARIO_ESSENTIALS, ElementRules::SCENARIO_DEFAULT, ElementRules::SCENARIO_LIVE)) {
            return [];
        }

        return [
            fn (string $attribute, ContentBlockElement $value) => $this->validateContentBlock($element, $value),
        ];
    }

    private function validateContentBlock(ElementInterface $element, ContentBlockElement $value): void
    {
        $value->setOwner($element);

        if ($element->ruleset->inScenarios(ElementRules::SCENARIO_ESSENTIALS, ElementRules::SCENARIO_LIVE)) {
            $value->ruleset->useScenario($element->ruleset->getScenario());
        }

        if (! $value->validate()) {
            // Merge errors from the ContentBlockElement onto the parent element
            // We need to use the Laravel MessageBag directly since Element uses Laravel validation
            foreach ($value->errors()->getMessages() as $attribute => $errors) {
                foreach ($errors as $error) {
                    $element->errors()->add("$this->handle.$attribute", $error);
                }
            }

            if ($value->id) {
                $element->addInvalidNestedElementIds([$value->id]);
            }
        }
    }

    #[Override]
    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        return $this->contentBlockManager()->getSearchKeywords($element);
    }

    /** @return array{name:string, type:Type, resolve:string, complexity:callable} */
    #[Override]
    public function getContentGqlType(): array
    {
        return [
            'name' => $this->handle,
            'type' => ContentBlockGenerator::generateType($this),
            'resolve' => ContentBlockResolver::class.'::resolve',
            'complexity' => Gql::eagerLoadComplexity(),
        ];
    }

    #[Override]
    public function getContentGqlMutationArgumentType(): Type
    {
        return ContentBlockInputType::getType($this);
    }

    // Events
    // -------------------------------------------------------------------------

    #[Override]
    public function afterSave(bool $isNew): void
    {
        Fields::saveLayout($this->getFieldLayout(), false);
        parent::afterSave($isNew);
    }

    #[Override]
    public function afterElementPropagate(ElementInterface $element, bool $isNew): void
    {
        $this->contentBlockManager()->maintainNestedElements($element, $isNew);
        parent::afterElementPropagate($element, $isNew);
    }

    #[Override]
    public function beforeElementDelete(ElementInterface $element): bool
    {
        if (! parent::beforeElementDelete($element)) {
            return false;
        }

        // Delete any entries that primarily belong to this element
        $this->contentBlockManager()->deleteNestedElements($element, $element->hardDelete);

        return true;
    }

    #[Override]
    public function beforeElementDeleteForSite(ElementInterface $element): bool
    {
        /** @var ContentBlockElement[] $contentBlocks */
        $contentBlocks = ContentBlockElement::find()
            ->primaryOwner($element)
            ->status(null)
            ->all();

        Elements::deleteElementsForSite($contentBlocks);

        return true;
    }

    #[Override]
    public function afterElementRestore(ElementInterface $element): void
    {
        // Also restore any entries for this element
        $this->contentBlockManager()->restoreNestedElements($element);

        parent::afterElementRestore($element);
    }

    /**
     * Creates an array of entries based on the given serialized data.
     *
     * @param  array<string, mixed>  $value  The raw field value
     * @param  ElementInterface  $element  The element the field is associated with
     * @param  bool  $fromRequest  Whether the data came from the request post data
     */
    private function _createContentBlockFromSerializedData(
        array $value,
        ElementInterface $element,
        bool $fromRequest,
    ): ContentBlockElement {
        // Get the old content block
        if ($element->id) {
            /** @var ContentBlockElement $contentBlock */
            $contentBlock = $this->createContentBlockQuery($element)->one();
        }

        $fieldNamespace = $element->getFieldParamNamespace();
        $baseFieldNamespace = $fieldNamespace ? "$fieldNamespace.$this->handle" : null;

        // Existing content block?
        if (isset($contentBlock)) {
            // Is this a derivative element, and does the content block primarily belong to the canonical?
            if (
                $element->getIsDerivative() &&
                ! $contentBlock->getIsDraft() &&
                $contentBlock->getPrimaryOwnerId() === $element->getCanonicalId() &&
                // this is so that extra drafts don't get created for matrix in matrix scenario
                // where both are set to inline-editable blocks view mode
                (
                    app()->runningInConsole() ||
                    request()->actionSegments() !== ['elements', 'update-field-layout']
                )
            ) {
                // Duplicate it as a draft. (We'll drop its draft status from NestedElementManager::saveNestedElements().)
                $contentBlock = app(Drafts::class)->createDraft($contentBlock, craftAuth()->id(), null, null, [
                    'canonicalId' => $contentBlock->id,
                    'primaryOwnerId' => $element->id,
                    'owner' => $element,
                    'siteId' => $element->siteId,
                    'propagating' => false,
                    'markAsSaved' => false,
                ]);
            }

            $contentBlock->forceSave = true;
        } else {
            $contentBlock = $this->createContentBlockElement($element);
        }

        // Set the content post location on the content block if we can
        if ($baseFieldNamespace) {
            $contentBlock->setFieldParamNamespace("$baseFieldNamespace.fields");
        }

        // if the owner is fresh, ensure the content block's content gets propagated to all sites
        if ($element->getIsFresh()) {
            $contentBlock->propagateAll = true;
        }

        if (isset($value['fields'])) {
            if ($fromRequest) {
                // Respect field layout conditions
                ElementHelper::setNestedFieldValuesFromRequest($contentBlock, $value['fields']);
            } else {
                foreach ($value['fields'] as $fieldHandle => $fieldValue) {
                    try {
                        $contentBlock->setFieldValue($fieldHandle, $fieldValue);
                    } catch (InvalidFieldException) {
                    }
                }
            }
        }

        return $contentBlock;
    }

    /**
     * Normalizes value so that it can be imported into a Content Block-type field.
     * The custom field values can be nested under a "fields" key or straight in the top-level array.
     *
     * The value has to be an array; each item in the array represents a field inside this singular nested entry.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function normalizeValueForImport(mixed $value, BaseImporter $importer, ?ElementInterface $rootOwner = null, array $importSettings = []): array
    {
        if (! is_array($value)) {
            return [];
        }

        // Container fields nested in the block belong to the content block element rather than to
        // the element this field is on, so that's the owner their match criteria has to look under.
        // Stays null when there's no block yet, so those fields skip matching and create new
        // elements.
        $contentBlock = $rootOwner?->id ? $this->createContentBlockQuery($rootOwner)->one() : null;

        return $this->normalizeNestedEntryForImport($value, $importer, $this->getFieldLayout(), $contentBlock, $importSettings['fields'] ?? []);
    }
}
