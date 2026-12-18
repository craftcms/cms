<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Craft;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Link;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use RuntimeException;

/**
 * Tests that Link fields only return linked elements the active schema can query.
 */
class LinkFieldScopeTest extends TestCase
{
    private EntryType $entryType;
    /** @var Link[] */
    private array $fields = [];
    private Section $articles;
    private Section $secret;

    protected function _before(): void
    {
        parent::_before();

        Craft::$app->getGql()->flushCaches();
        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = false;

        $siteId = Craft::$app->getSites()->getPrimarySite()->id;

        foreach (['linkScopeTestFull' => true, 'linkScopeTestString' => false] as $handle => $fullGraphqlData) {
            $field = new Link([
                'name' => $handle,
                'handle' => $handle,
                'types' => ['entry', 'url'],
                'fullGraphqlData' => $fullGraphqlData,
            ]);
            if (!Craft::$app->getFields()->saveField($field)) {
                throw new RuntimeException("Could not save field \"$handle\".");
            }
            $this->fields[$handle] = $field;
        }

        $this->entryType = new EntryType();
        $this->entryType->name = 'Link Scope Test Type';
        $this->entryType->handle = 'linkScopeTestType';
        $this->entryType->hasTitleField = true;
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([
            new EntryTitleField(),
            ...array_map(fn(Link $field): CustomField => new CustomField($field), array_values($this->fields)),
        ]);
        $fieldLayout->setTabs([$tab]);
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->articles = $this->_makeSection('linkScopeTestArticles', $siteId);
        $this->secret = $this->_makeSection('linkScopeTestSecret', $siteId);

        $secretEntry = $this->_makeEntry($this->secret, 'Secret', $siteId);
        $article = $this->_makeEntry($this->articles, 'Article', $siteId, false);
        foreach (array_keys($this->fields) as $handle) {
            $article->setFieldValue($handle, ['type' => 'entry', 'value' => $secretEntry->id]);
        }
        if (!Craft::$app->getElements()->saveElement($article)) {
            throw new RuntimeException('Could not save the article.');
        }
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->articles);
        Craft::$app->getEntries()->deleteSection($this->secret);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        foreach ($this->fields as $field) {
            Craft::$app->getFields()->deleteField($field);
        }

        parent::_after();
    }

    public function testLinksToQueryableEntriesResolve(): void
    {
        $article = $this->_queryArticle([
            "sections.{$this->articles->uid}:read",
            "sections.{$this->secret->uid}:read",
        ]);

        self::assertSame('Secret', $article['linkScopeTestFull']['elementTitle']);
        self::assertSame('Secret', $article['linkScopeTestFull']['element']['title']);
        self::assertStringEndsWith('linkScopeTestSecret/Secret', $article['linkScopeTestString']);
    }

    public function testLinksToEntriesOutsideTheSchemaAreLeftOut(): void
    {
        $article = $this->_queryArticle([
            "sections.{$this->articles->uid}:read",
        ]);

        self::assertNull($article['linkScopeTestFull']);
        self::assertNull($article['linkScopeTestString']);
    }

    /**
     * @param string[] $scope
     */
    private function _queryArticle(array $scope): array
    {
        $schema = new GqlSchema([
            'name' => 'Link Scope Test Schema',
            'scope' => $scope,
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);

        $response = Craft::$app->getGql()->executeQuery($schema, <<<GQL
{
  entries(section: "linkScopeTestArticles") {
    ... on linkScopeTestType_Entry {
      linkScopeTestFull { url elementTitle element { title } }
      linkScopeTestString
    }
  }
}
GQL);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertCount(1, $response['data']['entries']);

        return $response['data']['entries'][0];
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
                'hasUrls' => true,
                'uriFormat' => "$handle/{slug}",
            ]),
        ]);

        if (!Craft::$app->getEntries()->saveSection($section)) {
            throw new RuntimeException("Could not save section \"$handle\".");
        }

        return $section;
    }

    private function _makeEntry(Section $section, string $title, int $siteId, bool $save = true): Entry
    {
        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $this->entryType->id;
        $entry->title = $title;
        $entry->siteId = $siteId;

        if ($save && !Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException("Could not save entry \"$title\".");
        }

        return $entry;
    }
}
