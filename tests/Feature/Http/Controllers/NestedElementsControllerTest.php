<?php

declare(strict_types=1);

use CraftCms\Cms\Activity\Data\ActivitySubject;
use CraftCms\Cms\Activity\Models\ActivityEvent;
use CraftCms\Cms\Address\Models\Address as AddressModel;
use CraftCms\Cms\Auth\SessionAuth;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Events\ElementLifecycleDeleting;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\FieldLayout\FieldLayoutCompiler;
use CraftCms\Cms\Http\Controllers\Elements\UpdateFieldLayoutController;
use CraftCms\Cms\Http\Controllers\NestedElementsController;
use CraftCms\Cms\Section\Models\Section as SectionModel;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\Workflow\Activity\WorkflowActivityEvent;
use CraftCms\Cms\Workflow\Enums\WorkflowStatus;
use CraftCms\Cms\Workflow\Enums\WorkflowTransition;
use CraftCms\Cms\Workflow\Models\Workflow;
use CraftCms\Cms\Workflow\Workflows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Workbench\App\Workflow\AutomaticApprovalStage;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

function nestedElementsControllerPayload(ElementInterface $owner, string $attribute): array
{
    return [
        'ownerElementType' => $owner::class,
        'ownerId' => $owner->id,
        'ownerSiteId' => $owner->siteId,
        'attribute' => $attribute,
    ];
}

function nestedElementsControllerCreateMatrixOwnerFixture(): array
{
    $entryType = EntryTypeModel::factory()
        ->withFieldLayout()
        ->create([
            'name' => 'Block',
            'handle' => 'block',
            'hasTitleField' => true,
        ]);
    $ownerType = EntryTypeModel::factory()
        ->withFieldLayout()
        ->create([
            'name' => 'Block',
            'handle' => 'block',
            'hasTitleField' => true,
        ]);
    $section = SectionModel::factory()->withEntryTypes($ownerType, $entryType)->create();
    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$entryType->id]])
        ->withField('otherMatrix', Matrix::class, ['entryTypes' => [$entryType->id]])
        ->createElementWithFields();

    Sections::refreshSections();

    /** @var Matrix $field */
    $field = Fields::getFieldById($result->field('matrixField')->id);

    return [
        'owner' => EntryElement::find()->id($result->element->id)->one(),
        'field' => $field,
        'entryType' => $entryType,
        'ownerType' => $ownerType,
        'section' => $section,
    ];
}

function nestedElementsControllerCreateMatrixNestedEntry(
    EntryElement $owner,
    Matrix $field,
    EntryTypeModel $entryType,
    int $sortOrder,
    string $title,
    ?int $primaryOwnerId = null,
): EntryElement {
    $section = SectionModel::query()->findOrFail($owner->sectionId);
    $section->entryTypes()->syncWithoutDetaching([$entryType->id => ['sortOrder' => 2]]);

    $entry = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->title($title)
        ->createElement([
            'fieldId' => $field->id,
            'primaryOwnerId' => $primaryOwnerId ?? $owner->id,
        ]);

    DB::table(Table::ENTRIES)
        ->where('id', $entry->id)
        ->update(['sectionId' => null]);

    DB::table(Table::ELEMENTS_OWNERS)->insert([
        'elementId' => $entry->id,
        'ownerId' => $owner->id,
        'sortOrder' => $sortOrder,
    ]);

    Sections::refreshSections();

    return EntryElement::find()->id($entry->id)->status(null)->one();
}

function nestedElementsControllerOwnerSortOrders(int $ownerId): array
{
    return DB::table(Table::ELEMENTS_OWNERS)
        ->where('ownerId', $ownerId)
        ->orderBy('sortOrder')
        ->pluck('sortOrder', 'elementId')
        ->map(fn (mixed $sortOrder): int => (int) $sortOrder)
        ->all();
}

it('requires login for nested element routes', function (): void {
    auth()->logout();

    postJson(action([NestedElementsController::class, 'reorder']))->assertUnauthorized();
    postJson(action([NestedElementsController::class, 'destroy']))->assertUnauthorized();
});

it('validates the required owner params', function (): void {
    postJson(action([NestedElementsController::class, 'reorder']), [])
        ->assertJsonValidationErrors(['ownerElementType', 'ownerId', 'ownerSiteId', 'attribute']);
});

