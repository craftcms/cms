<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Auth;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

beforeEach(function (): void {
    actingAs(User::find()->one());
});

it('requires login', function (): void {
    Auth::logout();

    get(cp_url('entries/pages/new'))->assertRedirect(cp_url('login'));
});

it('requires a valid section handle', function (): void {
    get(cp_url('entries/non-existent-handle/new'))->assertBadRequest();
});

it('requires a valid site when passed', function (): void {
    Section::factory()->create([
        'handle' => 'blog',
    ]);

    get(cp_url('entries/blog/new').'?siteId=999')->assertBadRequest();
});

it('creates a draft and redirects to it', function (): void {
    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create([
        'handle' => 'blog',
    ]);

    get(cp_url('entries/blog/new'))->assertFound()
        ->assertRedirectContains(cp_url('content/entries/blog/'))
        ->assertRedirectContains('draftId')
        ->assertRedirectContains('fresh=1')
        ->assertNoCpMessages();

    getJson(cp_url('entries/blog/new'))
        ->assertJsonStructure([
            'cpEditUrl',
            'modelName',
            'modelClass',
            'entry',
            'modelId',
        ])
        ->assertJsonMissingPath('message');
});

it('passes the index it was created from on to the editor', function (): void {
    Section::factory()->withEntryTypes(EntryType::factory()->create())->create([
        'handle' => 'blog',
    ]);
    $returnUrl = cp_url('content/entries/blog').':QS:sort=title';

    get(cp_url('entries/blog/new').'?'.http_build_query(['returnUrl' => $returnUrl]))
        ->assertFound()
        ->assertRedirectContains(http_build_query(['returnUrl' => $returnUrl]));
});

it('does not assign authors when the section disallows them', function (): void {
    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create([
        'handle' => 'solo',
        'minAuthors' => 0,
        'maxAuthors' => 0,
    ]);

    $response = getJson(cp_url('entries/solo/new'))
        ->assertOk()
        ->json();

    $draft = Elements::getElementById($response['modelId']);

    expect($draft->sectionId)->toBe($section->id)
        ->and($draft->getAuthors())->toBeEmpty();
});

it('places the new entry before or after an entry in a structure section', function (string $param, array $expectedOrder): void {
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        Sites::getPrimarySite()->id => '{slug}',
    ]);
    $siteIds = [Sites::getPrimarySite()->id];
    $first = saveEntryWithSlug($section, $entryType, 'first', $siteIds);
    $second = saveEntryWithSlug($section, $entryType, 'second', $siteIds);
    $target = $param === 'before' ? $second : $first;

    $response = getJson(cp_url("entries/$section->handle/new").'?'.http_build_query([$param => $target->id]))
        ->assertOk()
        ->json();

    $new = Drafts::applyDraft(Elements::getElementById($response['modelId']));
    $ids = ['first' => $first->id, 'second' => $second->id, 'new' => $new->id];

    expect(Entry::find()->sectionId($section->id)->status(null)->ids())
        ->toBe(array_map(fn (string $name) => $ids[$name], $expectedOrder));
})->with([
    'before' => ['before', ['first', 'new', 'second']],
    'after' => ['after', ['first', 'new', 'second']],
]);
