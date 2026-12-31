<?php

namespace crafttests\unit\elements;

use Craft;
use craft\db\Table;
use craft\elements\Entry;
use craft\errors\InvalidElementException;
use craft\gql\resolvers\elements\Entry as EntryResolver;
use craft\helpers\Db;
use craft\mcp\ElementQueryCriteria;
use craft\mcp\public\Access;
use craft\mcp\public\ElementCriteria;
use craft\mcp\public\ElementQuery;
use craft\mcp\public\ElementSerializer;
use craft\mcp\PublicElementTypes;
use craft\mcp\Settings;
use craft\models\GqlSchema;
use craft\test\TestCase;
use crafttests\fixtures\NemFieldLayoutFixture;
use crafttests\fixtures\NemSectionFixture;
use crafttests\fixtures\SitesFixture;
use crafttests\fixtures\UserFixture;
use DateTime;

/**
 * The public MCP server and GraphQL schemas only expose entries from nested-entry fields whose owners they could
 * expose too.
 */
class PublicNestedEntryOwnersTest extends TestCase
{
    private const MATRIX_UID = 'nem-field-matrix-----------------uid';
    private const INNER_MATRIX_UID = 'nem-field-inner-matrix-----------uid';

    public function _fixtures(): array
    {
        return [
            'sites' => ['class' => SitesFixture::class],
            'nemFieldLayout' => ['class' => NemFieldLayoutFixture::class],
            'nemSection' => ['class' => NemSectionFixture::class],
            'users' => ['class' => UserFixture::class],
        ];
    }

    protected function _before(): void
    {
        parent::_before();
        Craft::$app->getGql()->flushCaches();
        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = false;
    }

    public function testNestedEntriesOfNonPublicOwnersAreHidden(): void
    {
        $live = $this->nestedIds($this->makeOwner('Live'))[0];
        $disabled = $this->nestedIds($this->makeOwner('Disabled', ['enabled' => false]))[0];
        $pending = $this->nestedIds($this->makeOwner('Pending', ['postDate' => new DateTime('+1 week')]))[0];
        $expired = $this->nestedIds($this->makeOwner('Expired', ['postDate' => new DateTime('-1 week'), 'expiryDate' => new DateTime('-1 day')]))[0];
        [$published, $draftOnly] = $this->editInDraft($this->makeOwner('Published'));
        $doublyNested = $this->nestedIds(Entry::find()->id($this->nestedIds($this->makeOwner('Disabled outer', ['enabled' => false], inner: true))[0])->status(null)->one())[0];

        foreach (['mcp' => $this->mcpIds([]), 'gql' => $this->gqlIds([])] as $api => $ids) {
            self::assertContains($live, $ids, $api);
            self::assertContains($published, $ids, $api);
            self::assertNotContains($disabled, $ids, $api);
            self::assertNotContains($pending, $ids, $api);
            self::assertNotContains($expired, $ids, $api);
            self::assertNotContains($draftOnly, $ids, $api);
            self::assertNotContains($doublyNested, $ids, $api);
        }
    }

    public function testGqlOwnerArgumentsCantReachNonPublicOwners(): void
    {
        $owner = $this->makeOwner('Published');
        [$published, $draftOnly, $draftId] = $this->editInDraft($owner);
        $disabledOwner = $this->makeOwner('Disabled', ['enabled' => false]);

        self::assertSame([], $this->gqlIds([], ['ownerId' => [$draftId]]));
        self::assertSame([], $this->gqlIds([], ['ownerId' => [$disabledOwner->id]]));
        self::assertSame([$published], $this->gqlIds([], ['ownerId' => [$owner->id]]));
        self::assertNotContains($draftOnly, $this->gqlIds([], ['field' => ['nemMatrix']]));
    }

    public function testStaticStatusesUseOwnersStoredStatus(): void
    {
        $live = $this->nestedIds($this->makeOwner('Live'))[0];
        // Past its post date, but update-statuses hasn't run yet
        $scheduledOwner = $this->makeOwner('Scheduled');
        $scheduled = $this->nestedIds($scheduledOwner)[0];
        Db::update(Table::ENTRIES, ['status' => Entry::STATUS_PENDING], ['id' => $scheduledOwner->id]);

        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $staticStatuses = $generalConfig->staticStatuses;
        $generalConfig->staticStatuses = true;

        try {
            foreach (['mcp' => $this->mcpIds([]), 'gql' => $this->gqlIds([])] as $api => $ids) {
                self::assertContains($live, $ids, $api);
                self::assertNotContains($scheduled, $ids, $api);
            }
        } finally {
            $generalConfig->staticStatuses = $staticStatuses;
        }
    }

