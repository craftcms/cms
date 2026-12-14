<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\SessionAuth;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Actions\Duplicate;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Events\ElementLifecycleRestoring;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Element\NestedElementManager;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Http\Controllers\Elements\DeleteElementsController;
use CraftCms\Cms\Http\Controllers\NestedElementsController;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\Workflow\Data\WorkflowStageContext;
use CraftCms\Cms\Workflow\Enums\WorkflowStatus;
use CraftCms\Cms\Workflow\Models\Workflow;
use CraftCms\Cms\Workflow\UserReview\UserReviewDecision;
use CraftCms\Cms\Workflow\UserReview\UserReviewStage;
use CraftCms\Cms\Workflow\Workflows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    actingAs(User::findOne());
    $this->freezeSecond();

    $childType = EntryType::factory()->create(['handle' => 'childBlock', 'hasTitleField' => true]);
    $innerField = Field::factory()->create([
        'handle' => 'innerMatrix',
        'type' => Matrix::class,
        'searchable' => true,
        'settings' => ['entryTypes' => [$childType->id]],
    ]);
    $ownerType = EntryType::factory()->withField($innerField)->create(['handle' => 'ownerBlock', 'hasTitleField' => true]);
    $outerField = Field::factory()->create([
        'handle' => 'outerMatrix',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$ownerType->id]],
    ]);
    $pageType = EntryType::factory()->withField($outerField)->create(['hasTitleField' => true]);
    $section = Section::factory()->withEntryTypes($pageType)->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();
    Sections::refreshSections();

    $page = EntryModel::factory()->forSection($section)->forEntryType($pageType)->createElement();
    $page->setFieldValue('outerMatrix', [
        'new1' => [
            'type' => 'ownerBlock',
            'title' => 'Owner',
            'fields' => ['innerMatrix' => [
                'new1' => ['type' => 'childBlock', 'title' => 'First'],
                'new2' => ['type' => 'childBlock', 'title' => 'Second'],
            ]],
        ],
    ]);
    expect(Elements::saveElement($page))->toBeTrue();

    $this->page = Entry::find()->id($page->id)->one();
    $this->owner = Entry::find()->ownerId($page->id)->fieldId($outerField->id)->one();
    $this->children = Entry::find()->ownerId($this->owner->id)->fieldId($innerField->id)->all();
    $this->innerField = $innerField;
    $this->childType = $childType;
});

it('makes owner and ancestor drafts outdated after nested content changes', function (string $operation) {
    $owner = $this->owner;
    $page = $this->page;
    [$first, $second] = $this->children;
    if (in_array($operation, ['detach', 'bulk detach'], true)) {
        $primaryOwner = Elements::duplicateElement($owner);
        $first->setPrimaryOwner($primaryOwner);
        expect(Elements::saveElement($first))->toBeTrue();
    }

    $this->travel(1)->seconds();
    $ownerDraft = app(Drafts::class)->createDraft($owner);
    $pageDraft = app(Drafts::class)->createDraft($page);
    Elements::mergeCanonicalChanges($ownerDraft);
    Elements::mergeCanonicalChanges($pageDraft);

    expect(ElementHelper::isOutdated($ownerDraft))->toBeFalse()
        ->and(ElementHelper::isOutdated($pageDraft))->toBeFalse();

    $this->travel(2)->seconds();

    if (in_array($operation, ['reorder', 'detach'], true)) {
        $this->withSession([
            SessionAuth::$authAccessParam => [
                "manageNestedElements::{$owner->id}::field:innerMatrix",
                "reorderNestedElements::{$owner->id}::field:innerMatrix",
            ],
        ])->postJson(action([NestedElementsController::class, $operation === 'reorder' ? 'reorder' : 'destroy']), [
            'ownerElementType' => Entry::class,
            'ownerId' => $owner->id,
            'ownerSiteId' => $owner->siteId,
            'attribute' => 'field:innerMatrix',
            'elementIds' => [$second->id],
            'offset' => 0,
            'elementId' => $first->id,
        ])->assertOk();
    } elseif (str_starts_with($operation, 'bulk')) {
        expect(new Delete(['elementType' => Entry::class])->performAction(
            Entry::find()->ownerId($owner->id)->fieldId($this->innerField->id)
                ->id($operation === 'bulk detach' ? [$first->id] : [$first->id, $second->id]),
        ))->toBeTrue();
    } else {
        expect(Elements::deleteElement($first, $operation === 'hard delete'))->toBeTrue();
    }

    $freshOwner = Entry::find()->id($owner->id)->one();
    $freshPage = Entry::find()->id($page->id)->one();
    $freshOwnerDraft = Entry::find()->id($ownerDraft->id)->drafts(true)->one();
    $freshPageDraft = Entry::find()->id($pageDraft->id)->drafts(true)->one();

    expect(ElementHelper::isOutdated($freshOwnerDraft))->toBeTrue()
        ->and(ElementHelper::isOutdated($freshPageDraft))->toBeTrue()
        ->and($freshOwner->dateUpdated->getTimestamp())->toBeGreaterThan($owner->dateUpdated->getTimestamp())
        ->and($freshPage->dateUpdated->getTimestamp())->toBeGreaterThan($page->dateUpdated->getTimestamp());

    $remainingIds = Entry::find()->ownerId($owner->id)->fieldId($this->innerField->id)->pluck('id')->all();
    expect($remainingIds)->toBe(match ($operation) {
        'reorder' => [$second->id, $first->id],
        'bulk delete' => [],
        default => [$second->id],
    });
})->with(['reorder', 'detach', 'delete', 'hard delete', 'bulk delete', 'bulk detach']);

