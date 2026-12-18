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
use craft\fields\Matrix;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

/**
 * Tests that Link fields only return linked elements the active schema can query.
 */
class LinkFieldScopeTest extends TestCase
{
    private EntryType $entryType;
    private EntryType $blockType;
    private Matrix $matrixField;
    /** @var Link[] */
    private array $fields = [];
    private Section $articles;
    private Section $secret;
    private Site $primarySite;
    private Site $otherSite;
    private Entry $article;
    private Entry $secretEntry;
    private bool $lazyGqlTypes;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    protected function _before(): void
    {
        parent::_before();

        Craft::$app->getGql()->flushCaches();
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $generalConfig->enableGraphqlCaching = false;
        $this->lazyGqlTypes = $generalConfig->lazyGqlTypes;
        $generalConfig->lazyGqlTypes = true;

        $this->primarySite = Craft::$app->getSites()->getPrimarySite();
        $this->otherSite = Craft::$app->getSites()->getSiteByHandle('testSite1');

        // Links can keep types that were removed from their field, so `linkScopeTestUrlOnly` holds entry links too
        foreach ([
            'linkScopeTestFull' => [true, ['entry', 'url']],
            'linkScopeTestString' => [false, ['entry', 'url']],
            'linkScopeTestUrlOnly' => [true, ['url']],
        ] as $handle => [$fullGraphqlData, $types]) {
            $field = new Link([
                'name' => $handle,
                'handle' => $handle,
                'types' => $types,
                'fullGraphqlData' => $fullGraphqlData,
            ]);
            if (!Craft::$app->getFields()->saveField($field)) {
                throw new RuntimeException("Could not save field \"$handle\".");
            }
            $this->fields[$handle] = $field;
        }

        $this->blockType = new EntryType([
            'name' => 'Link Scope Test Block',
            'handle' => 'linkScopeTestBlock',
            'hasTitleField' => true,
        ]);
        $blockLayout = new FieldLayout(['type' => Entry::class]);
        $blockTab = new FieldLayoutTab(['name' => 'Content']);
        $blockTab->setLayout($blockLayout);
        $blockTab->setElements([new EntryTitleField()]);
        $blockLayout->setTabs([$blockTab]);
        $this->blockType->setFieldLayout($blockLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->blockType)) {
            throw new RuntimeException('Could not save the block entry type.');
        }