    public function testOwnersExpiringThisMinuteAreHidden(): void
    {
        // Entry queries treat "now" as the end of the current minute
        $expiryDate = new DateTime();
        $expiryDate->setTime((int)$expiryDate->format('H'), (int)$expiryDate->format('i'), 59);
        $owner = $this->makeOwner('Expiring', ['postDate' => new DateTime('-1 week')]);
        $nested = $this->nestedIds($owner)[0];
        Db::update(Table::ENTRIES, ['expiryDate' => Db::prepareDateForDb($expiryDate)], ['id' => $owner->id]);

        self::assertNull(Entry::find()->id($owner->id)->one());
        self::assertNotContains($nested, $this->mcpIds([]));
        self::assertNotContains($nested, $this->gqlIds([]));
    }

    public function testAllowedStatesStillExposeNestedEntries(): void
    {
        $disabled = $this->nestedIds($this->makeOwner('Disabled', ['enabled' => false]))[0];
        [, $draftOnly] = $this->editInDraft($this->makeOwner('Published'));

        self::assertContains($disabled, $this->mcpIds(['publicAllowInactive' => true]));
        self::assertNotContains($draftOnly, $this->mcpIds(['publicAllowInactive' => true]));
        self::assertContains($draftOnly, $this->mcpIds(['publicAllowDrafts' => true]));
        self::assertNotContains($disabled, $this->mcpIds(['publicAllowDrafts' => true]));

        self::assertContains($disabled, $this->gqlIds(['elements.inactive:read']));
        self::assertNotContains($draftOnly, $this->gqlIds(['elements.inactive:read']));
        self::assertContains($draftOnly, $this->gqlIds(['elements.drafts:read']));
        self::assertNotContains($disabled, $this->gqlIds(['elements.drafts:read']));
    }

    /**
     * A field that wasn’t eager-loaded and doesn’t query nested entries, such as a CKEditor field’s `entries`, can
     * return the schema’s sections’ entries, and the nested entries of public owners in those sections, but not
     * other nested entries, whatever the arguments are.
     */
    public function testGqlFieldEntriesIncludeNestedEntriesOfOwnersInSchemaSections(): void
    {
        $owner = $this->makeOwner('Live', inner: true);
        $live = $this->nestedIds($owner)[0];
        $doublyNested = $this->nestedIds(Entry::find()->id($live)->one())[0];
        [, $draftOnly] = $this->editInDraft($this->makeOwner('Published'));
        $disabled = $this->nestedIds($this->makeOwner('Disabled', ['enabled' => false]))[0];

        $otherSectionOwner = new Entry([
            'sectionId' => 3001,
            'typeId' => 3002,
            'siteId' => 1,
            'title' => 'Other section owner ' . mt_rand(),
        ]);
        $otherSectionOwner->setFieldValue('nemPropagatingMatrix', [
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Other section']],
        ]);
        if (!Craft::$app->getElements()->saveElement($otherSectionOwner)) {
            throw new InvalidElementException($otherSectionOwner);
        }
        $otherSectionNested = $this->nestedIds($otherSectionOwner)[0];

        Craft::$app->getGql()->setActiveSchema(new GqlSchema([
            'name' => 'One section',
            'scope' => ['sections.nem-section----------------------uid:read'],
        ]));
        $ids = [$owner->id, $live, $doublyNested, $draftOnly, $disabled, $otherSectionOwner->id, $otherSectionNested];

        foreach ([[], ['id' => null, 'fieldId' => null, 'ownerId' => [$otherSectionOwner->id]]] as $arguments) {
            $result = array_map(intval(...), EntryResolver::prepareQuery((object)[
                'field' => Entry::find()->id($ids)->status(null)->drafts(null)->revisions(null),
            ], $arguments, 'field')->ids());
            $message = json_encode($arguments);

            if ($arguments === []) {
                self::assertContains($owner->id, $result, $message);
                self::assertContains($live, $result, $message);
                self::assertContains($doublyNested, $result, $message);
            }
            self::assertNotContains($draftOnly, $result, $message);
            self::assertNotContains($disabled, $result, $message);
            self::assertNotContains($otherSectionOwner->id, $result, $message);
            self::assertNotContains($otherSectionNested, $result, $message);
        }
    }