it('keeps nested draft and revision reorders separate from canonical ancestors', function (string $type) {
    $owner = $this->owner;
    $page = $this->page;
    $derivative = $type === 'revision'
        ? Elements::getElementById(app(Revisions::class)->createRevision($owner, force: true))
        : app(Drafts::class)->createDraft($owner, provisional: $type === 'provisional draft');
    $children = Entry::find()->ownerId($derivative->id)->fieldId($this->innerField->id)->revisions(null)->all();
    $originalDateUpdated = $derivative->dateUpdated->getTimestamp();
    $this->travel(2)->seconds();

    Elements::reorderNestedElements($derivative, new ElementCollection($children), [$children[1]->id], 0);

    $freshDerivative = Entry::find()->id($derivative->id)->drafts(null)->provisionalDrafts(null)->revisions(null)->one();
    expect($freshDerivative->dateUpdated->getTimestamp())->toBeGreaterThan($originalDateUpdated)
        ->and(Entry::find()->id($owner->id)->one()->dateUpdated->getTimestamp())->toBe($owner->dateUpdated->getTimestamp())
        ->and(Entry::find()->id($page->id)->one()->dateUpdated->getTimestamp())->toBe($page->dateUpdated->getTimestamp());
})->with(['draft', 'provisional draft', 'revision']);

it('does not touch ancestors when a nested reorder changes nothing', function () {
    $this->travel(2)->seconds();

    Elements::reorderNestedElements($this->owner, new ElementCollection($this->children), [$this->children[0]->id], 0);

    expect(Entry::find()->id($this->owner->id)->one()->dateUpdated->getTimestamp())->toBe($this->owner->dateUpdated->getTimestamp())
        ->and(Entry::find()->id($this->page->id)->one()->dateUpdated->getTimestamp())->toBe($this->page->dateUpdated->getTimestamp());
});

it('does not mark canonical content changed when deleting a nested derivative', function (string $type) {
    $child = $this->children[0];
    if ($type === 'unpublished draft') {
        $derivative = new Entry([
            'fieldId' => $this->innerField->id,
            'ownerId' => $this->owner->id,
            'typeId' => $this->childType->id,
            'siteId' => $this->owner->siteId,
        ]);
        $derivative->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        expect(app(Drafts::class)->saveElementAsDraft($derivative, markAsSaved: false))->toBeTrue();
    } else {
        $derivative = $type === 'revision'
            ? Elements::getElementById(app(Revisions::class)->createRevision($child, force: true))
            : app(Drafts::class)->createDraft($child, provisional: $type === 'provisional draft');
    }
    $this->travel(2)->seconds();

    expect(Elements::deleteElement($derivative, true))->toBeTrue()
        ->and(Entry::find()->id($this->owner->id)->one()->dateUpdated->getTimestamp())->toBe($this->owner->dateUpdated->getTimestamp())
        ->and(Entry::find()->id($this->page->id)->one()->dateUpdated->getTimestamp())->toBe($this->page->dateUpdated->getTimestamp());
})->with(['draft', 'provisional draft', 'revision', 'unpublished draft']);

