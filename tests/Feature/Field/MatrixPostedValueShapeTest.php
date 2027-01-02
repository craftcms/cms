<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\SessionAuth;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Elements as ElementsService;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayoutCompiler;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Validation\Events\ValidationRulesResolving;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

/**
 * The browser posts a Matrix field as an `{entries, sortOrder}` envelope, but the two
 * control panel stacks don't agree on where the `uid:` prefix goes: `block.twig` writes
 * prefixed `entries` keys and bare `sortOrder` values, while the UI controls prefix
 * both. Every shape below is something a real client sends.
 *
 * @see ElementHelper::nestedElementDelta()
 */

/**
 * @param  array<string, mixed>  $settings
 * @return array{0: EntryElement, 1: EntryType}
 */
function matrixShapeFixture(array $settings = []): array
{
    $innerField = Field::factory()->create([
        'name' => 'Inner Text',
        'handle' => 'shapeInnerText',
        'type' => PlainText::class,
    ]);

    $blockType = EntryType::factory()
        ->withField($innerField)
        ->create([
            'name' => 'Shape Block',
            'handle' => 'shapeBlock',
            'hasTitleField' => true,
        ]);

    $matrixField = Field::factory()->create([
        'name' => 'Shape Matrix',
        'handle' => 'shapeMatrix',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id], ...$settings],
    ]);

    $entryModel = Entry::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($matrixField))
        ->create();

    /** @var EntryElement $entry */
    $entry = entryQuery()->id($entryModel->id)->one();

    return [$entry, $blockType];
}

test('a Matrix entry keeps its title when nested fields are malformed', function (): void {
    [$entry, $type] = matrixShapeFixture();
    $entry->setFieldValueFromRequest('shapeMatrix', ['new1' => ['type' => $type->handle, 'title' => 'Block', 'fields' => 'x']]);
    expect($entry->getFieldValue('shapeMatrix')->one()->title)->toBe('Block');
});

/** @param array<string, mixed> $value */
function saveMatrixShape(EntryElement $entry, array $value): void
{
    $entry->setFieldValueFromRequest('shapeMatrix', $value);
    Elements::saveElement($entry);
}

/** @return list<string> */
function matrixShapeBlockUids(EntryElement $entry): array
{
    /** @var EntryElement $reloaded */
    $reloaded = entryQuery()->id($entry->id)->status(null)->one();

    return array_map(
        fn (EntryElement $block): string => $block->uid,
        array_values($reloaded->getFieldValue('shapeMatrix')->all()),
    );
}

beforeEach(fn () => actingAs(User::findOne()));

it('creates a block when the UI control prefixes both halves of the envelope', function (): void {
    [$entry, $blockType] = matrixShapeFixture();
    $uid = Str::uuid()->toString();

    // What NestedElementBlocksControl.vue and matrix-input.ce.ts post for a brand new block.
    saveMatrixShape($entry, [
        'entries' => ["uid:$uid" => ['type' => $blockType->handle, 'title' => 'Fresh']],
        'sortOrder' => ["uid:$uid"],
    ]);

    expect(matrixShapeBlockUids($entry))->toBe([$uid]);
});

it('creates a block when only the entries keys are prefixed', function (): void {
    [$entry, $blockType] = matrixShapeFixture();
    $uid = Str::uuid()->toString();

    // What `_components/fieldtypes/Matrix/block.twig` emits: prefixed entries keys,
    // bare sortOrder values.
    saveMatrixShape($entry, [
        'entries' => ["uid:$uid" => ['type' => $blockType->handle, 'title' => 'Fresh']],
        'sortOrder' => [$uid],
    ]);

    expect(matrixShapeBlockUids($entry))->toBe([$uid]);
});

it('keeps existing blocks while adding a new one', function (): void {
    [$entry, $blockType] = matrixShapeFixture();
    $existing = Str::uuid()->toString();

    saveMatrixShape($entry, [
        'entries' => ["uid:$existing" => ['type' => $blockType->handle, 'title' => 'First']],
        'sortOrder' => ["uid:$existing"],
    ]);

    $added = Str::uuid()->toString();

    saveMatrixShape($entry, [
        'entries' => [
            "uid:$existing" => ['type' => $blockType->handle, 'title' => 'First'],
            "uid:$added" => ['type' => $blockType->handle, 'title' => 'Second'],
        ],
        'sortOrder' => ["uid:$existing", "uid:$added"],
    ]);

    expect(matrixShapeBlockUids($entry))->toBe([$existing, $added]);
});

