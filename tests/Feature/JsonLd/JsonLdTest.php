<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\JsonLd\Events\SchemaGraphResolving;
use CraftCms\Cms\JsonLd\JsonLd;
use CraftCms\Cms\PageMeta\Events\BreadcrumbsResolving;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;

beforeEach(function () {
    $this->templates = sys_get_temp_dir().'/json-ld-'.uniqid();
    File::ensureDirectoryExists($this->templates);
    TemplateMode::set(TemplateMode::Site);
    Aliases::set('@templates', $this->templates);
    app(TemplateRoots::class)->register(TemplateMode::Site, '', $this->templates);
});

afterEach(function () {
    File::deleteDirectory($this->templates);
});

const JSON_LD_LAYOUT = '<!DOCTYPE html><html><head><meta charset="utf-8">{% block head %}{% endblock %}</head><body>{% block body %}{% endblock %}</body></html>';

/**
 * @param  array<string, string>  $templates
 */
function jsonLdTemplates(array $templates): void
{
    foreach ($templates as $path => $source) {
        File::ensureDirectoryExists(dirname(test()->templates.'/'.$path));
        File::put(test()->templates.'/'.$path, $source);
    }
}

/**
 * Creates a live entry at the given URI in a section with URLs. Its entry type gets the given JSON-LD settings.
 *
 * @param  array<string, mixed>  $schema
 */
function jsonLdEntry(string $uri, array $schema = [], ?Section $section = null, ?string $template = null): Entry
{
    if ($section === null) {
        $section = Section::factory()->create();
        $section->siteSettings()->update(['hasUrls' => true, 'uriFormat' => '{slug}', 'template' => $template]);
        Sections::refreshSections();
    }

    $model = EntryModel::factory()->forSection($section)->create();
    EntryType::query()->whereKey($model->typeId)->update(['schema' => $schema !== [] ? Json::encode($schema) : null]);
    EntryTypes::refreshEntryTypes();
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $model->id)->update(['uri' => $uri, 'slug' => basename($uri)]);

    return Entry::find()->id($model->id)->one();
}

/**
 * Returns the JSON-LD nodes for a page about the given element.
 *
 * @return list<array<string, mixed>>
 */
function jsonLdNodes(?Entry $entry): array
{
    $jsonLd = app(JsonLd::class);

    if ($entry !== null) {
        $jsonLd->use($entry);
    }

    return Json::decode($jsonLd->graph()->toJson())['@graph'];
}

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return list<string>
 */
function jsonLdTypes(array $nodes): array
{
    return array_column($nodes, '@type');
}

/**
 * Resets the page state, as a new request does.
 */
function jsonLdNewRequest(): void
{
    app()->forgetScopedInstances();
    Facade::clearResolvedInstances();
}

it('defaults entries to Article, and points every reference at a node in the graph', function () {
    $structure = createStructureHierarchy(2);
    $section = Section::factory()->create(['type' => 'structure', 'structureId' => $structure['structure']->id]);
    $section->siteSettings()->update(['hasUrls' => true, 'uriFormat' => '{slug}']);
    Sections::refreshSections();

    foreach ([$structure['root'], $structure['children'][0]] as $i => $item) {
        DB::table(Table::ENTRIES)->where('id', $item->id)->update(['sectionId' => $section->id]);
        DB::table(Table::ELEMENTS_SITES)->where('elementId', $item->id)->update(['uri' => "page-$i", 'slug' => "page-$i"]);
    }

    EntryType::query()->whereKey($structure['children'][0]->typeId)->update(['schema' => Json::encode(['authors' => true])]);
    EntryTypes::refreshEntryTypes();
    $parent = structuredEntry($structure['root']->id, $structure['structure']->id);
    $entry = structuredEntry($structure['children'][0]->id, $structure['structure']->id);
    $author = User::find()->id(UserModel::factory()->create(['fullName' => 'Ann Author'])->id)->one();
    $entry->setAuthors([$author]);

    $nodes = jsonLdNodes($entry);
    $ids = array_column($nodes, '@id');
    $references = [];
    array_walk_recursive($nodes, function (mixed $value, string|int $key) use (&$references) {
        if ($key === '@id') {
            $references[] = $value;
        }
    });

    expect(jsonLdTypes($nodes))->toBe(['Organization', 'WebSite', 'WebPage', 'BreadcrumbList', 'Article', 'Person'])
        ->and(array_unique($ids))->toHaveCount(6)
        ->and(array_diff($references, $ids))->toBe([])
        ->and($nodes[0]['@id'])->toBe('https://localhost/#organization')
        ->and($nodes[1]['@id'])->toBe('https://localhost/#website')
        ->and($nodes[2]['@id'])->toBe($entry->getUrl())
        ->and($nodes[4]['@id'])->toBe($entry->getUrl().'#article')
        ->and($nodes[4]['author'])->toBe([['@id' => "https://localhost/#/schema/person/$author->uid"]])
        ->and($nodes[5]['name'])->toBe('Ann Author')
        ->and(array_column($nodes[3]['itemListElement'], 'item'))->toBe(['https://localhost', $parent->getUrl(), $entry->getUrl()]);
});

