<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Data\EagerLoadPlan;
use CraftCms\Cms\Element\Events\ElementsEagerLoading;
use CraftCms\Cms\Element\Exporters\Expanded;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\LinkTypes;
use CraftCms\Cms\Field\LinkTypes\BaseElementLinkType;
use CraftCms\Cms\Field\LinkTypes\Entry as EntryLinkType;
use CraftCms\Cms\Field\LinkTypes\Url;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * @param  list<array<string, string>>  $values
 * @return list<int>
 */
function linkOwnerIds(array $values): array
{
    $first = EntryModel::factory()
        ->withField('link', Link::class, ['types' => ['entry', 'url']], value: $values[0])
        ->createElementWithFields()
        ->element;
    $ids = [$first->id];

    foreach (array_slice($values, 1) as $value) {
        $owner = Elements::duplicateElement($first);
        $owner->setFieldValue('link', $value);
        Elements::saveElement($owner);
        $ids[] = $owner->id;
    }

    BaseElementLinkType::forgetFetchedElements();

    return $ids;
}

function entryLink(Entry $target): array
{
    return ['type' => 'entry', 'value' => "{entry:$target->id@$target->siteId:url}"];
}

it('loads the linked elements of all queried elements together', function (): void {
    [$live, $disabled, $deleted] = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    $disabled->enabled = false;
    Elements::saveElement($disabled);
    $ids = linkOwnerIds([entryLink($live), entryLink($disabled), ['type' => 'url', 'value' => 'https://example.com'], entryLink($deleted)]);
    Elements::deleteElement($deleted, true);
    $links = Entry::find()->id($ids)->fixedOrder()->all();

    expect($links[0]->link->getElement()->id)->toBe($live->id);

    DB::enableQueryLog();

    expect($links[1]->link->getElement()->id)->toBe($disabled->id)
        ->and($links[1]->link->getUrl(anyStatus: false))->toBe('')
        ->and((string) $links[2]->link)->toBe('https://example.com')
        ->and($links[3]->link->getElement())->toBeNull()
        ->and($links[3]->link->getUrl())->toBe('')
        ->and($links[0]->link->getLabel())->toBe($live->title)
        ->and(DB::getQueryLog())->toBe([]);
});

it('eager-loads linked elements and their nested elements with()', function (): void {
    $targets = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    $ids = linkOwnerIds(array_map(entryLink(...), $targets));
    $owners = Entry::find()->id($ids)->fixedOrder()->with(['link.authors'])->all();

    DB::enableQueryLog();

    expect($owners[0]->link)->toBeInstanceOf(LinkData::class)
        ->and(array_map(fn (Entry $owner) => $owner->link->getElement()->id, $owners))->toBe(array_column($targets, 'id'))
        ->and(array_map(fn (Entry $owner) => $owner->link->getUrl(), $owners))->toBe(array_map(fn (Entry $target) => $target->getUrl() ?? '', $targets))
        ->and($owners[1]->link->getElement()->getAuthors())->toBe([])
        ->and(DB::getQueryLog())->toBe([]);
});

it('eager-loads links to specific and current sites together', function (): void {
    $targets = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    $ids = linkOwnerIds([entryLink($targets[0]), ['type' => 'entry', 'value' => "{entry:{$targets[1]->id}:url}"]]);
    $owners = Entry::find()->id($ids)->fixedOrder()->with(['link'])->all();

    DB::enableQueryLog();

    expect(array_map(fn (Entry $owner) => $owner->link->getElement()?->id, $owners))->toBe(array_column($targets, 'id'))
        ->and(DB::getQueryLog())->toBe([]);
});

it('only loads the links of the same field together', function (): void {
    $targets = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    $ids = [
        ...linkOwnerIds([entryLink($targets[0]), entryLink($targets[0])]),
        ...linkOwnerIds([entryLink($targets[1]), entryLink($targets[1])]),
    ];
    $owners = Entry::find()->id($ids)->fixedOrder()->all();

    expect($owners[0]->link->getElement()->id)->toBe($targets[0]->id)
        ->and($owners[2]->link->getElement()?->id)->toBe($targets[1]->id);
});

it('leaves links alone when eager-loading plans could load other elements', function (): void {
    $target = EntryModel::factory()->createElement();
    $ids = linkOwnerIds([entryLink($target), entryLink($target)]);
    $filtered = Entry::find()->id($ids)->with([['link', ['slug' => 'not-a-target']]])->all();

    expect($filtered[0]->link->getElement()->id)->toBe($target->id);
});