it('validates the required owner params for delete requests', function (): void {
    postJson(action([NestedElementsController::class, 'destroy']), [])
        ->assertJsonValidationErrors(['ownerElementType', 'ownerId', 'ownerSiteId', 'attribute']);
});

it('returns 400 for invalid owner params', function (): void {
    postJson(action([NestedElementsController::class, 'reorder']), [
        'ownerElementType' => User::class,
        'ownerId' => 999999,
        'ownerSiteId' => 1,
        'attribute' => 'addresses',
        'elementIds' => [],
        'offset' => 0,
    ])->assertBadRequest();
});

it('forbids nested element requests without session authorization', function (): void {
    $owner = User::findOne();

    postJson(action([NestedElementsController::class, 'reorder']), [
        ...nestedElementsControllerPayload($owner, 'addresses'),
        'elementIds' => [],
        'offset' => 0,
    ])->assertForbidden();
});

it('accepts canonical nested element authorization for provisional draft owners', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = nestedElementsControllerCreateMatrixOwnerFixture();

    $nestedEntry = nestedElementsControllerCreateMatrixNestedEntry($owner, $field, $entryType, 1, 'Draft block');

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($owner, auth()->id(), provisional: true);

    $this->withSession([
        SessionAuth::$authAccessParam => [
            sprintf('manageNestedElements::%s::%s', $owner->id, 'field:matrixField'),
            sprintf('reorderNestedElements::%s::%s', $owner->id, 'field:matrixField'),
        ],
    ])->postJson(action([NestedElementsController::class, 'reorder']), [
        ...nestedElementsControllerPayload($draft, 'field:matrixField'),
        'elementIds' => [$nestedEntry->id],
        'offset' => 0,
    ])->assertOk();
});

it('grants card reordering when compiling the field and changes only the prepared draft order', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = nestedElementsControllerCreateMatrixOwnerFixture();
    $first = nestedElementsControllerCreateMatrixNestedEntry($owner, $field, $entryType, 1, 'First');
    $second = nestedElementsControllerCreateMatrixNestedEntry($owner, $field, $entryType, 2, 'Second');

    app(FieldLayoutCompiler::class)->compile($owner->getFieldLayout(), $owner, new UiContext);
    $draft = app(Drafts::class)->createDraft($owner, auth()->id(), provisional: true);

    postJson(action([NestedElementsController::class, 'reorder']), [
        ...nestedElementsControllerPayload($draft, 'field:matrixField'),
        'elementIds' => [$first->id],
        'offset' => 1,
    ])->assertOk();

    expect(nestedElementsControllerOwnerSortOrders($draft->id))->toBe([$second->id => 1, $first->id => 2])
        ->and(nestedElementsControllerOwnerSortOrders($owner->id))->toBe([$first->id => 1, $second->id => 2]);
});

it('does not grant or accept card reordering for users who cannot save the owner', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'section' => $section] = nestedElementsControllerCreateMatrixOwnerFixture();
    $first = nestedElementsControllerCreateMatrixNestedEntry($owner, $field, $entryType, 1, 'First');
    $second = nestedElementsControllerCreateMatrixNestedEntry($owner, $field, $entryType, 2, 'Second');
    $viewer = UserModel::factory()
        ->withPermissions([
            'accessCp',
            sprintf('editSite:%s', $owner->getSite()->uid),
            sprintf('viewEntries:%s', $section->uid),
            sprintf('viewPeerEntries:%s', $section->uid),
        ])
        ->createElement();

    actingAs($viewer);

    postJson(action(UpdateFieldLayoutController::class), [
        'elementType' => EntryElement::class,
        'elementId' => $owner->id,
        'siteId' => $owner->siteId,
    ])->assertOk();

    $attribute = 'field:matrixField';
    expect(SessionAuth::checkAuthorization(sprintf('reorderNestedElements::%s::%s', $owner->id, $attribute)))->toBeFalse();

    $this->withSession([
        SessionAuth::$authAccessParam => [
            sprintf('manageNestedElements::%s::%s', $owner->id, $attribute),
            sprintf('reorderNestedElements::%s::%s', $owner->id, $attribute),
        ],
    ])->postJson(action([NestedElementsController::class, 'reorder']), [
        ...nestedElementsControllerPayload($owner, $attribute),
        'elementIds' => [$second->id],
        'offset' => 0,
    ])->assertForbidden();

    expect(nestedElementsControllerOwnerSortOrders($owner->id))->toBe([
        $first->id => 1,
        $second->id => 2,
    ]);
});

