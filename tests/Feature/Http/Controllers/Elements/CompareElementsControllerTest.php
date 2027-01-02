<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Events\ThumbUrlResolving;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Conditions\TextFieldConditionRule;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\FieldLayout\Enums\TabType;
use CraftCms\Cms\FieldLayout\FieldLayout as FieldLayoutConfig;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Pest\Mixins\Expectation;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;
use function Pest\Laravel\travel;

beforeEach(function () {
    actingAs(User::findOne());

    $this->secondarySite = Site::factory()->create(['handle' => 'secondary', 'name' => 'Secondary', 'language' => 'fr-FR']);

    $makeField = fn (string $name, string $handle, string $translationMethod) => Field::factory()->create([
        'name' => $name,
        'handle' => $handle,
        'type' => PlainText::class,
        'translationMethod' => $translationMethod,
    ]);
    $summaryField = $this->summaryField = $makeField('Summary', 'summary', 'site');
    $taglineField = $this->taglineField = $makeField('Tagline', 'tagline', 'site');
    $venueField = $this->venueField = $makeField('Venue', 'venue', 'none');
    $programmeField = Field::factory()->create([
        'name' => 'Programme',
        'handle' => 'programme',
        'type' => Table::class,
        'settings' => ['columns' => [
            'col1' => ['heading' => 'Date', 'handle' => 'date', 'type' => 'date'],
            'col2' => ['heading' => 'Link', 'handle' => 'link', 'type' => 'link', 'types' => ['url'], 'showLabelField' => true],
        ]],
    ]);
    Fields::refreshFields();

    $this->entryType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->state(function (array $attributes) use ($summaryField, $taglineField, $venueField, $programmeField) {
            $layout = FieldLayoutConfig::make($attributes['type']);
            $layout->tab('Content', fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(
                new CustomField(config: ['fieldUid' => $summaryField->uid]),
                new CustomField(config: ['fieldUid' => $taglineField->uid]),
                new CustomField(config: ['fieldUid' => $programmeField->uid]),
            ));
            $layout->tab('Visit', function (FieldLayoutTab $tab) use ($venueField) {
                $tab->type = TabType::Sidebar;
                $tab->add(new CustomField(config: ['fieldUid' => $venueField->uid]));
            });

            return ['config' => $layout->getConfig()];
        }))
        ->create(['hasTitleField' => true]);
    EntryTypes::refreshEntryTypes();

    $this->section = Section::factory()
        ->withSites($this->secondarySite)
        ->withEntryTypes($this->entryType)
        ->create(['handle' => 'exhibitions', 'enableVersioning' => true]);
});

/** @param array<string, string> $values */
function comparedEntry(array $values): Entry
{
    $entry = EntryModel::factory()
        ->forSection(test()->section)
        ->forEntryType(test()->entryType)
        ->createElement(['title' => 'Light and Line']);
    $entry->setFieldValues($values);
    expect(Elements::saveElement($entry))->toBeTrue();

    return $entry;
}

/** @param array<string, int|string> $params */
function compareScreenUrl(Entry $entry, array $params): string
{
    $canonical = $entry->getCanonical(true);

    // As the screen’s requests build it.
    url()->forceScheme('https');

    return Url::urlWithParams(
        route('craft.cp.elements.compare', ['id' => $canonical->id]),
        array_replace([...$params, 'siteId' => $canonical->siteId], $params),
    );
}

/**
 * The field nodes in one side’s pane, in order, out of their tabs.
 *
 * @return list<array<string, mixed>>
 */
function paneFields(AssertableInertia $page, string $side): array
{
    return collect($page->toArray()['props'][$side]['ui']['nodes'])
        ->flatMap(fn (array $node) => $node['component'] === 'craft:tab' ? $node['children'] : [$node])
        ->all();
}

/**
 * Whether each field on one side changed, by the field’s label.
 *
 * @return array<string, bool|null>
 */
function changedFields(AssertableInertia $page, string $side): array
{
    $changed = collect($page->toArray()['props']['rows'])->pluck('changed', "{$side}Uid");

    return collect(paneFields($page, $side))
        ->mapWithKeys(fn (array $node): array => [$node['props']['label'] => $changed[$node['props']['layoutUid'] ?? $node['uid']] ?? null])
        ->all();
}

/**
 * @param  array<int, array<string, mixed>>  $menu
 * @return array<string, mixed>
 */
function compareMenuLink(array $menu, string $label): array
{
    $link = collect($menu)->flatMap(fn (array $group) => $group['items'])->firstWhere('label', $label);
    expect($link)->not->toBeNull();

    return $link;
}

