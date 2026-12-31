<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\User\Conditions\AdminConditionRule;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

/**
 * @param  list<array{property?: string|null, name?: string|null, content: string}>  $tags
 * @return array<string, string>
 */
function gqlMetaTags(array $tags): array
{
    return collect($tags)->mapWithKeys(fn (array $tag) => [($tag['property'] ?? $tag['name']) => $tag['content']])->all();
}

it('describes each entry in its own site for headless front ends', function () {
    Cms::config()->headlessMode = true;
    $french = Site::factory()->create(['handle' => 'french', 'name' => 'Le Site', 'language' => 'fr-FR', 'baseUrl' => 'https://example.fr/']);
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($french)->create();
    $section->siteSettings()->update(['hasUrls' => true, 'uriFormat' => '{slug}']);
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Launch', 'slug' => 'launch']);
    Elements::saveElement($entry);
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->where('siteId', $french->id)->update(['title' => 'Lancement']);
    gqlActivateFullAccessSchema();

    $entries = graphQL("{ entries(id: {$entry->id}, site: \"*\") { title url jsonLd openGraph { property name content } } }")
        ->assertOk()
        ->json('data.entries');

    expect($entries)->toHaveCount(2);

    $bySite = collect($entries)->keyBy('title');
    $english = Sites::getPrimarySite();

    foreach (['Launch' => [$english->getName(), 'en_US'], 'Lancement' => ['Le Site', 'fr_FR']] as $title => [$siteName, $locale]) {
        $result = $bySite[$title];
        $graph = collect(Json::decode($result['jsonLd'])['@graph']);

        expect(gqlMetaTags($result['openGraph']))->toMatchArray([
            'og:title' => $title,
            'og:url' => $result['url'],
            'og:site_name' => $siteName,
            'og:locale' => $locale,
        ])
            ->and($graph->firstWhere('@type', 'WebSite')['name'])->toBe($siteName)
            ->and($graph->firstWhere('@type', 'WebPage')['url'])->toBe($result['url'])
            ->and($graph->firstWhere('@type', 'Article')['headline'])->toBe($title);
    }

    expect($bySite['Lancement']['url'])->toStartWith('https://example.fr/');
});

it('gives entries without a URL no page metadata', function () {
    $entry = EntryModel::factory()->createElement(['title' => 'Snippet']);
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->update(['uri' => null]);
    gqlActivateFullAccessSchema();

    graphQL("{ entry(id: {$entry->id}) { url jsonLd breadcrumbs { name } openGraph { content } } }")
        ->assertOk()
        ->assertJsonPath('data.entry.url', null)
        ->assertJsonPath('data.entry.jsonLd', null)
        ->assertJsonPath('data.entry.breadcrumbs', [])
        ->assertJsonPath('data.entry.openGraph', []);
});

it('returns an entry’s breadcrumb trail', function () {
    $structure = createStructureHierarchy(2);
    $section = Section::factory()->create(['type' => 'structure', 'structureId' => $structure['structure']->id]);
    $section->siteSettings()->update(['hasUrls' => true, 'uriFormat' => '{slug}']);
    Sections::refreshSections();
    $parent = $structure['root'];
    $child = $structure['children'][0];

    foreach (['guides' => $parent, 'guides/setup' => $child] as $uri => $item) {
        DB::table(Table::ENTRIES)->where('id', $item->id)->update(['sectionId' => $section->id]);
        DB::table(Table::ELEMENTS_SITES)->where('elementId', $item->id)->update(['uri' => $uri, 'slug' => basename($uri), 'title' => ucfirst(basename($uri))]);
    }
    gqlActivateFullAccessSchema();

    graphQL("{ entry(id: {$child->id}) { breadcrumbs { name url } } }")
        ->assertOk()
        ->assertJsonPath('data.entry.breadcrumbs', [
            ['name' => Sites::getPrimarySite()->getName(), 'url' => 'https://localhost'],
            ['name' => 'Guides', 'url' => 'https://localhost/guides'],
            ['name' => 'Setup', 'url' => 'https://localhost/guides/setup'],
        ]);
});

it('leaves sections the schema can’t query out of breadcrumbs and the JSON-LD graph', function () {
    $guides = Section::factory()->create(['type' => 'single']);
    $posts = Section::factory()->create();
    Section::query()->whereKey([$guides->id, $posts->id])->get()->each(fn (Section $section) => $section->siteSettings()->update(['hasUrls' => true, 'uriFormat' => '{slug}']));
    Sections::refreshSections();

    foreach (['guides' => $guides, 'guides/setup' => $posts] as $uri => $section) {
        $model = EntryModel::factory()->forSection($section)->create();
        DB::table(Table::ELEMENTS_SITES)->where('elementId', $model->id)->update(['uri' => $uri, 'slug' => basename($uri), 'title' => ucfirst(basename($uri))]);
    }

    $siteName = Sites::getPrimarySite()->getName();
    $query = '{ entry(uri: "guides/setup") { breadcrumbs { name } jsonLd } }';
    $gql = app(Gql::class);
    $full = $gql->executeQuery(new GqlSchema(['scope' => ['sites.'.Sites::getPrimarySite()->uid.':read', "sections.$guides->uid:read", "sections.$posts->uid:read"]]), $query);
    $gql->flushCaches();
    $limited = $gql->executeQuery(new GqlSchema(['scope' => ['sites.'.Sites::getPrimarySite()->uid.':read', "sections.$posts->uid:read"]]), $query);

    expect(array_column($full['data']['entry']['breadcrumbs'], 'name'))->toBe([$siteName, 'Guides', 'Setup'])
        ->and(array_column($limited['data']['entry']['breadcrumbs'], 'name'))->toBe([$siteName, 'Setup'])
        ->and($limited['data']['entry']['jsonLd'])->not->toContain('Guides');
});

it('leaves mapped fields hidden from the schema’s user out of page metadata', function () {
    $summary = Field::factory()->create(['handle' => 'summary', 'type' => PlainText::class]);
    $entryType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([new CustomField(config: ['fieldUid' => $summary->uid])]))
        ->create(['schema' => ['type' => 'Article', 'properties' => ['description' => 'summary']]]);
    $section = Section::factory()->withEntryTypes($entryType)->create();
    $section->siteSettings()->update(['hasUrls' => true, 'uriFormat' => '{slug}']);
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Post', 'slug' => 'post']);
    $entry->setFieldValue('summary', 'Admins only');
    Elements::saveElement($entry);
    $user = UserModel::factory()->withPermissions(["viewEntries:$section->uid", "viewPeerEntries:$section->uid"])->createElement(['admin' => false]);
    actingAs(UserModel::findOrFail($user->id));
    $condition = User::createCondition();
    $condition->addConditionRule(new AdminConditionRule(['value' => true]));
    EntryTypes::getEntryTypeById($entryType->id)->getFieldLayout()->getFieldByHandle('summary')->layoutElement->setUserCondition($condition);
    $gql = app(Gql::class);
    $gql->flushCaches();

    $result = $gql->executeQuery($gql->getSchemaForUser($user), "{ entry(id: $entry->id) { jsonLd openGraph { property name content } } }");

    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['entry']['jsonLd'])->toContain('Post')->not->toContain('Admins only')
        ->and(gqlMetaTags($result['data']['entry']['openGraph']))->not->toContain('Admins only');
});