it('does not touch ancestors again when repeating a delete or purging a trashed child', function (bool $hardDelete) {
    $child = $this->children[0];
    expect(Elements::deleteElement($child))->toBeTrue();
    $owner = Entry::find()->id($this->owner->id)->one();
    $page = Entry::find()->id($this->page->id)->one();
    $this->travel(2)->seconds();

    expect(Elements::deleteElement($child, $hardDelete))->toBeTrue()
        ->and(Entry::find()->id($owner->id)->one()->dateUpdated->getTimestamp())->toBe($owner->dateUpdated->getTimestamp())
        ->and(Entry::find()->id($page->id)->one()->dateUpdated->getTimestamp())->toBe($page->dateUpdated->getTimestamp());
})->with([false, true]);

it('touches a draft owner when its own nested draft is deleted without touching canonical content', function () {
    $ownerDraft = app(Drafts::class)->createDraft($this->owner);
    $childDraft = app(Drafts::class)->createDraft($this->children[0], newAttributes: [
        'ownerId' => $ownerDraft->id,
        'primaryOwnerId' => $ownerDraft->id,
    ]);
    expect($childDraft->getOwner()->id)->toBe($ownerDraft->id);
    $this->travel(2)->seconds();

    expect(Elements::deleteElement($childDraft))->toBeTrue()
        ->and(Entry::find()->id($ownerDraft->id)->drafts(true)->one()->dateUpdated->getTimestamp())
        ->toBeGreaterThan($ownerDraft->dateUpdated->getTimestamp())
        ->and(Entry::find()->id($this->owner->id)->one()->dateUpdated->getTimestamp())->toBe($this->owner->dateUpdated->getTimestamp())
        ->and(Entry::find()->id($this->page->id)->one()->dateUpdated->getTimestamp())->toBe($this->page->dateUpdated->getTimestamp());
});

it('can cascade a hard delete after the owner row has gone', function () {
    expect(Elements::deleteElement($this->page, true))->toBeTrue()
        ->and(Entry::find()->id($this->owner->id)->trashed(null)->one())->toBeNull()
        ->and(Entry::find()->id($this->children[0]->id)->trashed(null)->one())->toBeNull();
});

it('rejects cyclic ownership before writing a nested reorder', function () {
    $owner = $this->owner;
    $owner->setOwner($owner);
    $this->travel(2)->seconds();

    expect(fn () => Elements::reorderNestedElements($owner, new ElementCollection($this->children), [$this->children[1]->id], 0))
        ->toThrow(RuntimeException::class, 'Cyclic element ownership.');

    expect(Entry::find()->ownerId($owner->id)->fieldId($this->innerField->id)->pluck('id')->all())
        ->toBe(array_map(fn (Entry $child): int => $child->id, $this->children))
        ->and(Entry::find()->id($owner->id)->one()->dateUpdated->getTimestamp())->toBe($owner->dateUpdated->getTimestamp());
});

it('rolls back an owner restore when a descendant vetoes restoration', function () {
    expect(Elements::deleteElement($this->owner))->toBeTrue();
    Event::listen(function (ElementLifecycleRestoring $event) {
        if ($event->element->id === $this->children[1]->id) {
            $event->isValid = false;
        }
    });

    expect(fn () => Elements::restoreElement($this->owner))->toThrow(InvalidElementException::class);
    expect(Entry::find()->id($this->owner->id)->trashed()->status(null)->exists())->toBeTrue()
        ->and(Entry::find()->ownerId($this->owner->id)->trashed()->status(null)->count())->toBe(2);
});