it('gets the linked elements under an alias', function (): void {
    $target = EntryModel::factory()->createElement();
    $ids = linkOwnerIds([entryLink($target), ['type' => 'url', 'value' => 'https://example.com']]);
    $owners = Entry::find()->id($ids)->fixedOrder()->with(['link as linkedEntry'])->all();

    expect(array_map(fn (Entry $owner) => $owner->linkedEntry->ids()->all(), $owners))->toBe([[$target->id], []])
        ->and($owners[0]->link)->toBeInstanceOf(LinkData::class);
});

it('counts the linked elements', function (): void {
    $ids = linkOwnerIds([entryLink(EntryModel::factory()->createElement()), ['type' => 'url', 'value' => 'https://example.com']]);
    $owners = Entry::find()->id($ids)->fixedOrder()->with([['link', ['count' => true]]])->all();

    expect(array_map(fn (Entry $owner) => $owner->getEagerLoadedElementCount('link'), $owners))->toBe([1, 0])
        ->and($owners[0]->link)->toBeInstanceOf(LinkData::class);
});

it('leaves links alone for plans limited to some sites', function (): void {
    $site = Site::factory()->create();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($site)->create();
    $targets = [
        EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(),
        EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(),
    ];
    array_walk($targets, Elements::saveElement(...));
    $ids = linkOwnerIds([
        ['type' => 'entry', 'value' => "{entry:{$targets[0]->id}@$site->id:url}"],
        ['type' => 'entry', 'value' => "{entry:{$targets[1]->id}:url}"],
    ]);
    $owners = Entry::find()->id($ids)->fixedOrder()->with([new EagerLoadPlan(handle: 'link', alias: 'link', siteIds: [$site->id])])->all();

    DB::enableQueryLog();

    expect($owners[0]->link->getElement()->id)->toBe($targets[0]->id)
        ->and(DB::getQueryLog())->not->toBe([])
        ->and($owners[1]->link->getElement()->siteId)->toBe($targets[1]->siteId);
});

it('serializes links that haven’t been read', function (): void {
    $target = EntryModel::factory()->createElement();
    $ids = linkOwnerIds([entryLink($target), entryLink($target)]);
    $link = Entry::find()->id($ids)->fixedOrder()->all()[0]->link;
    $serialized = serialize($link);

    expect($serialized)->not->toContain('Closure')
        ->and(unserialize($serialized)->getElement()->id)->toBe($target->id);
});

it('serializes links that have been read without their element', function (): void {
    $target = EntryModel::factory()->createElement();
    $ids = linkOwnerIds([entryLink($target), entryLink($target)]);
    $link = Entry::find()->id($ids)->fixedOrder()->with(['link'])->all()[0]->link;
    $link->getElement();
    $serialized = serialize($link);

    expect($serialized)->not->toContain(sprintf('O:%d:"%s"', strlen(Entry::class), Entry::class))
        ->and(unserialize($serialized)->getElement()->id)->toBe($target->id);
});

it('restores serialized links', function (): void {
    $link = new LinkData('https://example.com', new Url);
    $link->target = '_blank';
    $restored = unserialize(serialize($link));

    expect($restored->getValue())->toBe('https://example.com')
        ->and($restored->getType())->toBe('url')
        ->and($restored->target)->toBe('_blank');
});

it('keeps the private properties of LinkData subclasses when serialized', function (): void {
    $link = new NotedLinkData('https://example.com', new Url);
    $link->setNote('Kept');

    expect(unserialize(serialize($link))->note())->toBe('Kept');
});

it('eager-loads every field that shares a handle', function (): void {
    $target = EntryModel::factory()->createElement();
    $linkOwner = EntryModel::factory()
        ->withField('related', Link::class, ['types' => ['entry', 'url']], value: ['type' => 'url', 'value' => 'https://example.com'])
        ->createElementWithFields()
        ->element;
    $entriesOwner = EntryModel::factory()
        ->withField('related', Entries::class, value: [$target->id])
        ->createElementWithFields()
        ->element;
    $owners = Entry::find()->id([$linkOwner->id, $entriesOwner->id])->fixedOrder()->with(['related'])->all();

    expect(array_map(fn (Entry $entry) => $entry->id, $owners[1]->getEagerLoadedElements('related')?->all() ?? []))->toBe([$target->id]);
});