        $this->matrixField = new Matrix([
            'name' => 'Link Scope Test Matrix',
            'handle' => 'linkScopeTestMatrix',
        ]);
        $this->matrixField->setEntryTypes([$this->blockType]);
        if (!Craft::$app->getFields()->saveField($this->matrixField)) {
            throw new RuntimeException('Could not save the Matrix field.');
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
            new CustomField($this->matrixField),
        ]);
        $fieldLayout->setTabs([$tab]);
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->articles = $this->_makeSection('linkScopeTestArticles');
        $this->secret = $this->_makeSection('linkScopeTestSecret');

        $this->secretEntry = $this->_makeEntry($this->secret, 'Secret');
        $this->article = $this->_makeEntry($this->articles, 'Article');
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->articles);
        Craft::$app->getEntries()->deleteSection($this->secret);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->matrixField);
        Craft::$app->getEntries()->deleteEntryType($this->blockType);
        foreach ($this->fields as $field) {
            Craft::$app->getFields()->deleteField($field);
        }
        Craft::$app->getConfig()->getGeneral()->lazyGqlTypes = $this->lazyGqlTypes;
        Craft::$app->getGql()->flushCaches();

        parent::_after();
    }

    public function testLinksToQueryableEntriesResolve(): void
    {
        $this->_linkArticleTo($this->secretEntry->id);
        $article = $this->_queryArticle(["sections.{$this->secret->uid}:read"]);

        self::assertSame('Secret', $article['linkScopeTestFull']['elementTitle']);
        self::assertSame('Secret', $article['linkScopeTestFull']['element']['title']);
        self::assertSame('Secret', $article['linkScopeTestUrlOnly']['elementTitle']);
        self::assertSame($this->secretEntry->getUrl(), $article['linkScopeTestString']);
    }

    public function testLinksToEntriesInSectionsOutsideTheSchemaAreLeftOut(): void
    {
        $this->_linkArticleTo($this->secretEntry->id);
        $this->_assertLeftOut($this->_queryArticle([]));
    }

    public function testLinksToDisabledEntriesNeedTheInactiveScope(): void
    {
        $this->secretEntry->enabled = false;
        Craft::$app->getElements()->saveElement($this->secretEntry);
        $this->_linkArticleTo($this->secretEntry->id);

        $this->_assertLeftOut($this->_queryArticle(["sections.{$this->secret->uid}:read"]));
        self::assertSame('Secret', $this->_queryArticle([
            "sections.{$this->secret->uid}:read",
            'elements.inactive:read',
        ])['linkScopeTestFull']['elementTitle']);
    }

    public function testLinksToDraftsNeedTheDraftsScope(): void
    {
        $draft = Craft::$app->getDrafts()->createDraft($this->secretEntry, Craft::$app->getUser()->getId() ?? 1);
        $this->_linkArticleTo($draft->id);

        $this->_assertLeftOut($this->_queryArticle(["sections.{$this->secret->uid}:read"]));
        self::assertSame('Secret', $this->_queryArticle([
            "sections.{$this->secret->uid}:read",
            'elements.drafts:read',
        ])['linkScopeTestFull']['elementTitle']);
    }

    public function testLinksToSitesOutsideTheSchemaAreLeftOut(): void
    {
        $this->_linkArticleTo(sprintf('{entry:%s@%s:url}', $this->secretEntry->id, $this->otherSite->id));

        $this->_assertLeftOut($this->_queryArticle(["sections.{$this->secret->uid}:read"]));
        self::assertSame('Secret', $this->_queryArticle([
            "sections.{$this->secret->uid}:read",
            "sites.{$this->otherSite->uid}:read",
        ])['linkScopeTestFull']['elementTitle']);
    }

    /**
     * @param array<string, mixed> $article
     */
    public function testLinksToNestedEntriesNeedTheirFieldScope(): void
    {
        $nested = new Entry([
            'fieldId' => $this->matrixField->id,
            'ownerId' => $this->article->id,
            'typeId' => $this->blockType->id,
            'siteId' => $this->primarySite->id,
            'title' => 'Nested',
        ]);
        if (!Craft::$app->getElements()->saveElement($nested)) {
            throw new RuntimeException('Could not save the nested entry.');
        }
        $this->_linkArticleTo($nested->id);

        $this->_assertLeftOut($this->_queryArticle([]));
        self::assertSame('Nested', $this->_queryArticle([
            "nestedentryfields.{$this->matrixField->uid}:read",
        ])['linkScopeTestFull']['elementTitle']);
    }

    /**
     * @param array<string, mixed> $article
     */
    private function _assertLeftOut(array $article): void
    {
        self::assertNull($article['linkScopeTestFull']);
        self::assertNull($article['linkScopeTestString']);
        self::assertNull($article['linkScopeTestUrlOnly']);
    }

    private function _linkArticleTo(int|string $value): void
    {
        foreach (array_keys($this->fields) as $handle) {
            $this->article->setFieldValue($handle, ['type' => 'entry', 'value' => $value]);
        }
        // Skip validation, which rejects new links of types the field no longer allows
        if (!Craft::$app->getElements()->saveElement($this->article, false)) {
            throw new RuntimeException('Could not save the article.');
        }
    }

    /**
     * @param string[] $scope The scope beyond reading the articles section in the primary site
     */
    private function _queryArticle(array $scope): array
    {
        $schema = new GqlSchema([
            'name' => 'Link Scope Test Schema',
            'scope' => [
                "sections.{$this->articles->uid}:read",
                "sites.{$this->primarySite->uid}:read",
                ...$scope,
            ],
        ]);

        Craft::$app->getGql()->flushCaches();
        Craft::$app->getGql()->setActiveSchema($schema);

        $response = Craft::$app->getGql()->executeQuery($schema, <<<GQL
{
  entries(section: "linkScopeTestArticles") {
    ... on linkScopeTestType_Entry {
      linkScopeTestFull { url elementTitle element { title } }
      linkScopeTestString
      linkScopeTestUrlOnly { elementTitle }
    }
  }
}
GQL);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertCount(1, $response['data']['entries']);

        return $response['data']['entries'][0];
    }

    private function _makeSection(string $handle): Section
    {
        $section = new Section();
        $section->name = $handle;
        $section->handle = $handle;
        $section->type = Section::TYPE_CHANNEL;
        $section->enableVersioning = false;
        $section->propagationMethod = PropagationMethod::All;
        $section->setEntryTypes([$this->entryType]);
        $section->setSiteSettings(array_map(fn(Site $site): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $site->id,
            'enabledByDefault' => true,
            'hasUrls' => true,
            'uriFormat' => "$handle/{slug}",
        ]), [$this->primarySite, $this->otherSite]));

        if (!Craft::$app->getEntries()->saveSection($section)) {
            throw new RuntimeException("Could not save section \"$handle\".");
        }

        return $section;
    }

    private function _makeEntry(Section $section, string $title): Entry
    {
        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $this->entryType->id;
        $entry->title = $title;
        $entry->siteId = $this->primarySite->id;

        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException("Could not save entry \"$title\".");
        }

        return $entry;
    }
}
