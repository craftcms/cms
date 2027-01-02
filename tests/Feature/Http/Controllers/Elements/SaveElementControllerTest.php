<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\Elements as ElementsService;
use CraftCms\Cms\Element\ElementTypes;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Exceptions\UnsupportedSiteException;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Http\Controllers\Elements\DeleteElementController;
use CraftCms\Cms\Http\Controllers\Elements\EditElementController;
use CraftCms\Cms\Http\Controllers\Elements\ElementDraftsController;
use CraftCms\Cms\Http\Controllers\Elements\SaveElementController;
use CraftCms\Cms\Release\Releases;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes as EntryTypesFacade;
use CraftCms\Cms\Support\Facades\Fields as FieldsFacade;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\Workflow\Models\Workflow;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\Fluent\AssertableJson;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());

    $this->entryType = EntryType::factory()->create();
    $this->section = Section::factory()->withEntryTypes($this->entryType)->create([
        'handle' => 'news',
        'enableVersioning' => true,
    ]);
});

/** A saved, disabled entry. `enabled` lives on `elements`, so not a factory attribute. */
function disabledEntry(Section $section, EntryType $entryType): Entry
{
    $entry = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->createElement([
            'title' => 'Canonical Title',
            'slug' => 'canonical-title',
        ]);

    /** @var Entry $element */
    $element = Entry::find()->id($entry->id)->status(null)->one();
    $element->enabled = false;
    Elements::saveElement($element);

    return $element;
}

function createSaveElementMatrixFixture(): array
{
    $innerField = Field::factory()->create([
        'name' => 'Inner Text',
        'handle' => 'innerText',
        'type' => PlainText::class,
    ]);

    $matrixEntryType = EntryType::factory()
        ->withField($innerField)
        ->create([
            'name' => 'Matrix Block',
            'handle' => 'matrixBlock',
            'hasTitleField' => true,
        ]);

    $matrixField = Field::factory()->create([
        'name' => 'Matrix Field',
        'handle' => 'matrixField',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$matrixEntryType->id]],
    ]);

    $ownerType = EntryType::factory()
        ->withField($matrixField)
        ->create([
            'name' => 'Owner',
            'handle' => 'owner',
            'hasTitleField' => true,
        ]);

    $section = Section::factory()
        ->withEntryTypes($ownerType)
        ->create([
            'handle' => 'owners',
        ]);

    $owner = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->createElement([
            'title' => 'Owner Entry',
            'slug' => Str::slug('Owner Entry '.Str::random(6)),
        ]);

    EntryTypesFacade::refreshEntryTypes();
    FieldsFacade::invalidateCaches();

    $matrixField = FieldsFacade::getFieldById($matrixField->id);
    /** @var Entry $owner */
    $owner = Entry::find()->id($owner->id)->status(null)->one();

    $blockUid = Str::uuid()->toString();
    $owner->setFieldValueFromRequest('matrixField', [
        'entries' => [
            "uid:$blockUid" => [
                'type' => $matrixEntryType->handle,
                'title' => 'Block 1',
                'enabled' => true,
                'fields' => [
                    'innerText' => 'Canonical matrix value',
                ],
            ],
        ],
        'sortOrder' => [$blockUid],
    ]);

    expect(Elements::saveElement($owner))->toBeTrue();

    $owner = Entry::find()->id($owner->id)->status(null)->one();
    $canonicalBlock = $owner->getFieldValue('matrixField')->status(null)->one();
    $ownerDraft = app(Drafts::class)->createDraft($owner, auth()->id(), name: 'Owner Draft');
    $draftBlock = app(Drafts::class)->createDraft($canonicalBlock, auth()->id(), name: 'Block Draft');

    /** @var Entry $ownerDraft */
    $ownerDraft = Entry::find()
        ->draftId($ownerDraft->draftId)
        ->siteId($ownerDraft->siteId)
        ->status(null)
        ->one();
    $draftBlock = Entry::find()
        ->draftId($draftBlock->draftId)
        ->fieldId($matrixField->id)
        ->ownerId($owner->id)
        ->drafts()
        ->siteId($draftBlock->siteId)
        ->status(null)
        ->one();

    return [
        'field' => $matrixField,
        'owner' => $owner,
        'ownerDraft' => $ownerDraft,
        'canonicalBlock' => $canonicalBlock,
        'draftBlock' => $draftBlock,
    ];
}

it('saves canonical workflow changes as a draft', function (): void {
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $entry = EntryModel::factory()
        ->forSection($this->section)
        ->forEntryType($this->entryType)
        ->createElement(['title' => 'Canonical Title']);

    $response = postJson(action([SaveElementController::class, 'store']), [
        'elementType' => Entry::class,
        'elementId' => $entry->id,
        'siteId' => $entry->siteId,
        'title' => 'Draft Title',
    ])->assertOk();

    /** @var Entry $draft */
    $draft = Entry::find()->draftOf($entry->id)->drafts()->status(null)->one();
    expect(Entry::find()->id($entry->id)->status(null)->one()->title)->toBe('Canonical Title')
        ->and($draft->title)->toBe('Draft Title')
        ->and($draft->isProvisionalDraft)->toBeFalse()
        ->and($response->json('element.id'))->toBe($draft->id);
});

it('saves disabled workflow entries without requiring review', function (): void {
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $entry = disabledEntry($this->section, $this->entryType);

    postJson(action([SaveElementController::class, 'store']), [
        'elementType' => Entry::class,
        'elementId' => $entry->id,
        'siteId' => $entry->siteId,
        'enabled' => false,
        'title' => 'Updated while disabled',
    ])->assertOk();

    expect(Entry::find()->id($entry->id)->status(null)->one()->title)->toBe('Updated while disabled')
        ->and(Entry::find()->draftOf($entry->id)->drafts()->status(null)->count())->toBe(0);
});