it('lets every field that shares a handle fetch its own value when one skips eager-loading', function (): void {
    $targets = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    $skippingOwner = EntryModel::factory()
        ->withField('related', SkippingEntries::class, value: [$targets[0]->id])
        ->createElementWithFields()
        ->element;
    $entriesOwner = EntryModel::factory()
        ->withField('related', Entries::class, value: [$targets[1]->id])
        ->createElementWithFields()
        ->element;
    $owners = Entry::find()->id([$skippingOwner->id, $entriesOwner->id])->fixedOrder()->with(['related'])->all();

    expect(array_map(fn (Entry $owner) => $owner->getFieldValue('related')->ids(), $owners))->toBe([[$targets[0]->id], [$targets[1]->id]]);
});

it('eager-loads every relation field that shares a handle', function (): void {
    $targets = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    $owners = [
        EntryModel::factory()->withField('related', Entries::class, value: [$targets[0]->id])->createElementWithFields()->element,
        EntryModel::factory()->withField('related', Entries::class, value: [$targets[1]->id])->createElementWithFields()->element,
    ];
    $owners = Entry::find()->id(array_column($owners, 'id'))->fixedOrder()->with(['related'])->all();

    expect(array_map(fn (Entry $owner) => $owner->getEagerLoadedElements('related')?->ids()->all(), $owners))->toBe([[$targets[0]->id], [$targets[1]->id]]);
});

it('frees source elements once their links have been read', function (array $with): void {
    $targets = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    $ids = linkOwnerIds(array_map(entryLink(...), $targets));
    $owners = Entry::find()->id($ids)->with($with)->all();
    foreach ($owners as $owner) {
        $owner->getFieldValue('link')->getUrl();
    }
    $source = WeakReference::create($owners[0]);
    unset($owners, $owner);

    gc_collect_cycles();

    expect($source->get())->toBeNull();
})->with([
    'lazily loaded' => [[]],
    'eager-loaded' => [['link']],
]);

it('collects the query tags of a previously missing link without fetching it again', function (): void {
    $target = EntryModel::factory()->createElement();
    $value = entryLink($target)['value'];
    Elements::deleteElement($target);
    $type = new EntryLinkType;
    expect($type->element($value))->toBeNull();

    DB::enableQueryLog();
    $dependencies = app(CacheDependencyCollector::class)->start();
    $element = $type->element($value);
    app(CacheDependencyCollector::class)->stop($dependencies);

    expect($element)->toBeNull()
        ->and($dependencies->getTags())->toContain("element::$target->id")
        ->and(DB::getQueryLog())->toBe([]);
});

it('collects each cache block’s linked element', function (array $with): void {
    $targets = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    $ids = linkOwnerIds(array_map(entryLink(...), $targets));
    $owners = Entry::find()->id($ids)->fixedOrder()->with($with)->all();
    $collected = [];

    foreach ($owners as $i => $owner) {
        // Read one link instance several times, as a template does when it keeps the link in a variable
        $link = $owner->link;

        foreach ([fn (LinkData $link) => $link->getUrl(), fn (LinkData $link) => $link->getUrl(), fn (LinkData $link) => $link->getElement()] as $read) {
            $dependencies = app(CacheDependencyCollector::class)->start();
            $read($link);
            app(CacheDependencyCollector::class)->stop($dependencies);
            $collected[] = in_array("element::{$targets[$i]->id}", $dependencies->getTags(), true);
        }
    }

    expect($collected)->toBe(array_fill(0, 9, true));
})->with([
    'lazily loaded' => [[]],
    'eager-loaded' => [['link']],
]);

it('loads the other links when one has an unknown link type', function (): void {
    $target = EntryModel::factory()->createElement();
    [$validId, $invalidId] = linkOwnerIds([entryLink($target), ['type' => 'url', 'value' => 'https://example.com']]);
    $content = DB::table(Table::ELEMENTS_SITES)->where('elementId', $invalidId)->value('content');
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $invalidId)->update([
        'content' => preg_replace('/"type":\s*"url"/', '"type":"removedPlugin"', (string) $content),
    ]);
    $owners = Entry::find()->id([$validId, $invalidId])->fixedOrder()->all();

    expect($owners[0]->link->getElement()?->id)->toBe($target->id)
        ->and($owners[1]->link->getUrl())->toBe('');
});

it('keeps fetched elements apart per link type', function (): void {
    $target = EntryModel::factory()->createElement();
    $value = "{entry:$target->id@$target->siteId:url}";
    $ids = linkOwnerIds([['type' => 'entry', 'value' => $value], ['type' => 'entry', 'value' => $value]]);
    Entry::find()->id($ids)->with(['link'])->all();

    expect(new SlugScopedEntryLinkType()->element($value))->toBeNull();
});