it('compares a draft with the current entry by default', function () {
    $entry = comparedEntry(['summary' => 'Shown in the East Gallery', 'venue' => 'Main campus']);
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');
    $draft->setFieldValue('summary', 'Shown in the North Wing');
    expect(Elements::saveElement($draft))->toBeTrue();

    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Compare')
            ->where('from.label', 'Current')
            ->where('to.label', 'Extended run')
            ->where('from.ui.values', fn ($values) => collect($values)->flatten()->contains('Shown in the East Gallery'))
            ->where('to.ui.values', fn ($values) => collect($values)->flatten()->contains('Shown in the North Wing'))
            ->where('rows', fn ($rows) => collect($rows)->pluck('changed')->contains(true))
            ->where('to.editor.draftId', $draft->draftId)
            ->where('redirectUrl', fn (string $url): bool => str_contains(Crypt::decrypt($url), "/compare/$entry->id?draftId=$draft->draftId")))
        ->assertInertia(function (AssertableInertia $page) {
            foreach (['from', 'to'] as $side) {
                expect(changedFields($page, $side))->toMatchArray([
                    'Summary' => true,
                    'Tagline' => false,
                    'Venue' => false,
                ])
                    ->and(collect(paneFields($page, $side))->pluck('props.status')->filter()->all())->toBe([])
                    ->and(collect(paneFields($page, $side))->pluck('props.labelBadge', 'props.label')->filter()->all())
                    ->toBe($side === 'to' ? ['Summary' => 'Changed'] : []);
            }
        });
});

it('links each version in the editor’s Versions panel to its default comparison, whichever is open', function (string $open) {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    app(Revisions::class)->createRevision($entry, auth()->id());
    travel(1)->minutes();
    $entry->setFieldValue('summary', 'Opens in April');
    expect(Elements::saveElement($entry))->toBeTrue();
    // The newest revision is the current entry's, so the panel lists the two before it.
    [$first, $second] = collect(Entry::find()->revisionOf($entry)->status(null)->all())->sortBy('revisionNum')->values()->all();
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');

    $links = [];
    $opened = match ($open) {
        'current' => $entry,
        'draft' => $draft,
        'revision' => $second,
    };
    get($opened->getCpEditUrl())
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$links) {
            $links = collect($page->toArray()['props']['contextMenu']['items'])
                ->where('type', 'link')
                ->filter(fn (array $item): bool => $item['label'] !== 'View all revisions')
                ->mapWithKeys(fn (array $item): array => [$item['label'] => $item['compareHref'] ?? null])
                ->all();
        });

    expect($links)->toBe([
        // Compared with the revision before its own.
        'Current' => compareScreenUrl($entry, []),
        // Compared with the current entry.
        'Extended run' => compareScreenUrl($entry, ['draftId' => $draft->draftId]),
        // Compared with the revision before it.
        "Revision $second->revisionNum" => compareScreenUrl($entry, ['revisionId' => $second->revisionId]),
        // The first one recorded has nothing before it.
        "Revision $first->revisionNum" => null,
    ]);
})->with(['current', 'draft', 'revision']);

it('leads the editor’s action menu with a link comparing the version being viewed with its base', function (string $open, bool $linked) {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    travel(1)->minutes();
    $entry->setFieldValue('summary', 'Opens in April');
    expect(Elements::saveElement($entry))->toBeTrue();
    [$first, $second] = collect(Entry::find()->revisionOf($entry)->status(null)->all())->sortBy('revisionNum')->values()->all();

    [$opened, $compareUrl] = match ($open) {
        'current' => [$entry, compareScreenUrl($entry, [])],
        // Saved once, so its own revision is its only one.
        'new entry' => [EntryModel::factory()->forSection(test()->section)->forEntryType(test()->entryType)->createElement(['title' => 'Just made']), null],
        'unsaved edits' => [app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true), compareScreenUrl($entry, [])],
        'draft' => [$draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run'), compareScreenUrl($entry, ['draftId' => $draft->draftId])],
        'revision' => [$second, compareScreenUrl($entry, ['revisionId' => $second->revisionId])],
        'first revision' => [$first, null],
    };

    $lead = null;
    get($open === 'unsaved edits' ? $entry->getCpEditUrl() : $opened->getCpEditUrl())
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$lead) {
            $lead = $page->toArray()['props']['actionMenu'][0] ?? null;
        });

    if ($linked) {
        expect($lead)->toMatchArray([
            'label' => 'Compare changes',
            'behavior' => ['type' => 'link', 'href' => $compareUrl],
        ]);
    } else {
        expect($lead['label'] ?? null)->not->toBe('Compare changes');
    }
})->with([
    'for the current entry' => ['current', true],
    'not for an entry with no revision before its own' => ['new entry', false],
    'for the user’s unsaved edits' => ['unsaved edits', true],
    'for a draft' => ['draft', true],
    'for a revision' => ['revision', true],
    'not for the first revision, with nothing before it' => ['first revision', false],
]);

it('shows the user’s unsaved edits as the current entry, compared with it as it’s saved', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    $edits = app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true);
    $edits->setFieldValue('summary', 'Opens in May');
    expect(Elements::saveElement($edits))->toBeTrue();

    get(compareScreenUrl($entry, []))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('from.label', 'Current')
            ->where('from.ui.values', fn ($values) => collect($values)->flatten()->contains('Opens in March'))
            ->where('to.ui.values', fn ($values) => collect($values)->flatten()->contains('Opens in May'))
            ->where('to.editor.isProvisionalDraft', true)
            ->where('badged', ['from' => false, 'to' => true]));
});