describe('store', function (): void {
    it('requires authentication', function (): void {
        Auth::logout();

        postJson(action([SaveElementController::class, 'store']))->assertUnauthorized();
    });

    it('returns any response resolved by the element request', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);

        post(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'draftId' => 999999,
        ])->assertRedirect($entry->getCpEditUrl());
    });

    it('returns 400 when no element is identified by the request', function (): void {
        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'siteId' => Sites::getPrimarySite()->id,
        ])->assertBadRequest();
    });

    it('returns 400 for drafts', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);
        /** @var Entry $draft */
        $draft = app(Drafts::class)->createDraft($entry, auth()->id(), name: 'Existing Draft');

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'draftId' => $draft->draftId,
            'siteId' => $draft->siteId,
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
        $revisionId = app(Revisions::class)->createRevision($entry, auth()->id());

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'revisionId' => $revisionId,
            'siteId' => $entry->siteId,
        ])->assertBadRequest();
    });

    it('ignores sensitive attributes when saving a user element', function (): void {
        $editor = UserModel::factory()->admin()->createElement();
        $targetUser = UserModel::factory()->createElement();
        $originalPassword = DB::table(Table::USERS)
            ->where('id', $targetUser->id)
            ->value('password');
        $originalEmail = $targetUser->email;

        actingAs($editor);

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => User::class,
            'elementId' => $targetUser->id,
            'email' => 'updated@example.com',
            'firstName' => 'Updated',
            'newPassword' => 'SecurePassword123!',
        ])->assertOk();

        $userRecord = DB::table(Table::USERS)
            ->where('id', $targetUser->id)
            ->first();

        expect($userRecord->password)->toBe($originalPassword)
            ->and($userRecord->email)->toBe($originalEmail)
            ->and($userRecord->firstName)->toBe('Updated');
    });

    it('keeps a user’s password reset requirement when saving the user element', function (): void {
        $targetUser = UserModel::factory()->createElement();
        DB::table(Table::USERS)
            ->where('id', $targetUser->id)
            ->update(['passwordResetRequired' => true]);

        actingAs(UserModel::factory()->admin()->createElement());

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => User::class,
            'elementId' => $targetUser->id,
            'fullName' => 'Updated Name',
        ])->assertOk();

        $userRecord = DB::table(Table::USERS)
            ->where('id', $targetUser->id)
            ->first();

        expect($userRecord->fullName)->toBe('Updated Name')
            ->and((bool) $userRecord->passwordResetRequired)->toBeTrue();
    });

    it('doesn’t let non-admins change other users’ usernames', function (): void {
        Edition::set(Edition::Pro);

        $admin = UserModel::factory()->admin()->createElement(['username' => 'original-admin']);

        actingAs(UserModel::factory()
            ->withPermissions(['accessCp', 'viewUsers', 'editUsers'])
            ->createElement());

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => User::class,
            'elementId' => $admin->id,
            'username' => 'renamed-by-editor',
            'firstName' => 'Updated',
        ])->assertOk();

        $adminRecord = DB::table(Table::USERS)->where('id', $admin->id)->first();

        expect($adminRecord->username)->toBe('original-admin')
            ->and($adminRecord->firstName)->toBe('Updated');
    });

    it('lets non-admins change their own username', function (): void {
        Edition::set(Edition::Pro);

        $editor = UserModel::factory()
            ->withPermissions(['accessCp', 'viewUsers', 'editUsers'])
            ->createElement(['username' => 'editor']);

        actingAs($editor);

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => User::class,
            'elementId' => $editor->id,
            'username' => 'renamed-self',
        ])->assertOk();

        expect(DB::table(Table::USERS)->where('id', $editor->id)->value('username'))->toBe('renamed-self');
    });

    it('lets admins change other users’ usernames', function (): void {
        Edition::set(Edition::Pro);

        $editor = UserModel::factory()->createElement(['username' => 'editor']);

        actingAs(UserModel::factory()->admin()->createElement());

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => User::class,
            'elementId' => $editor->id,
            'username' => 'renamed-by-admin',
        ])->assertOk();

        expect(DB::table(Table::USERS)->where('id', $editor->id)->value('username'))->toBe('renamed-by-admin');
    });

    it('forbids saving when the user cannot save the element', function (): void {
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

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'title' => 'Updated Title',
        ])->assertForbidden();
    });

    it('doesn’t let a draft authorize changes to its canonical entry’s nested entries', function (): void {
        $fixture = createSaveElementMatrixFixture();
        /** @var Entry $owner */
        $owner = $fixture['owner'];
        $section = $owner->getSection();
        $viewer = UserModel::factory()
            ->withPermissions([
                'accessCp',
                sprintf('editSite:%s', $owner->getSite()->uid),
                sprintf('viewEntries:%s', $section->uid),
                sprintf('viewPeerEntries:%s', $section->uid),
            ])
            ->createElement();
        $viewerGate = Gate::forUser($viewer);
        $adminGate = Gate::forUser(UserModel::factory()->admin()->createElement());

        // Anyone who can view the entry can create a draft of it, which shares the entry's nested entries
        $draft = app(Drafts::class)->createDraft($owner, $viewer->id);
        $sharedBlock = Entry::find()
            ->id($fixture['canonicalBlock']->id)
            ->fieldId($fixture['field']->id)
            ->ownerId($draft->id)
            ->status(null)
            ->one();

        // The draft lets the viewer save the shared block within it...
        expect($viewerGate->check('save', $sharedBlock))->toBeTrue()
            ->and($viewerGate->check('save', $fixture['canonicalBlock']))->toBeTrue()
            // ...but not the canonical block, which is also the live entry's content
            ->and($viewerGate->check('saveCanonical', $sharedBlock))->toBeFalse()
            ->and($viewerGate->check('saveWithOwners', $sharedBlock))->toBeFalse()
            ->and($viewerGate->check('saveWithOwners', $fixture['canonicalBlock']))->toBeFalse()
            ->and($adminGate->check('saveCanonical', $sharedBlock))->toBeTrue()
            ->and($adminGate->check('saveWithOwners', $sharedBlock))->toBeTrue();

        actingAs($viewer);

        $sharedBlockParams = [
            'elementType' => Entry::class,
            'elementId' => $sharedBlock->id,
            'siteId' => $sharedBlock->siteId,
            'ownerId' => $draft->id,
            'fieldId' => $fixture['field']->id,
        ];

        postJson(action([SaveElementController::class, 'store']), [
            ...$sharedBlockParams,
            'title' => 'Changed by a viewer',
        ])->assertForbidden();

        postJson(action([DeleteElementController::class, 'destroy']), $sharedBlockParams)->assertForbidden();

        $liveBlock = Entry::find()->id($sharedBlock->id)->status(null)->one();
        expect($liveBlock)->not->toBeNull()
            ->and($liveBlock->title)->toBe('Block 1');

        // Blocks created in the draft stay editable, but can't be added to the live entry
        $blockUid = Str::uuid()->toString();
        $draft->setFieldValueFromRequest('matrixField', [
            'entries' => [
                "uid:$blockUid" => [
                    'type' => 'matrixBlock',
                    'title' => 'Draft block',
                    'enabled' => true,
                ],
            ],
            'sortOrder' => [$blockUid],
        ]);
        expect(Elements::saveElement($draft))->toBeTrue();

        /** @var Entry $draftBlock */
        $draftBlock = Entry::find()
            ->fieldId($fixture['field']->id)
            ->primaryOwnerId($draft->id)
            ->status(null)
            ->one();

        expect($viewerGate->check('saveWithOwners', $draftBlock))->toBeTrue();

        $liveOwnershipCount = fn (int $elementId): int => DB::table(Table::ELEMENTS_OWNERS)
            ->where('elementId', $elementId)
            ->where('ownerId', $owner->id)
            ->count();
        $draftBlockParams = [
            'elementType' => Entry::class,
            'elementId' => $draftBlock->id,
            'siteId' => $draftBlock->siteId,
            'ownerId' => $draft->id,
            'fieldId' => $fixture['field']->id,
        ];

        // Posting the live entry as its primary owner is caught after the params are applied.
        // (The store route keeps its controller, and the request injected into it, from the first request above.)
        Route::getRoutes()->getByAction(SaveElementController::class.'@store')->flushController();
        app()->forgetScopedInstances();
        postJson(action([SaveElementController::class, 'store']), [
            ...$draftBlockParams,
            'primaryOwnerId' => $owner->id,
            'title' => 'Attached by a viewer',
        ])->assertForbidden();

        expect($liveOwnershipCount($draftBlock->id))->toBe(0)
            ->and(Entry::find()->id($draftBlock->id)->status(null)->one()->title)->toBe('Draft block');

        // A draft of the block can be applied within the viewer's draft, but not into the live entry
        $blockDraft = app(Drafts::class)->createDraft($draftBlock, $viewer->id);
        expect($viewerGate->check('saveCanonical', $blockDraft))->toBeTrue();

        // (The request is scoped, so it'd also carry over without this.)
        app()->forgetScopedInstances();
        postJson(action([ElementDraftsController::class, 'apply']), [
            ...$draftBlockParams,
            'draftId' => $blockDraft->draftId,
            'primaryOwnerId' => $owner->id,
        ])->assertForbidden();

        expect($liveOwnershipCount($draftBlock->id))->toBe(0);

        $blockDraft->setPrimaryOwnerId($owner->id);
        expect($viewerGate->check('saveCanonical', $blockDraft))->toBeFalse()
            ->and($adminGate->check('saveCanonical', $blockDraft))->toBeTrue();

        $draftBlock->setOwnerId($owner->id);
        expect($viewerGate->check('saveWithOwners', $draftBlock))->toBeFalse()
            ->and($adminGate->check('saveWithOwners', $draftBlock))->toBeTrue();

        $draftBlock->setOwnerId($draft->id);
        $draftBlock->setPrimaryOwnerId($owner->id);
        expect($viewerGate->check('saveWithOwners', $draftBlock))->toBeFalse();

        // A draft's block that also belongs to the live entry is part of the live entry's content too
        DB::table(Table::ELEMENTS_OWNERS)->insert([
            'elementId' => $draftBlock->id,
            'ownerId' => $owner->id,
            'sortOrder' => 99,
        ]);
        $draftBlock = Entry::find()
            ->id($draftBlock->id)
            ->ownerId($draft->id)
            ->status(null)
            ->one();

        expect($draftBlock->getPrimaryOwnerId())->toBe($draft->id)
            ->and($viewerGate->check('saveWithOwners', $draftBlock))->toBeFalse()
            ->and($adminGate->check('saveWithOwners', $draftBlock))->toBeTrue();
    });

    it('returns 500 when it cannot acquire a lock for an existing element', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);

        $lock = Cache::lock("element:$entry->id", 15);

        expect($lock->get())->toBeTrue();

        try {
            postJson(action([SaveElementController::class, 'store']), [
                'elementType' => Entry::class,
                'elementId' => $entry->id,
                'siteId' => $entry->siteId,
                'title' => 'Updated Title',
            ])->assertInternalServerError();
        } finally {
            $lock->release();
        }
    });

    it('returns a failure response when saving fails', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);
        $entry->errors()->add('title', 'Title is invalid.');

        app()->instance(ElementsService::class, new class(app(ElementTypes::class), app(ElementCaches::class), app(Releases::class), app(CacheInvalidator::class)) extends ElementsService
        {
            public function saveElement(
                ElementInterface $element,
                bool $runValidation = true,
                bool $propagate = true,
                ?bool $updateSearchIndex = null,
                bool $forceTouch = false,
                ?bool $crossSiteValidate = false,
                bool $saveContent = false,
            ): bool {
                return false;
            }
        });

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'title' => 'Updated Title',
        ])->assertBadRequest()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('message', mb_ucfirst(t('Couldn’t save {type}.', [
                    'type' => Entry::lowerDisplayName(),
                ])))
                ->where('modelName', 'element')
                ->etc()
            );
    });

    it('returns a failure response when saving throws an unsupported site exception', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);

        app()->instance(ElementsService::class, new class(app(ElementTypes::class), app(ElementCaches::class), app(Releases::class), app(CacheInvalidator::class)) extends ElementsService
        {
            public function saveElement(
                ElementInterface $element,
                bool $runValidation = true,
                bool $propagate = true,
                ?bool $updateSearchIndex = null,
                bool $forceTouch = false,
                ?bool $crossSiteValidate = false,
                bool $saveContent = false,
            ): bool {
                throw new UnsupportedSiteException($element, 999999, 'Unsupported site.');
            }
        });

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'title' => 'Updated Title',
        ])->assertBadRequest()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('errors.siteId.0', 'Unsupported site.')
                ->etc()
            );
    });

    it('maps multisite full-page saves to cross-site validation', function (): void {
        Site::factory()->create(['handle' => 'secondary']);

        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);
        actingAs(UserModel::findOrFail(auth()->id()));

        $elements = new class(app(ElementTypes::class), app(ElementCaches::class), app(Releases::class), app(CacheInvalidator::class)) extends ElementsService
        {
            public ?bool $capturedCrossSiteValidate = null;

            public function saveElement(
                ElementInterface $element,
                bool $runValidation = true,
                bool $propagate = true,
                ?bool $updateSearchIndex = null,
                bool $forceTouch = false,
                ?bool $crossSiteValidate = false,
                bool $saveContent = false,
            ): bool {
                $this->capturedCrossSiteValidate = $crossSiteValidate;

                return parent::saveElement(
                    $element,
                    $runValidation,
                    $propagate,
                    $updateSearchIndex,
                    $forceTouch,
                    $crossSiteValidate,
                    $saveContent,
                );
            }
        };

        app()->instance(ElementsService::class, $elements);

        $response = postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'title' => 'Updated Title',
            'slug' => 'updated-title',
        ]);

        $response->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('message', t('{type} saved.', ['type' => Entry::displayName()]))
                ->where('modelName', 'element')
                ->where('element.id', $entry->id)
                ->where('element.title', 'Updated Title')
                ->where('element.slug', 'updated-title')
                ->etc()
            );

        expect($elements->capturedCrossSiteValidate)->toBeTrue()
            ->and(Entry::find()->id($entry->id)->status(null)->one()->title)->toBe('Updated Title');
    });

    /**
     * One save per test on purpose: the controller takes its `ElementRequest`
     * through the constructor, so a second post in the same process is served
     * the first one's params.
     */
    it('disables an element when the status control posts false', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);

        expect($entry->enabled)->toBeTrue();

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'enabled' => false,
        ])->assertOk();

        expect(Entry::find()->id($entry->id)->status(null)->one()->enabled)->toBeFalse();
    });

    it('enables a disabled element when the status control posts true', function (): void {
        $entry = disabledEntry($this->section, $this->entryType);

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'enabled' => true,
        ])->assertOk();

        expect(Entry::find()->id($entry->id)->status(null)->one()->enabled)->toBeTrue();
    });

    /**
     * Unlike Craft 5, which force-enabled on a POST carrying no status: saves
     * that don't carry a status control — a delta save of one field, say —
     * leave the element's status alone. See CHANGELOG-WIP.md.
     */
    it('leaves the status alone when none is posted', function (): void {
        $entry = disabledEntry($this->section, $this->entryType);

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'title' => 'Renamed',
        ])->assertOk();

        $saved = Entry::find()->id($entry->id)->status(null)->one();

        expect($saved->title)->toBe('Renamed')
            ->and($saved->enabled)->toBeFalse();
    });

    it('can clear asset alt text', function (): void {
        Queue::fake();
        config()->set('filesystems.disks.save-element-controller-test', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/save-element-controller-test'),
        ]);

        $volume = Volume::factory()->create(['disk' => 'save-element-controller-test']);
        $folder = VolumeFolder::factory()->create(['volumeId' => $volume->id]);
        $assetModel = AssetModel::factory()->create([
            'volumeId' => $volume->id,
            'folderId' => $folder->id,
        ]);
        $asset = Asset::find()->id($assetModel->id)->one();
        $assetModel->sites()->attach($asset->siteId, ['alt' => 'Existing alt text']);

        postJson(action([SaveElementController::class, 'store']), [
            'elementType' => Asset::class,
            'elementId' => $asset->id,
            'siteId' => $asset->siteId,
            'alt' => '',
        ])->assertOk();

        // Laravel's ConvertEmptyStringsToNull middleware turns the posted '' into null before it reaches the element.
        expect(Asset::find()->id($asset->id)->one()->alt)->toBeNull();
    });

    it('redirects to a new draft when add another is requested', function (): void {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);

        $draftCount = Entry::find()->drafts()->status(null)->count();

        post(cp_url('actions/elements/save'), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
            'title' => 'Updated Title',
            'addAnother' => 1,
        ])->assertRedirect();

        expect(Entry::find()->drafts()->status(null)->count())->toBe($draftCount + 1);
    });
});