it('keeps independently added inner entries only after publication', function (string $operation) {
    $drafts = app(Drafts::class);
    $draft = $drafts->createDraft($this->page, auth()->id());
    $draft->setFieldValueFromRequest('outerMatrix', [$this->owner->id => ['title' => 'Owner']]);
    expect(Elements::saveElement($draft))->toBeTrue();
    $copy = Entry::find()->ownerId($draft->id)->status(null)->one();
    $child = new Entry([
        'fieldId' => $this->innerField->id,
        'ownerId' => $copy->id,
        'typeId' => $this->childType->id,
        'siteId' => $copy->siteId,
        'title' => 'Third',
    ]);
    if ($operation === 'create') {
        expect(Elements::saveElement($child))->toBeTrue();
    } elseif ($operation === 'duplicate') {
        expect(new Duplicate(['elementType' => Entry::class])->performAction(
            Entry::find()->ownerId($copy->id)->fieldId($this->innerField->id)->id($this->children[0]->id),
        ))->toBeTrue();
        expect(Entry::find()->ownerId($copy->id)->count())->toBe(3);
    } else {
        expect($drafts->saveElementAsDraft($child, markAsSaved: false))->toBeTrue();
        if ($operation === 'publish') {
            $drafts->applyDraft($child);
        }
    }
    $this->travel(1)->second();
    expect(Elements::deleteElement($this->owner))->toBeTrue();
    $drafts->applyDraft(Entry::find()->draftId($draft->draftId)->status(null)->one());
    $owner = Entry::find()->id($this->owner->id)->one();
    if ($operation === 'unpublished') {
        expect($owner)->toBeNull();
    } else {
        expect($owner)->not->toBeNull()
            ->and($owner->innerMatrix->pluck('title')->all())->toEqualCanonicalizing(['First', 'Second', $operation === 'duplicate' ? 'First' : 'Third']);
    }
})->with(['create', 'publish', 'unpublished', 'duplicate']);

it('keeps the live Matrix order after discarding an unsaved inner entry', function () {
    $drafts = app(Drafts::class);
    $draft = $drafts->createDraft($this->owner, auth()->id());
    $child = new Entry([
        'fieldId' => $this->innerField->id,
        'ownerId' => $draft->id,
        'typeId' => $this->childType->id,
        'siteId' => $draft->siteId,
    ]);
    $child->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
    expect($drafts->saveElementAsDraft($child, markAsSaved: false))->toBeTrue();
    expect(Elements::deleteElement($child, true))->toBeTrue();

    $this->travel(1)->second();
    Elements::reorderNestedElements($this->owner, new ElementCollection($this->children), [$this->children[1]->id], 0);
    $titles = fn () => Entry::find()->ownerId($this->owner->id)->pluck('title')->all();
    expect($titles())->toBe(['Second', 'First']);
    $drafts->applyDraft(Entry::find()->draftId($draft->draftId)->status(null)->one());
    expect($titles())->toBe(['Second', 'First']);
});

it('restores only shared children deleted with an edited draft owner', function () {
    $drafts = app(Drafts::class);
    $draft = $drafts->createDraft($this->page, auth()->id());
    $draft->setFieldValueFromRequest('outerMatrix', [$this->owner->id => ['title' => 'Edited']]);
    expect(Elements::saveElement($draft))->toBeTrue();
    $copy = Entry::find()->ownerId($draft->id)->status(null)->one();
    expect($copy->innerMatrix->ids())->toBe(array_column($this->children, 'id'));

    $this->travel(1)->second();
    expect(Elements::deleteElement($this->children[1]))->toBeTrue();
    expect(Elements::deleteElement($this->owner))->toBeTrue();
    $drafts->applyDraft(Entry::find()->draftId($draft->draftId)->status(null)->one());
    $owner = Entry::find()->id($this->owner->id)->one();
    expect($owner->title)->toBe('Edited')
        ->and($owner->innerMatrix->ids())->toBe([$this->children[0]->id])
        ->and(DB::table(Table::SEARCHINDEX)->where('elementId', $owner->id)
            ->where('fieldId', $this->innerField->id)->value('keywords'))->toBe(' first ');
});

it('respects a child removal when applying an older draft after its owner was restored', function () {
    $drafts = app(Drafts::class);
    $makeDraft = function (array $children) use ($drafts) {
        $draft = $drafts->createDraft($this->page, auth()->id());
        $draft->setFieldValueFromRequest('outerMatrix', [$this->owner->id => [
            'fields' => ['innerMatrix' => $children],
        ]]);
        expect(Elements::saveElement($draft))->toBeTrue();

        return $draft->draftId;
    };
    $first = [$this->children[0]->id => ['title' => 'First']];
    $older = $makeDraft($first + [$this->children[1]->id => ['title' => 'Second']]);
    $newer = $makeDraft($first);
    $this->travel(1)->second();
    expect(Elements::deleteElement($this->owner))->toBeTrue();
    foreach ([$newer, $older] as $id) {
        $drafts->applyDraft(Entry::find()->draftId($id)->status(null)->one());
        expect(Entry::find()->ownerId($this->owner->id)->ids())->toBe([$this->children[0]->id]);
    }
});

