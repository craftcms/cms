<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Elements as ElementsService;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Http\Controllers\Elements\DuplicateElementController;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\BulkOps;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\Fluent\AssertableJson;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());

    $this->entryType = EntryType::factory()->create();
    $this->section = Section::factory()->withEntryTypes($this->entryType)->create([
        'handle' => 'blog',
        'enableVersioning' => true,
    ]);
});

describe('duplicate', function (): void {
    it('requires authentication', function (): void {
        Auth::logout();

        postJson(action([DuplicateElementController::class, 'duplicate']), [
            'elementType' => Entry::class,
        ])->assertUnauthorized();
    });

    it('returns 400 when no element is identified by the request', function (): void {
        postJson(action([DuplicateElementController::class, 'duplicate']), [
            'elementType' => Entry::class,
            'elementId' => 999999,
            'siteId' => Sites::getPrimarySite()->id,
        ])->assertBadRequest();
    });

    it('returns 400 for revisions', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);
        /** @var Entry $revision */
        $revision = Elements::getElementById(app(Revisions::class)->createRevision($entry, auth()->id()));

        postJson(action([DuplicateElementController::class, 'duplicate']), [
            'elementType' => Entry::class,
            'revisionId' => $revision->revisionId,
            'siteId' => $revision->siteId,
        ])->assertBadRequest();
    });

    it('forbids duplicating an element without permission', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);

        $viewer = UserModel::factory()
            ->withPermissions([
                'accessCp',
                sprintf('editSite:%s', Sites::getPrimarySite()->uid),
                sprintf('viewEntries:%s', $this->section->uid),
                sprintf('viewPeerEntries:%s', $this->section->uid),
            ])
            ->createElement();

        actingAs($viewer);

        postJson(action([DuplicateElementController::class, 'duplicate']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
        ])->assertForbidden();
    });

    it('returns a failure response when duplication raises an invalid element exception', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);
        $entry->errors()->add('title', 'Title is invalid.');

        $elements = Mockery::mock(ElementsService::class);
        $elements->shouldReceive('duplicateElement')
            ->once()
            ->andThrow(new InvalidElementException($entry));

        app()->instance(ElementsService::class, $elements);

        postJson(action([DuplicateElementController::class, 'duplicate']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
        ])->assertBadRequest()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('message', t('Couldn’t duplicate {type}.', ['type' => Entry::lowerDisplayName()]))
                ->where('errors.title.0', 'Title is invalid.')
                ->etc()
            );
    });

    it('duplicates a canonical element', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);

        $response = postJson(action([DuplicateElementController::class, 'duplicate']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
        ])->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('message', t('{type} duplicated.', ['type' => Entry::displayName()]))
                ->where('modelName', 'element')
                ->where('element.title', 'Canonical Title')
                ->etc()
            );

        /** @var Entry $duplicate */
        $duplicate = Entry::find()
            ->id($response->json('element.id'))
            ->siteId($entry->siteId)
            ->status(null)
            ->one();

        expect($duplicate)->not->toBeNull()
            ->and($duplicate->id)->not->toBe($entry->id)
            ->and($duplicate->getCanonicalId())->toBe($duplicate->id)
            ->and($duplicate->draftId)->toBeNull()
            ->and($duplicate->title)->toBe('Canonical Title');
    });

    it('returns the stored creator when saving a canonical element as a new unpublished draft', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);

        $response = postJson(action([DuplicateElementController::class, 'duplicate']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'asUnpublishedDraft' => true,
        ])->assertOk();

        $storedCreatorId = DB::table(Table::DRAFTS)
            ->where('id', $response->json('element.draftId'))
            ->value('creatorId');

        expect($storedCreatorId)->toBe(auth()->id())
            ->and($response->json('element.draftCreatorId'))->toBe($storedCreatorId);
    });

    it('leaves no unused draft when saving a draft as a new entry', function (): void {
        $entry = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->createElement();
        $draft = app(Drafts::class)->createDraft($entry, auth()->id());

        $response = postJson(action([DuplicateElementController::class, 'duplicate']), [
            'elementType' => Entry::class,
            'draftId' => $draft->draftId,
            'siteId' => $draft->siteId,
            'asUnpublishedDraft' => true,
        ])->assertOk();

        expect(DB::table(Table::DRAFTS)->pluck('id')->all())->toEqualCanonicalizing([
            $draft->draftId,
            $response->json('element.draftId'),
        ]);
        expect(Entry::find()->draftId($draft->draftId)->status(null)->one()?->id)->toBe($draft->id);
    });

    it('saves an untitled entry as an unpublished draft on both sites', function (): void {
        $this->entryType->update(['hasTitleField' => false]);
        $site = Site::factory()->create();
        SectionSiteSettings::factory()->create([
            'sectionId' => $this->section->id,
            'siteId' => $site->id,
            'hasUrls' => true,
            'uriFormat' => 'blog/{slug}',
        ]);
        $entry = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)
            ->createElement(['title' => '', 'slug' => 'original']);
        expect(Elements::saveElement($entry))->toBeTrue();
        expect(Entry::find()->id($entry->id)->siteId($site->id)->status(null)->one()->title)->toBeEmpty();

        $response = postJson(action([DuplicateElementController::class, 'duplicate']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'asUnpublishedDraft' => true,
        ])->assertOk();

        $copies = Entry::find()->draftId($response->json('element.draftId'))->siteId('*')->status(null)->all();
        expect($copies)->toHaveCount(2);
        foreach ($copies as $copy) {
            expect($copy->getIsUnpublishedDraft())->toBeTrue()
                ->and(ElementHelper::isTempSlug($copy->slug))->toBeTrue();
        }
    });

    it('duplicates a provisional draft as an unpublished draft and deletes the provisional source', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);
        /** @var Entry $draft */
        $draft = app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true);

        $response = postJson(action([DuplicateElementController::class, 'duplicate']), [
            'elementType' => Entry::class,
            'draftId' => $draft->draftId,
            'siteId' => $draft->siteId,
            'asUnpublishedDraft' => true,
            'deleteProvisionalDraft' => true,
        ])->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('message', t('{type} duplicated.', ['type' => Entry::displayName()]))
                ->where('element.draftName', t('First draft'))
                ->etc()
            );

        /** @var Entry $duplicate */
        $duplicate = Entry::find()
            ->id($response->json('element.id'))
            ->drafts()
            ->status(null)
            ->one();

        expect($duplicate)->not->toBeNull()
            ->and($duplicate->draftId)->not->toBeNull()
            ->and($duplicate->getIsUnpublishedDraft())->toBeTrue()
            ->and($duplicate->draftName)->toBe(t('First draft'))
            ->and(Entry::find()->draftId($draft->draftId)->status(null)->one())->toBeNull();
    });
});