it('starts the trail at the homepage and fills a flat entry’s from the live elements its URI starts with', function () {
    $entry = function (string $uri, string $title, bool $pending = false): Entry {
        $id = jsonLdEntry($uri)->id;
        DB::table(Table::ELEMENTS_SITES)->where('elementId', $id)->update(['title' => $title]);
        DB::table(Table::ENTRIES)->where('id', $id)->update(['postDate' => $pending ? now()->addYear() : now()->subDay()]);

        return Entry::find()->id($id)->status(null)->one();
    };
    $home = $entry('__home__', 'Welcome');
    $entry('blog', 'Blog');
    $entry('blog/2026', 'Archive', pending: true);
    $launch = $entry('blog/2026/launch', 'Launch');

    $homeCrumbs = app(JsonLd::class)->breadcrumbs();
    app(JsonLd::class)->use($home);
    $homeOnly = app(JsonLd::class)->breadcrumbs();
    jsonLdNewRequest();
    app(JsonLd::class)->use($launch);

    expect($homeCrumbs)->toBe([])
        ->and($homeOnly)->toBe([])
        ->and(app(JsonLd::class)->breadcrumbs())->toBe([
            ['name' => 'Welcome', 'url' => $home->getUrl()],
            ['name' => 'Blog', 'url' => 'https://localhost/blog'],
            ['name' => 'Launch', 'url' => $launch->getUrl()],
        ]);

    Event::listen(function (BreadcrumbsResolving $event) {
        array_splice($event->breadcrumbs, -1, 0, [['name' => 'News', 'url' => 'https://localhost/news']]);
    });
    jsonLdNewRequest();
    $trail = collect(jsonLdNodes($launch))->firstWhere('@type', 'BreadcrumbList')['itemListElement'];

    expect(array_column($trail, 'name'))->toBe(['Welcome', 'Blog', 'News', 'Launch'])
        ->and(array_column($trail, 'position'))->toBe([1, 2, 3, 4]);
});

it('describes the site with its own schema type, name and links', function () {
    $site = Sites::getPrimarySite();
    $site->schema = ['type' => 'LocalBusiness', 'name' => 'Corner Bakery', 'sameAs' => ['https://example.com/bakery', '']];

    $nodes = jsonLdNodes(null);

    expect($nodes[0])->toMatchArray([
        '@type' => 'LocalBusiness',
        '@id' => 'https://localhost/#organization',
        'name' => 'Corner Bakery',
        'sameAs' => ['https://example.com/bakery'],
    ])->and($nodes[1]['publisher'])->toBe(['@id' => 'https://localhost/#organization']);

    $site->schema = ['type' => 'Person', 'name' => 'Jane Doe'];

    expect(jsonLdNodes(null)[0])->toMatchArray(['@type' => 'Person', '@id' => 'https://localhost/#/schema/person/identity'])
        ->and(jsonLdNodes(null)[1]['publisher'])->toBe(['@id' => 'https://localhost/#/schema/person/identity']);

    // `Patient` is a `MedicalAudience` before it’s a `Person`, and `Recipe` is neither an organization nor a person
    $site->schema = ['type' => 'Patient'];
    $patient = jsonLdNodes(null)[0];
    $site->schema = ['type' => 'Recipe'];

    expect($patient)->toMatchArray(['@type' => 'Patient', '@id' => 'https://localhost/#/schema/person/identity'])
        ->and(jsonLdNodes(null)[0])->toMatchArray(['@type' => 'Organization', '@id' => 'https://localhost/#organization']);
});