describe('storeForDerivative', function (): void {
    it('requires authentication', function (): void {
        Auth::logout();

        postJson(action([SaveElementController::class, 'storeForDerivative']))->assertUnauthorized();
    });

    it('returns 400 when no new owner is identified', function (): void {
        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
        ])->assertBadRequest();
    });

    it('returns 400 when the element is not a nested draft derivative', function (): void {
        $fixture = createSaveElementMatrixFixture();

        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
            'elementId' => $fixture['canonicalBlock']->id,
            'siteId' => $fixture['canonicalBlock']->siteId,
            'ownerId' => $fixture['owner']->id,
            'fieldId' => $fixture['field']->id,
            'newOwnerId' => $fixture['ownerDraft']->id,
        ])->assertBadRequest();
    });

    it('returns 400 when the new owner is canonical', function (): void {
        $fixture = createSaveElementMatrixFixture();

        DB::table(Table::ENTRIES)
            ->where('id', $fixture['draftBlock']->id)
            ->update(['primaryOwnerId' => $fixture['owner']->id]);

        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
            'elementId' => $fixture['draftBlock']->id,
            'siteId' => $fixture['draftBlock']->siteId,
            'ownerId' => $fixture['ownerDraft']->id,
            'fieldId' => $fixture['field']->id,
            'draftId' => $fixture['draftBlock']->draftId,
            'newOwnerId' => $fixture['owner']->id,
        ])->assertBadRequest();
    });

    it('returns 400 when the new owner does not share the nested element primary owner', function (): void {
        $fixture = createSaveElementMatrixFixture();

        DB::table(Table::ENTRIES)
            ->where('id', $fixture['draftBlock']->id)
            ->update(['primaryOwnerId' => $fixture['owner']->id]);

        $otherFixture = createSaveElementMatrixFixture();

        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
            'elementId' => $fixture['draftBlock']->id,
            'siteId' => $fixture['draftBlock']->siteId,
            'ownerId' => $fixture['ownerDraft']->id,
            'fieldId' => $fixture['field']->id,
            'draftId' => $fixture['draftBlock']->draftId,
            'newOwnerId' => $otherFixture['ownerDraft']->id,
        ])->assertBadRequest();
    });

    it('forbids saving when the derivative owner cannot be saved', function (): void {
        $fixture = createSaveElementMatrixFixture();

        DB::table(Table::ENTRIES)
            ->where('id', $fixture['draftBlock']->id)
            ->update(['primaryOwnerId' => $fixture['owner']->id]);

        Gate::before(function ($user, string $ability, array $arguments) use ($fixture): ?false {
            if ($ability === 'save' && ($arguments[0]->id ?? null) === $fixture['ownerDraft']->id) {
                return false;
            }

            return null;
        });

        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
            'elementId' => $fixture['draftBlock']->id,
            'siteId' => $fixture['draftBlock']->siteId,
            'ownerId' => $fixture['ownerDraft']->id,
            'fieldId' => $fixture['field']->id,
            'draftId' => $fixture['draftBlock']->draftId,
            'newOwnerId' => $fixture['ownerDraft']->id,
        ])->assertForbidden();
    });

    it('returns a failure response when saving the derivative fails', function (): void {
        $fixture = createSaveElementMatrixFixture();

        DB::table(Table::ENTRIES)
            ->where('id', $fixture['draftBlock']->id)
            ->update(['primaryOwnerId' => $fixture['owner']->id]);

        $elements = new class(app(ElementTypes::class), app(ElementCaches::class), app(Releases::class), app(CacheInvalidator::class)) extends ElementsService
        {
            public int $saveCalls = 0;

            public function saveElement(
                ElementInterface $element,
                bool $runValidation = true,
                bool $propagate = true,
                ?bool $updateSearchIndex = null,
                bool $forceTouch = false,
                ?bool $crossSiteValidate = false,
                bool $saveContent = false,
            ): bool {
                $this->saveCalls++;

                if ($this->saveCalls === 1) {
                    return true;
                }

                $element->errors()->add('title', 'Title is invalid.');

                return false;
            }
        };

        app()->instance(ElementsService::class, $elements);

        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
            'elementId' => $fixture['draftBlock']->id,
            'siteId' => $fixture['draftBlock']->siteId,
            'ownerId' => $fixture['ownerDraft']->id,
            'fieldId' => $fixture['field']->id,
            'draftId' => $fixture['draftBlock']->draftId,
            'newOwnerId' => $fixture['ownerDraft']->id,
            'title' => 'Updated Block Title',
        ])->assertBadRequest()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('message', mb_ucfirst(t('Couldn’t save {type}.', [
                    'type' => Entry::lowerDisplayName(),
                ])))
                ->etc()
            );
    });

    it('returns a failure response when saving the derivative throws an unsupported site exception', function (): void {
        $fixture = createSaveElementMatrixFixture();

        DB::table(Table::ENTRIES)
            ->where('id', $fixture['draftBlock']->id)
            ->update(['primaryOwnerId' => $fixture['owner']->id]);

        $elements = new class(app(ElementTypes::class), app(ElementCaches::class), app(Releases::class), app(CacheInvalidator::class)) extends ElementsService
        {
            public int $saveCalls = 0;

            public function saveElement(
                ElementInterface $element,
                bool $runValidation = true,
                bool $propagate = true,
                ?bool $updateSearchIndex = null,
                bool $forceTouch = false,
                ?bool $crossSiteValidate = false,
                bool $saveContent = false,
            ): bool {
                $this->saveCalls++;

                if ($this->saveCalls === 1) {
                    return true;
                }

                throw new UnsupportedSiteException($element, 999999, 'Unsupported site.');
            }
        };

        app()->instance(ElementsService::class, $elements);

        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
            'elementId' => $fixture['draftBlock']->id,
            'siteId' => $fixture['draftBlock']->siteId,
            'ownerId' => $fixture['ownerDraft']->id,
            'fieldId' => $fixture['field']->id,
            'draftId' => $fixture['draftBlock']->draftId,
            'newOwnerId' => $fixture['ownerDraft']->id,
            'title' => 'Updated Block Title',
        ])->assertBadRequest()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('errors.siteId.0', 'Unsupported site.')
                ->etc()
            );
    });

    it('saves nested draft elements for derivative owners and removes their draft data', function (): void {
        $fixture = createSaveElementMatrixFixture();

        DB::table(Table::ENTRIES)
            ->where('id', $fixture['draftBlock']->id)
            ->update(['primaryOwnerId' => $fixture['owner']->id]);

        $sortOrder = DB::table(Table::ELEMENTS_OWNERS)
            ->where('elementId', $fixture['draftBlock']->id)
            ->where('ownerId', $fixture['owner']->id)
            ->value('sortOrder');

        $draftRowExists = DB::table(Table::DRAFTS)
            ->where('id', $fixture['draftBlock']->draftId)
            ->exists();

        expect($draftRowExists)->toBeTrue();

        $response = postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
            'elementId' => $fixture['draftBlock']->id,
            'siteId' => $fixture['draftBlock']->siteId,
            'ownerId' => $fixture['ownerDraft']->id,
            'fieldId' => $fixture['field']->id,
            'draftId' => $fixture['draftBlock']->draftId,
            'newOwnerId' => $fixture['ownerDraft']->id,
            'title' => 'Updated Block Title',
            'fields' => ['innerText' => 'Staged matrix value'],
        ]);

        $response->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('message', t('{type} saved.', ['type' => Entry::displayName()]))
                ->where('modelName', 'element')
                ->where('element.id', $fixture['draftBlock']->id)
                ->where('element.title', 'Updated Block Title')
                ->etc()
            );

        /** @var Entry $savedBlock */
        $savedBlock = Entry::find()
            ->id($fixture['draftBlock']->id)
            ->status(null)
            ->one();

        expect($savedBlock->draftId)->toBeNull()
            ->and($savedBlock->getOwnerId())->toBe($fixture['ownerDraft']->id)
            ->and($savedBlock->getPrimaryOwnerId())->toBe($fixture['ownerDraft']->id)
            ->and($savedBlock->title)->toBe('Updated Block Title')
            ->and(DB::table(Table::ELEMENTS_OWNERS)
                ->where('elementId', $savedBlock->id)
                ->where('ownerId', $fixture['ownerDraft']->id)
                ->value('sortOrder'))
            ->toBe($sortOrder)
            ->and(DB::table(Table::DRAFTS)
                ->where('id', $fixture['draftBlock']->draftId)
                ->exists())
            ->toBeFalse();

        $editUrl = $savedBlock->getCpEditUrl();
        expect($editUrl)->toContain("edit/{$savedBlock->id}");

        $slideout = getJson(action(EditElementController::class, [
            'elementId' => $savedBlock->id,
            'siteId' => $savedBlock->siteId,
            'ownerId' => $fixture['ownerDraft']->id,
            'fieldId' => $fixture['field']->id,
        ]), [
            'X-Inertia' => 'true',
            'X-Craft-Container-Id' => 'slideout-1',
        ])->assertOk();
        expect($slideout->json('props.content'))->toContain('Staged matrix value')
            ->toMatch('/name="[^"]+\[elementId\]" value="'.$savedBlock->id.'"/');
        expect(Entry::find()->id($fixture['canonicalBlock']->id)->status(null)->one()->getFieldValue('innerText'))
            ->toBe('Canonical matrix value');

        $ownerDraft = Entry::find()->id($fixture['ownerDraft']->id)->drafts(null)->status(null)->one();
        $control = $fixture['field']->uiControl(new FieldContext(
            path: 'matrixField',
            value: $ownerDraft->getFieldValue('matrixField'),
            element: $ownerDraft,
        ));
        $initialCard = collect($control->props()['cards'])->firstWhere('id', $savedBlock->id);
        parse_str((string) parse_url($initialCard['editUrl'], PHP_URL_QUERY), $initialCardEditQuery);
        expect(parse_url($initialCard['editUrl'], PHP_URL_PATH))->toBe(parse_url(action(EditElementController::class), PHP_URL_PATH))
            ->and($initialCardEditQuery)->toMatchArray([
                'elementId' => (string) $savedBlock->id,
                'siteId' => (string) $savedBlock->siteId,
                'fieldId' => (string) $fixture['field']->id,
                'ownerId' => (string) $fixture['ownerDraft']->id,
            ])
            ->and($initialCard['cardAttributes']['data']['cp-url'])->toBe($editUrl)
            ->and($initialCard['cardAttributes']['data']['owner-id'])->toBe($fixture['ownerDraft']->id)
            ->and($initialCard['cardAttributes']['data']['field-id'])->toBe($fixture['field']->id);

    });

    it('keeps the original owner in the response when saving for a derivative fails validation', function (): void {
        $fixture = createSaveElementMatrixFixture();
        $ownerDraft = app(Drafts::class)->createDraft($fixture['owner'], auth()->id(), provisional: true);
        $blockDraft = app(Drafts::class)->createDraft($fixture['canonicalBlock'], auth()->id(), provisional: true);

        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
            'elementId' => $fixture['canonicalBlock']->id,
            'draftId' => $blockDraft->draftId,
            'provisional' => true,
            'siteId' => $blockDraft->siteId,
            'ownerId' => $fixture['owner']->id,
            'fieldId' => $fixture['field']->id,
            'newOwnerId' => $ownerDraft->id,
            'title' => '',
        ])->assertBadRequest()
            ->assertJsonValidationErrors('title')
            ->assertJsonPath('element.ownerId', $fixture['owner']->id)
            ->assertJsonPath('element.primaryOwnerId', $fixture['owner']->id);

        expect(DB::table(Table::ELEMENTS_OWNERS)->where('elementId', $blockDraft->id)->pluck('ownerId')->all())
            ->toBe([$fixture['owner']->id]);
    });

    it('doesn’t let a request move a nested draft into another owner when saving it for a derivative', function (): void {
        $fixture = createSaveElementMatrixFixture();
        $ownerDraft = app(Drafts::class)->createDraft($fixture['owner'], auth()->id(), provisional: true);
        $blockDraft = app(Drafts::class)->createDraft($fixture['canonicalBlock'], auth()->id(), provisional: true);

        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
            'elementId' => $fixture['canonicalBlock']->id,
            'draftId' => $blockDraft->draftId,
            'provisional' => true,
            'siteId' => $blockDraft->siteId,
            'ownerId' => $fixture['owner']->id,
            'fieldId' => $fixture['field']->id,
            'newOwnerId' => $ownerDraft->id,
            'primaryOwnerId' => $fixture['owner']->id,
            'title' => 'Moved into the live entry',
        ])->assertForbidden();

        expect(DB::table(Table::ELEMENTS_OWNERS)->where('elementId', $blockDraft->id)->pluck('ownerId')->all())
            ->toBe([$fixture['owner']->id])
            ->and(Entry::find()->id($blockDraft->id)->drafts()->provisionalDrafts()->status(null)->one())->not->toBeNull();
    });

    it('doesn’t publish a nested draft in a live owner that an earlier draft save gave it', function (): void {
        $fixture = createSaveElementMatrixFixture();
        /** @var Entry $owner */
        $owner = $fixture['owner'];
        $section = $owner->getSection();
        $ownerType = EntryType::find($owner->getType()->id);
        $otherSection = Section::factory()->withEntryTypes($ownerType)->create(['handle' => 'others']);
        /** @var Entry $otherEntry */
        $otherEntry = EntryModel::factory()
            ->forSection($otherSection)
            ->forEntryType($ownerType)
            ->createElement(['title' => 'Other Entry']);
        $editor = UserModel::factory()
            ->withPermissions([
                'accessCp',
                sprintf('editSite:%s', $owner->getSite()->uid),
                sprintf('viewEntries:%s', $section->uid),
                sprintf('viewPeerEntries:%s', $section->uid),
                sprintf('saveEntries:%s', $section->uid),
                sprintf('savePeerEntries:%s', $section->uid),
                sprintf('viewEntries:%s', $otherSection->uid),
                sprintf('viewPeerEntries:%s', $otherSection->uid),
            ])
            ->createElement();
        expect(Gate::forUser($editor)->check('save', $otherEntry))->toBeFalse();

        $ownerDraft = app(Drafts::class)->createDraft($owner, $editor->id);
        $blockDraft = app(Drafts::class)->createDraft($fixture['canonicalBlock'], $editor->id);
        actingAs($editor);

        $blockDraftParams = [
            'elementType' => Entry::class,
            'elementId' => $fixture['canonicalBlock']->id,
            'draftId' => $blockDraft->draftId,
            'siteId' => $blockDraft->siteId,
            'ownerId' => $owner->id,
            'fieldId' => $fixture['field']->id,
        ];

        // Saving the draft with another live entry as its primary owner leaves that entry's ownership row behind
        // once the draft is saved with its own primary owner again
        postJson(action([ElementDraftsController::class, 'store']), [
            ...$blockDraftParams,
            'primaryOwnerId' => $otherEntry->id,
        ])->assertOk();
        Route::getRoutes()->getByAction(ElementDraftsController::class.'@store')->flushController();
        app()->forgetScopedInstances();
        postJson(action([ElementDraftsController::class, 'store']), [
            ...$blockDraftParams,
            'primaryOwnerId' => $owner->id,
        ])->assertOk();

        expect(DB::table(Table::ELEMENTS_OWNERS)->where('elementId', $blockDraft->id)->pluck('ownerId')->sort()->values()->all())
            ->toBe([$owner->id, $otherEntry->id]);

        app()->forgetScopedInstances();
        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            ...$blockDraftParams,
            'newOwnerId' => $ownerDraft->id,
            'title' => 'Published in another entry',
        ])->assertForbidden();

        expect(Entry::find()->id($blockDraft->id)->drafts()->status(null)->one())->not->toBeNull()
            ->and(Entry::find()->fieldId($fixture['field']->id)->ownerId($otherEntry->id)->status(null)->count())->toBe(0);
    });

    // https://github.com/craftcms/cms/issues/22189
    it('keeps a doubly nested entry saved for a derivative out of the live owner', function (): void {
        $textField = Field::factory()->create(['name' => 'Text', 'handle' => 'text', 'type' => PlainText::class]);
        $itemType = EntryType::factory()->withField($textField)->create(['name' => 'Item', 'handle' => 'item']);
        $itemsField = Field::factory()->create([
            'name' => 'Items',
            'handle' => 'items',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$itemType->id]],
        ]);
        $groupType = EntryType::factory()->withField($itemsField)->create(['name' => 'Group', 'handle' => 'group', 'hasTitleField' => true]);
        $groupsField = Field::factory()->create([
            'name' => 'Groups',
            'handle' => 'groups',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$groupType->id]],
        ]);
        $ownerType = EntryType::factory()->withField($groupsField)->create(['name' => 'Owner', 'handle' => 'owner']);
        $section = Section::factory()->withEntryTypes($ownerType)->create(['handle' => 'owners']);
        $entry = EntryModel::factory()->forSection($section)->forEntryType($ownerType)->createElement(['title' => 'Owner Entry']);
        EntryTypesFacade::refreshEntryTypes();
        FieldsFacade::invalidateCaches();

        // An entry with a group, which has an item
        /** @var Entry $entry */
        $entry = Entry::find()->id($entry->id)->status(null)->one();
        $entry->setFieldValueFromRequest('groups', [
            'entries' => [
                'new1' => [
                    'type' => 'group',
                    'title' => 'A',
                    'fields' => [
                        'items' => [
                            'entries' => ['new1' => ['type' => 'item', 'title' => 'a1', 'fields' => ['text' => 'a1']]],
                            'sortOrder' => ['new1'],
                        ],
                    ],
                ],
            ],
            'sortOrder' => ['new1'],
        ]);
        expect(Elements::saveElement($entry))->toBeTrue();
        $group = Entry::find()->ownerId($entry->id)->fieldId($groupsField->id)->status(null)->one();
        $item = Entry::find()->ownerId($group->id)->fieldId($itemsField->id)->status(null)->one();
        $nestedEntry = fn (int $id, int $ownerId) => Entry::find()->id($id)->ownerId($ownerId)->drafts(null)->status(null)->one();
        $saveForDerivative = function (array $params) {
            Route::getRoutes()->getByAction(SaveElementController::class.'@storeForDerivative')->flushController();
            app()->forgetScopedInstances();

            return postJson(action([SaveElementController::class, 'storeForDerivative']), [
                'elementType' => Entry::class,
                'provisional' => true,
                ...$params,
            ])->assertOk();
        };

        // A saved draft of the entry
        $entryDraft = app(Drafts::class)->createDraft($entry, auth()->id());

        // Change the group in the draft, as its slideout does
        $groupDraft = app(Drafts::class)->createDraft($nestedEntry($group->id, $entryDraft->id), auth()->id(), provisional: true);
        $saveForDerivative([
            'elementId' => $group->id,
            'draftId' => $groupDraft->draftId,
            'siteId' => $groupDraft->siteId,
            'ownerId' => $entryDraft->id,
            'fieldId' => $groupsField->id,
            'newOwnerId' => $entryDraft->id,
            'title' => 'Changed',
        ]);
        $draftGroup = Entry::find()->ownerId($entryDraft->id)->fieldId($groupsField->id)->status(null)->one();
        expect($draftGroup->getCanonicalId())->toBe($group->id);

        // Open the draft’s group again, and change its item
        $draftGroupDraft = app(Drafts::class)->createDraft($nestedEntry($draftGroup->id, $entryDraft->id), auth()->id(), provisional: true);
        $itemDraft = app(Drafts::class)->createDraft($nestedEntry($item->id, $draftGroupDraft->id), auth()->id(), provisional: true);
        $saveForDerivative([
            'elementId' => $item->id,
            'draftId' => $itemDraft->draftId,
            'siteId' => $itemDraft->siteId,
            'ownerId' => $draftGroupDraft->id,
            'fieldId' => $itemsField->id,
            'newOwnerId' => $draftGroupDraft->id,
            'fields' => ['text' => 'a1 draft'],
        ]);

        // The changed item belongs to the group’s provisional draft, and the live group still only has the original
        $itemTexts = fn (int $ownerId) => Entry::find()
            ->ownerId($ownerId)
            ->fieldId($itemsField->id)
            ->status(null)
            ->collect()
            ->map(fn (Entry $entry) => $entry->getFieldValue('text'))
            ->all();
        expect($itemTexts($draftGroupDraft->id))->toBe(['a1 draft'])
            ->and($itemTexts($group->id))->toBe(['a1']);
    });

    it('returns no draft metadata after saving a provisional draft for a derivative', function (): void {
        $fixture = createSaveElementMatrixFixture();
        $ownerDraft = app(Drafts::class)->createDraft($fixture['owner'], auth()->id(), provisional: true);
        $blockDraft = app(Drafts::class)->createDraft($fixture['canonicalBlock'], auth()->id(), provisional: true);

        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Entry::class,
            'elementId' => $fixture['canonicalBlock']->id,
            'draftId' => $blockDraft->draftId,
            'provisional' => true,
            'siteId' => $blockDraft->siteId,
            'ownerId' => $fixture['owner']->id,
            'fieldId' => $fixture['field']->id,
            'newOwnerId' => $ownerDraft->id,
            'title' => 'Updated Block Title',
        ])->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('element.id', $blockDraft->id)
                ->where('element.isDraft', false)
                ->where('element.isProvisionalDraft', false)
                ->where('element.draftCreatorId', null)
                ->where('element.draftName', null)
                ->etc()
            );

        $savedBlock = Entry::find()->id($blockDraft->id)->status(null)->one();

        expect($savedBlock->draftId)->toBeNull()
            ->and($savedBlock->isProvisionalDraft)->toBeFalse()
            ->and($savedBlock->draftCreatorId)->toBeNull();
    });

    // https://github.com/craftcms/cms/issues/20413
    it('saves nested addresses for derivative owners that aren’t saved in the primary site', function (): void {
        $secondarySite = Site::factory()->create();
        Sites::refreshSites();

        $addressesField = Field::factory()->create([
            'name' => 'Addresses',
            'handle' => 'addresses',
            'type' => Addresses::class,
        ]);
        $ownerType = EntryType::factory()->withField($addressesField)->create();
        $section = Section::factory()
            ->withSites($secondarySite)
            ->withEntryTypes($ownerType)
            ->create(['propagationMethod' => PropagationMethod::Custom]);
        EntryTypesFacade::refreshEntryTypes();
        FieldsFacade::invalidateCaches();

        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $ownerType->id,
            'siteId' => $secondarySite->id,
            'title' => 'Secondary Site Entry',
        ]);
        expect(Elements::saveElement($entry))->toBeTrue()
            ->and(Entry::find()->id($entry->id)->siteId(Sites::getPrimarySite()->id)->status(null)->exists())->toBeFalse();

        $address = new Address([
            'fieldId' => $addressesField->id,
            'ownerId' => $entry->id,
            'title' => 'Test Address',
            'countryCode' => 'NL',
            'locality' => 'Amsterdam',
            'postalCode' => '1011 AB',
            'addressLine1' => 'Original',
        ]);
        expect(Elements::saveElement($address))->toBeTrue();

        $entryDraft = app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true);
        $addressDraft = app(Drafts::class)->createDraft($address, auth()->id(), provisional: true);

        postJson(action([SaveElementController::class, 'storeForDerivative']), [
            'elementType' => Address::class,
            'elementId' => $address->id,
            'draftId' => $addressDraft->draftId,
            'provisional' => true,
            'siteId' => $secondarySite->id,
            'ownerId' => $entry->id,
            'fieldId' => $addressesField->id,
            'newOwnerId' => $entryDraft->id,
            'addressLine1' => 'Changed',
        ])->assertOk();

        $draftAddress = Address::find()->ownerId($entryDraft->id)->status(null)->one();

        expect($draftAddress?->addressLine1)->toBe('Changed')
            ->and($draftAddress->getPrimaryOwnerId())->toBe($entryDraft->id)
            ->and($draftAddress->getCanonicalId())->toBe($address->id)
            ->and(Address::find()->id($address->id)->status(null)->one()->addressLine1)->toBe('Original');
    });
});
