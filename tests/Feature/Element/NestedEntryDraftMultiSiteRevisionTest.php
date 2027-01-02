<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;

/**
 * @return list<string>
 */
function nestedEntryTitles(EntryElement $owner, string $fieldHandle): array
{
    return EntryElement::find()
        ->ownerId($owner->id)
        ->fieldId(Fields::getFieldByHandle($fieldHandle)->id)
        ->siteId(Sites::getPrimarySite()->id)
        ->revisions($owner->getIsRevision() ? null : false)
        ->drafts($owner->getIsDraft() ? null : false)
        ->status(null)
        ->orderBy('sortOrder')
        ->pluck('title')
        ->all();
}

function nestedEntry(EntryElement $owner, string $fieldHandle, int $index): EntryElement
{
    return EntryElement::find()
        ->ownerId($owner->id)
        ->fieldId(Fields::getFieldByHandle($fieldHandle)->id)
        ->siteId(Sites::getPrimarySite()->id)
        ->revisions($owner->getIsRevision() ? null : false)
        ->drafts($owner->getIsDraft() ? null : false)
        ->status(null)
        ->orderBy('sortOrder')
        ->all()[$index];
}

it('gives a nested entry added through a draft a complete first revision on a multi-site install', function (): void {
    actingAs(User::factory()->admin()->create());

    $secondSite = Site::factory()->create();
    Sites::refreshSites();

    $childEntryType = EntryTypeModel::factory()->create(['handle' => 'child', 'hasTitleField' => true]);
    $innerMatrixField = Field::factory()->create([
        'handle' => 'innerBlocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$childEntryType->id]],
    ]);
    Fields::refreshFields();

    $blockEntryType = EntryTypeModel::factory()
        ->withField($innerMatrixField)
        ->create(['handle' => 'block', 'hasTitleField' => true]);
    $outerMatrixField = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockEntryType->id], 'enableVersioning' => true],
    ]);
    Fields::refreshFields();

    $pageEntryType = EntryTypeModel::factory()->withField($outerMatrixField)->create(['hasTitleField' => true]);
    EntryTypes::refreshEntryTypes();

    $section = Section::factory()
        ->withEntryTypes($pageEntryType)
        ->withSites($secondSite)
        ->create([
            'type' => SectionType::Channel,
            'enableVersioning' => true,
            'propagationMethod' => PropagationMethod::All,
        ]);

    $page = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($pageEntryType)
        ->createElement(['title' => 'Page']);
    expect(Elements::saveElement($page))->toBeTrue();

    travel(1)->minutes();

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($page, auth()->id());
    $draft->setFieldValue('blocks', [
        'new1' => [
            'type' => 'block',
            'title' => 'Block',
            'fields' => [
                'innerBlocks' => [
                    'new1' => ['type' => 'child', 'title' => 'Child'],
                ],
            ],
        ],
    ]);
    expect(Elements::saveElement($draft))->toBeTrue();

    $draftBlock = nestedEntry($draft, 'blocks', 0);
    expect(EntryElement::find()->revisionOf($draftBlock)->site('*')->status(null)->count())->toBe(0);

    $page = app(Drafts::class)->applyDraft($draft);
    $block = nestedEntry($page, 'blocks', 0);
    expect(nestedEntryTitles($block, 'innerBlocks'))->toBe(['Child']);

    $firstBlockRevision = EntryElement::find()
        ->revisionOf($block)
        ->siteId(Sites::getPrimarySite()->id)
        ->status(null)
        ->orderBy('elements.id')
        ->one();
    expect($firstBlockRevision)->not->toBeNull()
        ->and(nestedEntryTitles($firstBlockRevision, 'innerBlocks'))->toBe(['Child']);

    $pageRevision = EntryElement::find()
        ->revisionOf($page)
        ->siteId(Sites::getPrimarySite()->id)
        ->status(null)
        ->orderBy(['elements.id' => SORT_DESC])
        ->one();

    $page = app(Revisions::class)->revertToRevision($pageRevision, auth()->id());

    expect(nestedEntryTitles(nestedEntry($page, 'blocks', 0), 'innerBlocks'))->toBe(['Child']);
});