    /**
     * Only a nested entry’s primary owner (or a draft or revision of it) decides whether it’s public, not other
     * owners it was added to.
     */
    public function testOnlyPrimaryOwnersCount(): void
    {
        $liveOwner = $this->makeOwner('Live');
        $disabled = $this->nestedIds($this->makeOwner('Disabled', ['enabled' => false]))[0];

        $otherSectionOwner = new Entry([
            'sectionId' => 3001,
            'typeId' => 3002,
            'siteId' => 1,
            'title' => 'Other section owner ' . mt_rand(),
        ]);
        $otherSectionOwner->setFieldValue('nemPropagatingMatrix', [
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Other section']],
        ]);
        if (!Craft::$app->getElements()->saveElement($otherSectionOwner)) {
            throw new InvalidElementException($otherSectionOwner);
        }
        $otherSectionNested = $this->nestedIds($otherSectionOwner)[0];

        foreach ([$disabled, $otherSectionNested] as $i => $nestedId) {
            Db::insert(Table::ELEMENTS_OWNERS, [
                'elementId' => $nestedId,
                'ownerId' => $liveOwner->id,
                'sortOrder' => $i + 2,
            ]);
        }

        self::assertNotContains($disabled, $this->mcpIds([]));
        self::assertNotContains($disabled, $this->gqlIds([]));

        Craft::$app->getGql()->setActiveSchema(new GqlSchema([
            'name' => 'One section',
            'scope' => ['sections.nem-section----------------------uid:read'],
        ]));
        $result = array_map(intval(...), EntryResolver::prepareQuery((object)[
            'field' => Entry::find()->id([$disabled, $otherSectionNested])->status(null),
        ], [], 'field')->ids());
        self::assertSame([], $result);

        // A revision of an owner reuses the revisions of nested entries that haven’t changed since the last one,
        // whose primary owner is the earlier (here disabled) revision
        $owner = $this->makeOwner('Revised', ['enabled' => false]);
        $revisionsService = Craft::$app->getRevisions();
        $revisionsService->createRevision($owner, force: true);
        $owner->enabled = true;
        if (!Craft::$app->getElements()->saveElement($owner)) {
            throw new InvalidElementException($owner);
        }
        $revisionId = $revisionsService->createRevision($owner, force: true);
        $nestedRevisionId = Entry::find()->ownerId($revisionId)->revisions()->status(null)->ids()[0];
        self::assertNotEquals($revisionId, Entry::find()->id($nestedRevisionId)->revisions()->status(null)->one()->primaryOwnerId);
        self::assertContains((int)$nestedRevisionId, $this->gqlIds(['elements.revisions:read'], ['revisions' => true]));
    }

    /** @return list<int> */
    private function mcpIds(array $settings): array
    {
        $container = Craft::$app->get('mcp')->getCapabilityContainer();
        $types = $container->get(PublicElementTypes::class);
        $access = new Access(new Settings([
            'publicEnabled' => true,
            'publicSiteHandles' => [Craft::$app->getSites()->getPrimarySite()->handle],
            'publicNestedEntryFieldHandles' => ['nemMatrix', 'nemInnerMatrix'],
            ...$settings,
        ]), $types);
        $query = new ElementQuery(
            $access,
            new ElementCriteria($access, $container->get(ElementQueryCriteria::class)),
            $container->get(ElementSerializer::class),
            $types,
            Craft::$app->getElements(),
        );

        return array_map(intval(...), array_column($query->query('entry', ['limit' => 100])['elements'], 'id'));
    }

    /**
     * Returns the IDs a root `entries` GraphQL query returns for a schema with both Matrix fields.
     *
     * @param list<string> $scope Extra schema scope
     * @param array $arguments Query arguments
     * @return list<int>
     */
    private function gqlIds(array $scope, array $arguments = []): array
    {
        Craft::$app->getGql()->setActiveSchema(new GqlSchema([
            'name' => 'Public nested entries',
            'scope' => [
                'nestedentryfields.' . self::MATRIX_UID . ':read',
                'nestedentryfields.' . self::INNER_MATRIX_UID . ':read',
                ...$scope,
            ],
        ]));

        return array_map(intval(...), EntryResolver::prepareRootQuery($arguments)->ids());
    }

    private function makeOwner(string $text, array $attributes = [], bool $inner = false): Entry
    {
        $fields = ['nemText' => $text];

        if ($inner) {
            $fields['nemInnerMatrix'] = ['new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => "$text inner"]]];
        }

        $entry = new Entry([
            'sectionId' => 3000,
            'typeId' => 3000,
            'title' => "$text owner " . mt_rand(),
            ...$attributes,
        ]);
        $entry->setFieldValue('nemMatrix', ['new1' => ['type' => 'nemBlock', 'fields' => $fields]]);

        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new InvalidElementException($entry);
        }

        return $entry;
    }

    /**
     * Changes the owner's nested entry in an unapplied draft.
     *
     * @return array{int, int, int} The canonical nested entry's ID, the ID of the draft's copy, and the draft's ID
     */
    private function editInDraft(Entry $owner): array
    {
        $canonicalId = $this->nestedIds($owner)[0];
        /** @var Entry $draft */
        $draft = Craft::$app->getDrafts()->createDraft($owner, 1);
        $draft->setFieldValue('nemMatrix', [
            $canonicalId => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Draft only']],
        ]);

        if (!Craft::$app->getElements()->saveElement($draft)) {
            throw new InvalidElementException($draft);
        }

        $draftNestedId = $this->nestedIds($draft)[0];
        self::assertNotSame($canonicalId, $draftNestedId);

        return [$canonicalId, $draftNestedId, $draft->id];
    }

    /** @return list<int> */
    private function nestedIds(Entry $owner): array
    {
        return Entry::find()
            ->ownerId($owner->id)
            ->siteId($owner->siteId)
            ->status(null)
            ->ids();
    }
}