it('reorders blocks when only a prefixed sortOrder is posted', function (): void {
    [$entry, $blockType] = matrixShapeFixture();
    [$first, $second] = [Str::uuid()->toString(), Str::uuid()->toString()];

    saveMatrixShape($entry, [
        'entries' => [
            "uid:$first" => ['type' => $blockType->handle, 'title' => 'First'],
            "uid:$second" => ['type' => $blockType->handle, 'title' => 'Second'],
        ],
        'sortOrder' => ["uid:$first", "uid:$second"],
    ]);

    // A drag-sort posts the order without re-sending each block's data. Treating these
    // identities as element IDs would drop every block.
    saveMatrixShape($entry, ['sortOrder' => ["uid:$second", "uid:$first"]]);

    expect(matrixShapeBlockUids($entry))->toBe([$second, $first]);
});

it('retains nested cards when only a sibling field in an outer block is edited', function (): void {
    actingAs(User::findOne());

    $text = Field::factory()->create(['handle' => 'siblingText', 'type' => PlainText::class]);
    $cardType = EntryType::factory()->create(['handle' => 'nestedCardType', 'hasTitleField' => true]);
    $cards = Field::factory()->create([
        'handle' => 'nestedCards',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$cardType->id], 'viewMode' => Matrix::VIEW_MODE_CARDS],
    ]);
    $blockLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $text->uid]),
        new CustomField(config: ['fieldUid' => $cards->uid]),
    ]);
    $blockType = EntryType::factory()->withFieldLayout($blockLayout)
        ->create(['handle' => 'outerBlockType', 'hasTitleField' => true]);
    $outer = Field::factory()->create([
        'handle' => 'outerBlocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id], 'viewMode' => Matrix::VIEW_MODE_BLOCKS],
    ]);
    $owner = entryQuery()->id(Entry::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($outer))
        ->create()->id)->one();

    $blockUid = Str::uuid()->toString();
    $cardUid = Str::uuid()->toString();
    $owner->setFieldValueFromRequest('outerBlocks', [
        'entries' => ["uid:$blockUid" => [
            'type' => $blockType->handle,
            'title' => 'Outer block',
            'fields' => [
                'siblingText' => 'Before',
                'nestedCards' => [
                    'entries' => ["uid:$cardUid" => ['type' => $cardType->handle, 'title' => 'Keep me']],
                    'sortOrder' => [$cardUid],
                ],
            ],
        ]],
        'sortOrder' => [$blockUid],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();

    $owner = entryQuery()->id($owner->id)->one();
    $owner->setFieldValueFromRequest('outerBlocks', [
        'entries' => ["uid:$blockUid" => [
            'type' => $blockType->handle,
            'fields' => ['siblingText' => 'After'],
        ]],
        'sortOrder' => [$blockUid],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();

    $block = entryQuery()->fieldId($outer->id)->ownerId($owner->id)->status(null)->one();
    expect($block->getFieldValue('siblingText'))->toBe('After')
        ->and($block->getFieldValue('nestedCards')->status(null)->all())->toHaveCount(1);

    app(FieldLayoutCompiler::class)->compile($owner->getFieldLayout(), $owner, new UiContext(mode: ControlMode::ReadOnly));
    expect(SessionAuth::checkAuthorization("manageNestedElements::{$block->id}::field:nestedCards"))->toBeFalse();
});

it('only marks the nested fields whose posted values changed as dirty', function (): void {
    [$entry, $blockType] = matrixShapeFixture();
    [$first, $second] = [Str::uuid()->toString(), Str::uuid()->toString()];
    $value = fn (string $firstText) => [
        'entries' => [
            "uid:$first" => ['type' => $blockType->handle, 'title' => 'First', 'fields' => ['shapeInnerText' => $firstText]],
            "uid:$second" => ['type' => $blockType->handle, 'title' => 'Second', 'fields' => ['shapeInnerText' => 'Untouched']],
        ],
        'sortOrder' => ["uid:$first", "uid:$second"],
    ];

    saveMatrixShape($entry, $value('Original'));

    // Editing one block's field posts every block's fields.
    /** @var EntryElement $owner */
    $owner = entryQuery()->id($entry->id)->one();
    $owner->setFieldValueFromRequest('shapeMatrix', $value('Edited'));
    [$firstBlock, $secondBlock] = array_values($owner->getFieldValue('shapeMatrix')->all());

    expect($firstBlock->getDirtyFields())->toBe(['shapeInnerText'])
        ->and($secondBlock->getDirtyFields())->toBe([]);
});

it('keeps a block edited in a draft when the canonical block’s identity is posted', function (bool $postUids): void {
    [$entry, $blockType] = matrixShapeFixture();
    [$first, $second] = [Str::uuid()->toString(), Str::uuid()->toString()];

    saveMatrixShape($entry, [
        'entries' => [
            "uid:$first" => ['type' => $blockType->handle, 'title' => 'First', 'fields' => ['shapeInnerText' => 'One']],
            "uid:$second" => ['type' => $blockType->handle, 'title' => 'Second', 'fields' => ['shapeInnerText' => 'Two']],
        ],
        'sortOrder' => ["uid:$first", "uid:$second"],
    ]);
    [$firstBlock, $secondBlock] = array_values(entryQuery()->id($entry->id)->one()->getFieldValue('shapeMatrix')->all());

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($entry, User::findOne()->id);
    saveMatrixShape($draft, [
        'entries' => ["uid:$first" => ['fields' => ['shapeInnerText' => 'Edited']]],
        'sortOrder' => ["uid:$first", "uid:$second"],
    ]);

    // Post the original order, which still names the canonical blocks rather than the draft’s copy
    $draft = entryQuery()->id($draft->id)->drafts()->status(null)->one();
    saveMatrixShape($draft, [
        'sortOrder' => $postUids
            ? ["uid:$firstBlock->uid", "uid:$secondBlock->uid"]
            : [$firstBlock->id, $secondBlock->id],
    ]);

    $draft = entryQuery()->id($draft->id)->drafts()->status(null)->one();
    $blocks = array_values($draft->getFieldValue('shapeMatrix')->status(null)->all());

    expect(array_map(fn (EntryElement $block): array => [$block->title, $block->getFieldValue('shapeInnerText')], $blocks))
        ->toBe([['First', 'Edited'], ['Second', 'Two']])
        ->and($blocks[0]->getCanonicalId())->toBe($firstBlock->id);
})->with([
    'element IDs' => [false],
    'UUIDs' => [true],
]);

it('reads a draft’s copy of a block from where its canonical identity was posted', function (bool $postUids): void {
    [$entry, $blockType] = matrixShapeFixture();
    $uid = Str::uuid()->toString();

    saveMatrixShape($entry, [
        'entries' => ["uid:$uid" => ['type' => $blockType->handle, 'title' => 'First', 'fields' => ['shapeInnerText' => 'One']]],
        'sortOrder' => ["uid:$uid"],
    ]);
    $block = entryQuery()->id($entry->id)->one()->getFieldValue('shapeMatrix')->one();

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($entry, User::findOne()->id);
    saveMatrixShape($draft, [
        'entries' => ["uid:$uid" => ['fields' => ['shapeInnerText' => 'Edited']]],
        'sortOrder' => ["uid:$uid"],
    ]);

    // Uploads are looked up under the entry’s field param namespace, so it has to match the posted key
    $draft = entryQuery()->id($draft->id)->drafts()->status(null)->one();
    $draft->setFieldParamNamespace('fields');
    $postedKey = $postUids ? "uid:$block->uid" : (string) $block->id;
    $draft->setFieldValueFromRequest('shapeMatrix', [
        'entries' => [$postedKey => ['fields' => ['shapeInnerText' => 'Edited again']]],
        'sortOrder' => [$postedKey],
    ]);
    $draftBlock = $draft->getFieldValue('shapeMatrix')->getResultOverride()[0];

    expect($draftBlock->getCanonicalId())->toBe($block->id)
        ->and($draftBlock->getFieldParamNamespace())->toBe("fields.shapeMatrix.entries.$postedKey.fields");
})->with([
    'element IDs' => [false],
    'UUIDs' => [true],
]);

it('saves only the blocks a delta posts, and keeps the rest', function (): void {
    [$entry, $blockType] = matrixShapeFixture();
    [$first, $second] = [Str::uuid()->toString(), Str::uuid()->toString()];

    saveMatrixShape($entry, [
        'entries' => [
            "uid:$first" => ['type' => $blockType->handle, 'title' => 'First', 'fields' => ['shapeInnerText' => 'One']],
            "uid:$second" => ['type' => $blockType->handle, 'title' => 'Second', 'fields' => ['shapeInnerText' => 'Two']],
        ],
        'sortOrder' => ["uid:$first", "uid:$second"],
    ]);

    $saved = [];
    Event::listen(ElementSaved::class, function (ElementSaved $event) use (&$saved): void {
        $saved[] = $event->element->uid;
    });

    /** @var EntryElement $owner */
    $owner = entryQuery()->id($entry->id)->one();
    saveMatrixShape($owner, [
        'entries' => ["uid:$second" => ['fields' => ['shapeInnerText' => 'Edited']]],
        'sortOrder' => ["uid:$first", "uid:$second"],
    ]);

    /** @var EntryElement $reloaded */
    $reloaded = entryQuery()->id($entry->id)->status(null)->one();
    $blocks = array_values($reloaded->getFieldValue('shapeMatrix')->status(null)->all());

    expect($saved)->toContain($second)->not->toContain($first)
        ->and(array_map(fn (EntryElement $block): array => [$block->title, $block->getFieldValue('shapeInnerText')], $blocks))
        ->toBe([['First', 'One'], ['Second', 'Edited']]);
});

it('validates and renders nested blocks without a query for each outer block', function (): void {
    $text = Field::factory()->create(['handle' => 'perBlockText', 'type' => PlainText::class]);
    $innerType = EntryType::factory()->withField($text)
        ->create(['handle' => 'perBlockInnerType', 'hasTitleField' => true]);
    $inner = Field::factory()->create([
        'handle' => 'perBlockInner',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$innerType->id], 'viewMode' => Matrix::VIEW_MODE_BLOCKS],
    ]);
    $outerType = EntryType::factory()->withField($inner)
        ->create(['handle' => 'perBlockOuterType', 'hasTitleField' => true]);
    $outer = Field::factory()->create([
        'handle' => 'perBlockOuter',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$outerType->id], 'viewMode' => Matrix::VIEW_MODE_BLOCKS],
    ]);
    $layout = FieldLayout::factory()->forField($outer)->create();

    $queriesFor = function (int $outerCount) use ($layout, $outerType, $innerType): int {
        $owner = entryQuery()->id(Entry::factory()->withFieldLayout($layout)->create()->id)->one();
        $outerBlocks = [];

        for ($o = 0; $o < $outerCount; $o++) {
            $innerBlocks = [];

            for ($i = 0; $i < 2; $i++) {
                $innerBlocks['uid:'.Str::uuid()->toString()] = [
                    'type' => $innerType->handle,
                    'title' => "Inner $o.$i",
                    'fields' => ['perBlockText' => "Text $o.$i"],
                ];
            }

            $outerBlocks['uid:'.Str::uuid()->toString()] = [
                'type' => $outerType->handle,
                'title' => "Outer $o",
                'fields' => ['perBlockInner' => ['entries' => $innerBlocks, 'sortOrder' => array_keys($innerBlocks)]],
            ];
        }

        $owner->setFieldValueFromRequest('perBlockOuter', ['entries' => $outerBlocks, 'sortOrder' => array_keys($outerBlocks)]);
        expect(Elements::saveElement($owner))->toBeTrue();

        $owner = entryQuery()->id($owner->id)->one();
        DB::flushQueryLog();
        DB::enableQueryLog();

        expect($owner->validate())->toBeTrue();
        $ui = app(FieldLayoutCompiler::class)->compile($owner->getFieldLayout(), $owner, new UiContext(mode: ControlMode::Editable));

        DB::disableQueryLog();

        expect(Json::encode($ui))->toContain('Text '.($outerCount - 1).'.1');

        return count(DB::getQueryLog());
    };

    // Warms up what every request loads once, so only per-block queries can differ.
    $queriesFor(1);

    expect($queriesFor(4))->toBe($queriesFor(2));
});