/**
 * @return array{0: EntryElement, 1: EntryElement, 2: Site, 3: list<EntryElement>}
 */
function outdatedDraftMultiSiteFixture(): array
{
    actingAs(User::factory()->admin()->create());

    $secondSite = Site::factory()->create();
    Sites::refreshSites();

    $blockEntryType = EntryTypeModel::factory()->create(['handle' => 'block', 'hasTitleField' => true]);
    $matrixField = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockEntryType->id], 'propagationMethod' => 'none'],
    ]);
    Fields::refreshFields();

    $pageEntryType = EntryTypeModel::factory()->withField($matrixField)->create(['hasTitleField' => true]);
    EntryTypes::refreshEntryTypes();

    $section = Section::factory()
        ->withEntryTypes($pageEntryType)
        ->withSites($secondSite)
        ->create([
            'type' => SectionType::Channel,
            'enableVersioning' => true,
            'propagationMethod' => PropagationMethod::All,
        ]);

    $page = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($pageEntryType)
        ->createElement(['title' => 'Page']);
    $page->setFieldValue('blocks', [
        'new1' => ['type' => 'block', 'title' => 'P1'],
        'new2' => ['type' => 'block', 'title' => 'P2'],
    ]);
    expect(Elements::saveElement($page))->toBeTrue();

    $otherSitePage = EntryElement::find()->id($page->id)->siteId($secondSite->id)->status(null)->one();
    $otherSitePage->setFieldValue('blocks', [
        'new1' => ['type' => 'block', 'title' => 'X'],
        'new2' => ['type' => 'block', 'title' => 'Y'],
        'new3' => ['type' => 'block', 'title' => 'Z'],
    ]);
    expect(Elements::saveElement($otherSitePage))->toBeTrue();

    travel(1)->minutes();

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($page, auth()->id());
    $draft->title = 'Page A';
    expect(Elements::saveElement($draft))->toBeTrue();

    return [$page, $draft, $secondSite, otherSiteBlocks($page, $secondSite)];
}

/**
 * @return list<EntryElement>
 */
function otherSiteBlocks(EntryElement $owner, Site $site): array
{
    return EntryElement::find()
        ->ownerId($owner->id)
        ->fieldId(Fields::getFieldByHandle('blocks')->id)
        ->siteId($site->id)
        ->drafts($owner->getIsDraft() ? null : false)
        ->status(null)
        ->all();
}

/**
 * @param  list<EntryElement>  $blocks
 * @return array<string, mixed>
 */
function reorderedBlocks(array $blocks): array
{
    return [
        'sortOrder' => array_map(fn (EntryElement $block) => $block->id, $blocks),
        'entries' => collect($blocks)->mapWithKeys(fn (EntryElement $block) => [$block->id => ['type' => 'block']])->all(),
    ];
}

function publishOtherSiteBlockOrder(EntryElement $page, Site $site, array $blocks): void
{
    travel(1)->minutes();

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft(
        EntryElement::find()->id($page->id)->siteId($site->id)->status(null)->one(),
        auth()->id(),
    );
    $draft->setFieldValue('blocks', reorderedBlocks($blocks));
    expect(Elements::saveElement($draft))->toBeTrue();
    app(Drafts::class)->applyDraft($draft);
}

function applyPrimarySiteDraft(EntryElement $draft): EntryElement
{
    travel(1)->minutes();

    return app(Drafts::class)->applyDraft(
        EntryElement::find()->id($draft->id)->siteId(Sites::getPrimarySite()->id)->drafts()->status(null)->one(),
    );
}