describe('bulkDuplicate', function (): void {
    it('requires authentication', function (): void {
        Auth::logout();

        postJson(action([DuplicateElementController::class, 'bulkDuplicate']))->assertUnauthorized();
    });

    it('validates the payload', function (): void {
        postJson(action([DuplicateElementController::class, 'bulkDuplicate']), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['elements', 'newAttributes']);
    });

    it('skips unidentified elements', function (): void {
        postJson(action([DuplicateElementController::class, 'bulkDuplicate']), [
            'elements' => [[
                'type' => Entry::class,
                'id' => 999999,
                'siteId' => Sites::getPrimarySite()->id,
            ]],
            'newAttributes' => [
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
            ],
        ])->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('message', mb_ucfirst(t('{type} duplicated.', ['type' => Entry::displayName()])))
                ->where('newElements', [])
                ->etc()
            )
            ->assertCpMessage('success', mb_ucfirst(t('{type} duplicated.', ['type' => Entry::displayName()])));
    });

    it('forbids bulk duplication when the user cannot duplicate the element', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);

        $viewer = UserModel::factory()
            ->withPermissions([
                'accessCp',
                sprintf('editSite:%s', Sites::getPrimarySite()->uid),
                sprintf('viewEntries:%s', $this->section->uid),
                sprintf('viewPeerEntries:%s', $this->section->uid),
            ])
            ->createElement();

        actingAs($viewer);

        postJson(action([DuplicateElementController::class, 'bulkDuplicate']), [
            'elements' => [[
                'type' => Entry::class,
                'id' => $entry->id,
                'siteId' => $entry->siteId,
            ]],
            'newAttributes' => [
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
            ],
        ])->assertForbidden();
    });

    it('does not allow bulk duplicate attributes to target an existing element ID', function (): void {
        $source = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Source Title',
                'slug' => 'source-title',
            ]);
        $target = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Target Title',
                'slug' => 'target-title',
            ]);

        postJson(action([DuplicateElementController::class, 'bulkDuplicate']), [
            'elements' => [[
                'type' => Entry::class,
                'id' => $source->id,
                'siteId' => $source->siteId,
            ]],
            'newAttributes' => [
                'id' => $target->id,
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
                'title' => 'Injected Title',
            ],
        ])->assertBadRequest();

        $duplicate = Entry::find()
            ->title('Injected Title')
            ->siteId($source->siteId)
            ->status(null)
            ->one();
        $target = Entry::find()
            ->id($target->id)
            ->siteId($target->siteId)
            ->status(null)
            ->one();

        expect($duplicate)->toBeNull()
            ->and($target->title)->toBe('Target Title');
    });

    it('keeps bulk duplication atomic and cleans up bulk state', function (?string $failure): void {
        $entries = collect(['First title', 'Second title'])->map(fn (string $title) => EntryModel::factory()
            ->forSection($this->section)->forEntryType($this->entryType)->createElement(['title' => $title]));
        $originalPostDate = DB::table(Table::ENTRIES)->where('id', $entries[0]->id)->value('postDate');
        $deferredCalls = 0;
        BulkOps::defer(ElementSaved::class, function () use ($entries, &$deferredCalls): void {
            $deferredCalls++;
            DB::table(Table::ENTRIES)->where('id', $entries[0]->id)->update(['postDate' => '2030-01-01 00:00:00']);
        });

        if ($failure === 'authorization') {
            $gate = Mockery::mock(Gate::getFacadeRoot())->makePartial();
            $gate->shouldReceive('check')->withArgs(fn (string $ability, mixed $element) => $ability === 'duplicate' && $element instanceof Entry && $element->duplicateOf?->id === $entries[1]->id
            )->once()->andReturn(false);
            Gate::swap($gate);
        }

        $persistedIds = [];
        Event::listen(ElementSaved::class, function (ElementSaved $event) use (&$persistedIds): void {
            if ($event->element instanceof Entry && $event->element->duplicateOf !== null && $event->element->getIsCanonical()) {
                $persistedIds[] = $event->element->id;
                expect(DB::table(Table::ENTRIES)->where('id', $event->element->id)->exists())->toBeTrue();
                expect(BulkOps::activeKeys())->not->toBeEmpty();
            }
        });
        Event::listen(ElementSaving::class, function (ElementSaving $event) use ($entries, $failure): void {
            if ($failure === 'invalid' && $event->element->duplicateOf?->id === $entries[1]->id) {
                $event->element->errors()->add('title', 'Title is invalid.');
                $event->isValid = false;
            }
        });

        $response = postJson(action([DuplicateElementController::class, 'bulkDuplicate']), [
            'elements' => [
                ['type' => Entry::class, 'id' => $entries[0]->id, 'siteId' => $entries[0]->siteId],
                ['type' => Entry::class, 'id' => 999999, 'siteId' => $entries[0]->siteId],
                ['type' => Entry::class, 'id' => $entries[1]->id, 'siteId' => $entries[1]->siteId],
            ],
            'newAttributes' => ['sectionId' => $this->section->id, 'typeId' => $this->entryType->id],
        ]);

        if ($failure === 'invalid') {
            $response->assertBadRequest()->assertJsonPath('message', t('Couldn’t duplicate {type}.', ['type' => Entry::lowerDisplayName()]))
                ->assertJsonPath('errors.title', ['Title is invalid.'])->assertJsonPath('element.title', 'Second title');
        } elseif ($failure === 'authorization') {
            $response->assertForbidden();
        } else {
            $response->assertOk()->assertJsonCount(2, 'newElements')
                ->assertJsonPath('newElements.0.id', $persistedIds[0])->assertJsonPath('newElements.0.title', 'First title')
                ->assertJsonPath('newElements.1.id', $persistedIds[1])->assertJsonPath('newElements.1.title', 'Second title');
        }

        expect($persistedIds)->toHaveCount($failure === null ? 2 : 1);
        expect(Entry::find()->status(null)->count())->toBe($failure === null ? 4 : 2);
        expect(DB::table(Table::ENTRIES)->whereIn('id', $persistedIds)->count())->toBe($failure === null ? 2 : 0);
        expect($deferredCalls)->toBe(1);
        expect(DB::table(Table::ENTRIES)->where('id', $entries[0]->id)->value('postDate'))
            ->toBe($failure === null ? '2030-01-01 00:00:00' : $originalPostDate);
        expect(BulkOps::activeKeys())->toBe([]);
        expect(DB::table(Table::ELEMENTS_BULKOPS)->count())->toBe(0);
        expect(DB::table(Table::BULKOPEVENTS)->count())->toBe(0);
    })->with(['invalid', 'authorization', null]);

    it('keeps drafts as drafts', function (string $source, bool $intoMatrixField, bool $expectDraft): void {
        $siteId = Sites::getPrimarySite()->id;

        if ($source === 'unpublishedDraft') {
            $entry = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
                'siteId' => $siteId,
                'title' => 'Harbour lights',
            ]);
            expect(app(Drafts::class)->saveElementAsDraft($entry, auth()->id()))->toBeTrue();
        } else {
            $entry = EntryModel::factory()
                ->forSection($this->section)
                ->forEntryType($this->entryType)
                ->createElement(['title' => 'Harbour lights']);

            if ($source === 'draft') {
                $entry = app(Drafts::class)->createDraft($entry, auth()->id());
            }
        }

        if ($intoMatrixField) {
            $fixture = EntryModel::factory()
                ->withField('items', Matrix::class, ['entryTypes' => [$this->entryType->id]])
                ->createElementWithFields();
            $newAttributes = [
                'primaryOwnerId' => $fixture->element->id,
                'ownerId' => $fixture->element->id,
                'fieldId' => $fixture->field('items')->id,
                'siteId' => $siteId,
            ];
        } else {
            // What the entry index sends
            $newAttributes = [
                'sectionId' => $this->section->id,
                'placeInStructure' => true,
                'siteId' => $siteId,
            ];
        }

        $response = postJson(action([DuplicateElementController::class, 'bulkDuplicate']), [
            // What the control panel's clipboard stores
            'elements' => [[
                'type' => Entry::class,
                'id' => $entry->id,
                'draftId' => $entry->draftId,
                'siteId' => $siteId,
            ]],
            'newAttributes' => $newAttributes,
        ])->assertOk();

        $newId = $response->json('newElements.0.id');
        $copy = Entry::find()->id($newId)->siteId($siteId)->drafts(null)->status(null)->one();

        expect($copy)->not->toBeNull()
            ->and($copy->getIsUnpublishedDraft())->toBe($expectDraft)
            ->and(Entry::find()->id($newId)->siteId($siteId)->exists())->toBe(! $expectDraft);
    })->with([
        'draft of a live entry' => ['draft', false, true],
        'unpublished draft' => ['unpublishedDraft', false, true],
        'live entry' => ['canonical', false, false],
        'draft into a Matrix field' => ['draft', true, false],
    ]);

    it('keeps a copied provisional draft', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement(['title' => 'Harbour lights']);
        $draft = app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true);

        postJson(action([DuplicateElementController::class, 'bulkDuplicate']), [
            'elements' => [[
                'type' => Entry::class,
                'id' => $draft->id,
                'draftId' => $draft->draftId,
                'siteId' => $draft->siteId,
            ]],
            'newAttributes' => ['sectionId' => $this->section->id, 'siteId' => $draft->siteId],
        ])->assertOk();

        expect(Entry::find()->draftId($draft->draftId)->provisionalDrafts()->siteId($draft->siteId)->status(null)->exists())->toBeTrue();
    });

    it('lets users who can only create entries paste drafts but not live entries', function (bool $asDraft): void {
        $site = Sites::getPrimarySite();
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'siteId' => $site->id,
            'title' => 'Harbour lights',
        ]);
        expect($asDraft
            ? app(Drafts::class)->saveElementAsDraft($entry, auth()->id())
            : Elements::saveElement($entry)
        )->toBeTrue();

        actingAs(UserModel::factory()
            ->withPermissions([
                'accessCp',
                sprintf('editSite:%s', $site->uid),
                sprintf('viewEntries:%s', $this->section->uid),
                sprintf('viewPeerEntries:%s', $this->section->uid),
                sprintf('viewPeerEntryDrafts:%s', $this->section->uid),
                sprintf('createEntries:%s', $this->section->uid),
            ])
            ->createElement());

        $response = postJson(action([DuplicateElementController::class, 'bulkDuplicate']), [
            'elements' => [[
                'type' => Entry::class,
                'id' => $entry->id,
                'draftId' => $entry->draftId,
                'siteId' => $site->id,
            ]],
            'newAttributes' => ['sectionId' => $this->section->id, 'siteId' => $site->id],
        ]);

        $asDraft
            ? $response->assertOk()->assertJsonPath('newElements.0.draftId', fn ($draftId) => $draftId !== null)
            : $response->assertForbidden();
    })->with([
        'draft' => [true],
        'live entry' => [false],
    ]);

    it('duplicates revisions as regular elements', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Original Title',
                'slug' => 'original-title',
            ]);
        /** @var Entry $revision */
        $revision = Elements::getElementById(app(Revisions::class)->createRevision($entry, auth()->id()));

        $response = postJson(action([DuplicateElementController::class, 'bulkDuplicate']), [
            'elements' => [[
                'type' => Entry::class,
                'revisionId' => $revision->revisionId,
                'siteId' => $revision->siteId,
            ]],
            'newAttributes' => [
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
            ],
        ])->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('message', mb_ucfirst(t('{type} duplicated.', ['type' => Entry::displayName()])))
                ->has('newElements', 1)
                ->where('newElements.0.title', 'Original Title')
                ->etc()
            )
            ->assertCpMessage('success', mb_ucfirst(t('{type} duplicated.', ['type' => Entry::displayName()])));

        /** @var Entry $duplicate */
        $duplicate = Entry::find()
            ->id($response->json('newElements.0.id'))
            ->siteId($entry->siteId)
            ->status(null)
            ->one();

        expect($duplicate)->not->toBeNull()
            ->and($duplicate->id)->not->toBe($entry->id)
            ->and($duplicate->revisionId)->toBeNull()
            ->and($duplicate->title)->toBe('Original Title');
    });
});