it('checks only the blocks a draft save writes', function (): void {
    [$entry, $blockType] = matrixShapeFixture();
    [$first, $second] = [Str::uuid()->toString(), Str::uuid()->toString()];

    saveMatrixShape($entry, [
        'entries' => [
            "uid:$first" => ['type' => $blockType->handle, 'title' => 'Stale'],
            "uid:$second" => ['type' => $blockType->handle, 'title' => 'Second'],
        ],
        'sortOrder' => ["uid:$first", "uid:$second"],
    ]);

    $draftId = app(Drafts::class)->createDraft(entryQuery()->id($entry->id)->one(), auth()->id(), provisional: true)->draftId;

    // A rule added once the blocks are saved, which the first one now breaks.
    Event::listen(function (ValidationRulesResolving $event): void {
        if ($event->subject instanceof EntryElement && $event->subject->ownerId !== null) {
            $event->addRule('title', 'not_in:Stale,Rejected');
        }
    });
    expect(entryQuery()->uid($first)->status(null)->one()->validate())->toBeFalse();

    $saveDraft = function (?string $secondTitle) use ($draftId, $first, $second): bool {
        /** @var EntryElement $draft */
        $draft = entryQuery()->draftId($draftId)->provisionalDrafts()->status(null)->one();

        if ($secondTitle === null) {
            $draft->setDirtyFields(['shapeMatrix']);
        } else {
            $draft->setFieldValueFromRequest('shapeMatrix', [
                'entries' => ["uid:$second" => ['title' => $secondTitle]],
                'sortOrder' => ["uid:$first", "uid:$second"],
            ]);
        }

        $draft->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);

        return Elements::saveElement($draft);
    };

    expect($saveDraft('Second, edited'))->toBeTrue()
        ->and($saveDraft('Rejected'))->toBeFalse()
        // Without posted blocks, the save writes every block.
        ->and($saveDraft(null))->toBeFalse();
});