it('fills the entry’s schema type node from its mapped fields', function () {
    $summary = Field::factory()->create(['handle' => 'summary', 'type' => PlainText::class]);
    $ingredients = Field::factory()->create(['handle' => 'ingredients', 'type' => PlainText::class]);
    $entryType = EntryType::factory()->withFieldLayout(FieldLayoutModel::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $summary->uid]),
        new CustomField(config: ['fieldUid' => $ingredients->uid]),
    ]))->create(['schema' => [
        'type' => 'Recipe',
        'properties' => ['description' => 'summary', 'recipeIngredient' => 'ingredients', 'keywords' => 'missingField'],
    ]]);
    $section = Section::factory()->withEntryTypes($entryType)->create();
    $section->siteSettings()->update(['hasUrls' => true, 'uriFormat' => '{slug}']);
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();

    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['slug' => 'pancakes', 'title' => 'Pancakes']);
    $entry->setFieldValue('summary', '<p>Fluffy &amp; quick</p>');
    $entry->setFieldValue('ingredients', 'Flour');
    Elements::saveElement($entry);
    $entry = Entry::find()->id($entry->id)->one();

    $nodes = jsonLdNodes($entry);

    expect(jsonLdTypes($nodes))->toBe(['Organization', 'WebSite', 'WebPage', 'BreadcrumbList', 'Recipe'])
        ->and($nodes[4])->toMatchArray([
            '@id' => $entry->getUrl().'#recipe',
            'name' => 'Pancakes',
            'mainEntityOfPage' => ['@id' => $entry->getUrl()],
            'description' => 'Fluffy & quick',
            'recipeIngredient' => 'Flour',
        ])
        ->and($nodes[4])->not->toHaveKey('keywords');
});

it('adds a main entity only when fields fill it, and a page type instead of WebPage', function () {
    $recipe = jsonLdEntry('recipe', ['type' => 'Recipe']);
    $faq = jsonLdEntry('faq', ['type' => 'FAQPage']);
    $page = jsonLdEntry('page', ['type' => 'WebPage']);

    expect(jsonLdTypes(jsonLdNodes($recipe)))->toBe(['Organization', 'WebSite', 'WebPage', 'BreadcrumbList']);

    jsonLdNewRequest();

    expect(jsonLdTypes(jsonLdNodes($faq)))->toBe(['Organization', 'WebSite', 'FAQPage', 'BreadcrumbList']);

    jsonLdNewRequest();

    expect(jsonLdTypes(jsonLdNodes($page)))->toBe(['Organization', 'WebSite', 'WebPage', 'BreadcrumbList']);
});

it('publishes authors only when the entry type does, and never their username', function () {
    $named = User::find()->id(UserModel::factory()->create(['fullName' => 'Ann Author'])->id)->one();
    $unnamed = UserModel::factory()->create(['fullName' => null, 'firstName' => null, 'lastName' => null, 'username' => 'jane@example.com']);
    $unpublished = jsonLdEntry('unpublished');
    $unpublished->setAuthors([$named]);
    $published = jsonLdEntry('published', ['authors' => true]);
    $published->setAuthors([$named, User::find()->id($unnamed->id)->one()]);

    $unpublishedNodes = jsonLdNodes($unpublished);
    jsonLdNewRequest();
    $publishedNodes = jsonLdNodes($published);

    expect(jsonLdTypes($unpublishedNodes))->toBe(['Organization', 'WebSite', 'WebPage', 'BreadcrumbList', 'Article'])
        ->and($unpublishedNodes[4])->not->toHaveKey('author')
        ->and(Json::encode($unpublishedNodes))->not->toContain('Ann Author')
        ->and(jsonLdTypes($publishedNodes))->toBe(['Organization', 'WebSite', 'WebPage', 'BreadcrumbList', 'Article', 'Person'])
        ->and($publishedNodes[4]['author'])->toBe([['@id' => "https://localhost/#/schema/person/$named->uid"]])
        ->and(Json::encode($publishedNodes))->not->toContain('jane@example.com');
});

it('adds the graph to a Twig page’s head and escapes a title that would end the script', function () {
    jsonLdTemplates(['_layout.twig' => JSON_LD_LAYOUT, 'post.twig' => '{% extends "_layout" %}']);
    $entry = jsonLdEntry('post', template: 'post');
    $title = 'Tips </script><script>alert(1)</script>';
    Elements::saveElement(tap($entry, fn (Entry $entry) => $entry->title = $title));

    $html = $this->get('/post')->assertOk()->getContent();
    [$head] = explode('</head>', $html, 2);
    preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);

    expect(preg_match_all('/ld\+json/', $html))->toBe(1)
        ->and($head)->toContain('application/ld+json')
        ->and($html)->not->toContain('<script>alert(1)')
        ->and(Json::decode($matches[1])['@graph'][4]['headline'])->toBe($title);
});

