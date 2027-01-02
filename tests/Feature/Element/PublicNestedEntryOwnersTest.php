<?php

declare(strict_types=1);

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Factories\EntryFactory;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Resolvers\Elements\Entry as EntryResolver;
use CraftCms\Cms\Mcp\Public\ElementQuery;
use CraftCms\Cms\Mcp\Settings;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

// The public MCP server and GraphQL schemas only expose entries from nested-entry fields whose owners they could
// expose too.

beforeEach(function (): void {
    actingAs(User::findOne());
    app(Gql::class)->flushCaches();

    $this->blockType = EntryType::factory()->create(['handle' => 'publicBlock']);
    $this->ownerType = EntryType::factory()->create(['handle' => 'publicOwner']);
    $this->section = Section::factory()->withEntryTypes($this->ownerType, $this->blockType)->create();
    $this->field = Field::factory()->create([
        'handle' => 'publicBlocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$this->blockType->id]],
    ]);
    Fields::refreshFields();
    Sections::refreshSections();
});

function publicNestedOwner(EntryModel $model): EntryElement
{
    return EntryElement::find()->id($model->id)->status(null)->one();
}

/** Creates a nested entry in the Matrix field, owned by `$owner`, and returns its ID. */
function publicNestedEntry(EntryElement $owner): int
{
    $test = test();
    $entry = EntryModel::factory()
        ->forSection($test->section)
        ->forEntryType($test->blockType)
        ->create(['fieldId' => $test->field->id, 'primaryOwnerId' => $owner->id]);

    DB::table(Table::ENTRIES)->where('id', $entry->id)->update(['sectionId' => null]);
    DB::table(Table::ELEMENTS_OWNERS)->insert(['elementId' => $entry->id, 'ownerId' => $owner->id, 'sortOrder' => 1]);

    return $entry->id;
}

function publicOwnerFactory(): EntryFactory
{
    return EntryModel::factory()->forSection(test()->section)->forEntryType(test()->ownerType);
}

/** @return list<int> */
function publicMcpIds(array $settings = []): array
{
    app()->instance(Settings::class, new Settings([
        'publicSiteHandles' => [Sites::getPrimarySite()->handle],
        'publicNestedEntryFieldHandles' => ['publicBlocks'],
        ...$settings,
    ]));

    return array_map(intval(...), array_column(app(ElementQuery::class)->query('entry', ['limit' => 100])['elements'], 'id'));
}

/** @return list<int> */
function publicGqlIds(array $scope = [], array $arguments = []): array
{
    app(Gql::class)->setActiveSchema(new GqlSchema([
        'name' => 'Public nested entries',
        'scope' => ['nestedentryfields.'.test()->field->uid.':read', ...$scope],
    ]));

    return array_map(intval(...), EntryResolver::prepareRootQuery($arguments)->ids());
}

it('hides nested entries of non-public owners', function (): void {
    $liveOwner = publicNestedOwner(publicOwnerFactory()->create());
    $live = publicNestedEntry($liveOwner);

    $disabledOwner = publicNestedOwner(publicOwnerFactory()->create());
    DB::table(Table::ELEMENTS)->where('id', $disabledOwner->id)->update(['enabled' => false]);
    $disabled = publicNestedEntry($disabledOwner);

    $pending = publicNestedEntry(publicNestedOwner(publicOwnerFactory()->pending()->create()));
    $expired = publicNestedEntry(publicNestedOwner(publicOwnerFactory()->expired()->create()));

    // The live owner's draft gets its own copy of the nested entry
    $draft = app(Drafts::class)->createDraft($liveOwner);
    $draftOnly = publicNestedEntry($draft);

    // A nested entry whose own owner is nested under a disabled entry
    $outer = EntryElement::find()->id($disabled)->status(null)->one();
    $doublyNested = publicNestedEntry($outer);

    foreach (['mcp' => publicMcpIds(), 'gql' => publicGqlIds()] as $ids) {
        expect($ids)->toContain($live)
            ->not->toContain($disabled)
            ->not->toContain($pending)
            ->not->toContain($expired)
            ->not->toContain($draftOnly)
            ->not->toContain($doublyNested);
    }
});

