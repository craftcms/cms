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
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

/**
 * Tests that the `prev`/`next` GraphQL element-navigation fields stay scoped to what the
 * active schema is allowed to read, rather than rebuilding an unscoped query (see
 * craft\gql\types\elements\Element::resolve()).
 */
class ElementPrevNextTest extends TestCase
{
    private EntryType $entryType;
    private Section $sectionA;
    private Section $sectionB;
    private Entry $entryA1;
    private Entry $entryA2;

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
        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = false;

        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

        $this->entryType = new EntryType();
        $this->entryType->name = 'Prev/Next Test Type';
        $this->entryType->handle = 'prevNextTestType';
        $this->entryType->hasTitleField = true;
        $this->entryType->setFieldLayout($this->_makeFieldLayout());
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->sectionA = $this->_makeSection('prevNextTestSectionA', $primarySiteId);
        $this->sectionB = $this->_makeSection('prevNextTestSectionB', $primarySiteId);

        // Saved in this order so the elements' IDs land in ascending order: A1, B1, A2.
        // Section B sits between two Section A entries so scoped navigation has to skip
        // over it, rather than just happening to stop before reaching it.
        $this->entryA1 = $this->_makeEntry($this->sectionA, 'Entry A1', $primarySiteId);
        $this->_makeEntry($this->sectionB, 'Entry B1', $primarySiteId);
        $this->entryA2 = $this->_makeEntry($this->sectionA, 'Entry A2', $primarySiteId);
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->sectionA);
        Craft::$app->getEntries()->deleteSection($this->sectionB);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);

        parent::_after();
    }

    /**
     * `next(orderBy: "id asc")` must skip past an out-of-scope neighbor and return the next
     * element the active schema can actually read, instead of leaking the out-of-scope one.
     */
    public function testNextSkipsOutOfScopeElement(): void
    {
        // `orderBy` is (deliberately, for backwards compatibility - see cleanseQueryCriteria())
        // a no-op for `prev`/`next`, so the underlying query falls back to entries' default
        // order (newest first), making A2 the first row and A1 the last. "Next" from A2 is
        // therefore A1, skipping over the out-of-scope B1 that sits between them by ID.
        $result = $this->_queryNeighbor($this->entryA2->id, 'next');

        self::assertNotNull($result);
        self::assertEquals($this->entryA1->id, $result['id']);
        self::assertSame('prevNextTestSectionA', $result['sectionHandle']);
    }

    /**
     * `prev(orderBy: "id asc")` must behave symmetrically to `next`.
     */
    public function testPrevSkipsOutOfScopeElement(): void
    {
        $result = $this->_queryNeighbor($this->entryA1->id, 'prev');

        self::assertNotNull($result);
        self::assertEquals($this->entryA2->id, $result['id']);
        self::assertSame('prevNextTestSectionA', $result['sectionHandle']);
    }

    /**
     * If nothing beyond the out-of-scope neighbor is in scope either, `next` must return
     * null rather than falling back to an unscoped result.
     */
    public function testNextReturnsNullWhenNoInScopeElementRemains(): void
    {
        Craft::$app->getElements()->deleteElement($this->entryA2, true);

        $result = $this->_queryNeighbor($this->entryA1->id, 'next');

        self::assertNull($result);
    }

    public function testNavigationRespectsOffset(): void
    {
        $this->_makeEntry($this->sectionA, 'Entry A3', $this->entryA1->siteId);
        $schema = new GqlSchema([
            'name' => 'Prev/Next Test Schema',
            'scope' => ["sections.{$this->sectionA->uid}:read"],
        ]);
        Craft::$app->getGql()->setActiveSchema($schema);

        $query = '{ entries { next(offset: 1) { title } prev(offset: 1) { title } } }';
        $response = Craft::$app->getGql()->executeQuery($schema, $query);

        self::assertArrayNotHasKey('errors', $response);
        $entries = $response['data']['entries'];
        self::assertSame(['title' => 'Entry A1'], $entries[1]['next']);
        self::assertSame(['title' => 'Entry A2'], $entries[2]['prev']);
        self::assertNull($entries[1]['prev']);
    }

    /**
     * With no criteria, `prev`/`next` read the cached sibling from the query's own result
     * array (see craft\base\Element::_getRelativeElement()) rather than routing through the
     * new scoped-query path, so this is untouched by this fix.
     */
    public function testNoArgumentsUsesResultSetCache(): void
    {
        $schema = new GqlSchema([
            'name' => 'Prev/Next Test Schema',
            'scope' => ["sections.{$this->sectionA->uid}:read"],
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);

        $query = '{ entries(section: "prevNextTestSectionA") { id next { id } prev { id } } }';
        $response = Craft::$app->getGql()->executeQuery($schema, $query);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));

        $entries = $response['data']['entries'];
        self::assertCount(2, $entries);

        // Default order is newest first, so A2 is first and A1 is last in this result set.
        self::assertEquals($this->entryA2->id, $entries[0]['id']);
        self::assertNull($entries[0]['prev']);
        self::assertEquals($this->entryA1->id, $entries[0]['next']['id']);

        self::assertEquals($this->entryA1->id, $entries[1]['id']);
        self::assertEquals($this->entryA2->id, $entries[1]['prev']['id']);
        self::assertNull($entries[1]['next']);
    }

    /**
     * `localized` under `prev`/`next` isn't eager-loaded, so it must still only return sites
     * the active schema can read.
     */
    public function testLocalizedUnderNextIsLimitedToAllowedSites(): void
    {
        $sitesService = Craft::$app->getSites();
        $primarySite = $sitesService->getPrimarySite();
        $otherSite = $sitesService->getSiteByHandle('testSite1');
        $excludedSite = $sitesService->getSiteByHandle('testSite2');
        $section = $this->_makeSection('prevNextTestSectionC', $primarySite->id, $otherSite->id, $excludedSite->id);

        try {
            $this->_makeEntry($section, 'Entry C1', $primarySite->id);
            $this->_makeEntry($section, 'Entry C2', $primarySite->id);

            $query = '{ entries(section: "prevNextTestSectionC") { id next { id localized { id siteId prev { siteId } next { siteId } } } } }';
            $siteIds = fn (array $localized): array => array_map(fn (array $element): string => (string)$element['siteId'], $localized);

            // Control: with every site in scope, `localized` returns the other two sites' copies.
            $localized = $this->_queryNextLocalized($query, [
                "sections.$section->uid:read",
                "sites.$primarySite->uid:read",
                "sites.$otherSite->uid:read",
                "sites.$excludedSite->uid:read",
            ]);
            self::assertEqualsCanonicalizing([(string)$otherSite->id, (string)$excludedSite->id], $siteIds($localized));

            // With the third site out of scope, its copy isn't returned, or reachable through prev/next.
            $localized = $this->_queryNextLocalized($query, [
                "sections.$section->uid:read",
                "sites.$primarySite->uid:read",
                "sites.$otherSite->uid:read",
            ]);
            self::assertSame([(string)$otherSite->id], $siteIds($localized));
            self::assertNull($localized[0]['prev']);
            self::assertNull($localized[0]['next']);

            // With only the primary site in scope, it returns nothing.
            $localized = $this->_queryNextLocalized($query, [
                "sections.$section->uid:read",
                "sites.$primarySite->uid:read",
            ]);
            self::assertSame([], $localized);
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    /**
     * Runs `$query` against a schema with the given scope, and returns the first entry’s `next.localized` value.
     */
    private function _queryNextLocalized(string $query, array $scope): array
    {
        $schema = new GqlSchema([
            'name' => 'Prev/Next Localized Test Schema',
            'scope' => $scope,
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);
        $response = Craft::$app->getGql()->executeQuery($schema, $query);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertNotNull($response['data']['entries'][0]['next']);

        return $response['data']['entries'][0]['next']['localized'];
    }

    /**
     * Runs `entries(id: $anchorId) { $field(orderBy: "id asc") { id title sectionHandle } }`
     * against a schema scoped to Section A only, and returns the `$field` value.
     *
     * @return array{id: mixed, title: string, sectionHandle: string}|null
     */
    private function _queryNeighbor(int $anchorId, string $field): ?array
    {
        $schema = new GqlSchema([
            'name' => 'Prev/Next Test Schema',
            'scope' => ["sections.{$this->sectionA->uid}:read"],
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);

        $query = sprintf(
            '{ entries(id: %d) { %s(orderBy: "id asc") { id title sectionHandle } } }',
            $anchorId,
            $field,
        );

        $response = Craft::$app->getGql()->executeQuery($schema, $query);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));

        return $response['data']['entries'][0][$field] ?? null;
    }

    private function _makeSection(string $handle, int ...$siteIds): Section
    {
        $section = new Section();
        $section->name = $handle;
        $section->handle = $handle;
        $section->type = Section::TYPE_CHANNEL;
        $section->enableVersioning = false;
        $section->propagationMethod = PropagationMethod::All;
        $section->setEntryTypes([$this->entryType]);
        $section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'enabledByDefault' => true,
            'hasUrls' => false,
        ]), $siteIds));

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

    private function _makeFieldLayout(): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new EntryTitleField()]);
        $fieldLayout->setTabs([$tab]);

        return $fieldLayout;
    }
}
