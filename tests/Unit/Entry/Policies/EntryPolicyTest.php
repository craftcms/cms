<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Policies\EntryPolicy;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Sections as SectionsFacade;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->policy = app(EntryPolicy::class);

    $this->channelSection = new Section([
        'id' => 1,
        'name' => 'Blog',
        'handle' => 'blog',
        'type' => SectionType::Channel,
        'uid' => 'channel-section-uid',
        'propagationMethod' => PropagationMethod::All,
    ]);

    $this->singleSection = new Section([
        'id' => 2,
        'name' => 'Homepage',
        'handle' => 'homepage',
        'type' => SectionType::Single,
        'uid' => 'single-section-uid',
        'propagationMethod' => PropagationMethod::All,
    ]);

    $this->customPropagationSection = new Section([
        'id' => 3,
        'name' => 'Products',
        'handle' => 'products',
        'type' => SectionType::Channel,
        'uid' => 'custom-propagation-uid',
        'propagationMethod' => PropagationMethod::Custom,
    ]);
});

it('is registered with the gate', function (): void {
    expect(Gate::getPolicyFor(Entry::class))->toBeInstanceOf(EntryPolicy::class);
});

it('returns false without section for view', function (): void {
    $user = createEntryTestUser([]);
    $entry = new Entry;

    $result = $this->policy->view($user, $entry);

    expect($result)->toBeFalse();
});

it('returns false without view entries permission', function (): void {
    $user = createEntryTestUser([]);
    $entry = createEntryTestEntry($this->channelSection);

    $result = $this->policy->view($user, $entry);

    expect($result)->toBeFalse();
});

it('returns true for single with view entries permission', function (): void {
    $user = createEntryTestUser(['viewEntries:single-section-uid']);
    $entry = createEntryTestEntry($this->singleSection);

    $result = $this->policy->view($user, $entry);

    expect($result)->toBeTrue();
});