it('keeps GraphQL owner arguments from reaching non-public owners', function (): void {
    $liveOwner = publicNestedOwner(publicOwnerFactory()->create());
    $live = publicNestedEntry($liveOwner);
    $draft = app(Drafts::class)->createDraft($liveOwner);
    $draftOnly = publicNestedEntry($draft);
    $disabledOwner = publicNestedOwner(publicOwnerFactory()->create());
    DB::table(Table::ELEMENTS)->where('id', $disabledOwner->id)->update(['enabled' => false]);
    publicNestedEntry($disabledOwner);

    // The draft shares the live owner's nested entries, which stay visible through the live owner
    expect(publicGqlIds(arguments: ['ownerId' => [$draft->id]]))->toBe([$live])
        ->and(publicGqlIds(arguments: ['ownerId' => [$disabledOwner->id]]))->toBe([])
        ->and(publicGqlIds(arguments: ['ownerId' => [$liveOwner->id]]))->toBe([$live])
        ->and(publicGqlIds(arguments: ['field' => ['publicBlocks']]))->not->toContain($draftOnly);
});

it('uses owners\' stored statuses when statuses are static', function (): void {
    app(GeneralConfig::class)->staticStatuses = true;
    $live = publicNestedEntry(publicNestedOwner(publicOwnerFactory()->create()));
    // Past its post date, but craft:update-statuses hasn't run yet
    $scheduledOwner = publicNestedOwner(publicOwnerFactory()->create());
    DB::table(Table::ENTRIES)->where('id', $scheduledOwner->id)->update(['status' => EntryElement::STATUS_PENDING]);
    $scheduled = publicNestedEntry($scheduledOwner);

    foreach ([publicMcpIds(), publicGqlIds()] as $ids) {
        expect($ids)->toContain($live)->not->toContain($scheduled);
    }
});

it('hides nested entries of owners expiring this minute', function (): void {
    // Entry queries treat "now" as the end of the current minute
    $owner = publicNestedOwner(publicOwnerFactory()->create());
    DB::table(Table::ENTRIES)->where('id', $owner->id)->update(['expiryDate' => Query::prepareDateForDb(now()->endOfMinute())]);
    $nested = publicNestedEntry($owner);

    expect(EntryElement::find()->id($owner->id)->one())->toBeNull()
        ->and(publicMcpIds())->not->toContain($nested)
        ->and(publicGqlIds())->not->toContain($nested);
});

it('lets each allowed state reopen only its own owners', function (): void {
    $disabledOwner = publicNestedOwner(publicOwnerFactory()->create());
    DB::table(Table::ELEMENTS)->where('id', $disabledOwner->id)->update(['enabled' => false]);
    $disabled = publicNestedEntry($disabledOwner);
    $draftOnly = publicNestedEntry(app(Drafts::class)->createDraft(publicNestedOwner(publicOwnerFactory()->create())));

    expect(publicMcpIds(['publicAllowInactive' => true]))->toContain($disabled)->not->toContain($draftOnly)
        ->and(publicMcpIds(['publicAllowDrafts' => true]))->toContain($draftOnly)->not->toContain($disabled)
        ->and(publicGqlIds(['elements.inactive:read']))->toContain($disabled)->not->toContain($draftOnly)
        ->and(publicGqlIds(['elements.drafts:read']))->toContain($draftOnly)->not->toContain($disabled);
});

