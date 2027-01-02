<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->entry1 = EntryModel::factory()->create();
    $this->entry2 = EntryModel::factory()->create();
    $this->entry3 = EntryModel::factory()->create();
});

describe('find', function (): void {
    test('returns an ElementQuery instance', function (): void {
        $query = Entry::find();

        expect($query)->toBeInstanceOf(ElementQuery::class);
    });

    test('returns query for the correct element class', function (): void {
        $query = Entry::find();

        expect($query->elementType)->toBe(Entry::class);
    });
});

describe('findOne', function (): void {
    test('returns a single element by ID', function (): void {
        $result = Entry::findOne($this->entry1->id);

        expect($result)->toBeInstanceOf(Entry::class)
            ->and($result->id)->toBe($this->entry1->id);
    });

    test('returns null when element not found', function (): void {
        $result = Entry::findOne(99999999);

        expect($result)->toBeNull();
    });

    test('accepts criteria array', function (): void {
        $result = Entry::findOne(['id' => $this->entry2->id]);

        expect($result)->toBeInstanceOf(Entry::class)
            ->and($result->id)->toBe($this->entry2->id);
    });
});

describe('findAll', function (): void {
    test('returns all elements when no criteria', function (): void {
        $results = Entry::findAll();

        expect($results)->toBeArray()
            ->and(count($results))->toBeGreaterThanOrEqual(3);
    });

    test('returns elements matching criteria', function (): void {
        $results = Entry::findAll([
            'id' => [$this->entry1->id, $this->entry2->id],
        ]);

        expect($results)->toBeArray()
            ->toHaveCount(2);
    });

    test('returns empty array when no matches', function (): void {
        $results = Entry::findAll(['id' => 99999999]);

        expect($results)->toBeArray()
            ->toBeEmpty();
    });
});

describe('get', function (): void {
    test('returns elements regardless of draft, revision, or status', function (Closure $createElementId): void {
        actingAs(User::findOne());

        $elementId = $createElementId(Entry::findOne($this->entry1->id));

        expect(Entry::get($elementId)?->id)->toBe($elementId);
    })->with([
        'draft' => fn (Entry $entry) => app(Drafts::class)->createDraft($entry)->id,
        'provisional draft' => fn (Entry $entry) => app(Drafts::class)->createDraft($entry, User::findOne()->id, provisional: true)->id,
        'revision' => fn (Entry $entry) => app(Revisions::class)->createRevision($entry),
        'disabled' => function (Entry $entry): ?int {
            $entry->enabled = false;
            Elements::saveElement($entry);

            return $entry->id;
        },
    ]);

    test('accepts string ID', function (): void {
        $result = Entry::get((string) $this->entry1->id);

        expect($result)->toBeInstanceOf(Entry::class)
            ->and($result->id)->toBe($this->entry1->id);
    });

    test('returns null when element not found', function (): void {
        $result = Entry::get(99999999);

        expect($result)->toBeNull();
    });
});

describe('createCondition', function (): void {
    test('returns ElementCondition instance', function (): void {
        $condition = Element::createCondition();

        expect($condition)->toBeInstanceOf(ElementConditionInterface::class);
    });

    test('condition is configured for the element type', function (): void {
        $condition = Element::createCondition();

        expect($condition->elementType)->toBe(Element::class);
    });
});