it('validates reorder params', function (): void {
    $owner = User::findOne();

    $this->withSession([
        SessionAuth::$authAccessParam => [
            sprintf('manageNestedElements::%s::%s', $owner->id, 'addresses'),
            sprintf('reorderNestedElements::%s::%s', $owner->id, 'addresses'),
        ],
    ])->postJson(action([NestedElementsController::class, 'reorder']), nestedElementsControllerPayload($owner, 'addresses'))
        ->assertJsonValidationErrors(['elementIds', 'offset']);
});

it('reorders collection-backed nested elements', function (): void {
    $owner = User::findOne();
    $first = AddressModel::factory()->withOwnedElement($owner, 1)->createElement();
    $second = AddressModel::factory()->withOwnedElement($owner, 2)->createElement();
    $third = AddressModel::factory()->withOwnedElement($owner, 3)->createElement();

    $this->withSession([
        SessionAuth::$authAccessParam => [
            sprintf('manageNestedElements::%s::%s', $owner->id, 'addresses'),
            sprintf('reorderNestedElements::%s::%s', $owner->id, 'addresses'),
        ],
    ])->postJson(action([NestedElementsController::class, 'reorder']), [
        ...nestedElementsControllerPayload($owner, 'addresses'),
        'elementIds' => [$second->id],
        'offset' => 0,
    ])
        ->assertOk()
        ->assertJsonPath('message', t('New {total, plural, =1{position} other{positions}} saved.', ['total' => 1]));

    expect(nestedElementsControllerOwnerSortOrders($owner->id))->toBe([
        $second->id => 1,
        $first->id => 2,
        $third->id => 3,
    ]);
});

it('reorders only entries in the requested Matrix field', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = nestedElementsControllerCreateMatrixOwnerFixture();

    $first = nestedElementsControllerCreateMatrixNestedEntry($owner, $field, $entryType, 1, 'First');
    $second = nestedElementsControllerCreateMatrixNestedEntry($owner, $field, $entryType, 2, 'Second');
    $third = nestedElementsControllerCreateMatrixNestedEntry($owner, $field, $entryType, 3, 'Third');
    $other = nestedElementsControllerCreateMatrixNestedEntry($owner, Fields::getFieldByHandle('otherMatrix'), $entryType, 1, 'Other');

    $this->withSession([
        SessionAuth::$authAccessParam => [
            sprintf('manageNestedElements::%s::%s', $owner->id, 'field:matrixField'),
            sprintf('reorderNestedElements::%s::%s', $owner->id, 'field:matrixField'),
        ],
    ])->postJson(action([NestedElementsController::class, 'reorder']), [
        ...nestedElementsControllerPayload($owner, 'field:matrixField'),
        'elementIds' => [$second->id, $other->id, $second->id],
        'offset' => 0,
    ])->assertOk();

    expect(nestedElementsControllerOwnerSortOrders($owner->id))->toEqual([
        $second->id => 1,
        $other->id => 1,
        $first->id => 2,
        $third->id => 3,
    ]);
});

it('validates destroy params', function (): void {
    $owner = User::findOne();

    $this->withSession([
        SessionAuth::$authAccessParam => [sprintf('manageNestedElements::%s::%s', $owner->id, 'addresses')],
    ])->postJson(action([NestedElementsController::class, 'destroy']), nestedElementsControllerPayload($owner, 'addresses'))
        ->assertJsonValidationErrors(['elementId']);
});

it('returns 400 when the nested element cannot be found', function (): void {
    $owner = User::findOne();

    $this->withSession([
        SessionAuth::$authAccessParam => [sprintf('manageNestedElements::%s::%s', $owner->id, 'addresses')],
    ])->postJson(action([NestedElementsController::class, 'destroy']), [
        ...nestedElementsControllerPayload($owner, 'addresses'),
        'elementId' => 999999,
    ])->assertStatus(400);
});

