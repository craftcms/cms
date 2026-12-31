<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\OpenGraph\Events\OpenGraphTagsRendering;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->templates = sys_get_temp_dir().'/open-graph-'.uniqid();
    File::ensureDirectoryExists($this->templates);
    TemplateMode::set(TemplateMode::Site);
    Aliases::set('@templates', $this->templates);
    app(TemplateRoots::class)->register(TemplateMode::Site, '', $this->templates);
});

afterEach(function () {
    File::deleteDirectory($this->templates);
});

const OG_LAYOUT = '<!DOCTYPE html><html><head><meta charset="utf-8">{% block head %}{% endblock %}</head><body>{% block body %}{% endblock %}</body></html>';

/**
 * @param  array<string, string>  $templates
 */
function ogTemplates(array $templates): void
{
    foreach ($templates as $path => $source) {
        File::put(test()->templates.'/'.$path, $source);
    }
}

/**
 * Returns the `<head>` tags with a property or name, as `property => [contents]`, in order.
 *
 * @return array<string, list<string>>
 */
function ogHeadTags(string $html): array
{
    [$head] = explode('</head>', $html, 2);
    preg_match_all('/<meta (?:property|name)="([^"]+)" content="([^"]*)">/', $head, $matches, PREG_SET_ORDER);
    $tags = [];

    foreach ($matches as [, $property, $content]) {
        $tags[$property][] = html_entity_decode($content, ENT_QUOTES | ENT_HTML5);
    }

    return $tags;
}

/**
 * Creates a 1200×800 image asset on a volume whose root-relative URL is `/uploads`, or without public URLs.
 */
function ogImage(bool $public = true): Asset
{
    config()->set('filesystems.disks.og-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/open-graph'),
        'url' => '/uploads',
    ]);
    $volume = Volume::factory()->create(['disk' => 'og-disk', 'hasUrls' => $public]);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);

    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'share.jpg',
        'kind' => 'image',
        'width' => 1200,
        'height' => 800,
    ]);
    $asset->getVolume()->sourceDisk()->put($asset->getPath(), file_get_contents(dirname(__DIR__, 2).'/_data/assets/files/background.jpg'));
    $asset->alt = 'A "quoted" alt';
    Elements::saveElement($asset);

    return $asset;
}

/**
 * Requests a page as a new request would, without the page state of earlier ones.
 */
function ogGet(string $uri): string
{
    app()->forgetScopedInstances();
    Facade::clearResolvedInstances();

    return test()->get($uri)->assertOk()->getContent();
}

function ogEntry(string $uri, ?string $template = null): Entry
{
    $section = Section::factory()->create();
    $section->siteSettings()->update(['hasUrls' => true, 'uriFormat' => '{slug}', 'template' => $template]);
    Sections::refreshSections();
    $model = EntryModel::factory()->forSection($section)->create();
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $model->id)->update(['uri' => $uri, 'slug' => $uri]);

    return Entry::find()->id($model->id)->one();
}

it('prints nothing until a template sets a tag, then fills in the page’s defaults', function () {
    ogTemplates([
        '_layout.twig' => OG_LAYOUT,
        'plain.twig' => '{% extends "_layout" %}',
        'post.twig' => '{% extends "_layout" %}{% block body %}{% do og.set({title: "Tips & \"tricks\"", twitter: {site: "@craftcms"}}) %}{% endblock %}',
    ]);
    $entry = ogEntry('post', 'post');
    $site = Sites::getCurrentSite();

    $plain = ogGet('/plain');
    $tags = ogHeadTags(ogGet('/post'));

    expect($plain)->not->toContain('og:')
        ->and($tags)->toBe([
            'og:type' => ['website'],
            'og:title' => ['Tips & "tricks"'],
            'og:url' => [$entry->getUrl()],
            'og:site_name' => [$site->getName()],
            'og:locale' => [str_replace('-', '_', $site->getLanguage())],
            'twitter:card' => ['summary'],
            'twitter:site' => ['@craftcms'],
        ]);
});

it('gives asset images an absolute, transformed URL with their size, type and alt, and a large X card', function () {
    $asset = ogImage();
    ogTemplates([
        '_layout.twig' => OG_LAYOUT,
        'default.twig' => '{% extends "_layout" %}{% block body %}{% do og.set({image: craft.assets.id('.$asset->id.').one()}) %}{% endblock %}',
        'original.twig' => '{% extends "_layout" %}{% block body %}{% do og.set({image: {asset: craft.assets.id('.$asset->id.').one(), transform: false}}) %}{% endblock %}',
    ]);
    $baseUrl = rtrim(Sites::getCurrentSite()->getBaseUrl(), '/');

    $default = ogHeadTags(ogGet('/default'));
    $original = ogHeadTags(ogGet('/original'));

    expect($default['og:image'][0])->toStartWith($baseUrl.'/')
        ->and($default['og:image'][0])->not->toContain('/actions/')
        ->and($default)->toMatchArray([
            'og:image:type' => ['image/jpeg'],
            'og:image:width' => ['1200'],
            'og:image:height' => ['630'],
            'og:image:alt' => ['A "quoted" alt'],
            'twitter:card' => ['summary_large_image'],
        ])
        ->and($original)->toMatchArray([
            'og:image' => [$baseUrl.'/uploads/share.jpg'],
            'og:image:width' => ['1200'],
            'og:image:height' => ['800'],
        ]);
});