it('applies template changes after SchemaGraphResolving listeners, and prints no script after disable()', function () {
    jsonLdTemplates([
        '_layout.twig' => JSON_LD_LAYOUT,
        'removed.twig' => '{% extends "_layout" %}{% do jsonLd.remove("FAQPage") %}',
        'disabled.twig' => '{% extends "_layout" %}{% do jsonLd.disable() %}',
        'merged.twig' => '{% extends "_layout" %}{% do jsonLd.merge("FAQPage", {name: null, about: "Pancakes"}) %}',
    ]);
    Event::listen(fn (SchemaGraphResolving $event) => $event->graph->add(['@type' => 'FAQPage', 'name' => 'Questions']));

    $disabled = $this->get('/disabled')->assertOk()->getContent();
    jsonLdNewRequest();
    $merged = $this->get('/merged')->assertOk()->getContent();
    jsonLdNewRequest();
    $removed = $this->get('/removed')->assertOk()->getContent();

    expect($removed)->toContain('"@type":"WebPage"')
        ->and($removed)->not->toContain('FAQPage')
        ->and($disabled)->not->toContain('ld+json')
        ->and($merged)->toContain('{"@type":"FAQPage","about":"Pancakes"}');
});

it('replays jsonLd calls from a cached block on a cache hit', function () {
    $entry = jsonLdEntry('chosen');
    jsonLdTemplates([
        '_layout.twig' => JSON_LD_LAYOUT,
        'first.twig' => '{% extends "_layout" %}{% block body %}{% cache globally using key "json-ld-block" %}{% do jsonLd.use(craft.entries.id('.$entry->id.').one()) %}{% do jsonLd.add({"@type": "FAQPage", name: "Questions"}) %}{% do jsonLd.remove("WebSite") %}{% do jsonLd.merge("webpage", {genre: "Help"}) %}First{% endcache %}{% endblock %}',
        'second.twig' => '{% extends "_layout" %}{% block body %}{% cache globally using key "json-ld-block" %}Second{% endcache %}{% endblock %}',
    ]);

    $first = $this->get('/first')->assertOk()->getContent();
    jsonLdNewRequest();
    $second = $this->get('/second')->assertOk()->getContent();

    foreach ([$first, $second] as $html) {
        expect(preg_match_all('/"@type":"FAQPage"/', $html))->toBe(1)
            ->and($html)->not->toContain('"@type":"WebSite"')
            ->and($html)->toContain('"genre":"Help"')
            ->and($html)->toContain('"@type":"Article","@id":"'.$entry->getUrl().'#article"');
    }

    expect($second)->not->toContain('Second');
});

it('gives a template route a WebPage at the site’s URL, whatever host the request used', function () {
    jsonLdTemplates(['_layout.twig' => JSON_LD_LAYOUT, 'about.twig' => '{% extends "_layout" %}']);

    $about = $this->get('/about')->assertOk()->getContent();
    $otherHost = $this->get('http://other.example/about')->assertOk()->getContent();

    expect($about)->toContain('"@type":"WebPage","@id":"https://localhost/about"')
        ->and($otherHost)->toContain('"@type":"WebPage","@id":"https://localhost/about"')
        ->and($otherHost)->not->toContain('other.example');
});

it('prints the script once in the <head> of Twig pages and Blade pages with @craftHead, with Vite’s nonce', function () {
    jsonLdTemplates([
        '_layout.twig' => JSON_LD_LAYOUT,
        'plain.twig' => '{% extends "_layout" %}',
        'head.blade.php' => '<html><head>@craftHead</head><body></body></html>',
        'without.blade.php' => '<html><head></head><body></body></html>',
    ]);

    [$twigHead] = explode('</head>', $this->get('/plain')->assertOk()->getContent(), 2);
    [$bladeHead] = explode('</head>', $this->get('/head')->assertOk()->getContent(), 2);
    $without = $this->get('/without')->assertOk()->getContent();
    jsonLdNewRequest();
    Vite::useCspNonce('from-vite');
    $vite = $this->get('/plain')->assertOk()->getContent();

    expect(preg_match_all('/<script type="application\/ld\+json">/', $twigHead))->toBe(1)
        ->and(preg_match_all('/ld\+json/', $bladeHead))->toBe(1)
        ->and($without)->not->toContain('ld+json')
        ->and($vite)->toContain('<script type="application/ld+json" nonce="from-vite">');
});

it('gives an error page at an entry’s URL no JSON-LD', function () {
    jsonLdTemplates([
        '_layout.twig' => JSON_LD_LAYOUT,
        'post.twig' => '{% exit 404 %}',
        'errors/404.twig' => '{% extends "_layout" %}',
    ]);
    jsonLdEntry('post', template: 'post');

    $html = $this->get('/post')->assertNotFound()->getContent();

    expect($html)->not->toContain('ld+json');
});
