<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use function CraftCms\Cms\renderObjectTemplate;
use function CraftCms\Cms\renderString;
use function Pest\Laravel\actingAs;

class TestFeatureElementHelperElement extends Element
{
    public ?string $uriFormat = null;

    #[Override]
    public static function displayName(): string
    {
        return 'Test Element';
    }

    #[Override]
    public function getUriFormat(): ?string
    {
        return $this->uriFormat;
    }
}

class TestFeatureOutdatedElement extends Element
{
    public ?Element $canonical = null;

    #[Override]
    public static function displayName(): string
    {
        return 'Test Outdated Element';
    }

    #[Override]
    public function getCanonical(bool $anySite = false): Element
    {
        return $this->canonical ?? $this;
    }
}

beforeEach(function (): void {
    actingAs(User::findOne());
});

function createElementHelperElement(array $attributes = []): TestFeatureElementHelperElement
{
    $element = new TestFeatureElementHelperElement;
    $element->siteId = Site::first()->id;

    foreach ($attributes as $key => $value) {
        $element->{$key} = $value;
    }

    return $element;
}

test('sets unique uri', function (array $expected, array $attributes): void {
    $entry = createElementHelperElement($attributes);

    ElementHelper::setUniqueUri($entry);

    foreach ($expected as $key => $value) {
        expect($entry->{$key})->toBe($value);
    }
})->with([
    [['uri' => null], ['uriFormat' => null]],
    [['uri' => null], ['uriFormat' => '']],
    [['uri' => 'craft'], ['uriFormat' => '{slug}', 'slug' => 'craft']],
    [['uri' => 'test'], ['uriFormat' => 'test/{slug}']],
    [['uri' => 'test/test'], ['uriFormat' => 'test/{slug}', 'slug' => 'test']],
    [['uri' => 'test/tes.!@#$%^&*()_t'], ['uriFormat' => 'test/{slug}', 'slug' => 'tes.!@#$%^&*()_t']],
    [['uri' => 'different-uri/With--URL--1'], ['uriFormat' => 'different-uri/{slug}', 'slug' => 'With--URL--1']],
]);

test('set unique uri increments slug when uri already exists', function (): void {
    $existingElementId = Entry::factory()->create()->id;

    DB::table('elements_sites')
        ->where('elementId', $existingElementId)
        ->where('siteId', Site::first()->id)
        ->update([
            'slug' => 'With--URL--1',
            'uri' => 'some-uri/With--URL--1',
            'title' => 'Existing',
            'enabled' => true,
            'dateUpdated' => now(),
        ]);

    $entry = createElementHelperElement([
        'uriFormat' => 'some-uri/{slug}',
        'slug' => 'With--URL--1',
    ]);

    ElementHelper::setUniqueUri($entry);

    expect($entry->uri)->toBe('some-uri/With--URL--1-2');
});

test('set unique uri respects max slug increment', function (): void {
    Cms::config()->slugs->maxIncrement = 0;

    $entry = createElementHelperElement([
        'uriFormat' => 'test/{slug}',
    ]);

    expect(fn () => ElementHelper::setUniqueUri($entry))->toThrow(OperationAbortedException::class);
});

test('set unique uri trims long slugs instead of failing', function (): void {
    $entry = createElementHelperElement([
        'uriFormat' => 'test/{slug}',
        'slug' => 'asdsadsadaasdasdadssssssssssssssssssssssssssssssssssssssssssssssadsasdsdaadsadsasddasadsdasasasdsadsadaasdasdadssssssssssssssssssssssssssssssssssssssssssssssadsasdsdaadsadsasddasadsdasasasdsadsadaasdasdadsssssssssssssssssssssssssssssssssssssssss22ssss',
    ]);

    ElementHelper::setUniqueUri($entry);

    expect($entry->uri)->toStartWith('test/')->and(mb_strlen((string) $entry->uri))->toBeLessThanOrEqual(255);
});

test('set unique uri renders dates in the system time zone, not the user’s preferred one', function (): void {
    Cms::config()->timezone = 'America/Los_Angeles';
    Cms::setDefaultTimezone();
    Cms::config()->routing->cpTrigger = 'admin';
    app()->instance('request', Request::create('/admin'));
    Users::saveUserPreferences(User::findOne(), ['timeZone' => 'Pacific/Kiritimati']);

    expect(Cms::timezone())->toBe('Pacific/Kiritimati');

    $element = createElementHelperElement([
        'uriFormat' => 'news/{dateCreated|date("Y/m/d")}/{dateCreated|atom|slice(0, 10)}/{slug}',
        'slug' => 'launch',
        'dateCreated' => new DateTime('1995-12-10 13:37'),
    ]);

    ElementHelper::setUniqueUri($element);

    expect($element->uri)->toBe('news/1995/12/10/1995-12-10/launch')
        ->and(Cms::timezone())->toBe('Pacific/Kiritimati')
        ->and(renderObjectTemplate('{dateCreated|atom|slice(0, 10)}', $element))->toBe('1995-12-11')
        ->and(renderString('{{ date|atom|slice(0, 10) }}', ['date' => $element->dateCreated]))->toBe('1995-12-11');
});

