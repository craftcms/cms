<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Models\Address;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Queries\AddressQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Data\Site as SiteData;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

function routableSection(array $settings, ?Site $site = null): Section
{
    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create();

    SectionSiteSettings::query()->updateOrCreate(
        ['sectionId' => $section->id, 'siteId' => ($site ?? Site::firstOrFail())->id],
        [
            'uid' => (string) Str::uuid(),
            'hasUrls' => false,
            'uriFormat' => null,
            'template' => null,
            'route' => null,
            ...$settings,
        ],
    );

    Sections::refreshSections();

    return $section;
}

function routableEntry(Section $section, array $attributes = []): int
{
    return EntryModel::factory()
        ->forSection($section)
        ->forEntryType($section->entryTypes()->firstOrFail())
        ->create($attributes)
        ->id;
}

function routableMatrixField(array $settings): Field
{
    $field = Field::factory()->create([
        'handle' => 'matrix'.Str::random(6),
        'type' => Matrix::class,
        'settings' => ['siteSettings' => [Site::firstOrFail()->uid => $settings]],
    ]);

    Fields::invalidateCaches();
    Fields::refreshFields();

    return $field;
}

function routableNestedEntry(Field $field, int $ownerId): int
{
    $id = routableEntry(routableSection([]));

    DB::table(Table::ENTRIES)->where('id', $id)->update([
        'sectionId' => null,
        'fieldId' => $field->id,
        'primaryOwnerId' => $ownerId,
    ]);

    return $id;
}

function routableIds(mixed $siteId = null, mixed $status = 'live'): array
{
    return Entry::find()
        ->routable()
        ->siteId($siteId)
        ->status($status)
        ->ids();
}

it('lists entries in sections with URLs and a template or route', function () {
    $template = routableEntry(routableSection(['hasUrls' => true, 'uriFormat' => 'a/{slug}', 'template' => 'a/_entry']));
    $route = routableEntry(routableSection(['hasUrls' => true, 'uriFormat' => 'b/{slug}', 'route' => 'App\Http\Controllers\PageController@show']));
    $namedRoute = routableEntry(routableSection(['hasUrls' => true, 'uriFormat' => 'e/{slug}', 'route' => 'pages.show']));
    $noTemplate = routableEntry(routableSection(['hasUrls' => true, 'uriFormat' => 'c/{slug}']));
    $noUrls = routableEntry(routableSection(['template' => 'd/_entry']));

    expect(routableIds())
        ->toContain($template)
        ->toContain($route)
        ->toContain($namedRoute)
        ->not->toContain($noTemplate)
        ->not->toContain($noUrls);
});

it('lists the homepage only when its section has a template or route', function () {
    $withTemplate = routableEntry(routableSection(['hasUrls' => true, 'uriFormat' => '__home__', 'template' => 'index']));
    $withoutTemplate = routableEntry(routableSection(['hasUrls' => true, 'uriFormat' => '__home__']));

    DB::table(Table::ELEMENTS_SITES)->whereIn('elementId', [$withTemplate, $withoutTemplate])->update(['uri' => '__home__']);

    expect(routableIds())
        ->toContain($withTemplate)
        ->not->toContain($withoutTemplate);
});

it('leaves out entries without a URI', function () {
    $id = routableEntry(routableSection(['hasUrls' => true, 'uriFormat' => 'a/{slug}', 'template' => 'a/_entry']));

    DB::table(Table::ELEMENTS_SITES)->where('elementId', $id)->update(['uri' => null]);

    expect(routableIds())->not->toContain($id);
});

it('leaves statuses to the status param', function () {
    $section = routableSection(['hasUrls' => true, 'uriFormat' => 'a/{slug}', 'template' => 'a/_entry']);
    $pending = routableEntry($section, ['postDate' => now()->addDay()]);

    expect(routableIds())->not->toContain($pending)
        ->and(routableIds(status: null))->toContain($pending);
});

it('lists nested entries whose Matrix field has a URI format and a template or route', function () {
    $owner = routableEntry(routableSection([]));
    $routed = routableNestedEntry(routableMatrixField(['uriFormat' => 'x/{slug}', 'template' => 'x/_block']), $owner);
    $uriOnly = routableNestedEntry(routableMatrixField(['uriFormat' => 'y/{slug}']), $owner);
    $templateOnly = routableNestedEntry(routableMatrixField(['template' => 'z/_block']), $owner);

    expect(routableIds())
        ->toContain($routed)
        ->not->toContain($uriOnly)
        ->not->toContain($templateOnly);
});