it('retains a draft owner after removing an inner entry in the creation second', function (string $operation) {
    $drafts = app(Drafts::class);
    $draft = $drafts->createDraft($this->page, auth()->id());
    $data = ['title' => 'Owner'];
    if ($operation === 'delete') {
        $data['fields']['innerMatrix'] = [
            $this->children[0]->id => ['title' => 'First'],
            $this->children[1]->id => ['title' => 'Second'],
        ];
    }
    $draft->setFieldValueFromRequest('outerMatrix', [$this->owner->id => $data]);
    expect(Elements::saveElement($draft))->toBeTrue();
    $owner = Entry::find()->ownerId($draft->id)->status(null)->one();
    $child = $owner->innerMatrix->one();
    expect($child->getPrimaryOwnerId() === $owner->id)->toBe($operation === 'delete');
    if ($operation === 'bulk detach') {
        expect(new Delete(['elementType' => Entry::class])->performAction(
            Entry::find()->ownerId($owner->id)->fieldId($this->innerField->id)->id($child->id),
        ))->toBeTrue();
    } elseif ($operation === 'delete-elements') {
        $this->postJson(action([DeleteElementsController::class, 'destroy']), [
            'elementType' => Entry::class,
            'elementIds' => [$child->id],
            'ownerId' => $owner->id,
        ])->assertOk();
    } else {
        $this->withSession([
            SessionAuth::$authAccessParam => ["manageNestedElements::{$owner->id}::field:innerMatrix"],
        ])->postJson(action([NestedElementsController::class, 'destroy']), [
            'ownerElementType' => Entry::class,
            'ownerId' => $owner->id,
            'ownerSiteId' => $owner->siteId,
            'attribute' => 'field:innerMatrix',
            'elementId' => $child->id,
        ])->assertOk();
    }
    expect(Entry::find()->ownerId($owner->id)->pluck('title')->all())->toBe(['Second']);
    $this->travel(1)->second();
    expect(Elements::deleteElement($this->owner))->toBeTrue();
    Event::listen(function (ElementLifecycleRestoring $event) {
        if ($event->element->id === $this->children[0]->id) {
            $event->isValid = false;
        }
    });
    $drafts->applyDraft(Entry::find()->draftId($draft->draftId)->status(null)->one());
    $restored = Entry::find()->id($this->owner->id)->one();
    expect($restored)->not->toBeNull()
        ->and($restored->innerMatrix->ids())->toBe([$this->children[1]->id]);
})->with(['delete', 'detach', 'bulk detach', 'delete-elements']);

it('restores all shared children with a paginated query factory', function () {
    $draft = app(Drafts::class)->createDraft($this->owner, auth()->id());
    expect($draft->innerMatrix->ids())->toBe(array_column($this->children, 'id'));
    expect(Elements::deleteElement($this->owner))->toBeTrue();
    $target = Entry::find()->id($this->owner->id)->trashed()->status(null)->one();
    $target->updatingFromDerivative = true;
    $field = $draft->getFieldLayout()->getFieldByHandle('innerMatrix');
    $query = fn (Entry $owner) => Entry::find()->owner($owner)->fieldId($field->id)->limit(1)->offset(1);
    $manager = new NestedElementManager(Entry::class, $query, ['field' => $field]);
    $manager->duplicateNestedElements($draft, $target);

    expect(Entry::find()->ownerId($target->id)->ids())->toBe(array_column($this->children, 'id'));
});

it('respects live deletion after saving unchanged children with a paginated query factory', function (bool $loaded) {
    $drafts = app(Drafts::class);
    $draft = $drafts->createDraft($this->page, auth()->id());
    $draft->setFieldValueFromRequest('outerMatrix', [$this->owner->id => ['title' => 'Owner']]);
    expect(Elements::saveElement($draft))->toBeTrue();
    $owner = Entry::find()->ownerId($draft->id)->status(null)->one();
    $field = $owner->getFieldLayout()->getFieldByHandle('innerMatrix');
    $query = fn (Entry $owner) => Entry::find()->owner($owner)->fieldId($field->id)->limit(1)->offset(1);
    $manager = new NestedElementManager(Entry::class, $query, ['field' => $field]);
    $owner->setFieldValue('innerMatrix', $loaded ? $owner->innerMatrix->collect() : $query($owner));
    $manager->maintainNestedElements($owner, false);
    expect(Entry::find()->ownerId($owner->id)->pluck('title')->all())->toBe(['First', 'Second']);

    $this->travel(1)->second();
    expect(Elements::deleteElement($this->owner))->toBeTrue();
    $drafts->applyDraft(Entry::find()->draftId($draft->draftId)->status(null)->one());
    expect(Entry::find()->id($this->owner->id)->exists())->toBeFalse();
})->with(['collection' => true, 'query' => false]);