it('deletes only the ownership when the nested element primarily belongs to another owner', function (): void {
    [
        'owner' => $owner,
        'field' => $field,
        'entryType' => $entryType,
        'ownerType' => $ownerType,
        'section' => $section,
    ] = nestedElementsControllerCreateMatrixOwnerFixture();

    $primaryOwner = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->createElement();
    $nestedEntry = nestedElementsControllerCreateMatrixNestedEntry(
        $owner,
        $field,
        $entryType,
        1,
        'Shared block',
        $primaryOwner->id,
    );

    $this->withSession([
        SessionAuth::$authAccessParam => [sprintf('manageNestedElements::%s::%s', $owner->id, 'field:matrixField')],
    ])->postJson(action([NestedElementsController::class, 'destroy']), [
        ...nestedElementsControllerPayload($owner, 'field:matrixField'),
        'elementId' => $nestedEntry->id,
    ])
        ->assertOk()
        ->assertJsonPath('message', t('{type} deleted.', ['type' => EntryElement::displayName()]));

    expect(DB::table(Table::ELEMENTS_OWNERS)
        ->where('ownerId', $owner->id)
        ->where('elementId', $nestedEntry->id)
        ->exists())->toBeFalse()
        ->and(DB::table(Table::ELEMENTS)->where('id', $nestedEntry->id)->value('dateDeleted'))
        ->toBeNull();
});

it('returns a failure response when deleting a primary nested element fails', function (): void {
    $owner = User::find()->id(User::findOne()->id)->one();
    $address = AddressModel::factory()->withOwnedElement($owner, 1)->createElement();

    Event::listen(ElementLifecycleDeleting::class, function (ElementLifecycleDeleting $event) use ($address): void {
        if ($event->element->id !== $address->id) {
            return;
        }

        $event->isValid = false;
    });

    $this->withSession([
        SessionAuth::$authAccessParam => [sprintf('manageNestedElements::%s::%s', $owner->id, 'addresses')],
    ])->postJson(action([NestedElementsController::class, 'destroy']), [
        ...nestedElementsControllerPayload($owner, 'addresses'),
        'elementId' => $address->id,
    ])
        ->assertStatus(400)
        ->assertJsonPath('message', t('Couldn’t delete {type}.', ['type' => $address::lowerDisplayName()]));
});

it('deletes query-backed nested elements that primarily belong to the owner', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = nestedElementsControllerCreateMatrixOwnerFixture();

    $nestedEntry = nestedElementsControllerCreateMatrixNestedEntry($owner, $field, $entryType, 1, 'Block');

    $this->withSession([
        SessionAuth::$authAccessParam => [sprintf('manageNestedElements::%s::%s', $owner->id, 'field:matrixField')],
    ])->postJson(action([NestedElementsController::class, 'destroy']), [
        ...nestedElementsControllerPayload($owner, 'field:matrixField'),
        'elementId' => $nestedEntry->id,
    ])
        ->assertOk()
        ->assertJsonPath('message', t('{type} deleted.', ['type' => EntryElement::displayName()]));

    expect(DB::table(Table::ELEMENTS)->where('id', $nestedEntry->id)->value('dateDeleted'))
        ->not->toBeNull();
});

it('withdraws a review when someone outside it deletes a primary nested element', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = nestedElementsControllerCreateMatrixOwnerFixture();
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
        'stages' => [[
            'uid' => Str::uuid7()->toString(),
            'name' => 'External review',
            'type' => AutomaticApprovalStage::class,
            'settings' => [],
        ]],
    ]);
    SectionModel::query()->whereKey($owner->sectionId)->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($owner, auth()->id(), name: 'Reviewed draft');
    $nestedEntry = nestedElementsControllerCreateMatrixNestedEntry($draft, $field, $entryType, 1, 'Draft block');
    $run = app(Workflows::class)->submitForReview($draft);

    $this->withSession([
        SessionAuth::$authAccessParam => [sprintf('manageNestedElements::%s::%s', $owner->id, 'field:matrixField')],
    ])->postJson(action([NestedElementsController::class, 'destroy']), [
        ...nestedElementsControllerPayload($draft, 'field:matrixField'),
        'elementId' => $nestedEntry->id,
    ])->assertOk();

    $withdrawals = ActivityEvent::query()
        ->subject(ActivitySubject::fromElement($owner))
        ->eventTypes(WorkflowActivityEvent::class)
        ->get()
        ->filter(fn (ActivityEvent $event): bool => $event->data['type'] === WorkflowTransition::Withdraw->value);

    expect($run->fresh()->status)->toBe(WorkflowStatus::Withdrawn)
        ->and($withdrawals)->toHaveCount(1);
});
