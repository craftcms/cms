<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Craft;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Entries;
use craft\fields\Table;
use craft\helpers\Gql;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use RuntimeException;
use yii\base\Event;

/**
 * Tests that `_count` fields count a relation field’s elements without changing a list of them
 * that’s selected alongside, whether that list is limited or aliased.
 */
class ElementCountTest extends TestCase
{
    private Entries $field;
    private EntryType $entryType;
    private Section $section;
    private Entry $source;
    /** @var Entry[] */
    private array $targets = [];

    protected function _before(): void
    {
        parent::_before();

        Craft::$app->getGql()->flushCaches();
        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = false;

        $siteId = Craft::$app->getSites()->getPrimarySite()->id;

        $this->field = new Entries([
            'name' => 'Count Test Related',
            'handle' => 'countTestRelated',
        ]);
        if (!Craft::$app->getFields()->saveField($this->field)) {
            throw new RuntimeException('Could not save field.');
        }

        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new EntryTitleField(), new CustomField($this->field)]);
        $fieldLayout->setTabs([$tab]);

        $this->entryType = new EntryType();
        $this->entryType->name = 'Count Test Type';
        $this->entryType->handle = 'countTestType';
        $this->entryType->hasTitleField = true;
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->section = new Section();
        $this->section->name = 'Count Test Section';
        $this->section->handle = 'countTestSection';
        $this->section->type = Section::TYPE_CHANNEL;
        $this->section->enableVersioning = false;
        $this->section->propagationMethod = PropagationMethod::All;
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $siteId,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }

        $this->targets = [];
        for ($i = 1; $i <= 3; $i++) {
            $this->targets[] = $this->_makeEntry("Target $i", $siteId);
        }

        $this->source = $this->_makeEntry('Source', $siteId, array_map(fn (Entry $entry): ?int => $entry->id, $this->targets));
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->field);

        parent::_after();
    }

    /**
     * @dataProvider countDataProvider
     */
    public function testCountAlongsideList(string $selection, string $listKey, int $listLength): void
    {
        $gql = Craft::$app->getGql();
        $schema = $gql->getPublicSchema() ?? throw new RuntimeException('No public schema.');
        $schema->scope = ["sections.{$this->section->uid}:read"];
        $gql->setActiveSchema($schema);

        $query = sprintf('{ entry(id: %d) { ... on countTestType_Entry { %s } } }', $this->source->id, $selection);
        $response = $gql->executeQuery($schema, $query);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));

        $targetIds = array_map(fn (Entry $entry): array => ['id' => (string)$entry->id], $this->targets);

        self::assertSame([
            $listKey => array_slice($targetIds, 0, $listLength),
            '_count' => 3,
        ], $response['data']['entry']);
    }

    public function testMutationLimitsRelatedEntriesWithoutLimitingTheirCount(): void
    {
        Craft::$app->getSearch()->indexElementAttributes($this->targets[0]);
        $config = Craft::$app->getConfig()->getGeneral();
        $previousLimit = $config->maxGraphqlResults;
        $config->maxGraphqlResults = 2;
        try {
            $response = Craft::$app->getGql()->executeQuery(Gql::createFullAccessSchema(), <<<GRAPHQL
mutation (\$limit: Int, \$target: QueryArgument!) {
  saved: save_countTestSection_countTestType_Entry(id: {$this->source->id}, title: "Updated") {
    countTestRelated(limit: \$limit) { id }
    selected: countTestRelated(id: [\$target]) { id }
    none: countTestRelated(limit: 0) { id }
    negative: countTestRelated(limit: -1) { id }
    unrelated: countTestRelated(relatedToEntries: {id: {$this->targets[0]->id}}) { id }
    matches: countTestRelated(search: "arget 1", searchTermOptions: {subLeft: true}) { id }
    _count(field: "countTestRelated")
  }
}
GRAPHQL, ['target' => $this->targets[2]->id], debugMode: true);
        } finally {
            $config->maxGraphqlResults = $previousLimit;
        }

        self::assertArrayNotHasKey('errors', $response, print_r($response['errors'] ?? [], true));
        self::assertCount(2, $response['data']['saved']['countTestRelated']);
        self::assertSame([['id' => (string)$this->targets[2]->id]], $response['data']['saved']['selected']);
        self::assertSame([], $response['data']['saved']['none']);
        self::assertSame([], $response['data']['saved']['negative']);
        self::assertSame([], $response['data']['saved']['unrelated']);
        self::assertSame([['id' => (string)$this->targets[0]->id]], $response['data']['saved']['matches']);
        self::assertSame(3, $response['data']['saved']['_count']);
    }

    public function testCustomHistoryFieldsInMutation(): void
    {
        $table = new Table([
            'name' => 'Revisions',
            'handle' => 'revisions',
            'columns' => ['col1' => ['heading' => 'Note', 'handle' => 'note', 'type' => 'singleline']],
        ]);
        self::assertTrue(Craft::$app->getFields()->saveField($table));
        $layout = $this->entryType->getFieldLayout();
        $tab = $layout->getTabs()[0];
        $tab->setElements([...$tab->getElements(), new CustomField($table)]);
        $layout->setGeneratedFields([['handle' => 'drafts', 'template' => 'Draft text']]);
        $this->entryType->setFieldLayout($layout);
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($this->entryType));
        Craft::$app->getEntries()->reset();
        Craft::$app->getFields()->reset();
        Craft::$app->getGql()->flushCaches();
        $response = Craft::$app->getGql()->executeQuery(Gql::createFullAccessSchema(), <<<GRAPHQL
mutation {
  saved: save_countTestSection_countTestType_Entry(id: {$this->source->id}, title: "Updated", revisions: [{note: "First"}]) {
    drafts
    revisions { note }
  }
}
GRAPHQL, debugMode: true);
        self::assertArrayNotHasKey('errors', $response, print_r($response['errors'] ?? [], true));
        self::assertSame('Draft text', $response['data']['saved']['drafts']);
        self::assertSame([['note' => 'First']], $response['data']['saved']['revisions']);
    }

    public function testOverlappingDraftSelectionsInMutation(): void
    {
        $draft = Craft::$app->getDrafts()->createDraft($this->targets[0]);
        $nextDraft = Craft::$app->getDrafts()->createDraft($this->targets[2]);
        $response = Craft::$app->getGql()->executeQuery(Gql::createFullAccessSchema(), <<<GRAPHQL
mutation {
  saved: save_countTestSection_countTestType_Entry(id: {$this->source->id}, title: "Updated") {
    next(section: "countTestSection") { id drafts { id } }
    title: countTestRelated(limit: 1) { id }
    parent: countTestRelated(id: -1) { id }
    actualParent: parent { id }
    countTestRelated(limit: 1) {
      ... on countTestType_Entry { drafts { revisions { id } } }
      drafts { id }
    }
  }
}
GRAPHQL, debugMode: true);
        self::assertArrayNotHasKey('errors', $response, print_r($response['errors'] ?? [], true));
        $result = $response['data']['saved']['countTestRelated'][0]['drafts'][0];
        self::assertSame([['id' => (string)$this->targets[0]->id]], $response['data']['saved']['title']);
        self::assertSame([], $response['data']['saved']['parent']);
        self::assertNull($response['data']['saved']['actualParent']);
        self::assertSame((string)$draft->id, $result['id']);
        self::assertSame((string)$this->targets[2]->id, $response['data']['saved']['next']['id']);
        self::assertSame([['id' => (string)$nextDraft->id]], $response['data']['saved']['next']['drafts']);
        self::assertSame([], $result['revisions']);
    }

    public function testStructureRelationsInMutation(): void
    {
        $this->section->enableVersioning = true;
        $this->section->type = Section::TYPE_STRUCTURE;
        self::assertTrue(Craft::$app->getEntries()->saveSection($this->section));
        $structures = Craft::$app->getStructures();
        Craft::$app->getEntries()->reset();
        $id = Craft::$app->getEntries()->getSectionById($this->section->id)->structureId;
        self::assertTrue($structures->appendToRoot($id, $this->source));
        self::assertTrue($structures->append($id, $this->targets[0], $this->source));
        self::assertTrue($structures->append($id, $this->targets[1], $this->source));

        $response = Craft::$app->getGql()->executeQuery(Gql::createFullAccessSchema(), <<<GRAPHQL
mutation {
  saved: save_countTestSection_countTestType_Entry(id: {$this->source->id}, title: "Updated") {
    children(orderBy: "title desc") { title }
    first: descendants(orderBy: "title asc", limit: 1) { title }
    last: descendants(orderBy: "title desc", limit: 1) { title }
    one: currentRevision { ... on countTestType_Entry { countTestRelated(limit: 1) { id } } }
    two: currentRevision { ... on countTestType_Entry { countTestRelated(limit: 2) { id } } }
  }
  child: save_countTestSection_countTestType_Entry(id: {$this->targets[0]->id}, title: "Child") {
    actual: parent { id children(limit: 1) { id } }
    both: parent { children(limit: 2) { id } }
    missing: parent(id: -1) { id }
  }
}
GRAPHQL, debugMode: true);
        self::assertArrayNotHasKey('errors', $response, print_r($response['errors'] ?? [], true));
        self::assertCount(1, $response['data']['child']['actual']['children']);
        self::assertCount(2, $response['data']['child']['both']['children']);
        self::assertSame((string)$this->source->id, $response['data']['child']['actual']['id']);
        self::assertNull($response['data']['child']['missing']);
        self::assertSame([
            'children' => [['title' => 'Target 2'], ['title' => 'Target 1']],
            'first' => [['title' => 'Target 1']],
            'last' => [['title' => 'Target 2']],
            'one' => ['countTestRelated' => [['id' => (string)$this->targets[0]->id]]],
            'two' => ['countTestRelated' => [['id' => (string)$this->targets[0]->id], ['id' => (string)$this->targets[1]->id]]],
        ], $response['data']['saved']);

        $this->source->enabled = false;
        self::assertTrue(Craft::$app->getElements()->saveElement($this->source));
        $response = Craft::$app->getGql()->executeQuery(Gql::createFullAccessSchema(), <<<GRAPHQL
mutation {
  child: save_countTestSection_countTestType_Entry(id: {$this->targets[0]->id}, title: "Child") {
    parent { id }
    live: parent(status: "live") { id }
  }
}
GRAPHQL, debugMode: true);
        self::assertArrayNotHasKey('errors', $response, print_r($response['errors'] ?? [], true));
        self::assertSame(['parent' => ['id' => (string)$this->source->id], 'live' => null], $response['data']['child']);
    }

    public function testRandomOrderInMutation(): void
    {
        $db = Craft::$app->getDb();
        $order = $db->getIsMysql() ? 'rand()' : 'random()';
        $orders = [];
        $capture = function (Event $event) use ($db, &$orders): void {
            $orders[] = $db->getQueryBuilder()->buildOrderBy($event->sender->query->orderBy);
        };
        Event::on(EntryQuery::class, EntryQuery::EVENT_AFTER_PREPARE, $capture);
        try {
            $response = Craft::$app->getGql()->executeQuery(Gql::createFullAccessSchema(), <<<GRAPHQL
mutation {
  saved: save_countTestSection_countTestType_Entry(id: {$this->source->id}, title: "Updated") {
    countTestRelated(orderBy: "$order", limit: 1) { id }
  }
}
GRAPHQL, debugMode: true);
        } finally {
            Event::off(EntryQuery::class, EntryQuery::EVENT_AFTER_PREPARE, $capture);
        }

        self::assertArrayNotHasKey('errors', $response, print_r($response['errors'] ?? [], true));
        self::assertCount(1, $response['data']['saved']['countTestRelated']);
        self::assertStringContainsString("order by $order", strtolower(implode("\n", $orders)));
    }

    public static function countDataProvider(): array
    {
        return [
            'list with a limit of 0' => ['countTestRelated(limit: 0) { id } _count(field: "countTestRelated")', 'countTestRelated', 3],
            'limited list' => ['countTestRelated(limit: 2) { id } _count(field: "countTestRelated")', 'countTestRelated', 2],
            'aliased list' => ['items: countTestRelated { id } _count(field: "countTestRelated")', 'items', 3],
            'aliased limited list' => ['items: countTestRelated(limit: 1) { id } _count(field: "countTestRelated")', 'items', 1],
        ];
    }

    /**
     * @param int[] $relatedIds
     */
    private function _makeEntry(string $title, int $siteId, array $relatedIds = []): Entry
    {
        $entry = new Entry();
        $entry->sectionId = $this->section->id;
        $entry->typeId = $this->entryType->id;
        $entry->title = $title;
        $entry->siteId = $siteId;

        if ($relatedIds !== []) {
            $entry->setFieldValue('countTestRelated', $relatedIds);
        }

        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException("Could not save entry \"$title\".");
        }

        return $entry;
    }
}