it('renders the blocks a Matrix field shows once its entries are validated', function (): void {
    [$entry, $blockType] = matrixShapeFixture(['viewMode' => Matrix::VIEW_MODE_BLOCKS]);
    $uid = Str::uuid()->toString();

    saveMatrixShape($entry, [
        'entries' => ["uid:$uid" => ['type' => $blockType->handle, 'title' => 'Block']],
        'sortOrder' => ["uid:$uid"],
    ]);

    // A saved draft of the block, which validation checks but the block UI doesn't show.
    app(Drafts::class)->createDraft(entryQuery()->uid($uid)->status(null)->one(), auth()->id(), 'Block draft');

    // Fetched with another entry, since nested entries are only eager-loaded for more than one owner.
    $owner = collect(entryQuery()->id([$entry->id, Entry::factory()->create()->id])->all())->firstWhere('id', $entry->id);
    $owner->validate();
    $ui = app(FieldLayoutCompiler::class)->compile($owner->getFieldLayout(), $owner, new UiContext(mode: ControlMode::Editable));

    expect($ui->values['fields']['shapeMatrix']['sortOrder'])->toBe([$uid]);
});

it('renders the blocks of each Matrix field that shares a handle with another', function (): void {
    [$first, $blockType] = matrixShapeFixture(['viewMode' => Matrix::VIEW_MODE_BLOCKS]);
    $other = Field::factory()->create([
        'handle' => 'otherShapeMatrix',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id], 'viewMode' => Matrix::VIEW_MODE_BLOCKS],
    ]);
    $layout = FieldLayout::factory()
        ->withContentTab([new CustomField(config: ['fieldUid' => $other->uid, 'handle' => 'shapeMatrix'])])
        ->create();
    $second = entryQuery()->id(Entry::factory()->withFieldLayout($layout)->create()->id)->one();
    $uids = [];

    foreach ([$first, $second] as $owner) {
        $uids[$owner->id] = Str::uuid()->toString();
        saveMatrixShape($owner, [
            'entries' => ["uid:{$uids[$owner->id]}" => ['type' => $blockType->handle, 'title' => 'Block']],
            'sortOrder' => ["uid:{$uids[$owner->id]}"],
        ]);
    }

    foreach (entryQuery()->id(array_keys($uids))->all() as $owner) {
        $ui = app(FieldLayoutCompiler::class)->compile($owner->getFieldLayout(), $owner, new UiContext(mode: ControlMode::Editable));

        expect($ui->values['fields']['shapeMatrix']['sortOrder'])->toBe([$uids[$owner->id]]);
    }
});