test('returns site statuses for unsaved enabled element', function (): void {
    $entry = Entry::factory()->createElement();
    $entry->id = null;
    $entry->enabled = true;
    $entry->setEnabledForSite(true);

    expect(ElementHelper::siteStatusesForElement($entry))->each->toBeTrue();
});

test('returns each site status for a saved element', function (): void {
    $primarySite = Site::firstOrFail();
    $secondarySite = Site::factory()->create();
    $entry = Entry::factory()
        ->forSection(Section::factory()->withSites($secondarySite)->create())
        ->createElement();

    $entry->setEnabledForSite([
        $primarySite->id => true,
        $secondarySite->id => false,
    ]);
    Elements::saveElement($entry);

    $statuses = ElementHelper::siteStatusesForElement($entry);

    expect($statuses[$primarySite->id])->toBeTrue()
        ->and($statuses[$secondarySite->id])->toBeFalse();
});

test('detects drafts revisions and outdated derivatives', function (): void {
    $entry = Entry::factory()->createElement();
    $draft = app(Drafts::class)->createDraft($entry);
    $revisionId = app(Revisions::class)->createRevision($entry);
    $revision = Elements::getElementById($revisionId, EntryElement::class, $entry->siteId);

    $canonical = new TestFeatureOutdatedElement;
    $canonical->id = 999;
    $canonical->dateUpdated = now();

    $derivative = new TestFeatureOutdatedElement;
    $derivative->id = 1000;
    $derivative->setCanonicalId($canonical->id);
    $derivative->canonical = $canonical;
    $derivative->dateCreated = now()->subDay();
    $derivative->dateLastMerged = now()->subDays(2);

    expect(ElementHelper::isDraft($draft))->toBeTrue()
        ->and(ElementHelper::isRevision($revision))->toBeTrue()
        ->and(ElementHelper::isDraftOrRevision($draft))->toBeTrue()
        ->and(ElementHelper::isDraftOrRevision($revision))->toBeTrue()
        ->and(ElementHelper::isOutdated($derivative))->toBeTrue();
});

test('builds editor and revisions urls', function (): void {
    $entry = Entry::factory()->createElement(['slug' => 'my-entry']);

    expect(ElementHelper::elementEditorUrl($entry, false))->toContain('/edit/'.$entry->getCanonicalId().'-my-entry')
        ->and(ElementHelper::elementRevisionsUrl($entry))->toContain('/revisions/'.$entry->getCanonicalId().'-my-entry')
        ->and(ElementHelper::postEditUrl($entry))->toBeString();
});

test('detects multisite elements', function (): void {
    $secondarySite = Site::factory()->create();

    $multiSiteEntry = Entry::factory()
        ->forSection(Section::factory()->withSites($secondarySite)->create())
        ->enabledForSites($secondarySite)
        ->createElement();
    $singleSiteEntry = Entry::factory()
        ->forSection(Section::factory()->create())
        ->createElement();

    expect(ElementHelper::isMultiSite($multiSiteEntry))->toBeTrue()
        ->and(ElementHelper::isMultiSite($singleSiteEntry))->toBeFalse();
});

it('checks a nested element against its owner’s canonical element in another site', function (): void {
    $canonical = Entry::factory()->createElement();
    $otherSite = Site::factory()->create();

    $derivative = new EntryElement([
        'id' => $canonical->id + 1000,
        'siteId' => $otherSite->id,
        'sectionId' => $canonical->sectionId,
        'typeId' => $canonical->typeId,
    ]);
    $derivative->setCanonicalId($canonical->id);

    $nested = new EntryElement;
    $nested->setPrimaryOwnerId($derivative->id);
    expect(ElementHelper::belongsToCanonicalOwner($nested, $derivative))->toBeFalse();

    $nested->setPrimaryOwnerId($canonical->id);
    expect(ElementHelper::belongsToCanonicalOwner($nested, $derivative))->toBeTrue();
});
