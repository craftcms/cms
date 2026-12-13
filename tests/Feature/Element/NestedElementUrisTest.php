<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Enums\PropagationMethod;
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
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Support\Facades\DB;

/**
 * Creates a two-site page whose `groups` Matrix field holds a group entry,
 * which holds a leaf entry in its own `leaves` Matrix field. Every level
 * uses a different URI format per site, and nested levels build on `owner.uri`.
 *
 * @return array{page: EntryElement, section: Section, siteA: int, siteB: int}
 */
function createNestedUriPage(): array
{
    $siteA = Sites::getPrimarySite();
    $siteBModel = Site::factory()->create();
    Sites::refreshSites();
    $siteB = Sites::getSiteById($siteBModel->id);

    $leafType = EntryTypeModel::factory()->create(['handle' => 'leaf', 'hasTitleField' => true]);
    $leavesField = Field::factory()->create([
        'handle' => 'leaves',
        'type' => Matrix::class,
        'settings' => [
            'entryTypes' => [$leafType->id],
            'propagationMethod' => PropagationMethod::All->value,
            'siteSettings' => [
                $siteA->uid => ['uriFormat' => '{owner.uri}/leaf-a/{slug}'],
                $siteB->uid => ['uriFormat' => '{owner.uri}/leaf-b/{slug}'],
            ],
        ],
    ]);
    Fields::refreshFields();

    $groupType = EntryTypeModel::factory()->withField($leavesField)->create(['handle' => 'group', 'hasTitleField' => true]);
    $groupsField = Field::factory()->create([
        'handle' => 'groups',
        'type' => Matrix::class,
        'settings' => [
            'entryTypes' => [$groupType->id],
            'propagationMethod' => PropagationMethod::All->value,
            'siteSettings' => [
                $siteA->uid => ['uriFormat' => '{owner.uri}/group-a/{slug}'],
                $siteB->uid => ['uriFormat' => '{owner.uri}/group-b/{slug}'],
            ],
        ],
    ]);
    Fields::refreshFields();

    $pageType = EntryTypeModel::factory()->withField($groupsField)->create(['hasTitleField' => true]);
    EntryTypes::refreshEntryTypes();

    $section = Section::factory()
        ->withEntryTypes($pageType)
        ->withSites($siteBModel)
        ->create([
            'type' => SectionType::Channel,
            'propagationMethod' => PropagationMethod::All,
        ]);
    $section->siteSettings()->where('siteId', $siteA->id)->update(['hasUrls' => true, 'uriFormat' => 'site-a/{slug}']);
    $section->siteSettings()->where('siteId', $siteB->id)->update(['hasUrls' => true, 'uriFormat' => 'site-b/{slug}']);
    Sections::refreshSections();

    $page = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($pageType)
        ->createElement(['title' => 'Page', 'slug' => 'page']);
    $page->setFieldValue('groups', [
        'new1' => [
            'type' => 'group',
            'title' => 'Group',
            'slug' => 'group',
            'fields' => [
                'leaves' => [
                    'new1' => ['type' => 'leaf', 'title' => 'Leaf', 'slug' => 'leaf'],
                ],
            ],
        ],
    ]);
    expect(Elements::saveElement($page))->toBeTrue();

    return ['page' => $page, 'section' => $section, 'siteA' => $siteA->id, 'siteB' => $siteB->id];
}

/**
 * Returns the stored URIs of the page, its group, and the group's leaf, keyed by level and site ID.
 *
 * @return array<string, array<int, string|null>>
 */
function storedNestedUris(EntryElement $page): array
{
    $groupId = (int) DB::table(Table::ELEMENTS_OWNERS)->where('ownerId', $page->id)->value('elementId');
    $leafId = (int) DB::table(Table::ELEMENTS_OWNERS)->where('ownerId', $groupId)->value('elementId');

    return collect(['page' => $page->id, 'group' => $groupId, 'leaf' => $leafId])
        ->map(fn (int $id) => DB::table(Table::ELEMENTS_SITES)
            ->where('elementId', $id)
            ->orderBy('siteId')
            ->pluck('uri', 'siteId')
            ->all())
        ->all();
}

it('stores each site’s own owner URI on nested Matrix entries when they are first saved', function () {
    ['page' => $page, 'siteA' => $a, 'siteB' => $b] = createNestedUriPage();

    expect(storedNestedUris($page))->toBe([
        'page' => [$a => 'site-a/page', $b => 'site-b/page'],
        'group' => [$a => 'site-a/page/group-a/group', $b => 'site-b/page/group-b/group'],
        'leaf' => [$a => 'site-a/page/group-a/group/leaf-a/leaf', $b => 'site-b/page/group-b/group/leaf-b/leaf'],
    ]);
});

it('updates nested Matrix entry URIs when the owner’s URI is updated', function (bool $queue) {
    ['page' => $page, 'section' => $section, 'siteA' => $a, 'siteB' => $b] = createNestedUriPage();

    $section->siteSettings()->where('siteId', $a)->update(['uriFormat' => 'new-a/{slug}']);
    $section->siteSettings()->where('siteId', $b)->update(['uriFormat' => 'new-b/{slug}']);
    Sections::refreshSections();

    Elements::updateElementSlugAndUri(
        EntryElement::find()->id($page->id)->siteId($a)->status(null)->one(),
        queue: $queue,
    );

    expect(storedNestedUris($page))->toBe([
        'page' => [$a => 'new-a/page', $b => 'new-b/page'],
        'group' => [$a => 'new-a/page/group-a/group', $b => 'new-b/page/group-b/group'],
        'leaf' => [$a => 'new-a/page/group-a/group/leaf-a/leaf', $b => 'new-b/page/group-b/group/leaf-b/leaf'],
    ]);
})->with([
    'directly' => false,
    'queued' => true,
]);

it('updates nested Matrix entry URIs when the owner’s slug changes on a normal save', function () {
    ['page' => $page, 'siteA' => $a, 'siteB' => $b] = createNestedUriPage();

    $page = EntryElement::find()->id($page->id)->siteId($a)->status(null)->one();
    $page->slug = 'renamed';
    expect(Elements::saveElement($page))->toBeTrue();

    expect(storedNestedUris($page))->toBe([
        'page' => [$a => 'site-a/renamed', $b => 'site-b/page'],
        'group' => [$a => 'site-a/renamed/group-a/group', $b => 'site-b/page/group-b/group'],
        'leaf' => [$a => 'site-a/renamed/group-a/group/leaf-a/leaf', $b => 'site-b/page/group-b/group/leaf-b/leaf'],
    ]);
});