it('renders each site’s own blocks for owners fetched across sites', function (): void {
    [$entry, $blockType] = matrixShapeFixture(['viewMode' => Matrix::VIEW_MODE_BLOCKS, 'propagationMethod' => 'none']);
    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create(['sectionId' => $entry->sectionId, 'siteId' => $secondSite->id, 'hasUrls' => true]);
    Sections::refreshSections();
    app(ElementsService::class)->propagateElement($entry, $secondSite->id);

    foreach ([$entry->siteId, $secondSite->id] as $siteId) {
        $uid = 'uid:'.Str::uuid()->toString();
        saveMatrixShape(entryQuery()->id($entry->id)->siteId($siteId)->status(null)->one(), [
            'entries' => [$uid => ['type' => $blockType->handle, 'title' => "Block for site $siteId"]],
            'sortOrder' => [$uid],
        ]);
    }

    $owners = entryQuery()->id($entry->id)->site('*')->status(null)->all();
    expect($owners)->toHaveCount(2);

    foreach ($owners as $owner) {
        $ui = app(FieldLayoutCompiler::class)->compile($owner->getFieldLayout(), $owner, new UiContext(mode: ControlMode::Editable));

        expect(Json::encode($ui))->toContain("Block for site $owner->siteId");
    }
});

it('gives a new owner’s posted blocks each site’s own owner URI', function (): void {
    $primarySite = Sites::getPrimarySite();
    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    $blockType = EntryType::factory()->create(['handle' => 'uriBlock', 'hasTitleField' => true]);
    $matrixField = Field::factory()->create([
        'handle' => 'uriMatrix',
        'type' => Matrix::class,
        'settings' => [
            'entryTypes' => [$blockType->id],
            'siteSettings' => [
                $primarySite->uid => ['uriFormat' => '{owner.uri}/{slug}'],
                $secondSite->uid => ['uriFormat' => '{owner.uri}/{slug}'],
            ],
        ],
    ]);
    Fields::refreshFields();
    $ownerType = EntryType::factory()->withField($matrixField)->create();
    EntryTypes::refreshEntryTypes();
    $section = createSectionWithUriFormats(SectionType::Channel, $ownerType, [
        $primarySite->id => 'first/{slug}',
        $secondSite->id => 'second/{slug}',
    ]);

    $owner = new EntryElement([
        'siteId' => $primarySite->id,
        'sectionId' => $section->id,
        'typeId' => $ownerType->id,
        'title' => 'Group',
        'slug' => 'group',
    ]);
    $owner->setFieldValueFromRequest('uriMatrix', [
        'entries' => ['new1' => ['type' => $blockType->handle, 'title' => 'Block', 'slug' => 'block']],
        'sortOrder' => ['new1'],
    ]);
    // The control panel validates a new owner in every site it's saved to
    expect(Elements::saveElement($owner, crossSiteValidate: true))->toBeTrue();

    $blockId = entryQuery()->ownerId($owner->id)->fieldId($matrixField->id)->status(null)->one()->id;

    expect(elementUri($blockId, $primarySite->id))->toBe('first/group/block')
        ->and(elementUri($blockId, $secondSite->id))->toBe('second/group/block');
});
