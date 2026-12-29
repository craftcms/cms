<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Table;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\events\DefineGqlValidationRulesEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Entries;
use craft\gql\ArgumentManager;
use craft\gql\ArgumentsOnDefinedFields;
use craft\gql\resolvers\elements\Entry as EntryResolver;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\services\Gql;
use craft\test\TestCase;
use RuntimeException;
use yii\base\Event;

/**
 * Tests that `relatedToEntries` criteria only match entries the active schema can read.
 */
class RelationArgumentScopeTest extends TestCase
{
    private EntryType $entryType;
    private Entries $field;
    private Entries $otherField;
    private Section $articles;
    private Section $secret;
    private Entry $article;
    private Entry $secretEntry;

    protected function _before(): void
    {
        parent::_before();

        Craft::$app->getGql()->flushCaches();
        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = false;

        $siteId = Craft::$app->getSites()->getPrimarySite()->id;

        $this->field = new Entries([
            'name' => 'Relation Scope Test Field',
            'handle' => 'relationScopeTestField',
        ]);
        if (!Craft::$app->getFields()->saveField($this->field)) {
            throw new RuntimeException('Could not save field.');
        }

        // A relation field that the entry type’s field layout doesn’t have
        $this->otherField = new Entries([
            'name' => 'Relation Scope Test Other Field',
            'handle' => 'relationScopeTestOtherField',
        ]);
        if (!Craft::$app->getFields()->saveField($this->otherField)) {
            throw new RuntimeException('Could not save field.');
        }

        $this->entryType = new EntryType();
        $this->entryType->name = 'Relation Scope Test Type';
        $this->entryType->handle = 'relationScopeTestType';
        $this->entryType->hasTitleField = true;
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new EntryTitleField(), new CustomField($this->field)]);
        $fieldLayout->setTabs([$tab]);
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->articles = $this->_makeSection('relationScopeTestArticles', $siteId);
        $this->secret = $this->_makeSection('relationScopeTestSecret', $siteId);

        $this->article = $this->_makeEntry($this->articles, 'Article', $siteId);
        $this->secretEntry = $this->_makeEntry($this->secret, 'Secret', $siteId);

        Db::insert(Table::RELATIONS, [
            'fieldId' => $this->field->id,
            'sourceId' => $this->article->id,
            'targetId' => $this->secretEntry->id,
            'sortOrder' => 1,
        ]);
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->articles);
        Craft::$app->getEntries()->deleteSection($this->secret);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->field);
        Craft::$app->getFields()->deleteField($this->otherField);

        parent::_after();
    }

    public function testCriteriaMatchReadableEntries(): void
    {
        self::assertSame([$this->article->id], $this->_queryArticlesRelatedToSecret([
            "sections.{$this->articles->uid}:read",
            "sections.{$this->secret->uid}:read",
        ]));
    }

    public function testCriteriaIgnoreEntriesOutsideTheSchema(): void
    {
        self::assertSame([], $this->_queryArticlesRelatedToSecret([
            "sections.{$this->articles->uid}:read",
        ]));
    }

    /**
     * Tests that a relation field that wasn’t eager-loaded, such as on a mutation’s result, only returns entries
     * the schema can read as well.
     */
    public function testFieldsThatArentEagerLoadedOnlyReturnReadableEntries(): void
    {
        self::assertEquals([$this->secretEntry->id], $this->_resolveRelatedEntryIds([
            "sections.{$this->articles->uid}:read",
            "sections.{$this->secret->uid}:read",
        ]));

        self::assertEquals([], $this->_resolveRelatedEntryIds([
            "sections.{$this->articles->uid}:read",
        ]));
    }

    /**
     * Tests that arguments GraphQL can’t validate are refused. The entry type defines the field, but the entry
     * interface it’s selected on doesn’t.
     */
    #[DataProvider('unvalidatedArgumentsProvider')]
    public function testUnvalidatedArgumentsAreRefused(string $selection): void
    {
        $response = $this->_queryArticles($selection);

        self::assertArrayNotHasKey('data', $response);
        self::assertStringContainsString('can’t have arguments', (string) ($response['errors'][0]['message'] ?? ''));
    }

    public static function unvalidatedArgumentsProvider(): array
    {
        return [
            'on a field the type doesn’t define' => [
                'relationScopeTestField(relatedToEntries: { a: { andWhere: "not valid SQL (" } }) { id }',
            ],
            'within a field the type doesn’t define' => [
                'relationScopeTestField { children(andWhere: "not valid SQL (") { id } }',
            ],
            // `prev` isn’t eager-loaded, so the fields within it get a condition builder of their own
            'within a field that isn’t eager-loaded' => [
                'prev { relationScopeTestField { children(andWhere: "not valid SQL (") { id } } }',
            ],
        ];
    }

    public function testFieldsOutsideTheTypeStillResolveWithoutArguments(): void
    {
        $response = $this->_queryArticles('relationScopeTestField { id }');

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertEquals([
            ['id' => $this->article->id, 'relationScopeTestField' => [['id' => $this->secretEntry->id]]],
        ], $response['data']['entries']);
    }

    /**
     * Tests that fields an object type doesn’t define are still skipped, along with the fields within them. The
     * schema can’t read any volumes, so its `Query` type doesn’t define `assets`.
     */
    public function testFieldsThatObjectTypesDontDefineAreSkipped(): void
    {
        $response = $this->_queryArticles('title', 'assets(limit: 1) { url(width: 100) }');

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertSame(['entries'], array_keys($response['data']));
    }

    /**
     * Tests that the condition builder drops the arguments of a field an object type doesn’t define. GraphQL doesn’t
     * resolve the field, so its arguments aren’t refused, but the condition builder still finds the field by its
     * handle and builds an eager-loading plan for it.
     *
     * The plan’s criteria are never applied, as no entry’s field layout has the field, and relation criteria only
     * keep the keys their input type defines. The `orderBy` argument is what shows that the arguments are dropped:
     * the condition builder prepares the arguments of every plan it builds, which fails for an unsafe `orderBy`.
     *
     * The criteria are in an object rather than a list, as GraphQL throws a `TypeError` for a list whose type it
     * doesn’t know.
     */
    public function testArgumentsOnFieldsThatObjectTypesDontDefineAreIgnored(): void
    {
        $response = $this->_queryArticles(<<<'GQL'
... on relationScopeTestType_Entry {
  relationScopeTestOtherField(relatedToEntries: { a: { andWhere: "not valid SQL (" } }, orderBy: "not valid SQL (") {
    children(andWhere: "not valid SQL (") { id }
  }
}
GQL);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertEquals([['id' => $this->article->id]], $response['data']['entries']);
    }

    /**
     * Tests that an argument GraphQL can’t validate doesn’t reach a query without the validation rule that refuses
     * it, which the `defineGqlValidationRules` event can remove.
     *
     * The condition builder drops the argument, as the entry interface doesn’t define the field, so the field is
     * eager-loaded as if the argument weren’t there. The entry type does define the argument, so GraphQL passes it
     * to the field’s resolver, without the criteria key its input type doesn’t define, and the resolver returns the
     * eager-loaded entry.
     */
    public function testUnvalidatedArgumentsAreIgnoredWithoutTheValidationRule(): void
    {
        $response = $this->_queryArticlesWithoutArgumentRule('relationScopeTestField(relatedToEntries: { a: { andWhere: "1=0" } }) { id }');

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertEquals([
            ['id' => $this->article->id, 'relationScopeTestField' => [['id' => $this->secretEntry->id]]],
        ], $response['data']['entries']);
    }

    /**
     * Tests that the condition builder drops the arguments of the fields within a field GraphQL can’t validate,
     * without the validation rule that refuses them.
     *
     * The entry type doesn’t define `andWhere` for the field, so GraphQL doesn’t pass it to the field’s resolver.
     * If the condition builder kept it, eager loading would fail, as element queries don’t have an `andWhere`
     * property.
     */
    public function testUnvalidatedNestedArgumentsAreIgnoredWithoutTheValidationRule(): void
    {
        // The nested field is only eager-loaded if the secret entry is related to something
        $this->_relateSecretEntryToArticle();

        $response = $this->_queryArticlesWithoutArgumentRule('relationScopeTestField { id relationScopeTestField(andWhere: "1=0") { id } }');

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertEquals([
            [
                'id' => $this->article->id,
                'relationScopeTestField' => [
                    ['id' => $this->secretEntry->id, 'relationScopeTestField' => [['id' => $this->article->id]]],
                ],
            ],
        ], $response['data']['entries']);
    }

    /**
     * Tests that GraphQL validates the arguments of a field selected on a type that defines it, so relation
     * criteria can only have the keys their input type defines.
     */
    #[DataProvider('undefinedCriteriaProvider')]
    public function testCriteriaOnDefinedFieldsAreValidated(string $query, array $variables): void
    {
        $schema = new GqlSchema([
            'name' => 'Relation Scope Test Schema',
            'scope' => [
                "sections.{$this->articles->uid}:read",
                "sections.{$this->secret->uid}:read",
            ],
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);

        $response = Craft::$app->getGql()->executeQuery($schema, $query, $variables);

        self::assertNull($response['data'] ?? null);
        self::assertStringContainsString('andWhere', (string) ($response['errors'][0]['message'] ?? ''));
    }

    public static function undefinedCriteriaProvider(): array
    {
        return [
            'in the query' => [
                '{ entries { ... on relationScopeTestType_Entry { relationScopeTestField(relatedToEntries: [{ andWhere: "not valid SQL (" }]) { id } } } }',
                [],
            ],
            'in a variable' => [
                'query($criteria: [EntryRelationCriteriaInput]) { entries { ... on relationScopeTestType_Entry { relationScopeTestField(relatedToEntries: $criteria) { id } } } }',
                ['criteria' => [['andWhere' => 'not valid SQL (']]],
            ],
        ];
    }

    public function testArgumentsOnDefinedFieldsStillApply(): void
    {
        $response = $this->_queryArticles(<<<GQL
... on relationScopeTestType_Entry {
  matching: relationScopeTestField(id: {$this->secretEntry->id}) { id }
  other: relationScopeTestField(id: {$this->article->id}) { id }
}
GQL);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertEquals([
            ['id' => $this->article->id, 'matching' => [['id' => $this->secretEntry->id]], 'other' => []],
        ], $response['data']['entries']);
    }

    /**
     * Tests that arguments still apply to fields within fields, when each is selected within a named fragment on a
     * type that defines it.
     */
    public function testNestedArgumentsOnDefinedFieldsStillApply(): void
    {
        $this->_relateSecretEntryToArticle();

        $response = $this->_queryArticles('...articleFields', '', <<<GQL
fragment articleFields on relationScopeTestType_Entry {
  matching: relationScopeTestField(id: {$this->secretEntry->id}) {
    id
    ...relatedFields
  }
  other: relationScopeTestField(id: {$this->article->id}) { id }
}

fragment relatedFields on relationScopeTestType_Entry {
  matching: relationScopeTestField(id: {$this->article->id}) { id }
  other: relationScopeTestField(id: {$this->secretEntry->id}) { id }
}
GQL);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertEquals([
            [
                'id' => $this->article->id,
                'matching' => [
                    ['id' => $this->secretEntry->id, 'matching' => [['id' => $this->article->id]], 'other' => []],
                ],
                'other' => [],
            ],
        ], $response['data']['entries']);
    }

    public function testCriteriaCantCallQueryBuilderMethods(): void
    {
        Craft::$app->getGql()->setActiveSchema(new GqlSchema([
            'name' => 'Relation Scope Test Schema',
            'scope' => [
                "sections.{$this->articles->uid}:read",
                "sections.{$this->secret->uid}:read",
            ],
        ]));

        // The handler only passes the criteria that the relation's input type defines to the resolver
        $arguments = (new ArgumentManager())->prepareArguments([
            'relatedToEntries' => [['andWhere' => 'not valid SQL (', 'section' => 'relationScopeTestSecret']],
        ]);

        self::assertEquals(['and', ['element' => Entry::find()->sectionId($this->secret->id)->ids()]], $arguments['relatedTo']);
    }

    /**
     * Runs a query for the articles with the given selection, on a schema that can read both sections.
     */
    private function _queryArticles(string $selection, string $rootSelection = '', string $fragments = ''): array
    {
        $schema = new GqlSchema([
            'name' => 'Relation Scope Test Schema',
            'scope' => [
                "sections.{$this->articles->uid}:read",
                "sections.{$this->secret->uid}:read",
            ],
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);

        return Craft::$app->getGql()->executeQuery($schema, "{ entries(section: \"relationScopeTestArticles\") { id $selection } $rootSelection } $fragments");
    }

    /**
     * Runs a query for the articles with the given selection, without the validation rule that refuses arguments
     * GraphQL can’t validate.
     */
    private function _queryArticlesWithoutArgumentRule(string $selection): array
    {
        $callback = function (DefineGqlValidationRulesEvent $event): void {
            unset($event->validationRules[ArgumentsOnDefinedFields::class]);
        };

        Event::on(Gql::class, Gql::EVENT_DEFINE_GQL_VALIDATION_RULES, $callback);

        try {
            return $this->_queryArticles($selection);
        } finally {
            Event::off(Gql::class, Gql::EVENT_DEFINE_GQL_VALIDATION_RULES, $callback);
        }
    }

    /**
     * Resolves the article’s relation field without eager-loading it, and returns the IDs of the entries it returns.
     *
     * @param string[] $scope
     * @return int[]
     */
    private function _resolveRelatedEntryIds(array $scope): array
    {
        Craft::$app->getGql()->setActiveSchema(new GqlSchema([
            'name' => 'Relation Scope Test Schema',
            'scope' => $scope,
        ]));

        $article = Entry::find()->id($this->article->id)->status(null)->one();
        $article->setFieldValue($this->field->handle, [$this->secretEntry->id]);

        return EntryResolver::prepareQuery($article, [], $this->field->handle)->ids();
    }

    /**
     * Relates the secret entry back to the article, so the article’s related entry has a related entry of its own.
     */
    private function _relateSecretEntryToArticle(): void
    {
        Db::insert(Table::RELATIONS, [
            'fieldId' => $this->field->id,
            'sourceId' => $this->secretEntry->id,
            'targetId' => $this->article->id,
            'sortOrder' => 1,
        ]);
    }

    /**
     * @param string[] $scope
     * @return int[]
     */
    private function _queryArticlesRelatedToSecret(array $scope): array
    {
        $schema = new GqlSchema([
            'name' => 'Relation Scope Test Schema',
            'scope' => $scope,
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);

        $response = Craft::$app->getGql()->executeQuery($schema, <<<GQL
{
  entries(section: "relationScopeTestArticles", relatedToEntries: [{ section: "relationScopeTestSecret" }]) {
    id
  }
}
GQL);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));

        return array_map(fn (array $entry): int => (int)$entry['id'], $response['data']['entries']);
    }

    private function _makeSection(string $handle, int $siteId): Section
    {
        $section = new Section();
        $section->name = $handle;
        $section->handle = $handle;
        $section->type = Section::TYPE_CHANNEL;
        $section->enableVersioning = false;
        $section->propagationMethod = PropagationMethod::All;
        $section->setEntryTypes([$this->entryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $siteId,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);

        if (!Craft::$app->getEntries()->saveSection($section)) {
            throw new RuntimeException("Could not save section \"$handle\".");
        }

        return $section;
    }

    private function _makeEntry(Section $section, string $title, int $siteId): Entry
    {
        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $this->entryType->id;
        $entry->title = $title;
        $entry->siteId = $siteId;

        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException("Could not save entry \"$title\".");
        }

        return $entry;
    }
}