it('leaves out images without public URLs', function () {
    $asset = ogImage(public: false);
    ogTemplates([
        '_layout.twig' => OG_LAYOUT,
        'private.twig' => '{% extends "_layout" %}{% block body %}{% do og.set({title: "Private", image: craft.assets.id('.$asset->id.').one()}) %}{% endblock %}',
    ]);

    $tags = ogHeadTags(ogGet('/private'));

    expect($tags['og:title'])->toBe(['Private'])
        ->and($tags)->not->toHaveKey('og:image');
});

it('fills tags from the entry type’s mapped fields and its Article schema type', function () {
    $summary = Field::factory()->create(['handle' => 'summary', 'type' => PlainText::class]);
    $shareTitle = Field::factory()->create(['handle' => 'shareTitle', 'type' => PlainText::class]);
    $layout = fn () => FieldLayoutModel::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $summary->uid]),
        new CustomField(config: ['fieldUid' => $shareTitle->uid]),
    ]);
    $article = EntryType::factory()->withFieldLayout($layout())->create(['schema' => [
        'type' => 'TechArticle',
        'properties' => ['headline' => 'shareTitle', 'description' => 'summary'],
    ]]);
    $page = EntryType::factory()->withFieldLayout($layout())->create(['schema' => [
        'type' => 'WebPage',
        'properties' => ['description' => 'summary'],
    ]]);
    $section = Section::factory()->withEntryTypes($article, $page)->create();
    $section->siteSettings()->update(['hasUrls' => true, 'uriFormat' => '{slug}', 'template' => 'entry']);
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();
    ogTemplates(['_layout.twig' => OG_LAYOUT, 'entry.twig' => '{% extends "_layout" %}{% block body %}{% do og.fromElement() %}{% endblock %}']);

    $entries = [];
    foreach (['article' => $article, 'page' => $page] as $slug => $entryType) {
        $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['slug' => $slug, 'title' => ucfirst($slug)]);
        $entry->setFieldValue('summary', '<p>Fluffy &amp; quick</p>');
        $entry->setFieldValue('shareTitle', 'Shared title');
        Elements::saveElement($entry);
        $entries[$slug] = Entry::find()->id($entry->id)->one();
    }

    $articleTags = ogHeadTags(ogGet('/article'));
    $pageTags = ogHeadTags(ogGet('/page'));

    expect($articleTags)->toMatchArray([
        'og:type' => ['article'],
        'og:title' => ['Shared title'],
        'og:description' => ['Fluffy & quick'],
        'og:url' => [$entries['article']->getUrl()],
        'article:published_time' => [$entries['article']->postDate->format(DATE_ATOM)],
    ])
        ->and($pageTags)->toMatchArray([
            'og:type' => ['website'],
            'og:title' => ['Page'],
            'og:description' => ['Fluffy & quick'],
        ])
        ->and($pageTags)->not->toHaveKey('article:published_time');
});

it('replays og calls from a cached block on a cache hit', function () {
    ogTemplates([
        '_layout.twig' => OG_LAYOUT,
        'first.twig' => '{% extends "_layout" %}{% block body %}{% cache globally using key "og-block" %}{% do og.set({title: "Cached", article: {tag: ["a", "b"]}}) %}{% do og.tag("fb:app_id", "123") %}First{% endcache %}{% endblock %}',
        'second.twig' => '{% extends "_layout" %}{% block body %}{% cache globally using key "og-block" %}Second{% endcache %}{% endblock %}',
    ]);

    $first = ogHeadTags(ogGet('/first'));
    $second = ogGet('/second');

    expect(ogHeadTags($second))->toBe([...$first, 'og:url' => [Sites::getCurrentSite()->getBaseUrl().'second']])
        ->and($first)->toMatchArray(['og:title' => ['Cached'], 'article:tag' => ['a', 'b'], 'fb:app_id' => ['123']])
        ->and($second)->toContain('First')->not->toContain('Second');
});

it('prints Blade pages’ tags at @craftHead, and lets listeners change them', function () {
    $set = '@php(\\CraftCms\\Cms\\Support\\Facades\\Og::set(["title" => "Blade", "image" => "/images/share.png"]))';
    ogTemplates([
        'head.blade.php' => '<html><head>@craftHead</head><body>'.$set.'</body></html>',
        'bare.blade.php' => '<html><head></head><body>'.$set.'</body></html>',
    ]);
    Event::listen(OpenGraphTagsRendering::class, function (OpenGraphTagsRendering $event) {
        $event->tags = array_values(array_filter($event->tags, fn (array $tag) => ($tag['name'] ?? null) !== 'twitter:card'));
    });

    $head = ogHeadTags(ogGet('/head'));
    $bare = ogGet('/bare');

    expect($head['og:title'])->toBe(['Blade'])
        ->and($head['og:image'])->toBe([Sites::getCurrentSite()->getBaseUrl().'images/share.png'])
        ->and($head)->not->toHaveKey('twitter:card')
        ->and($bare)->not->toContain('og:');
});