it('leaves link types with their own element query to them', function (): void {
    app(LinkTypes::class)->register(SlugScopedEntryLinkType::class);
    $target = EntryModel::factory()->createElement();
    $owner = EntryModel::factory()
        ->withField('link', Link::class, ['types' => ['slugScopedEntry']], value: ['type' => 'slugScopedEntry', 'value' => "{entry:$target->id@$target->siteId:url}"])
        ->createElementWithFields()
        ->element;
    BaseElementLinkType::forgetFetchedElements();

    expect(Entry::find()->id($owner->id)->with(['link'])->one()->link->getElement())->toBeNull();

    app(LinkTypes::class)->remove(SlugScopedEntryLinkType::class);
});

it('loads the other links’ elements when a link is first read', function (Closure $read): void {
    $targets = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    $ids = linkOwnerIds(array_map(entryLink(...), $targets));
    $owners = Entry::find()->id($ids)->fixedOrder()->all();

    $read($owners[0]->link);
    DB::table(Table::ELEMENTS)->where('id', $targets[1]->id)->delete();

    expect($owners[1]->link->getElement()?->id)->toBe($targets[1]->id);
})->with([
    'getElement()' => [fn (LinkData $link) => $link->getElement()],
    'getUrl()' => [fn (LinkData $link) => $link->getUrl()],
    'getValue()' => [fn (LinkData $link) => $link->getValue()],
    'getLabel()' => [fn (LinkData $link) => $link->getLabel()],
    'getFilename(false)' => [fn (LinkData $link) => $link->getFilename(false)],
]);

it('resolves eager-loaded and lazily loaded links to the same site', function (array $with): void {
    $primarySite = Sites::getCurrentSite();
    $site = Site::factory()->create();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($site)->create();
    $multiSiteTarget = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();
    Elements::saveElement($multiSiteTarget);
    $primarySiteTarget = EntryModel::factory()->createElement();
    $ids = linkOwnerIds([
        ['type' => 'entry', 'value' => "{entry:$multiSiteTarget->id@$primarySite->id:url}"],
        ['type' => 'entry', 'value' => "{entry:$multiSiteTarget->id@$site->id:url}"],
        ['type' => 'entry', 'value' => "{entry:$multiSiteTarget->id:url}"],
        ['type' => 'entry', 'value' => "{entry:$primarySiteTarget->id:url}"],
    ]);
    Sites::setCurrentSite($site->id);

    try {
        $owners = Entry::find()->id($ids)->siteId($primarySite->id)->fixedOrder()->with($with)->all();
        $resolved = array_map(function (Entry $owner): array {
            $element = $owner->link->getElement();

            return [$element?->id, $element?->siteId];
        }, $owners);
    } finally {
        Sites::setCurrentSite($primarySite->id);
    }

    expect($resolved)->toBe([
        [$multiSiteTarget->id, $primarySite->id],
        [$multiSiteTarget->id, $site->id],
        [$multiSiteTarget->id, $site->id],
        [$primarySiteTarget->id, $primarySite->id],
    ]);
})->with([
    'lazily loaded' => [[]],
    'eager-loaded' => [['link']],
]);

it('leaves the links of other field layout providers alone', function (): void {
    $targets = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    [$ownerA] = linkOwnerIds([entryLink($targets[0])]);
    [$ownerB] = linkOwnerIds([entryLink($targets[1])]);
    $typeA = Entry::find()->id($ownerA)->one()->getType()->handle;
    $owners = Entry::find()->id([$ownerA, $ownerB])->fixedOrder()->with(["$typeA:link"])->all();

    expect($owners[1]->link->getElement()?->id)->toBe($targets[1]->id)
        ->and(new EntryLinkType()->element(entryLink($targets[1])['value'])?->id)->toBe($targets[1]->id)
        ->and($owners[0]->link->getElement()?->id)->toBe($targets[0]->id);
});

it('keeps the other links’ nested elements when a missing link is read', function (): void {
    $targets = [EntryModel::factory()->createElement(), EntryModel::factory()->createElement()];
    $deleted = EntryModel::factory()->createElement();
    $ids = linkOwnerIds([...array_map(entryLink(...), $targets), entryLink($deleted)]);
    Elements::deleteElement($deleted, true);
    $owners = Entry::find()->id($ids)->fixedOrder()->with(['link.authors'])->all();

    expect($owners[2]->link->getElement())->toBeNull();

    DB::enableQueryLog();

    expect($owners[0]->link->getElement()->getAuthors())->toBe([])
        ->and(DB::getQueryLog())->toBe([]);
});