it('keeps the nested entry order published for another site when applying an outdated draft', function (): void {
    [$page, $draft, $secondSite, [$x, $y, $z]] = outdatedDraftMultiSiteFixture();

    publishOtherSiteBlockOrder($page, $secondSite, [$x, $z, $y]);
    expect(array_column(otherSiteBlocks($page, $secondSite), 'title'))->toBe(['X', 'Z', 'Y']);

    $page = applyPrimarySiteDraft($draft);

    expect($page->title)->toBe('Page A')
        ->and(nestedEntryTitles($page, 'blocks'))->toBe(['P1', 'P2'])
        ->and(array_column(otherSiteBlocks($page, $secondSite), 'title'))->toBe(['X', 'Z', 'Y']);
});

it('keeps an outdated draft’s own nested entry order for another site when applying it', function (): void {
    [$page, $draft, $secondSite, [$x, $y, $z]] = outdatedDraftMultiSiteFixture();

    $otherSiteDraft = EntryElement::find()->id($draft->id)->siteId($secondSite->id)->drafts()->status(null)->one();
    $otherSiteDraft->setFieldValue('blocks', reorderedBlocks([$z, $y, $x]));
    expect(Elements::saveElement($otherSiteDraft))->toBeTrue();

    publishOtherSiteBlockOrder($page, $secondSite, [$x, $z, $y]);

    $page = applyPrimarySiteDraft($draft);

    expect(array_column(otherSiteBlocks($page, $secondSite), 'title'))->toBe(['Z', 'Y', 'X']);
});

// The draft is reordered from each site in turn, so one case fails without the fix whichever site is merged first
it('keeps an outdated draft’s reorder of nested entries saved to all sites', function (bool $fromOtherSite): void {
    actingAs(User::factory()->admin()->create());

    $secondSite = Site::factory()->create();
    Sites::refreshSites();

    $blockEntryType = EntryTypeModel::factory()->create(['handle' => 'block', 'hasTitleField' => true]);
    $matrixField = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockEntryType->id], 'propagationMethod' => 'all'],
    ]);
    Fields::refreshFields();

    $pageEntryType = EntryTypeModel::factory()->withField($matrixField)->create(['hasTitleField' => true]);
    EntryTypes::refreshEntryTypes();

    $section = Section::factory()
        ->withEntryTypes($pageEntryType)
        ->withSites($secondSite)
        ->create([
            'type' => SectionType::Channel,
            'enableVersioning' => true,
            'propagationMethod' => PropagationMethod::All,
        ]);

    $page = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($pageEntryType)
        ->createElement(['title' => 'Page']);
    $page->setFieldValue('blocks', [
        'new1' => ['type' => 'block', 'title' => 'A'],
        'new2' => ['type' => 'block', 'title' => 'B'],
    ]);
    expect(Elements::saveElement($page))->toBeTrue();
    $reorderSite = $fromOtherSite ? $secondSite : Site::findOrFail(Sites::getPrimarySite()->id);
    [$a, $b] = otherSiteBlocks($page, $reorderSite);

    travel(1)->minutes();

    // Reorder the blocks from one site, so the field is only modified for that site
    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft(
        EntryElement::find()->id($page->id)->siteId($reorderSite->id)->status(null)->one(),
        auth()->id(),
    );
    $draft->setFieldValue('blocks', reorderedBlocks([$b, $a]));
    expect(Elements::saveElement($draft))->toBeTrue();

    // Something else updates the canonical page, so the draft is outdated
    travel(1)->minutes();
    $page->title = 'Page 2';
    expect(Elements::saveElement($page))->toBeTrue();

    $page = applyPrimarySiteDraft($draft);

    expect($page->title)->toBe('Page 2')
        ->and(nestedEntryTitles($page, 'blocks'))->toBe(['B', 'A'])
        ->and(array_column(otherSiteBlocks($page, $secondSite), 'title'))->toBe(['B', 'A']);
})->with([
    'primary site' => [false],
    'other site' => [true],
]);
