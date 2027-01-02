<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\DeletionBlockers\BaseDeletionBlocker;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Elements as ElementsService;
use CraftCms\Cms\Element\ElementTypes;
use CraftCms\Cms\Element\Events\DefineDeletionBlockers;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Element\Jobs\ReplaceRelations;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Http\Controllers\Elements\DeleteElementsController;
use CraftCms\Cms\Release\Releases;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

it('requires authentication', function (): void {
    Auth::logout();

    postJson(action([DeleteElementsController::class, 'deletionBlockers']))->assertUnauthorized();
    postJson(action([DeleteElementsController::class, 'destroy']))->assertUnauthorized();
    postJson(action([DeleteElementsController::class, 'replaceRelationsModal']))->assertUnauthorized();
    postJson(action([DeleteElementsController::class, 'replaceRelations']))->assertUnauthorized();
});

it('requires element ids for controller actions', function (string $method): void {
    postJson(action([DeleteElementsController::class, $method]), [
        'elementType' => Entry::class,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('elementIds');
})->with([
    'deletionBlockers',
    'destroy',
    'replaceRelationsModal',
    'replaceRelations',
]);

describe('deletionBlockers', function (): void {
    it('returns only active blockers with element preview assets', function (): void {
        $entry = EntryModel::factory()->createElement();

        Event::listen(function (DefineDeletionBlockers $event) use ($entry): void {
            expect($event->elementType)->toBe(Entry::class)
                ->and($event->elements->ids()->all())->toBe([$entry->id])
                ->and($event->hardDelete)->toBeTrue();

            $event->blockers = [
                new DeleteElementsControllerTestBlocker(active: false, summary: 'Inactive blocker'),
                new DeleteElementsControllerTestBlocker(active: true, summary: 'Active blocker', details: '<p>Details</p>', actions: [
                    ['label' => 'Resolve'],
                ]),
            ];
        });

        postJson(action([DeleteElementsController::class, 'deletionBlockers']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
            'hardDelete' => true,
        ])->assertOk()
            ->assertJsonCount(1, 'blockers')
            ->assertJsonPath('totalElements', 1)
            ->assertJsonPath('blockers.0.summary', 'Active blocker')
            ->assertJsonPath('blockers.0.details', '<p>Details</p>')
            ->assertJsonPath('blockers.0.actions.0.label', 'Resolve')
            ->assertJsonStructure(['elementPreview', 'headHtml', 'bodyHtml']);
    });

    it('checks trashed elements before they are deleted permanently', function (): void {
        $entry = EntryModel::factory()->createElement();
        Elements::deleteElement($entry);
        $checkedIds = null;

        Event::listen(function (DefineDeletionBlockers $event) use (&$checkedIds): void {
            $checkedIds = $event->elements->ids()->all();
        });

        postJson(action([DeleteElementsController::class, 'deletionBlockers']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
            'hardDelete' => true,
        ])->assertOk()
            ->assertJsonPath('totalElements', 1);

        expect($checkedIds)->toBe([$entry->id]);
    });

    it('checks archived elements', function (): void {
        $entry = EntryModel::factory()->createElement();
        DB::table(Table::ELEMENTS)->where('id', $entry->id)->update(['archived' => true]);
        $checkedIds = null;

        Event::listen(function (DefineDeletionBlockers $event) use (&$checkedIds): void {
            $checkedIds = $event->elements->ids()->all();
        });

        postJson(action([DeleteElementsController::class, 'deletionBlockers']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
        ])->assertOk()
            ->assertJsonPath('totalElements', 1);

        expect($checkedIds)->toBe([$entry->id]);
    });

    it('excludes nested elements owned by a non-primary owner from blockers', function (): void {
        $fixture = createDeleteElementsControllerNestedElementFixture();

        Event::listen(function (DefineDeletionBlockers $event): void {
            expect($event->elements)->toHaveCount(0);

            $event->blockers = [
                new DeleteElementsControllerTestBlocker(active: true),
            ];
        });

        postJson(action([DeleteElementsController::class, 'deletionBlockers']), [
            'elementType' => Entry::class,
            'elementIds' => [$fixture['nested']->id],
            'ownerId' => $fixture['secondaryOwner']->id,
        ])->assertOk()
            ->assertJsonCount(1, 'blockers');
    });
});

describe('destroy', function (): void {
    it('soft deletes each selected element', function (): void {
        $first = EntryModel::factory()->createElement();
        $second = EntryModel::factory()->createElement();

        postJson(action([DeleteElementsController::class, 'destroy']), [
            'elementType' => Entry::class,
            'elementIds' => [$first->id, $second->id],
        ])->assertOk();

        expect(Entry::find()->id($first->id)->status(null)->trashed()->one()?->dateDeleted)->not->toBeNull()
            ->and(Entry::find()->id($second->id)->status(null)->trashed()->one()?->dateDeleted)->not->toBeNull();
    });

    it('soft deletes the canonical element selected through a provisional draft', function (): void {
        $entry = EntryModel::factory()->createElement();
        $draft = app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true);

        postJson(action([DeleteElementsController::class, 'destroy']), [
            'elementType' => Entry::class,
            'elementIds' => [$draft->id],
        ])->assertOk();

        expect(Entry::find()->id($entry->id)->status(null)->trashed()->one()?->dateDeleted)->not->toBeNull();
    });

    it('hard deletes selected elements when requested', function (): void {
        $entry = EntryModel::factory()->createElement();

        postJson(action([DeleteElementsController::class, 'destroy']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
            'hardDelete' => true,
        ])->assertOk();

        expect(DB::table(Table::ELEMENTS)->where('id', $entry->id)->exists())->toBeFalse();
    });

    it('includes descendants for soft deletes when requested', function (): void {
        $hierarchy = createStructureHierarchy();
        $deletedIds = [];
        $descendantIds = collect([$hierarchy['children'], $hierarchy['nested']])
            ->flatten()
            ->map(fn (Entry $entry) => $entry->id)
            ->all();

        app()->bind(ElementsService::class, function () use (&$deletedIds): ElementsService {
            return new class(app(ElementTypes::class), app(ElementCaches::class), app(Releases::class), app(CacheInvalidator::class), $deletedIds) extends ElementsService
            {
                public function __construct(
                    ElementTypes $elementTypes,
                    ElementCaches $elementCaches,
                    Releases $releases,
                    CacheInvalidator $cacheInvalidator,
                    private array &$deletedIds,
                ) {
                    parent::__construct($elementTypes, $elementCaches, $releases, $cacheInvalidator);
                }

                public function deleteElement(ElementInterface $element, bool $hard = false): bool
                {
                    $this->deletedIds[] = $element->id;

                    return true;
                }
            };
        });

        postJson(action([DeleteElementsController::class, 'destroy']), [
            'elementType' => Entry::class,
            'elementIds' => [$hierarchy['root']->id],
            'withDescendants' => true,
        ])->assertOk();

        expect($deletedIds)->toContain($hierarchy['root']->id, ...$descendantIds);
    });

    it('keeps the structure when restoring elements deleted with their descendants', function (): void {
        $siteId = Sites::getPrimarySite()->id;
        $entryType = EntryType::factory()->create();
        $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [$siteId => '{slug}']);
        $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteId]);
        $child = saveEntryWithSlug($section, $entryType, 'child', [$siteId], $parent->id);
        $grandchild = saveEntryWithSlug($section, $entryType, 'grandchild', [$siteId], $child->id);

        postJson(action([DeleteElementsController::class, 'destroy']), [
            'elementType' => Entry::class,
            'elementIds' => [$parent->id],
            'withDescendants' => true,
        ])->assertOk();

        foreach ([$parent, $child, $grandchild] as $entry) {
            $trashed = Entry::find()->id($entry->id)->status(null)->trashed()->one();
            expect(Elements::restoreElement($trashed))->toBeTrue();
        }

        $levels = Entry::find()
            ->id([$parent->id, $child->id, $grandchild->id])
            ->status(null)
            ->pluck('structureelements.level', 'elements.id');

        expect($levels->all())->toEqual([
            $parent->id => 1,
            $child->id => 2,
            $grandchild->id => 3,
        ]);
    });

    it('skips elements the user cannot view or delete', function (string $blockedAbility): void {
        $blocked = EntryModel::factory()->createElement();
        $allowed = EntryModel::factory()->createElement();

        Gate::before(function ($user, string $ability, array $arguments) use ($blocked, $blockedAbility): ?false {
            if ($ability === $blockedAbility && ($arguments[0]->id ?? null) === $blocked->id) {
                return false;
            }

            return null;
        });

        postJson(action([DeleteElementsController::class, 'destroy']), [
            'elementType' => Entry::class,
            'elementIds' => [$blocked->id, $allowed->id],
        ])->assertOk();

        expect(Entry::find()->id($blocked->id)->status(null)->trashed()->exists())->toBeFalse()
            ->and(Entry::find()->id($allowed->id)->status(null)->trashed()->exists())->toBeTrue();
    })->with(['view', 'delete']);

    it('returns ok when an element deletion is cancelled', function (): void {
        $entry = EntryModel::factory()->createElement();

        Event::listen(ElementDeleting::class, function (ElementDeleting $event) use ($entry): void {
            if ($event->element->id === $entry->id) {
                $event->isValid = false;
            }
        });

        postJson(action([DeleteElementsController::class, 'destroy']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
        ])->assertOk();

        expect(Entry::find()->id($entry->id)->status(null)->trashed()->exists())->toBeFalse();
    });

});