it('lets a field that isn’t eager-loaded return nested entries of public owners in the schema’s sections only', function (): void {
    // Such as a CKEditor field's `entries`, which queries the entries its content references by ID
    $owner = publicNestedOwner(publicOwnerFactory()->create());
    $live = publicNestedEntry($owner);
    $doublyNested = publicNestedEntry(EntryElement::find()->id($live)->status(null)->one());
    $draftOnly = publicNestedEntry(app(Drafts::class)->createDraft($owner));
    $disabledOwner = publicNestedOwner(publicOwnerFactory()->create());
    DB::table(Table::ELEMENTS)->where('id', $disabledOwner->id)->update(['enabled' => false]);
    $disabled = publicNestedEntry($disabledOwner);

    $otherSection = Section::factory()->withEntryTypes($this->ownerType, $this->blockType)->create();
    Sections::refreshSections();
    $otherSectionOwner = publicNestedOwner(EntryModel::factory()->forSection($otherSection)->forEntryType($this->ownerType)->create());
    $otherSectionNested = publicNestedEntry($otherSectionOwner);

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'name' => 'One section',
        'scope' => ["sections.{$this->section->uid}:read"],
    ]));
    $ids = [$owner->id, $live, $doublyNested, $draftOnly, $disabled, $otherSectionOwner->id, $otherSectionNested];
    $fieldIds = fn (array $arguments): array => array_map(intval(...), EntryResolver::prepareQuery((object) [
        'field' => EntryElement::find()->id($ids)->status(null)->drafts(null)->revisions(null),
    ], $arguments, 'field')->ids());

    expect($fieldIds([]))->toContain($owner->id, $live, $doublyNested);

    foreach ([[], ['id' => null, 'fieldId' => null, 'ownerId' => [$otherSectionOwner->id]]] as $arguments) {
        expect($fieldIds($arguments))
            ->not->toContain($draftOnly)
            ->not->toContain($disabled)
            ->not->toContain($otherSectionOwner->id)
            ->not->toContain($otherSectionNested);
    }
});

it('lets schemas tied to a user return nested entries within entries the user can view', function (): void {
    $ownOnlySection = Section::factory()->withEntryTypes($this->ownerType, $this->blockType)->create();
    $hiddenSection = Section::factory()->withEntryTypes($this->ownerType, $this->blockType)->create();
    Sections::refreshSections();

    $user = UserModel::factory()->withPermissions([
        'accessCp',
        'editSite:'.Sites::getPrimarySite()->uid,
        "viewEntries:{$this->section->uid}",
        "viewPeerEntries:{$this->section->uid}",
        "viewEntries:$ownOnlySection->uid",
    ])->createElement(['admin' => false]);
    $peer = UserModel::factory()->createElement(['admin' => false]);

    $nestedIn = function (Section $section, User $author): int {
        $owner = publicNestedOwner(EntryModel::factory()->forSection($section)->forEntryType($this->ownerType)->create());
        $owner->setAuthorIds([$author->id]);
        Elements::saveElement($owner);

        return publicNestedEntry($owner);
    };
    $inPeer = $nestedIn($this->section, $peer);
    $inOwn = $nestedIn($ownOnlySection, $user);
    $inPeerInOwnOnly = $nestedIn($ownOnlySection, $peer);
    $inHidden = $nestedIn($hiddenSection, $peer);
    // Nested entries within those nested entries follow the same outermost owners
    $doublyNested = fn (int $id): int => publicNestedEntry(EntryElement::find()->id($id)->status(null)->one());
    $doublyInPeer = $doublyNested($inPeer);
    $doublyInPeerInOwnOnly = $doublyNested($inPeerInOwnOnly);
    $doublyInHidden = $doublyNested($inHidden);
    $ids = [$inPeer, $inOwn, $inPeerInOwnOnly, $inHidden, $doublyInPeer, $doublyInPeerInOwnOnly, $doublyInHidden];

    // Drafts follow draft permissions, even when the user can view the canonical entry
    $ownCanonical = EntryElement::find()->id(EntryElement::find()->id($inOwn)->status(null)->one()->getPrimaryOwnerId())->status(null)->one();
    $peerCanonical = EntryElement::find()->id(EntryElement::find()->id($inPeer)->status(null)->one()->getPrimaryOwnerId())->status(null)->one();
    $inOwnDraft = publicNestedEntry(app(Drafts::class)->createDraft($ownCanonical, $user->id));
    $inPeerDraft = publicNestedEntry(app(Drafts::class)->createDraft($peerCanonical, $peer->id));
    array_push($ids, $inOwnDraft, $inPeerDraft);

    // Only primary owners count, not other owners the user can view
    $ownOwnerId = EntryElement::find()->id($inOwn)->status(null)->one()->getPrimaryOwnerId();
    foreach ([$inHidden => $ownOwnerId, $doublyInHidden => $inPeer] as $nestedId => $ownerId) {
        DB::table(Table::ELEMENTS_OWNERS)->insert(['elementId' => $nestedId, 'ownerId' => $ownerId, 'sortOrder' => 2]);
    }

    actingAs(UserModel::findOrFail($user->id));
    $gql = app(Gql::class);
    $gql->flushCaches();
    $schema = $gql->getSchemaForUser($user);

    // Such as a CKEditor field's `entries`, which queries the entries its content references by ID
    $gql->setActiveSchema($schema);
    $fieldIds = array_map(intval(...), EntryResolver::prepareQuery((object) [
        'field' => EntryElement::find()->id($ids)->status(null),
    ], [], 'field')->ids());
    sort($fieldIds);

    $result = $gql->executeQuery($schema, '{ entries(id: ['.implode(', ', $ids).']) { id } }');
    $rootIds = array_map(intval(...), array_column($result['data']['entries'], 'id'));
    sort($rootIds);

    $expected = [$inPeer, $inOwn, $doublyInPeer, $inOwnDraft];
    sort($expected);
    expect($fieldIds)->toBe($expected)
        ->and($rootIds)->toBe($expected);
});

