<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Conditions\ViewableConditionRule;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Gql\Arguments\Elements\Entry as EntryArguments;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql as GqlService;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\GqlHelper as Gql;
use CraftCms\Cms\Gql\Interfaces\Elements\Entry as EntryInterface;
use CraftCms\Cms\Gql\Resolvers\Elements\Entry as EntryResolver;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\EntrySelect;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Collection;
use Override;

use function CraftCms\Cms\t;

/**
 * Entries represents an Entries field.
 *
 * @phpstan-import-type ArgumentConfig from \GraphQL\Type\Definition\Argument
 *
 * @since 6.0.0
 */
class Entries extends BaseRelationField
{
    /**
     * @var bool Whether to show input sources for sections the user doesn’t have permission to view
     */
    public bool $showUnpermittedSections = false;

    #[Override]
    protected ?string $inputJsClass = 'Craft.EntrySelectInput';

    #[Override]
    public static function displayName(): string
    {
        return t('Entries');
    }

    #[Override]
    public static function icon(): string
    {
        return 'newspaper';
    }

    public static function elementType(): string
    {
        return Entry::class;
    }

    #[Override]
    public static function defaultSelectionLabel(): string
    {
        return t('Add an entry');
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%1$s<\\%3$s>|\\%2$s<int, \\%3$s>', EntryQuery::class, ElementCollection::class, Entry::class);
    }

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        // Default showUnpermittedSections to true for existing Entries fields
        if (isset($config['id']) && ! isset($config['showUnpermittedSections'])) {
            $config['showUnpermittedSections'] = true;
        }

        parent::__construct($config);

        // Add the “Viewable” rule by default
        if (! isset($config['id']) && is_null($this->getSelectionCondition())) {
            $condition = static::createSelectionCondition();
            $condition->getConditionRules()->addRule(new ViewableConditionRule(['value' => true]));
            $this->setSelectionCondition($condition);
        }
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return parent::settingsUi($context)->add(
            UiField::make(t('Show unpermitted sections'))
                ->instructions(t('Whether to show sections that the user doesn’t have permission to view.'))
                ->control(Lightswitch::make('showUnpermittedSections')->value($this->showUnpermittedSections)),
        );
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function inputTemplateVariables(array|ElementQueryInterface|null $value = null, ?ElementInterface $element = null): array
    {
        $variables = parent::inputTemplateVariables($value, $element);

        if ($section = $this->searchSection($element)) {
            $variables['jsSettings']['sectionId'] = $section->id;
        }

        return $variables;
    }

    #[Override]
    protected function selectControl(FieldContext $context): ElementSelect
    {
        $section = $this->searchSection($context->element);

        $canCreate = $section !== null
            && Sections::getPublishableSections()->contains('id', $section->id)
            && Sites::getEditableSiteIdsForSection($section)->contains($this->targetSiteId($context->element));

        return EntrySelect::make($context->path)->createSection($canCreate ? $section : null);
    }

    /**
     * Returns the section the search input can create entries in: the field’s one source’s, when it’s a section.
     *
     * A new entry can’t be relied on to meet a selection condition, so none is offered when the field has one, unless
     * all it asks is that the entry be viewable, which every Entries field asks by default, and which an entry the
     * user creates is.
     */
    private function searchSection(?ElementInterface $element): ?Section
    {
        if (! $this->showSearchInput($element)) {
            return null;
        }

        $rules = $this->getSelectionCondition()?->getConditionRules()->getRules() ?? [];

        foreach ($rules as $rule) {
            if (! $rule instanceof ViewableConditionRule || ! $rule->value) {
                return null;
            }
        }

        /** @var string[] $sources */
        $sources = $this->getInputSources($element);

        if (! preg_match('/^section:(.+)$/', (string) reset($sources), $matches)) {
            return null;
        }

        return Sections::getSectionByUid($matches[1]);
    }

    #[Override]
    public function includeInGqlSchema(GqlSchema $schema): bool
    {
        return Gql::canQueryEntries($schema);
    }

    /**
     * @return array{
     *     name: string|null,
     *     type: Type,
     *     args: array<string, ArgumentConfig|Type>,
     *     resolve: string,
     *     complexity: callable,
     * }
     */
    #[Override]
    public function getContentGqlType(): array
    {
        return [
            'name' => $this->handle,
            'type' => Type::nonNull(Type::listOf(EntryInterface::getType())),
            'args' => [
                ...EntryArguments::getArguments(),
                ...$this->gqlFieldArguments(),
            ],
            'resolve' => EntryResolver::class.'::resolve',
            'complexity' => GqlHelper::relatedArgumentComplexity(GqlService::GRAPHQL_COMPLEXITY_EAGER_LOAD),
        ];
    }

    /** @return array{sectionId:list<int>, typeId:list<int>, editable?:true}|null */
    #[Override]
    public function getEagerLoadingGqlConditions(): ?array
    {
        $allowedEntities = Gql::extractAllowedEntitiesFromSchema();
        $sectionUids = array_flip($allowedEntities['sections'] ?? []);

        if (empty($sectionUids)) {
            return null;
        }

        $sectionIds = [];
        $entryTypeIds = [];

        foreach (Sections::getAllSections() as $section) {
            if (isset($sectionUids[$section->uid])) {
                $sectionIds[] = $section->id;
                array_push(
                    $entryTypeIds,
                    ...array_map(fn (EntryType $entryType): ?int => $entryType->id, $section->getEntryTypes()),
                );
            }
        }

        $conditions = [
            'sectionId' => $sectionIds,
            'typeId' => array_unique($entryTypeIds),
        ];

        // Limit authenticated queries to entries the user can view
        if (Gql::getSchemaUser()) {
            $conditions['editable'] = true;
        }

        return $conditions;
    }

    protected function createSelectionCondition(): ElementCondition
    {
        return Entry::createCondition();
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        $mockup = new Entry;
        $mockup->title = t('Related {type} Title', ['type' => $mockup->displayName()]);
        if ($this->sources === '*') {
            $section = Sections::getAllSections()->first();
        } else {
            $section = Sections::getSectionByUid(str_replace('section:', '', $this->sources[0]));
        }

        if (! $section) {
            // if we don't have a section, let's return a string, cause chipHtml will complain about not being able to get a type
            return $mockup->title.' - '.t('placeholder');
        }

        $mockup->sectionId = $section->id;

        return app(ElementHtml::class)->chipHtml($mockup);
    }

    /** @return list<string>|string|null */
    #[Override]
    public function getInputSources(?ElementInterface $element = null): array|string|null
    {
        if ($this->sources === null) {
            return $this->sources;
        }

        // Enforce the showUnpermittedSections setting
        if (! $this->showUnpermittedSections) {
            // get all the native & custom sources that user has permissions to view
            $permittedSources = ElementSources::getSources(Entry::class)
                ->where('type', '!==', ElementSources::TYPE_HEADING)
                ->pluck('key')
                ->flip()
                ->all();

            // if the field is set to show all the sources
            if ($this->sources === '*') {
                // return all the native & custom sources that user has permissions to view
                return array_keys($permittedSources);
            }

            // otherwise, go through all the selected sources and return ones that user has permissions to view
            return Collection::make((array) $this->sources)
                ->filter(fn ($source): bool => isset($permittedSources[$source]))
                ->values()
                ->all();
        }

        return $this->sources;
    }

    #[Override]
    protected function exportAsAttributes(): array
    {
        return [...parent::exportAsAttributes(), 'slug' => t('Slug'), 'uri' => t('URI')];
    }
}