it('lists the user’s unsaved edits beside the current entry as saved, and selects whichever each side shows', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    travel(1)->minutes();
    $entry->setFieldValue('summary', 'Opens in April');
    expect(Elements::saveElement($entry))->toBeTrue();
    $edits = app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true);
    $edits->setFieldValue('summary', 'Opens in May');
    expect(Elements::saveElement($edits))->toBeTrue();

    /** @return list<array{string, string|null, bool, bool}> Each of the current group's items: its label, badge, and whether it's selected or disabled. */
    $current = fn (array $menu): array => collect($menu[0]['items'])
        ->map(fn (array $item): array => [$item['label'], $item['badge']['label'] ?? null, $item['selected'] ?? false, $item['disabled'] ?? false])
        ->all();

    // By default, the edits, compared with the entry as it's saved.
    get(compareScreenUrl($entry, []))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($current) {
            $props = $page->toArray()['props'];

            // Each side can't choose what the other shows.
            expect($current($props['to']['versionMenu']))->toBe([['Current', null, false, true], ['Current', 'Edited', true, false]])
                ->and($current($props['from']['versionMenu']))->toBe([['Current', null, true, false], ['Current', 'Edited', false, true]])
                ->and([$props['from']['edited'], $props['to']['edited']])->toBe([false, true])
                ->and($props['to']['editor']['isProvisionalDraft'])->toBeTrue();
        });
    app()->forgetScopedInstances();

    // Asked for as it's saved, the entry isn't editable here, as saving would go into the edits.
    get(compareScreenUrl($entry, ['edits' => 0, 'from' => 'edits']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('to.edited', false)
            ->where('to.editor', null)
            ->where('from.edited', true)
            ->where('to.ui.values', fn ($values) => collect($values)->flatten()->contains('Opens in April'))
            ->where('from.ui.values', fn ($values) => collect($values)->flatten()->contains('Opens in May')));
});

it('lists only the current entry when the user has no unsaved edits to it', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');

    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('from.versionMenu.0.items', fn ($items): bool => collect($items)->pluck('label')->all() === ['Current'])
            ->where('from.edited', false));
});

it('badges changes on the side that made them, or on both when neither did', function (string $from, string $to, array $badged) {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    $first = Entry::find()->revisionOf($entry)->status(null)->one();
    travel(1)->minutes();
    $entry->setFieldValue('summary', 'Opens in April');
    expect(Elements::saveElement($entry))->toBeTrue();
    $second = collect(Entry::find()->revisionOf($entry)->status(null)->all())->sortByDesc('revisionNum')->first();
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');
    $draft->setFieldValue('summary', 'Opens in May');
    expect(Elements::saveElement($draft))->toBeTrue();
    $otherDraft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Short run');

    $versions = [
        'current' => [[], 'current'],
        'draft' => [['draftId' => $draft->draftId], "draft-$draft->draftId"],
        'other draft' => [['draftId' => $otherDraft->draftId], "draft-$otherDraft->draftId"],
        'older revision' => [['revisionId' => $first->revisionId], "revision-$first->revisionId"],
        'newer revision' => [['revisionId' => $second->revisionId], "revision-$second->revisionId"],
    ];

    get(compareScreenUrl($entry, [...$versions[$to][0], 'from' => $versions[$from][1]]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('badged', $badged)
            ->where('rows', fn ($rows) => collect($rows)->pluck('changed')->contains(true)))
        ->assertInertia(function (AssertableInertia $page) use ($badged) {
            foreach (['from', 'to'] as $side) {
                expect(collect(paneFields($page, $side))->pluck('props.labelBadge')->filter()->isNotEmpty())->toBe($badged[$side]);
            }
        });
})->with([
    'the newer of two revisions' => ['older revision', 'newer revision', ['from' => false, 'to' => true]],
    'the newer of two revisions, on the left' => ['newer revision', 'older revision', ['from' => true, 'to' => false]],
    'the current entry over a revision' => ['current', 'older revision', ['from' => true, 'to' => false]],
    'a draft over the current entry' => ['current', 'draft', ['from' => false, 'to' => true]],
    'a draft over a revision, on the left' => ['draft', 'older revision', ['from' => true, 'to' => false]],
    'both of two drafts' => ['other draft', 'draft', ['from' => true, 'to' => true]],
]);

it('doesn’t flag a table with date and link columns that both versions hold the same rows in', function () {
    $entry = comparedEntry(['summary' => 'Shown in the East Gallery']);
    $entry->setFieldValue('programme', [
        ['col1' => '2026-10-24', 'col2' => ['type' => 'url', 'value' => 'https://example.com/tickets', 'label' => 'Book tickets']],
    ]);
    expect(Elements::saveElement($entry))->toBeTrue();
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');
    $draft->setFieldValue('summary', 'Shown in the North Wing');
    expect(Elements::saveElement($draft))->toBeTrue();

    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) {
            foreach (['from', 'to'] as $side) {
                expect(changedFields($page, $side))->toMatchArray([
                    'Summary' => true,
                    'Programme' => false,
                ]);
            }
        });
});