it('counts only nested entries\' primary owners and their drafts and revisions', function (): void {
    $liveOwner = publicNestedOwner(publicOwnerFactory()->create());
    $disabledOwner = publicNestedOwner(publicOwnerFactory()->create());
    DB::table(Table::ELEMENTS)->where('id', $disabledOwner->id)->update(['enabled' => false]);
    $disabled = publicNestedEntry($disabledOwner);

    $otherSection = Section::factory()->withEntryTypes($this->ownerType, $this->blockType)->create();
    Sections::refreshSections();
    $otherSectionNested = publicNestedEntry(publicNestedOwner(EntryModel::factory()->forSection($otherSection)->forEntryType($this->ownerType)->create()));

    // Add both nested entries to an owner that is public and in the schema's section
    foreach ([$disabled, $otherSectionNested] as $i => $nestedId) {
        DB::table(Table::ELEMENTS_OWNERS)->insert(['elementId' => $nestedId, 'ownerId' => $liveOwner->id, 'sortOrder' => $i + 2]);
    }

    expect(publicMcpIds())->not->toContain($disabled)
        ->and(publicGqlIds())->not->toContain($disabled);

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'name' => 'One section',
        'scope' => ["sections.{$this->section->uid}:read"],
    ]));
    expect(EntryResolver::prepareQuery((object) [
        'field' => EntryElement::find()->id([$disabled, $otherSectionNested])->status(null),
    ], [], 'field')->ids())->toBe([]);

    // A revision of an owner reuses the revisions of nested entries that haven't changed since the last one, whose
    // primary owner is the earlier (here disabled) revision
    $revisions = app(Revisions::class);
    $owner = publicNestedOwner(publicOwnerFactory()->create());
    DB::table(Table::ELEMENTS)->where('id', $owner->id)->update(['enabled' => false]);
    $disabledRevision = $revisions->createRevision(publicNestedOwner(EntryModel::find($owner->id)), force: true);
    DB::table(Table::ELEMENTS)->where('id', $owner->id)->update(['enabled' => true]);
    $liveRevision = $revisions->createRevision(publicNestedOwner(EntryModel::find($owner->id)), force: true);
    expect($liveRevision)->not->toBe($disabledRevision);
    $nestedRevision = publicNestedEntry(EntryElement::find()->id($disabledRevision)->revisions()->status(null)->one());
    DB::table(Table::ELEMENTS_OWNERS)->insert(['elementId' => $nestedRevision, 'ownerId' => $liveRevision, 'sortOrder' => 1]);

    expect(publicGqlIds(['elements.revisions:read']))->toContain($nestedRevision);
});