describe('replaceRelationsModal', function (): void {
    it('requires a source element type', function (): void {
        $entry = EntryModel::factory()->createElement();

        postJson(action([DeleteElementsController::class, 'replaceRelationsModal']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sourceElementType');
    });

    it('returns modal content for choosing the replacement target', function (): void {
        $entry = EntryModel::factory()->createElement();

        $response = post(action([DeleteElementsController::class, 'replaceRelationsModal']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
            'hardDelete' => true,
            'sourceElementType' => Entry::class,
        ])->assertOk()
            ->assertJsonPath('action', 'delete-elements/replace-relations')
            ->assertJsonPath('submitButtonLabel', 'Replace')
            ->assertJson(fn ($json) => $json
                ->where('action', 'delete-elements/replace-relations')
                ->where('submitButtonLabel', 'Replace')
                ->where('formAttributes', [])
                ->where('errorSummary', null)
                ->has('namespace')
                ->has('headHtml')
                ->has('bodyHtml')
                ->has('deltaNames')
                ->has('initialDeltaValues')
                ->has('content'));

        expect($response->json('content'))->toContain(
            'elementType',
            'elementIds',
            'hardDelete',
            'sourceElementType',
            'delete-elements/replace-relations',
        );
    });
});

describe('replaceReferencesModal', function (): void {
    it('returns modal content with the selected target ids', function (): void {
        $entry = EntryModel::factory()->createElement();

        $response = post(action([DeleteElementsController::class, 'replaceReferencesModal']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
            'hardDelete' => true,
        ])->assertOk()
            ->assertJsonPath('action', 'delete-elements/replace-references')
            ->assertJsonPath('submitButtonLabel', 'Replace');

        expect($response->json('content'))->toContain(
            'elementType',
            'elementIds',
            'hardDelete',
            'delete-elements/replace-references',
        );
    });
});

it('preserves replacement UI settings and hidden values', function (string $method, string $action, bool $hardDelete): void {
    $first = EntryModel::factory()->createElement();
    $second = EntryModel::factory()->createElement();
    $response = postJson(action([DeleteElementsController::class, $method]), [
        'elementType' => Entry::class,
        'elementIds' => [$first->id, $second->id],
        'hardDelete' => $hardDelete,
        'sourceElementType' => Entry::class,
    ])->assertOk();

    $namespace = $response->json('namespace');
    $crawler = new Crawler('<form>'.$response->json('content').'</form>', 'http://localhost');
    $settings = json_decode($crawler->filter('craft-entry-select-input')->attr('settings'), true);

    expect($settings['name'])->toBe("{$namespace}[newTargetId]")
        ->and($settings['single'])->toBeTrue()
        ->and($settings['limit'])->toBe(1)
        ->and($settings['criteria']['id'])->toEqualCanonicalizing(['not', $first->id, $second->id]);

    $values = [
        'newTargetId' => '',
        'elementType' => Entry::class,
        'elementIds' => [(string) $first->id, (string) $second->id],
        'hardDelete' => $hardDelete ? '1' : '0',
    ];
    if ($method === 'replaceRelationsModal') {
        $values['sourceElementType'] = Entry::class;
    }
    $values['action'] = $action;

    $submitted = $crawler->filter('form')->form()->getPhpValues();
    sort($submitted[$namespace]['elementIds']);

    expect($submitted)->toBe([$namespace => $values]);
})->with([
    ['replaceRelationsModal', 'delete-elements/replace-relations'],
    ['replaceReferencesModal', 'delete-elements/replace-references'],
])->with([false, true]);

describe('replaceRelations', function (): void {
    it('requires a source element type and new target id', function (): void {
        $entry = EntryModel::factory()->createElement();

        postJson(action([DeleteElementsController::class, 'replaceRelations']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['sourceElementType', 'newTargetId']);
    });

    it('returns failure when the replacement target is empty', function (): void {
        $entry = EntryModel::factory()->createElement();

        postJson(action([DeleteElementsController::class, 'replaceRelations']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
            'sourceElementType' => Entry::class,
            'newTargetId' => 0,
        ])->assertBadRequest()
            ->assertJsonPath('message', 'No new entry selected.');
    });

    it('queues relation replacement for all related source elements', function (): void {
        Queue::fake();

        $field = Field::factory()->create([
            'handle' => 'relatedEntries',
            'type' => Entries::class,
        ]);
        $firstSource = EntryModel::factory()->createElement();
        $secondSource = EntryModel::factory()->createElement();
        $oldTarget = EntryModel::factory()->createElement();
        $newTarget = EntryModel::factory()->createElement();

        DB::table(Table::RELATIONS)->insert([
            [
                'fieldId' => $field->id,
                'sourceId' => $firstSource->id,
                'sourceSiteId' => $firstSource->siteId,
                'targetId' => $oldTarget->id,
                'sortOrder' => 1,
                'dateCreated' => now(),
                'dateUpdated' => now(),
                'uid' => fake()->uuid(),
            ],
            [
                'fieldId' => $field->id,
                'sourceId' => $secondSource->id,
                'sourceSiteId' => $secondSource->siteId,
                'targetId' => $oldTarget->id,
                'sortOrder' => 1,
                'dateCreated' => now(),
                'dateUpdated' => now(),
                'uid' => fake()->uuid(),
            ],
        ]);

        postJson(action([DeleteElementsController::class, 'replaceRelations']), [
            'elementType' => Entry::class,
            'elementIds' => [$oldTarget->id],
            'sourceElementType' => Entry::class,
            'newTargetId' => $newTarget->id,
        ])->assertOk()
            ->assertJsonPath('message', 'Relations queued to be replaced.');

        Queue::assertPushed(ReplaceRelations::class, fn (ReplaceRelations $job) => $job->sourceElementType === Entry::class &&
            $job->targetElementType === Entry::class &&
            collect($job->sourceIds)->sort()->values()->all() === collect([$firstSource->id, $secondSource->id])->sort()->values()->all() &&
            $job->oldTargetIds === [$oldTarget->id] &&
            $job->newTargetId === $newTarget->id);
    });
});

describe('replaceReferences', function (): void {
    it('returns failure when the replacement target does not exist', function (): void {
        $entry = EntryModel::factory()->createElement();

        postJson(action([DeleteElementsController::class, 'replaceReferences']), [
            'elementType' => Entry::class,
            'elementIds' => [$entry->id],
            'newTargetId' => 999999,
        ])->assertBadRequest()
            ->assertJsonPath('message', 'The selected entry could not be found.');
    });
});

function createDeleteElementsControllerNestedElementFixture(): array
{
    $field = Field::factory()->create([
        'type' => ContentBlock::class,
    ]);

    Fields::refreshFields();

    $primaryOwner = EntryModel::factory()->createElement();
    $secondaryOwner = EntryModel::factory()->createElement();
    $nested = EntryModel::factory()->createElement([
        'primaryOwnerId' => $primaryOwner->id,
        'fieldId' => $field->id,
    ]);

    DB::table(Table::ELEMENTS_OWNERS)->insert([
        [
            'elementId' => $nested->id,
            'ownerId' => $primaryOwner->id,
            'sortOrder' => 1,
        ],
        [
            'elementId' => $nested->id,
            'ownerId' => $secondaryOwner->id,
            'sortOrder' => 2,
        ],
    ]);

    return [
        'field' => $field,
        'primaryOwner' => Elements::getElementById($primaryOwner->id),
        'secondaryOwner' => Elements::getElementById($secondaryOwner->id),
        'nested' => Entry::find()
            ->id($nested->id)
            ->ownerId($primaryOwner->id)
            ->status(null)
            ->one(),
    ];
}

class DeleteElementsControllerTestBlocker extends BaseDeletionBlocker
{
    public function __construct(
        private readonly bool $active,
        private readonly string $summary = 'Test blocker',
        private readonly ?string $details = null,
        private readonly array $actions = [],
    ) {
        parent::__construct(ElementCollection::make(), false);
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function getSummary(): string
    {
        return $this->summary;
    }

    public function getDetails(): ?string
    {
        return $this->details;
    }

    public function getActions(): array
    {
        return $this->actions;
    }
}