it('keeps a field only the older version shows in its place among the rows', function () {
    $layout = FieldLayout::query()->findOrFail($this->entryType->fieldLayoutId);
    $config = $layout->config;
    $config['tabs'][0]['elements'][1]['elementCondition'] = [
        'class' => EntryCondition::class,
        'elementType' => Entry::class,
        'conditionRules' => [[
            'class' => TextFieldConditionRule::class,
            'uid' => Str::uuid()->toString(),
            'fieldUid' => $this->summaryField->uid,
            'layoutElementUid' => $config['tabs'][0]['elements'][0]['uid'],
            'operator' => 'notempty',
        ]],
    ];
    $layout->update(['config' => $config]);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $entry = comparedEntry(['summary' => 'Shown in the East Gallery', 'tagline' => 'Drawing as light']);
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'No summary');
    $draft->setFieldValue('summary', '');
    expect(Elements::saveElement($draft))->toBeTrue();

    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) {
            $labels = collect([...paneFields($page, 'from'), ...paneFields($page, 'to')])
                ->mapWithKeys(fn (array $node): array => [$node['props']['layoutUid'] ?? $node['uid'] => $node['props']['label']]);
            $rows = collect($page->toArray()['props']['rows'])
                ->map(fn (array $row): array => [$labels[$row['fromUid'] ?? $row['toUid']], $row['toUid'] !== null]);

            expect($rows->all())->toBe([
                ['Summary', true],
                ['Tagline', false],
                ['Programme', true],
                ['Venue', true],
            ]);
        });
});

it('keeps each field in its tab, along with sidebar tabs, which have no sidebar to go in', function () {
    $entry = comparedEntry(['summary' => 'Shown in the East Gallery', 'venue' => 'East Gallery']);
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');

    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) {
            foreach (['from', 'to'] as $side) {
                $tabs = collect($page->toArray()['props'][$side]['ui']['nodes'])->map(fn (array $node): array => [
                    $node['props']['label'],
                    $node['props']['sidebar'] ?? false,
                    collect($node['children'])->pluck('props.label')->all(),
                ]);

                expect($tabs->all())->toBe([
                    ['Content', false, ['Summary', 'Tagline', 'Programme']],
                    ['Visit', true, ['Venue']],
                ]);
            }
        });
});

it('names the element in its heading with its chip, without a status', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);

    get(compareScreenUrl($entry, []))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('title', 'Compare “Light and Line”')
            ->where('elementChip', fn (string $html): bool => str_contains($html, '<craft-chip')
                && str_contains($html, 'Light and Line')
                && str_contains($html, 'inline-chips')
                && ! str_contains($html, 'show-status')));
});

it('compares a revision with the revision before it', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    $firstId = app(Revisions::class)->createRevision($entry, auth()->id());
    travel(1)->minutes();
    $entry->setFieldValue('summary', 'Opens in April');
    expect(Elements::saveElement($entry))->toBeTrue();
    $secondId = app(Revisions::class)->createRevision($entry, auth()->id());

    $first = Entry::find()->id($firstId)->revisions(null)->status(null)->one();
    $second = Entry::find()->id($secondId)->revisions(null)->status(null)->one();
    get(compareScreenUrl($entry, ['revisionId' => $second->revisionId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('from.label', "Revision $first->revisionNum")
            ->where('to.label', "Revision $second->revisionNum")
            ->where('to.editor', null))
        ->assertInertia(fn (AssertableInertia $page): Expectation => expect(changedFields($page, 'to'))->toMatchArray([
            'Summary' => true,
            'Venue' => false,
        ]));
});

it('lists the current entry’s own revision only when it’s being compared', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    $firstId = app(Revisions::class)->createRevision($entry, auth()->id());
    travel(1)->minutes();
    $entry->setFieldValue('summary', 'Opens in April');
    expect(Elements::saveElement($entry))->toBeTrue();
    $currentId = app(Revisions::class)->createRevision($entry, auth()->id());

    $first = Entry::find()->id($firstId)->revisions(null)->status(null)->one();
    $current = Entry::find()->id($currentId)->revisions(null)->status(null)->one();
    $revisionLabels = fn (array $menu): array => collect($menu)
        ->firstWhere('heading', 'Revisions')['items'] ?? [];

    get(compareScreenUrl($entry, []))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => expect(
            collect($revisionLabels($page->toArray()['props']['from']['versionMenu']))->pluck('label')->all()
        )->toContain("Revision $first->revisionNum")->not->toContain("Revision $current->revisionNum"));

    app()->forgetScopedInstances();
    get(compareScreenUrl($entry, ['from' => "revision-$current->revisionId"]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): Expectation => expect(
            collect($revisionLabels($page->toArray()['props']['from']['versionMenu']))->pluck('label')->all()
        )->toContain("Revision $current->revisionNum"));
});

