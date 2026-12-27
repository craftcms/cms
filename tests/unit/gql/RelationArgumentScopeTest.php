<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Craft;
use craft\db\Table;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Entries;
use craft\gql\ArgumentManager;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use RuntimeException;

/**
 * Tests that `relatedToEntries` criteria only match entries the active schema can read.
 */
class RelationArgumentScopeTest extends TestCase
{
    private EntryType $entryType;
    private Entries $field;
    private Section $articles;
    private Section $secret;
    private Entry $article;

    protected function _before(): void
    {
        parent::_before();

        Craft::$app->getGql()->flushCaches();
        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = false;

        $siteId = Craft::$app->getSites()->getPrimarySite()->id;

        $this->entryType = new EntryType();
        $this->entryType->name = 'Relation Scope Test Type';
        $this->entryType->handle = 'relationScopeTestType';
        $this->entryType->hasTitleField = true;
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new EntryTitleField()]);
        $fieldLayout->setTabs([$tab]);
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->field = new Entries([
            'name' => 'Relation Scope Test Field',
            'handle' => 'relationScopeTestField',
        ]);
        if (!Craft::$app->getFields()->saveField($this->field)) {
            throw new RuntimeException('Could not save field.');
        }

        $this->articles = $this->_makeSection('relationScopeTestArticles', $siteId);
        $this->secret = $this->_makeSection('relationScopeTestSecret', $siteId);

        $this->article = $this->_makeEntry($this->articles, 'Article', $siteId);
        $secretEntry = $this->_makeEntry($this->secret, 'Secret', $siteId);

        Db::insert(Table::RELATIONS, [
            'fieldId' => $this->field->id,
            'sourceId' => $this->article->id,
            'targetId' => $secretEntry->id,
            'sortOrder' => 1,
        ]);
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->articles);
        Craft::$app->getEntries()->deleteSection($this->secret);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->field);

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

    public function testCriteriaCantCallQueryBuilderMethods(): void
    {
        $schema = new GqlSchema([
            'name' => 'Relation Scope Test Schema',
            'scope' => [
                "sections.{$this->articles->uid}:read",
                "sections.{$this->secret->uid}:read",
            ],
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);

        // The field isn’t in the entry type’s field layout, so the schema doesn’t define it and GraphQL doesn’t
        // validate its arguments
        $response = Craft::$app->getGql()->executeQuery($schema, <<<GQL
{
  entries(section: "relationScopeTestArticles") {
    relationScopeTestField(relatedToEntries: { a: { andWhere: "not valid SQL (", section: "relationScopeTestSecret" } }) {
      id
    }
  }
}
GQL);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));

        // The handler only passes the criteria that the relation's input type defines to the resolver
        $arguments = (new ArgumentManager())->prepareArguments([
            'relatedToEntries' => [['andWhere' => 'not valid SQL (', 'section' => 'relationScopeTestSecret']],
        ]);

        self::assertEquals(['and', ['element' => Entry::find()->sectionId($this->secret->id)->ids()]], $arguments['relatedTo']);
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