it('applies an inner Matrix reorder after an unchanged draft save', function () {
    $drafts = app(Drafts::class);
    $draft = $drafts->createDraft($this->page, auth()->id());
    $draft->setFieldValueFromRequest('outerMatrix', [
        $this->owner->id => ['fields' => ['innerMatrix' => [
            $this->children[0]->id => ['title' => 'First'],
            $this->children[1]->id => ['title' => 'Second'],
        ]]],
    ]);
    expect(Elements::saveElement($draft))->toBeTrue();
    $owner = Entry::find()->ownerId($draft->id)->status(null)->one();
    [, $second] = $owner->innerMatrix->status(null)->all();
    $this->withSession([
        SessionAuth::$authAccessParam => [
            "manageNestedElements::{$owner->id}::field:innerMatrix",
            "reorderNestedElements::{$owner->id}::field:innerMatrix",
        ],
    ])->postJson(action([NestedElementsController::class, 'reorder']), [
        'ownerElementType' => Entry::class,
        'ownerId' => $owner->id,
        'ownerSiteId' => $owner->siteId,
        'attribute' => 'field:innerMatrix',
        'elementIds' => [$second->id],
        'offset' => 0,
    ])->assertOk();

    $childTitles = fn (int $id) => Entry::find()->ownerId($id)->status(null)->pluck('title')->all();
    expect($childTitles($owner->id))->toBe(['Second', 'First']);
    $drafts->applyDraft(Entry::find()->draftId($draft->draftId)->status(null)->one());
    expect($childTitles($this->owner->id))->toBe(['Second', 'First']);
});

it('keeps an inline edit three levels deep after the live outer entry is deleted', function () {
    $page = EntryModel::factory()->withField('blocks', Matrix::class, [
        'entryTypes' => [$this->page->typeId],
    ], value: ['new1' => ['type' => $this->page->getType()->handle, 'title' => 'Outer', 'fields' => [
        'outerMatrix' => ['new1' => ['type' => 'ownerBlock', 'title' => 'Owner', 'fields' => [
            'innerMatrix' => ['new1' => ['type' => 'childBlock', 'title' => 'First']],
        ]]],
    ]]])->createElementWithFields()->element;
    $outer = $page->blocks->one();
    $middle = $outer->outerMatrix->one();
    $child = $middle->innerMatrix->one();
    $drafts = app(Drafts::class);
    $draft = $drafts->createDraft($page, auth()->id());
    $draft->setFieldValueFromRequest('blocks', [$outer->id => ['fields' => [
        'outerMatrix' => [$middle->id => ['fields' => ['innerMatrix' => [$child->id => ['title' => 'Edited']]]]],
    ]]]);
    expect(Elements::saveElement($draft))->toBeTrue();
    $this->travel(1)->second();
    expect(Elements::deleteElement($outer))->toBeTrue();
    $drafts->applyDraft(Entry::find()->draftId($draft->draftId)->status(null)->one());
    expect(Entry::find()->id($child->id)->one()?->title)->toBe('Edited');
});