it('compares two sites, flagging translations that differ but not fields the sites share', function () {
    $entry = comparedEntry(['summary' => 'Twelve works on paper', 'tagline' => 'Drawing as light', 'venue' => 'Main campus']);
    $translation = Entry::find()->id($entry->id)->siteId($this->secondarySite->id)->status(null)->one();
    $translation->setFieldValues(['summary' => 'Douze œuvres sur papier', 'tagline' => 'Drawing as light']);
    expect(Elements::saveElement($translation))->toBeTrue();

    get(compareScreenUrl($entry, ['siteId' => $translation->siteId, 'fromSiteId' => $entry->siteId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('from.siteName', $entry->getSite()->getName())
            ->where('to.siteName', 'Secondary')
            ->where('to.editor.siteId', $translation->siteId))
        ->assertInertia(fn (AssertableInertia $page): Expectation => expect(changedFields($page, 'to'))->toMatchArray([
            'Summary' => true,
            'Tagline' => false,
            'Venue' => false,
        ]));
});

it('links each version in one side’s menu to a comparison that keeps the other side', function () {
    $entry = comparedEntry(['summary' => 'Shown in the East Gallery']);
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');
    $revision = Entry::find()
        ->id(app(Revisions::class)->createRevision($entry, auth()->id()))
        ->revisions(null)
        ->status(null)
        ->one();
    // A newer revision, which is the current entry's, so the one above is listed.
    travel(1)->minutes();
    $entry->setFieldValue('summary', 'Shown in the North Wing');
    expect(Elements::saveElement($entry))->toBeTrue();
    app(Revisions::class)->createRevision($entry, auth()->id());

    $links = [];
    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$links, $revision) {
            $props = $page->toArray()['props'];
            $links = [
                'fromRevision' => compareMenuLink($props['from']['versionMenu'], "Revision $revision->revisionNum"),
                'fromCurrent' => compareMenuLink($props['from']['versionMenu'], 'Current'),
                'toRevision' => compareMenuLink($props['to']['versionMenu'], "Revision $revision->revisionNum")['href'],
            ];
        });

    expect($links['fromCurrent']['selected'])->toBeTrue()
        ->and($links['fromRevision']['selected'])->toBeFalse();

    app()->forgetScopedInstances();
    get($links['toRevision'])
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('from.label', 'Current')
            ->where('to.label', "Revision $revision->revisionNum"));

    app()->forgetScopedInstances();
    get($links['fromRevision']['href'])
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('from.label', "Revision $revision->revisionNum")
            ->where('to.label', 'Extended run'));
});

it('disables the choices that would show the same site and version on both sides', function () {
    $entry = comparedEntry(['summary' => 'Shown in the East Gallery']);
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');
    $disabled = fn (array $menu): array => collect($menu)
        ->flatMap(fn (array $item) => $item['items'] ?? [$item])
        ->filter(fn (array $item) => $item['disabled'] ?? false)
        ->map(fn (array $item): array => [$item['type'], $item['label'], isset($item['href'])])
        ->values()
        ->all();

    // The same site: each side’s version menu disables the other side’s version.
    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($disabled) {
            $props = $page->toArray()['props'];

            expect($disabled($props['from']['versionMenu']))->toBe([['button', 'Extended run', false]])
                ->and($disabled($props['to']['versionMenu']))->toBe([['button', 'Current', false]])
                ->and($disabled($props['from']['siteMenu']))->toBe([])
                ->and($disabled($props['to']['siteMenu']))->toBe([]);
        });

    // The same version: each side’s site menu disables the other side’s site.
    app()->forgetScopedInstances();
    get(compareScreenUrl($entry, ['siteId' => $this->secondarySite->id, 'fromSiteId' => $entry->siteId]))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($disabled, $entry) {
            $props = $page->toArray()['props'];

            expect($disabled($props['from']['siteMenu']))->toBe([['button', 'Secondary', false]])
                ->and($disabled($props['to']['siteMenu']))->toBe([['button', $entry->getSite()->getName(), false]])
                ->and($disabled($props['from']['versionMenu']))->toBe([])
                ->and($disabled($props['to']['versionMenu']))->toBe([]);
        });
});

it('returns 404 when the version to compare with belongs to another entry', function () {
    $entry = comparedEntry(['summary' => 'Ours']);
    $other = comparedEntry(['summary' => 'Theirs']);
    $otherDraft = app(Drafts::class)->createDraft($other, auth()->id());

    get(compareScreenUrl($entry, ['from' => "draft-$otherDraft->draftId"]))->assertNotFound();
});

it('forbids comparing a draft with a current entry the user can’t view', function () {
    $entry = comparedEntry(['summary' => 'Someone else’s']);
    $user = UserModel::factory()
        ->withPermissions([
            'accessCp',
            sprintf('editSite:%s', Site::query()->where('primary', true)->value('uid')),
            "viewEntries:{$this->section->uid}",
        ])
        ->createElement(['admin' => false]);
    $draft = app(Drafts::class)->createDraft($entry, $user->id);

    actingAs($user);

    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))->assertForbidden();
});

it('links each draft in the Versions panel to a comparison without looking up the current entry for each', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    app(Drafts::class)->createDraft($entry, auth()->id(), 'First');
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $queriesForEditScreen = function () use ($entry, &$queries): int {
        get($entry->getCpEditUrl())->assertOk();
        $queries = 0;
        get($entry->getCpEditUrl())->assertOk();

        return $queries;
    };

    $withOneDraft = $queriesForEditScreen();
    foreach (range(1, 3) as $i) {
        app(Drafts::class)->createDraft($entry, auth()->id(), "Draft $i");
    }

    expect($queriesForEditScreen())->toBe($withOneDraft);
});

function comparedAsset(): Asset
{
    config()->set('filesystems.disks.compare-test', ['driver' => 'local', 'root' => storage_path('framework/testing/compare')]);
    $volume = Volume::factory()->create(['disk' => 'compare-test', 'propagationMethod' => PropagationMethod::All->value]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => VolumeFolderModel::factory()->create(['volumeId' => $volume->id])->id,
        'filename' => 'light.txt',
        'kind' => 'text',
    ]);
    $asset->title = 'Light';
    expect(Elements::saveElement($asset))->toBeTrue();
    $translation = Asset::find()->id($asset->id)->siteId(test()->secondarySite->id)->one();
    $translation->title = 'Lumière';
    expect(Elements::saveElement($translation))->toBeTrue();

    return $translation;

}