it('returns true when user is author', function (): void {
    $user = createEntryTestUser(['viewEntries:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [$user->id]);

    $result = $this->policy->view($user, $entry);

    expect($result)->toBeTrue();
});

it('returns true with view peer entries permission', function (): void {
    $user = createEntryTestUser([
        'viewEntries:channel-section-uid',
        'viewPeerEntries:channel-section-uid',
    ]);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [999]);

    $result = $this->policy->view($user, $entry);

    expect($result)->toBeTrue();
});

it('returns false for peer entry without peer permission', function (): void {
    $user = createEntryTestUser(['viewEntries:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [999]);

    $result = $this->policy->view($user, $entry);

    expect($result)->toBeFalse();
});

it('returns true for draft creator', function (): void {
    $user = createEntryTestUser(['viewEntries:channel-section-uid']);
    $entry = createEntryTestDraft($this->channelSection, draftCreatorId: $user->id);

    $result = $this->policy->view($user, $entry);

    expect($result)->toBeTrue();
});

it('returns true for peer draft with view peer drafts permission', function (): void {
    $user = createEntryTestUser([
        'viewEntries:channel-section-uid',
        'viewPeerEntryDrafts:channel-section-uid',
    ]);
    $entry = createEntryTestDraft($this->channelSection, draftCreatorId: 999);

    $result = $this->policy->view($user, $entry);

    expect($result)->toBeTrue();
});

it('returns false for peer draft without peer drafts permission', function (): void {
    $user = createEntryTestUser(['viewEntries:channel-section-uid']);
    $entry = createEntryTestDraft($this->channelSection, draftCreatorId: 999);

    $result = $this->policy->view($user, $entry);

    expect($result)->toBeFalse();
});

it('returns false without section for save', function (): void {
    $user = createEntryTestUser([]);
    $entry = new Entry;

    $result = $this->policy->save($user, $entry);

    expect($result)->toBeFalse();
});

it('requires create entries permission for new entry', function (): void {
    $user = createEntryTestUser(['createEntries:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, id: null);

    $result = $this->policy->save($user, $entry);

    expect($result)->toBeTrue();
});

it('allows gate save canonical for unpublished drafts when creating a new entry is allowed', function (): void {
    $user = createEntryTestUser(['createEntries:channel-section-uid']);
    $entry = createEntryTestDraft($this->channelSection, draftCreatorId: $user->id, id: null, unpublished: true);
    Gate::policy($entry::class, EntryPolicy::class);

    $result = Gate::forUser($user)->check('saveCanonical', $entry);

    expect($result)->toBeTrue();
});

it('does not allow saving new single entry', function (): void {
    $user = createEntryTestUser(['createEntries:single-section-uid']);
    $entry = createEntryTestEntry($this->singleSection, id: null);

    $result = $this->policy->save($user, $entry);

    expect($result)->toBeFalse();
});

it('allows draft creator to save draft', function (): void {
    $user = createEntryTestUser([]);
    $entry = createEntryTestDraft($this->channelSection, draftCreatorId: $user->id);

    $result = $this->policy->save($user, $entry);

    expect($result)->toBeTrue();
});

it('allows peer draft with save peer drafts permission', function (): void {
    $user = createEntryTestUser(['savePeerEntryDrafts:channel-section-uid']);
    $entry = createEntryTestDraft($this->channelSection, draftCreatorId: 999);

    $result = $this->policy->save($user, $entry);

    expect($result)->toBeTrue();
});

it('denies peer draft without save peer drafts permission', function (): void {
    $user = createEntryTestUser([]);
    $entry = createEntryTestDraft($this->channelSection, draftCreatorId: 999);

    $result = $this->policy->save($user, $entry);

    expect($result)->toBeFalse();
});

it('allows author to save existing entry', function (): void {
    $user = createEntryTestUser(['saveEntries:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [$user->id]);

    $result = $this->policy->save($user, $entry);

    expect($result)->toBeTrue();
});

it('allows peer entry with save peer entries permission', function (): void {
    $user = createEntryTestUser([
        'saveEntries:channel-section-uid',
        'savePeerEntries:channel-section-uid',
    ]);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [999]);

    $result = $this->policy->save($user, $entry);

    expect($result)->toBeTrue();
});

it('allows saving single with save entries permission', function (): void {
    $user = createEntryTestUser(['saveEntries:single-section-uid']);
    $entry = createEntryTestEntry($this->singleSection);

    $result = $this->policy->save($user, $entry);

    expect($result)->toBeTrue();
});

it('returns false without section for delete', function (): void {
    $user = createEntryTestUser([]);
    $entry = new Entry;

    $result = $this->policy->delete($user, $entry);

    expect($result)->toBeFalse();
});

it('does not allow deleting single entry', function (): void {
    $user = createEntryTestUser([
        'deleteEntries:single-section-uid',
        'deletePeerEntries:single-section-uid',
    ]);
    $entry = createEntryTestEntry($this->singleSection);

    $result = $this->policy->delete($user, $entry);

    expect($result)->toBeFalse();
});

it('allows deleting single draft by creator', function (): void {
    $user = createEntryTestUser([]);
    $entry = createEntryTestDraft($this->singleSection, draftCreatorId: $user->id);

    $result = $this->policy->delete($user, $entry);

    expect($result)->toBeTrue();
});

it('allows draft creator to delete draft', function (): void {
    $user = createEntryTestUser([]);
    $entry = createEntryTestDraft($this->channelSection, draftCreatorId: $user->id);

    $result = $this->policy->delete($user, $entry);

    expect($result)->toBeTrue();
});

it('allows peer draft with delete peer drafts permission', function (): void {
    $user = createEntryTestUser(['deletePeerEntryDrafts:channel-section-uid']);
    $entry = createEntryTestDraft($this->channelSection, draftCreatorId: 999);

    $result = $this->policy->delete($user, $entry);

    expect($result)->toBeTrue();
});

it('allows author to delete entry', function (): void {
    $user = createEntryTestUser(['deleteEntries:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [$user->id]);

    $result = $this->policy->delete($user, $entry);

    expect($result)->toBeTrue();
});

it('allows peer entry with delete peer entries permission', function (): void {
    $user = createEntryTestUser([
        'deleteEntries:channel-section-uid',
        'deletePeerEntries:channel-section-uid',
    ]);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [999]);

    $result = $this->policy->delete($user, $entry);

    expect($result)->toBeTrue();
});

it('returns false for duplicate of singles', function (): void {
    $user = createEntryTestUser([
        'createEntries:single-section-uid',
        'saveEntries:single-section-uid',
    ]);
    $entry = createEntryTestEntry($this->singleSection);

    $result = $this->policy->duplicate($user, $entry);

    expect($result)->toBeFalse();
});

it('requires create and save permissions for duplicate', function (): void {
    $user = createEntryTestUser([
        'createEntries:channel-section-uid',
        'saveEntries:channel-section-uid',
    ]);
    $entry = createEntryTestEntry($this->channelSection);

    $result = $this->policy->duplicate($user, $entry);

    expect($result)->toBeTrue();
});

it('fails duplicate without save permission', function (): void {
    $user = createEntryTestUser(['createEntries:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection);

    $result = $this->policy->duplicate($user, $entry);

    expect($result)->toBeFalse();
});

it('requires only create permission for duplicate as draft', function (): void {
    $user = createEntryTestUser(['createEntries:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection);

    $result = $this->policy->duplicateAsDraft($user, $entry);

    expect($result)->toBeTrue();
});

it('returns false for duplicate as draft of singles', function (): void {
    $user = createEntryTestUser(['createEntries:single-section-uid']);
    $entry = createEntryTestEntry($this->singleSection);

    $result = $this->policy->duplicateAsDraft($user, $entry);

    expect($result)->toBeFalse();
});

it('returns same result for copy as view', function (): void {
    $user = createEntryTestUser(['viewEntries:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [$user->id]);

    $viewResult = $this->policy->view($user, $entry);
    $copyResult = $this->policy->copy($user, $entry);

    expect($copyResult)->toBe($viewResult);
});

it('allows creating drafts of entries the user can view', function (): void {
    $user = createEntryTestUser(['viewEntries:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [$user->id]);

    expect($this->policy->createDrafts($user, $entry))->toBeTrue();
});

it('denies creating drafts of entries the user can’t view', function (): void {
    $user = createEntryTestUser(['viewEntries:channel-section-uid', 'saveEntries:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [999]);

    expect($this->policy->createDrafts($user, $entry))->toBeFalse();
});

it('returns false for delete for site with non-custom propagation', function (): void {
    $user = createEntryTestUser(['deleteEntriesForSite:channel-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [$user->id]);

    $result = $this->policy->deleteForSite($user, $entry);

    expect($result)->toBeFalse();
});

it('allows draft creator to delete for site', function (): void {
    $user = createEntryTestUser([]);
    $entry = createEntryTestDraft($this->customPropagationSection, draftCreatorId: $user->id);

    $result = $this->policy->deleteForSite($user, $entry);

    expect($result)->toBeTrue();
});

it('allows peer draft with delete peer drafts permission for site', function (): void {
    $user = createEntryTestUser(['deletePeerEntryDrafts:custom-propagation-uid']);
    $entry = createEntryTestDraft($this->customPropagationSection, draftCreatorId: 999);

    $result = $this->policy->deleteForSite($user, $entry);

    expect($result)->toBeTrue();
});

it('allows author to delete for site', function (): void {
    $user = createEntryTestUser(['deleteEntriesForSite:custom-propagation-uid']);
    $entry = createEntryTestEntry($this->customPropagationSection, authorIds: [$user->id]);

    $result = $this->policy->deleteForSite($user, $entry);

    expect($result)->toBeTrue();
});

it('allows peer entry with delete peer entries for site permission', function (): void {
    $user = createEntryTestUser([
        'deleteEntriesForSite:custom-propagation-uid',
        'deletePeerEntriesForSite:custom-propagation-uid',
    ]);
    $entry = createEntryTestEntry($this->customPropagationSection, authorIds: [999]);

    $result = $this->policy->deleteForSite($user, $entry);

    expect($result)->toBeTrue();
});

it('allows changing author when the entry has no authors', function (): void {
    $user = createEntryTestUser([]);
    $entry = createEntryTestEntry($this->channelSection);

    $result = $this->policy->changeAuthor($user, $entry);

    expect($result)->toBeTrue();
});

it('allows changing author for current authors', function (): void {
    $user = createEntryTestUser([]);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [$user->id]);

    $result = $this->policy->changeAuthor($user, $entry);

    expect($result)->toBeTrue();
});

it('requires peer author permission for entries authored by someone else', function (): void {
    $entry = createEntryTestEntry($this->channelSection, authorIds: [999]);

    expect($this->policy->changeAuthor(createEntryTestUser([]), $entry))->toBeFalse()
        ->and($this->policy->changeAuthor(createEntryTestUser(['changeAuthorForPeerEntries:channel-section-uid']), $entry))->toBeTrue();
});

it('allows users with view entry permission to author entries', function (): void {
    $entry = createEntryTestEntry($this->channelSection);

    expect($this->policy->author(createEntryTestUser([]), $entry))->toBeFalse()
        ->and($this->policy->author(createEntryTestUser(['viewEntries:channel-section-uid']), $entry))->toBeTrue();
});

it('allows current authors to move entries when a compatible section exists', function (): void {
    $entryType = new EntryType(['id' => 7]);
    $compatibleSection = createEntryTestSectionWithEntryTypes(4, 'target-section-uid', [$entryType]);
    SectionsFacade::shouldReceive('getAllSections')->andReturn(collect([$compatibleSection]));

    $user = createEntryTestUser(['saveEntries:channel-section-uid', 'viewEntries:target-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [$user->id], typeId: 7);

    $result = $this->policy->move($user, $entry);

    expect($result)->toBeTrue();
});

it('requires save peer entries permission to move entries authored by someone else', function (): void {
    $entryType = new EntryType(['id' => 7]);
    $compatibleSection = createEntryTestSectionWithEntryTypes(4, 'target-section-uid', [$entryType]);
    SectionsFacade::shouldReceive('getAllSections')->andReturn(collect([$compatibleSection]));

    $entry = createEntryTestEntry($this->channelSection, authorIds: [999], typeId: 7);

    expect($this->policy->move(createEntryTestUser(['saveEntries:channel-section-uid', 'viewEntries:target-section-uid']), $entry))->toBeFalse()
        ->and($this->policy->move(createEntryTestUser([
            'saveEntries:channel-section-uid',
            'savePeerEntries:channel-section-uid',
            'viewEntries:target-section-uid',
        ]), $entry))->toBeTrue();
});

it('does not move entries without a compatible section the user can view', function (): void {
    $otherSection = createEntryTestSectionWithEntryTypes(4, 'other-section-uid', [new EntryType(['id' => 8])]);
    $hiddenSection = createEntryTestSectionWithEntryTypes(5, 'hidden-section-uid', [new EntryType(['id' => 7])]);
    SectionsFacade::shouldReceive('getAllSections')->andReturn(collect([$otherSection, $hiddenSection]));

    $user = createEntryTestUser(['saveEntries:channel-section-uid', 'viewEntries:other-section-uid']);
    $entry = createEntryTestEntry($this->channelSection, authorIds: [$user->id], typeId: 7);

    expect($this->policy->move($user, $entry))->toBeFalse();

    $user->grantedPermissions[] = 'viewEntries:hidden-section-uid';

    expect($this->policy->move($user, $entry))->toBeTrue();
});

it('does not treat a missing user id as the draft creator when moving drafts', function (): void {
    $entryType = new EntryType(['id' => 7]);
    $compatibleSection = createEntryTestSectionWithEntryTypes(4, 'target-section-uid', [$entryType]);
    SectionsFacade::shouldReceive('getAllSections')->andReturn(collect([$compatibleSection]));

    $user = createEntryTestUser(['saveEntries:channel-section-uid', 'viewEntries:target-section-uid']);
    $user->id = null;
    $entry = createEntryTestEntry($this->channelSection, typeId: 7);
    $entry->draftId = 100;
    $entry->draftCreatorId = null;

    $result = $this->policy->move($user, $entry);

    expect($result)->toBeFalse();
});

// Helper functions
function createEntryTestUser(array $permissions): User
{
    $user = new class extends User
    {
        public array $grantedPermissions = [];

        public function can($abilities, $arguments = []): bool
        {
            if (is_array($abilities)) {
                return array_all($abilities, fn (string|UnitEnum $ability) => $this->can($ability, $arguments));
            }

            return in_array($abilities, $this->grantedPermissions, true);
        }
    };

    // Below the file's hardcoded 999 "peer" author/creator id, so a random
    // user never accidentally becomes its own peer and flips these assertions.
    $user->id = random_int(1, 998);
    $user->grantedPermissions = $permissions;

    return $user;
}

function createEntryTestEntry(Section $section, ?int $id = 100, array $authorIds = [], int $typeId = 1): Entry
{
    $entry = new class extends Entry
    {
        public ?Section $mockSection = null;

        public ?EntryType $mockType = null;

        public array $mockAuthorIds = [];

        public function getSection(): ?Section
        {
            return $this->mockSection;
        }

        public function getType(): EntryType
        {
            return $this->mockType;
        }

        public function getAuthorIds(): array
        {
            return $this->mockAuthorIds;
        }
    };

    $entry->id = $id;
    $entry->siteId = null;
    $entry->sectionId = $section->id;
    $entry->mockSection = $section;
    $entry->mockType = new EntryType(['id' => $typeId]);
    $entry->mockAuthorIds = $authorIds;

    return $entry;
}

function createEntryTestSectionWithEntryTypes(int $id, string $uid, array $entryTypes): Section
{
    $section = new class extends Section
    {
        public array $mockEntryTypes = [];

        public function getEntryTypes(): array
        {
            return $this->mockEntryTypes;
        }
    };

    $section->id = $id;
    $section->uid = $uid;
    $section->type = SectionType::Channel;
    $section->mockEntryTypes = $entryTypes;

    return $section;
}

function createEntryTestDraft(Section $section, int $draftCreatorId, ?int $id = 100, bool $unpublished = false): Entry
{
    $entry = new class extends Entry
    {
        public ?Section $mockSection = null;

        public bool $mockIsCanonical = false;

        public function getSection(): ?Section
        {
            return $this->mockSection;
        }

        public function getIsCanonical(): bool
        {
            return $this->mockIsCanonical;
        }
    };

    $entry->id = $id;
    $entry->siteId = null;
    $entry->sectionId = $section->id;
    $entry->mockSection = $section;
    $entry->mockIsCanonical = $unpublished;
    $entry->draftId = 100;
    $entry->draftCreatorId = $draftCreatorId;

    return $entry;
}