it('leaves out nested entries owned by a draft or revision, or derived from another entry', function () {
    $field = routableMatrixField(['uriFormat' => 'x/{slug}', 'template' => 'x/_block']);
    $section = routableSection([]);
    $draftOwner = routableEntry($section);
    $revisionOwner = routableEntry($section);

    DB::table(Table::ELEMENTS)->where('id', $draftOwner)->update([
        'draftId' => DB::table(Table::DRAFTS)->insertGetId(['name' => 'Draft', 'provisional' => false, 'trackChanges' => false]),
    ]);
    DB::table(Table::ELEMENTS)->where('id', $revisionOwner)->update([
        'revisionId' => DB::table(Table::REVISIONS)->insertGetId(['canonicalId' => $revisionOwner, 'num' => 1]),
    ]);

    $live = routableNestedEntry($field, routableEntry($section));
    $inDraft = routableNestedEntry($field, $draftOwner);
    $inRevision = routableNestedEntry($field, $revisionOwner);
    $derived = routableNestedEntry($field, routableEntry($section));

    DB::table(Table::ELEMENTS)->where('id', $derived)->update(['canonicalId' => $live]);

    expect(routableIds())
        ->toContain($live)
        ->not->toContain($inDraft)
        ->not->toContain($inRevision)
        ->not->toContain($derived);
});

it('leaves out nested entries edited or added in a draft', function () {
    actingAs(User::findOne());

    $site = Site::firstOrFail();
    $blockType = EntryType::factory()->withFieldLayout()->create(['handle' => 'block', 'hasTitleField' => true]);
    $ownerType = EntryType::factory()->withFieldLayout()->create(['handle' => 'owner', 'hasTitleField' => true]);
    $section = Section::factory()->withEntryTypes($ownerType, $blockType)->create();
    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->withField('matrixField', Matrix::class, [
            'entryTypes' => [$blockType->id],
            'siteSettings' => [$site->uid => ['uriFormat' => 'blocks/{slug}', 'template' => 'blocks/_entry']],
        ])
        ->createElementWithFields();

    Sections::refreshSections();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $fieldId = $result->field('matrixField')->id;
    $owner = Entry::find()->id($result->element->id)->one();
    $owner->setFieldValue('matrixField', ['new1' => ['type' => 'block', 'title' => 'One', 'slug' => 'one']]);
    app(Elements::class)->saveElement($owner);

    $original = Entry::find()->fieldId($fieldId)->ownerId($owner->id)->one();
    $draft = app(Drafts::class)->createDraft($owner, auth()->id());
    $draft->setFieldValue('matrixField', [
        $original->id => ['type' => 'block', 'title' => 'Changed', 'slug' => 'changed'],
        'new1' => ['type' => 'block', 'title' => 'Added', 'slug' => 'added'],
    ]);
    app(Elements::class)->saveElement($draft);

    $inDraft = Entry::find()->fieldId($fieldId)->ownerId($draft->id)->status(null)->all();
    $copy = collect($inDraft)->firstWhere('uri', 'blocks/changed');
    $added = collect($inDraft)->firstWhere('uri', 'blocks/added');

    $canonicalIds = DB::table(Table::ELEMENTS)->whereIn('id', [$copy->id, $added->id])->pluck('canonicalId', 'id');

    expect((int) $canonicalIds[$copy->id])->toBe($original->id)
        ->and($canonicalIds[$added->id])->toBeNull()
        ->and(routableIds())->toContain($original->id)
        ->and(routableIds())->not->toContain($copy->id)
        ->and(routableIds())->not->toContain($added->id);
});

it('checks every owner up the chain', function () {
    $field = routableMatrixField(['uriFormat' => 'x/{slug}', 'template' => 'x/_block']);
    $section = routableSection([]);
    $liveRoot = routableEntry($section);
    $draftRoot = routableEntry($section);
    $trashedRoot = routableEntry($section);

    DB::table(Table::ELEMENTS)->where('id', $draftRoot)->update([
        'draftId' => DB::table(Table::DRAFTS)->insertGetId(['name' => 'Draft', 'provisional' => false, 'trackChanges' => false]),
    ]);
    DB::table(Table::ELEMENTS)->where('id', $trashedRoot)->update(['dateDeleted' => now()]);

    $live = routableNestedEntry($field, routableNestedEntry($field, $liveRoot));
    $inDraft = routableNestedEntry($field, routableNestedEntry($field, routableNestedEntry($field, $draftRoot)));
    $inTrash = routableNestedEntry($field, routableNestedEntry($field, $trashedRoot));

    expect(routableIds())
        ->toContain($live)
        ->not->toContain($inDraft)
        ->not->toContain($inTrash);
});