it('compares two image assets as images, with their files’ details, but not other files', function () {
    // The images have no files to make thumbnails from.
    Event::listen(fn (ThumbUrlResolving $event): string => $event->url = "/thumbs/{$event->asset->filename}");
    config()->set('filesystems.disks.compare-test', ['driver' => 'local', 'root' => storage_path('framework/testing/compare')]);
    $volume = Volume::factory()->create(['disk' => 'compare-test']);
    $folderId = VolumeFolderModel::factory()->create(['volumeId' => $volume->id])->id;
    $image = fn (string $filename, int $width, int $height, int $size) => AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folderId,
        'filename' => $filename,
        'kind' => 'image',
        'width' => $width,
        'height' => $height,
        'size' => $size,
    ]);
    $a = $image('harbor.jpg', 960, 640, 74_000);
    $b = $image('harbor-hero.png', 880, 587, 76_800);
    AssetModel::find($a->id)->sites()->syncWithoutDetaching([$a->siteId => ['alt' => 'Boats moored at dawn']]);
    $text = comparedAsset();

    get(route('craft.cp.elements.compare-elements', ['fromId' => $a->id, 'toId' => $b->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('images.details', fn (Collection $details): bool => $details->pluck('key')->all() === ['filename', 'dimensions', 'size', 'type', 'location'])
            ->where('images.from.alt', 'Boats moored at dawn')
            ->where('images.to.alt', null)
            ->where('images.from.details.filename', 'harbor.jpg')
            ->where('images.from.details.dimensions', '960 × 640')
            ->where('images.from.details.type', 'JPG')
            ->where('images.to.details.dimensions', '880 × 587')
            ->where('images.to.details.type', 'PNG')
            ->where('images.to.src', '/thumbs/harbor-hero.png')
            ->where('images.to.looksDifferent', null));

    $hash = fn (int $id, string $hash) => AssetModel::query()->whereKey($id)->update(['analysis' => json_encode(['hash' => $hash])]);
    $hash($a->id, '0000000000000000');
    $hash($b->id, 'ffffffffffffffff');
    get(route('craft.cp.elements.compare-elements', ['fromId' => $a->id, 'toId' => $b->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('images.to.looksDifferent', true));

    get(route('craft.cp.elements.compare-elements', ['fromId' => $a->id, 'toId' => $text->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('images', null));
});

it('links an asset’s other sites to a comparison from its edit screen', function () {
    $asset = comparedAsset();

    get(Url::urlWithParams($asset->getCpEditUrl(), ['siteId' => $asset->siteId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('sidebarUi.nodes', function (Collection $nodes) use ($asset) {
            $sites = collect($nodes->first(fn (array $node): bool => ($node['control']['component'] ?? null) === 'craft:element-sites')['control']['props']['sites'])
                ->pluck('compareUrl', 'id');

            return $sites[$asset->siteId] === null &&
                str_ends_with($sites[Sites::getPrimarySite()->id], sprintf('/compare/%s?fromSiteId=%s&siteId=%s', $asset->id, Sites::getPrimarySite()->id, $asset->siteId));
        }));
});

it('compares an asset in two sites, with site menus but no version menus, as assets have no drafts or revisions', function () {
    $asset = comparedAsset();
    $primary = Sites::getPrimarySite();

    get(route('craft.cp.elements.compare', ['id' => $asset->id, 'fromSiteId' => $primary->id, 'siteId' => $asset->siteId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Compare')
            ->where('from.label', 'Light')
            ->where('to.label', 'Lumière')
            ->where('from.siteName', $primary->getName())
            ->where('to.siteName', 'Secondary')
            ->where('from.versionMenu', [])
            ->where('to.versionMenu', [])
            // Sites are listed by their groups’ names, which the factory makes up.
            ->where('to.siteMenu', fn (Collection $menu): bool => $menu->pluck('label')->sort()->values()->all() === collect([$primary->getName(), 'Secondary'])->sort()->values()->all())
            ->where('to.editor.siteId', $asset->siteId));
});

it('shows a non-localized element without drafts or revisions with no menus, by its label', function () {
    $user = UserModel::factory()->createElement(['admin' => false, 'firstName' => 'Ada', 'lastName' => 'Lovelace']);

    get(route('craft.cp.elements.compare', ['id' => $user->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Compare')
            ->where('from.label', $user->getUiLabel())
            ->where('to.label', $user->getUiLabel())
            ->where('to.siteName', null)
            ->where('to.siteMenu', [])
            ->where('to.versionMenu', [])
            // Users have no field layout saved by default, which pairs the fields all the same.
            ->where('rows', fn (Collection $rows): bool => $rows->isNotEmpty() && $rows->every(fn (array $row): bool => $row['fromUid'] === $row['toUid'] && $row['changed'] === false)));
});

it('lists only the versions and sites the user can view in each side’s menus', function () {
    $entry = comparedEntry(['summary' => 'Someone else’s']);
    app(Revisions::class)->createRevision($entry, auth()->id());
    app(Drafts::class)->createDraft($entry, auth()->id(), 'Their draft');
    $user = UserModel::factory()
        ->withPermissions([
            'accessCp',
            sprintf('editSite:%s', Site::query()->where('primary', true)->value('uid')),
            "viewEntries:{$this->section->uid}",
        ])
        ->createElement(['admin' => false]);
    $first = app(Drafts::class)->createDraft($entry, $user->id, 'First');
    $second = app(Drafts::class)->createDraft($entry, $user->id, 'Second');

    actingAs($user);

    get(compareScreenUrl($entry, ['draftId' => $second->draftId, 'from' => "draft-$first->draftId"]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            // Not the current entry, its revisions, or someone else’s draft. Drafts are listed newest first, which
            // depends on whether they were saved in the same second.
            ->where('to.versionMenu', fn (Collection $menu): bool => $menu->flatMap(fn (array $group) => $group['items'])->pluck('label')->sort()->values()->all() === ['First', 'Second'])
            // Nor the site the user can’t edit.
            ->where('to.siteName', null)
            ->where('to.siteMenu', []));
});

it('edits each side the user can save', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');
    $revision = Entry::find()->revisionOf($entry)->status(null)->one();

    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('from.editor.canonicalId', $entry->id)
            ->where('from.editor.draftId', null)
            ->where('to.editor.draftId', $draft->draftId));
    app()->forgetScopedInstances();

    get(compareScreenUrl($entry, ['draftId' => $draft->draftId, 'from' => "revision-$revision->revisionId"]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('from.editor', null)
            ->where('to.editor.draftId', $draft->draftId));
});

it('lets each editor create a preview token without opening its edit page first', function () {
    $this->section->previewTargets = [['label' => 'Exhibition', 'urlFormat' => 'exhibitions/{slug}', 'refresh' => '1']];
    $this->section->save();
    app(Sections::class)->refreshSections();
    $entry = comparedEntry(['summary' => 'Opens in March']);
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');

    $tokenParams = [];
    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$tokenParams) {
            $props = $page->toArray()['props'];
            $tokenParams = [
                'from' => $props['from']['editor']['preview']['tokenParams'],
                'to' => $props['to']['editor']['preview']['tokenParams'],
            ];
        });

    expect($tokenParams['to']['draftId'])->toBe($draft->draftId)
        ->and($tokenParams['from'])->not->toHaveKey('draftId');

    foreach ($tokenParams as $params) {
        app()->forgetScopedInstances();
        postJson(Url::actionUrl('preview/create-token'), $params)
            ->assertOk()
            ->assertJsonStructure(['token']);
    }
});

it('links each editor’s versions and sites as its edit page does, without the comparison’s query', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Extended run');
    $revision = Entry::find()->revisionOf($entry)->status(null)->one();
    $hrefs = fn (array $items): array => collect($items)
        ->flatMap(fn (array $item): array => [$item['href'] ?? null, ...array_column($item['items'] ?? [], 'href')])
        ->filter()
        ->values()
        ->all();
    $links = fn (array $editor): array => [
        'versions' => $hrefs($editor['contextMenu']['items']),
        'crumbs' => collect($editor['crumbs'])->flatMap(fn (array $crumb): array => $hrefs($crumb['items'] ?? []))->all(),
    ];

    $expected = [];
    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$expected, $links) {
            $expected = $links($page->toArray()['props']);
        });
    app()->forgetScopedInstances();

    expect($expected['versions'])->not->toBe([])
        ->and($expected['crumbs'])->not->toBe([]);

    get(compareScreenUrl($entry, ['draftId' => $draft->draftId, 'from' => "revision-$revision->revisionId", 'fromSiteId' => $entry->siteId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): Expectation => expect($links($page->toArray()['props']['to']['editor']))->toBe($expected));
});

it('checks whether the user can save each side on its own', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    $user = UserModel::factory()
        ->withPermissions([
            'accessCp',
            sprintf('editSite:%s', Site::query()->where('primary', true)->value('uid')),
            "viewEntries:{$this->section->uid}",
            "viewPeerEntries:{$this->section->uid}",
        ])
        ->createElement(['admin' => false]);
    $draft = app(Drafts::class)->createDraft($entry, $user->id, 'Mine');

    actingAs($user);

    get(compareScreenUrl($entry, ['draftId' => $draft->draftId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('from.editor', null)
            ->where('to.editor.draftId', $draft->draftId));
});

it('edits the current entry on only one side when it’s in two sites', function () {
    $entry = comparedEntry(['summary' => 'Opens in March']);
    $translation = Entry::find()->id($entry->id)->siteId($this->secondarySite->id)->status(null)->one();

    // Each side would create its own unsaved edits, and the second would replace the first.
    get(compareScreenUrl($entry, ['siteId' => $translation->siteId, 'fromSiteId' => $entry->siteId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('from.editor', null)
            ->where('to.editor.siteId', $translation->siteId));
});

it('compares two separate entries, each by its own versions', function () {
    $a = comparedEntry(['summary' => 'Opens in March']);
    $b = comparedEntry(['summary' => 'Opens in May']);
    $b->title = 'Shadow and Form';
    expect(Elements::saveElement($b))->toBeTrue();
    $draft = app(Drafts::class)->createDraft($b, auth()->id(), 'Extended run');
    url()->forceScheme('https');
    $returnUrl = Url::cpUrl('content/entries');

    get(Url::urlWithParams(route('craft.cp.elements.compare-elements', ['fromId' => $a->id, 'toId' => $b->id]), ['returnUrl' => $returnUrl]))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($a, $b, $draft, $returnUrl) {
            $page
                ->component('elements/Compare')
                ->where('title', 'Compare “Light and Line” with “Shadow and Form”')
                ->where('fromElementChip', fn (string $html): bool => str_contains($html, 'Light and Line'))
                ->where('elementChip', fn (string $html): bool => str_contains($html, 'Shadow and Form'))
                ->where('from.label', 'Light and Line')
                ->where('to.label', 'Shadow and Form')
                ->where('from.ui.values', fn ($values) => collect($values)->flatten()->contains('Opens in March'))
                ->where('to.ui.values', fn ($values) => collect($values)->flatten()->contains('Opens in May'))
                ->where('badged', ['from' => true, 'to' => true])
                ->where('from.editor.canonicalId', $a->id)
                ->where('to.editor.canonicalId', $b->id)
                ->where('closeUrl', $returnUrl)
                ->where('reverseUrl', fn (string $url): bool => str_contains($url, "/compare/$b->id/$a->id"));

            $props = $page->toArray()['props'];

            expect(changedFields($page, 'to'))->toMatchArray(['Summary' => true, 'Tagline' => false])
                ->and(collect(paneFields($page, 'to'))->pluck('props.labelBadge', 'props.label')->filter()->all())
                ->toBe(['Summary' => 'Different'])
                ->and(compareMenuLink($props['to']['versionMenu'], 'Extended run')['href'])
                ->toContain("/compare/$a->id/$b->id?draftId=$draft->draftId")
                ->and(collect($props['from']['versionMenu'])->flatMap(fn (array $group) => $group['items'])->pluck('label')->all())
                ->not->toContain('Extended run');
        });
});

it('flags every differing value between two separate entries in two sites, as neither is the other’s translation', function () {
    $a = comparedEntry(['summary' => 'Opens in March', 'tagline' => 'Drawing as light']);
    $b = comparedEntry(['summary' => 'Opens in March', 'tagline' => 'Drawing as light']);
    $translation = Entry::find()->id($b->id)->siteId($this->secondarySite->id)->status(null)->one();
    $translation->setFieldValues(['summary' => 'Ouvre en mai']);
    expect(Elements::saveElement($translation))->toBeTrue();

    get(Url::urlWithParams(route('craft.cp.elements.compare-elements', ['fromId' => $a->id, 'toId' => $b->id]), [
        'siteId' => $translation->siteId,
        'fromSiteId' => $a->siteId,
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): Expectation => expect(changedFields($page, 'to'))->toMatchArray([
            'Summary' => true,
            'Tagline' => false,
        ]));
});

it('pairs the fields two entry types share, by their own layouts’ UIDs, for a condition to show later', function () {
    $a = comparedEntry(['summary' => 'Opens in March']);
    $summaryField = $this->summaryField;
    $otherType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->state(function (array $attributes) use ($summaryField) {
            $layout = FieldLayoutConfig::make($attributes['type']);
            $layout->tab('Content', fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(new CustomField(config: ['fieldUid' => $summaryField->uid])));

            return ['config' => $layout->getConfig()];
        }))
        ->create(['hasTitleField' => true]);
    EntryTypes::refreshEntryTypes();
    $section = Section::factory()->withEntryTypes($otherType)->create(['handle' => 'talks']);
    $b = EntryModel::factory()->forSection($section)->forEntryType($otherType)->createElement(['title' => 'Shadow and Form']);
    $summaryUid = fn (Entry $entry): string => collect($entry->getFieldLayout()->getElementsByType(CustomField::class))
        ->first(fn (CustomField $element): bool => $element->getField()->handle === 'summary')->uid;

    expect($summaryUid($a))->not->toBe($summaryUid($b));

    get(route('craft.cp.elements.compare-elements', ['fromId' => $a->id, 'toId' => $b->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('counterparts.from', [$summaryUid($a) => $summaryUid($b)])
            ->where('counterparts.to', [$summaryUid($b) => $summaryUid($a)]));
});

it('closes a comparison of two entries on the newer one’s edit page, without a control panel page to return to', function () {
    $a = comparedEntry(['summary' => 'Opens in March']);
    $b = comparedEntry(['summary' => 'Opens in May']);

    get(Url::urlWithParams(route('craft.cp.elements.compare-elements', ['fromId' => $a->id, 'toId' => $b->id]), ['returnUrl' => 'https://elsewhere.example/']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('closeUrl', $b->getCpEditUrl()));
});

it('forbids comparing with an entry the user can’t view', function () {
    $a = comparedEntry(['summary' => 'Opens in March']);
    $b = comparedEntry(['summary' => 'Opens in May']);
    $user = UserModel::factory()
        ->withPermissions(['accessCp', sprintf('editSite:%s', Site::query()->where('primary', true)->value('uid'))])
        ->createElement(['admin' => false]);
    $draft = app(Drafts::class)->createDraft($b, $user->id);

    actingAs($user);

    get(route('craft.cp.elements.compare-elements', ['fromId' => $a->id, 'toId' => $draft->id]))->assertForbidden();
});