it('keeps a nested owner only for a committed descendant edit', function (bool $independent, bool $deleteSibling, ?string $action = null) {
    $draft = app(Drafts::class)->createDraft($this->page, auth()->id());
    $draft->setFieldValueFromRequest('outerMatrix', [
        $this->owner->id => ['fields' => ['innerMatrix' => [
            $this->children[0]->id => ['title' => $independent ? 'First' : 'Edited'],
            $this->children[1]->id => ['title' => 'Second'],
        ]]],
    ]);
    expect(Elements::saveElement($draft))->toBeTrue();

    if ($independent) {
        $copy = Entry::find()->ownerId($draft->id)->status(null)->one();
        $child = $copy->innerMatrix->status(null)->one();
        expect($child->id)->not->toBe($this->children[0]->id);
        if ($action) {
            $child = app(Drafts::class)->createDraft($child, auth()->id());
        }
        $child->title = 'Edited';
        expect(Elements::saveElement($child))->toBeTrue();
        if ($action === 'discard') {
            expect(Elements::deleteElement($child, true))->toBeTrue();
        } elseif ($action === 'apply') {
            app(Drafts::class)->applyDraft($child);
        }
    }

    $this->travel(1)->second();
    if ($deleteSibling) {
        expect(Elements::deleteElement($this->children[1]))->toBeTrue();
    }
    expect(Elements::deleteElement($this->owner))->toBeTrue();
    $draft = Entry::find()->draftId($draft->draftId)->status(null)->one();
    Elements::mergeCanonicalChanges($draft);

    $owner = Entry::find()->ownerId($draft->id)->status(null)->one();
    if ($action === 'discard') {
        expect($owner)->toBeNull();

        return;
    }
    $titles = $deleteSibling ? ['Edited'] : ['Edited', 'Second'];
    expect($owner)->not->toBeNull()
        ->and($owner->innerMatrix->status(null)->pluck('title')->all())->toBe($titles);
    app(Drafts::class)->applyDraft($draft);
    expect(Entry::find()->id($this->children[0]->id)->status(null)->one()->title)->toBe('Edited')
        ->and(Entry::find()->id($this->children[1]->id)->status(null)->exists())->toBe(! $deleteSibling);
})->with([
    'first draft save' => [false, false],
    'independent save' => [true, false],
    'discarded child draft' => [true, false, 'discard'],
    'applied child draft' => [true, false, 'apply'],
    'independently deleted sibling' => [false, true],
]);

it('preserves approval when a canonical merge deletes nested content and its descendants', function () {
    $actor = User::findOne();
    $reviewer = UserModel::factory()->admin()->createElement();
    $group = UserGroup::factory()->create();
    $group->users()->sync([$reviewer->id]);
    $workflow = Workflow::query()->create([
        'name' => 'Nested content review',
        'uid' => Str::uuid7()->toString(),
        'stages' => [[
            'name' => 'Review',
            'uid' => Str::uuid7()->toString(),
            'type' => UserReviewStage::class,
            'settings' => ['approvalsRequired' => 1, 'userGroups' => [$group->uid]],
        ]],
    ]);
    Section::query()->whereKey($this->page->sectionId)->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();

    $draft = app(Drafts::class)->createDraft($this->page, $actor->id);
    $draft->setFieldValueFromRequest('outerMatrix', [
        'entries' => ["uid:{$this->owner->uid}" => [
            'type' => 'ownerBlock',
            'title' => 'Owner',
            'fields' => ['innerMatrix' => [
                'entries' => collect($this->children)->mapWithKeys(fn (Entry $child) => [
                    "uid:$child->uid" => ['type' => 'childBlock', 'title' => $child->title],
                ])->all(),
                'sortOrder' => array_map(fn (Entry $child) => $child->uid, $this->children),
            ]],
        ]],
        'sortOrder' => [$this->owner->uid],
    ]);
    expect(Elements::saveElement($draft))->toBeTrue();
    $draftOwner = $draft->getFieldValue('outerMatrix')->status(null)->one();
    $draftChildIds = $draftOwner->getFieldValue('innerMatrix')->status(null)->pluck('id')->all();
    expect($draftOwner->id)->not->toBe($this->owner->id)
        ->and($draftChildIds)->toHaveCount(2)
        ->and($draftChildIds)->not->toContain($this->children[0]->id);

    $workflows = app(Workflows::class);
    $run = $workflows->submitForReview($draft);
    $workflows->reportStageResult(
        runId: $run->id,
        stageUid: $workflow->refresh()->stages->sole()->uid,
        result: fn (WorkflowStageContext $context) => $context->stage->component()->decide(UserReviewDecision::Approved, null, $context, $reviewer),
        actor: $reviewer,
    );
    expect($run->fresh()->status)->toBe(WorkflowStatus::Approved);

    $this->travel(2)->seconds();
    expect(Elements::deleteElement($this->children[0]))->toBeTrue();
    expect(Elements::deleteElement($this->owner))->toBeTrue();
    $draft = Entry::find()->draftId($draft->draftId)->status(null)->one();
    Elements::mergeCanonicalChanges($draft);

    expect(Entry::find()->id($draftOwner->id)->status(null)->one())->toBeNull()
        ->and(Entry::find()->id($draftChildIds)->status(null)->count())->toBe(0)
        ->and($run->fresh()->status)->toBe(WorkflowStatus::Approved);
});