it('provides eager-loaded links’ reference targets', function (): void {
    $target = EntryModel::factory()->createElement();
    $ids = linkOwnerIds([entryLink($target), entryLink($target)]);
    $owners = Entry::find()->id($ids)->with(['link'])->all();
    $field = $owners[0]->getFieldLayout()->getFieldByHandle('link');
    DB::table(Table::ELEMENTS)->where('id', $target->id)->delete();

    expect($field->getReferenceTargetIds($owners[0]))->toBe([$target->id]);
});

it('localizes eager-loaded links when they propagate to another site', function (): void {
    $site = Site::factory()->create();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->withSites($site)->create();
    $target = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();
    Elements::saveElement($target);
    $first = EntryModel::factory()
        ->withField('link', Link::class, ['types' => ['entry', 'url'], 'translationMethod' => 'site'], value: entryLink($target))
        ->createElementWithFields()
        ->element;
    $second = Elements::duplicateElement($first);
    BaseElementLinkType::forgetFetchedElements();
    $source = Entry::find()->id([$first->id, $second->id])->fixedOrder()->with(['link'])->all()[0];
    $owner = clone $source;
    $owner->siteId = $site->id;
    $owner->propagating = true;
    $owner->propagateAll = true;
    $owner->propagatingFrom = $source;

    $localized = $source->getFieldLayout()->getFieldByHandle('link')->normalizeValue($source->link, $owner);

    expect($localized->serialize()['value'])->toBe("{entry:$target->id@$site->id:url}");
});

it('restores links serialized before eager-loading', function (): void {
    $payload = 'O:32:"CraftCms\Cms\Field\Data\LinkData":13:{s:9:"urlSuffix";N;s:6:"target";s:6:"_blank";s:5:"title";N;s:5:"class";N;s:2:"id";N;s:3:"rel";N;s:9:"ariaLabel";N;s:8:"download";b:0;s:39:"~CraftCms\Cms\Field\Data\LinkData~label";s:7:"Example";s:42:"~CraftCms\Cms\Field\Data\LinkData~filename";N;s:47:"~CraftCms\Cms\Field\Data\LinkData~elementLoader";N;s:39:"~CraftCms\Cms\Field\Data\LinkData~value";s:19:"https://example.com";s:42:"~CraftCms\Cms\Field\Data\LinkData~linkType";O:32:"CraftCms\Cms\Field\LinkTypes\Url":4:{s:41:"~CraftCms\Cms\Component\Component~_errors";N;s:21:"allowRootRelativeUrls";b:0;s:12:"allowAnchors";b:0;s:18:"allowCustomSchemes";b:0;}}';
    $link = unserialize(str_replace('~', "\0", $payload));

    expect($link)->toBeInstanceOf(LinkData::class)
        ->and($link->getValue())->toBe('https://example.com')
        ->and($link->getType())->toBe('url')
        ->and($link->getLabel())->toBe('Example')
        ->and($link->target)->toBe('_blank');
});

it('doesn’t eager-load linked elements for expanded exports', function (): void {
    $target = EntryModel::factory()->createElement();
    $ids = linkOwnerIds([entryLink($target), ['type' => 'url', 'value' => 'https://example.com']]);
    $handles = [];
    Event::listen(ElementsEagerLoading::class, function (ElementsEagerLoading $event) use (&$handles): void {
        array_push($handles, ...array_map(fn (EagerLoadPlan $plan) => $plan->handle, $event->with));
    });

    $data = new Expanded()->export(Entry::find()->id($ids)->fixedOrder());

    expect($handles)->not->toContain('link')
        ->and(array_map(fn (array $row) => $row['link']['value'], $data))->toBe([entryLink($target)['value'], 'https://example.com']);
});

class SlugScopedEntryLinkType extends EntryLinkType
{
    public static function id(): string
    {
        return 'slugScopedEntry';
    }

    protected static function referencedElementsQuery(array $ids, ?int $siteId): ElementQueryInterface
    {
        return parent::referencedElementsQuery($ids, $siteId)->slug('not-a-target');
    }
}

class NotedLinkData extends LinkData
{
    private string $note = '';

    public function setNote(string $note): void
    {
        $this->note = $note;
    }

    public function note(): string
    {
        return $this->note;
    }
}

class SkippingEntries extends Entries
{
    public function getEagerLoadingMap(array $sourceElements): array|null|false
    {
        return null;
    }
}