it('only needs URLs in headless mode', function () {
    $noTemplate = routableEntry(routableSection(['hasUrls' => true, 'uriFormat' => 'c/{slug}']));
    $noUrls = routableEntry(routableSection(['template' => 'd/_entry']));
    $nested = routableNestedEntry(routableMatrixField(['uriFormat' => 'y/{slug}']), routableEntry(routableSection([])));

    expect(routableIds())->not->toContain($noTemplate);

    app(GeneralConfig::class)->headlessMode = true;

    expect(routableIds())
        ->toContain($noTemplate)
        ->toContain($nested)
        ->not->toContain($noUrls);
});

it('applies each site’s settings', function () {
    $primary = Site::firstOrFail();
    $other = Site::factory()->create();
    $section = routableSection(['hasUrls' => true, 'uriFormat' => 'a/{slug}', 'template' => 'a/_entry']);

    SectionSiteSettings::query()->create([
        'uid' => (string) Str::uuid(),
        'sectionId' => $section->id,
        'siteId' => $other->id,
        'hasUrls' => true,
        'uriFormat' => 'a/{slug}',
    ]);
    Sections::refreshSections();

    $id = routableEntry($section);

    DB::table(Table::ELEMENTS_SITES)->insert([
        'elementId' => $id,
        'siteId' => $other->id,
        'slug' => 'other',
        'uri' => 'a/other',
        'enabled' => true,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => (string) Str::uuid(),
    ]);

    $rows = Entry::find()->routable()->site('*')->status(null)->id($id)->asArray()->all();

    expect(routableIds($primary->id))->toContain($id)
        ->and(routableIds($other->id, null))->not->toContain($id)
        ->and(collect($rows)->pluck('siteId')->map(fn ($siteId) => (int) $siteId)->all())->toBe([$primary->id]);
});

it('splits every entry between routable and routable(false)', function () {
    $owner = routableEntry(routableSection([]));
    $ids = [
        routableEntry(routableSection(['hasUrls' => true, 'uriFormat' => 'a/{slug}', 'template' => 'a/_entry'])),
        routableEntry(routableSection(['hasUrls' => true, 'uriFormat' => 'c/{slug}'])),
        routableNestedEntry(routableMatrixField(['uriFormat' => 'x/{slug}', 'template' => 'x/_block']), $owner),
        routableNestedEntry(routableMatrixField([]), $owner),
        $owner,
    ];

    $all = Entry::find()->status(null)->id($ids)->ids();
    $routable = Entry::find()->routable()->status(null)->id($ids)->ids();
    $notRoutable = Entry::find()->routable(false)->status(null)->id($ids)->ids();

    expect($routable)->toEqualCanonicalizing([$ids[0], $ids[2]])
        ->and($notRoutable)->toEqualCanonicalizing([$ids[1], $ids[3], $ids[4]])
        ->and([...$routable, ...$notRoutable])->toEqualCanonicalizing($all);
});

it('leaves out drafts, revisions and trashed entries', function () {
    $section = routableSection(['hasUrls' => true, 'uriFormat' => 'a/{slug}', 'template' => 'a/_entry']);
    $draft = routableEntry($section);
    $revision = routableEntry($section);
    $trashed = routableEntry($section);

    DB::table(Table::ELEMENTS)->where('id', $draft)->update([
        'draftId' => DB::table(Table::DRAFTS)->insertGetId(['name' => 'Draft', 'provisional' => false, 'trackChanges' => false]),
    ]);
    DB::table(Table::ELEMENTS)->where('id', $revision)->update([
        'revisionId' => DB::table(Table::REVISIONS)->insertGetId(['canonicalId' => routableEntry($section), 'num' => 1]),
    ]);
    DB::table(Table::ELEMENTS)->where('id', $trashed)->update(['dateDeleted' => now()]);

    expect(Entry::find()->drafts()->routable()->status(null)->ids())->not->toContain($draft)
        ->and(Entry::find()->drafts()->routable(false)->status(null)->ids())->toContain($draft)
        ->and(Entry::find()->revisions()->routable()->status(null)->ids())->not->toContain($revision)
        ->and(Entry::find()->trashed()->routable()->status(null)->ids())->not->toContain($trashed)
        ->and(Entry::find()->trashed()->routable(false)->status(null)->ids())->toContain($trashed);
});

it('uses the sites the query is narrowed to', function () {
    $address = Address::factory()->create();
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $address->id)->update(['uri' => 'addresses/home']);
    $query = fn () => new class extends AddressQuery
    {
        protected function routableCondition(SiteData $site): Closure
        {
            return fn (Builder $query) => $query->whereRaw('1 = 1');
        }
    };

    // Addresses aren't localized, so their queries use the primary site even when the current site is another one.
    Sites::setCurrentSite(Site::factory()->create()->id);

    expect($query()->routable()->ids())->toBe([$address->id])
        ->and($query()->routable(false)->ids())->toBe([]);
});
