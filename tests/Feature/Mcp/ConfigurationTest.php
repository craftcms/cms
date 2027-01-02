<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Conditions\AssetCondition;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\CustomNavigations;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\DeletionBlocker\BlockerRegistry;
use CraftCms\Cms\DeletionBlocker\SubjectTypeRegistry;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\DeletionBlockers\Contracts\DeletionBlockerInterface;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Assets as AssetsField;
use CraftCms\Cms\Field\Conditions\TextFieldConditionRule;
use CraftCms\Cms\Field\Entries as EntriesField;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Mcp\Capabilities\Configuration;
use CraftCms\Cms\Mcp\Configuration\ConfigurationTypeInterface;
use CraftCms\Cms\Mcp\Configuration\ConfigurationTypeRegistry;
use CraftCms\Cms\Mcp\Enums\ConfigurationOperation;
use CraftCms\Cms\Mcp\Schema\FieldLayoutConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields as FieldsService;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\Tests\TestClasses\Route\ConfiguredEntryController;
use CraftCms\Cms\Tests\TestClasses\Route\ProjectConfigRouteController;
use CraftCms\Cms\User\Conditions\AdminConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\Workflow\UserReview\UserReviewStage;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Exception\ToolCallException;
use Pest\Mixins\Expectation;

beforeEach(function (): void {
    Edition::set(Edition::Pro);
    McpTestNotes::$notes = [];
    McpTestNotes::$locked = false;
    McpTestNotes::$lockedDuringUpdate = null;
    McpTestNotes::$onRelease = null;
    McpTestBags::$created = null;
    McpTestForms::$submissionLayoutId = null;
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');
    $this->call = fn (string $operation, array $arguments = []): TestResponse => McpRequest::send($this, 'tools/call', [
        'name' => "configuration_$operation",
        'arguments' => $arguments,
    ])->assertOk();
    $this->operate = fn (string $operation, string $type, array $arguments = []): array => ($this->call)($operation, ['type' => $type, ...$arguments])
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');
});

it('manages configuration records using the shared operations', function (string $type, array $attributes, array $changes, array $retained): void {
    $created = ($this->operate)('create', $type, ['attributes' => $attributes])['item'];
    $updated = ($this->operate)('update', $type, [
        'identifier' => isset($created['handle']) ? ['handle' => $created['handle']] : ['id' => $created['id']],
        'attributes' => $changes,
    ])['item'];
    $fetched = ($this->operate)('get', $type, ['identifier' => ['uid' => $created['uid']]])['item'];
    $listed = ($this->operate)('list', $type);
    $deleted = ($this->operate)('delete', $type, ['identifier' => ['uid' => $created['uid']]]);
    $after = ($this->operate)('list', $type);

    expect($created)->toMatchArray($retained)
        ->and($updated)->toMatchArray($changes)
        ->and($updated)->toMatchArray($retained)
        ->and($fetched)->toMatchArray(['uid' => $created['uid'], ...$changes, ...$retained])
        ->and(array_column($listed['items'], 'uid'))->toContain($created['uid'])
        ->and($deleted)->toBe(['type' => $type, 'deleted' => true])
        ->and(array_column($after['items'], 'uid'))->not->toContain($created['uid']);
})->with([
    'entry types' => ['entry-types', ['name' => 'Article', 'handle' => 'article', 'showSlugField' => false], ['handle' => 'story'], ['showSlugField' => false]],
    'user groups' => ['user-groups', ['name' => 'Editors', 'handle' => 'editors', 'description' => 'Editorial staff'], ['handle' => 'authors', 'description' => null], ['name' => 'Editors']],
    'image transforms' => ['image-transforms', ['name' => 'Thumbnail', 'handle' => 'thumbnail', 'width' => 200, 'height' => 100, 'quality' => 80, 'mode' => 'fit'], ['handle' => 'small', 'width' => null], ['height' => 100, 'quality' => 80, 'mode' => 'fit']],
    'site groups' => ['site-groups', ['name' => 'Archive'], ['name' => 'Legacy'], []],
]);

it('refuses updates and deletes based on an outdated revision without changing the record', function (): void {
    $layout = fn (string $handle): array => ['tabs' => [['name' => 'Content', 'elements' => [
        ['type' => CustomField::class, 'fieldUid' => Field::factory()->create(['handle' => $handle, 'type' => PlainText::class])->uid],
    ]]]];
    $layoutA = $layout('fieldA');
    $layoutB = $layout('fieldB');
    $identifier = ['handle' => 'article'];
    $created = ($this->operate)('create', 'entry-types', ['attributes' => ['name' => 'Article', 'handle' => 'article']]);
    $read = ($this->operate)('get', 'entry-types', ['identifier' => $identifier]);

    $updated = ($this->operate)('update', 'entry-types', ['identifier' => $identifier, 'attributes' => ['fieldLayout' => $layoutA], 'expectedRevision' => $read['revision']]);

    foreach ([
        ['update', ['attributes' => ['fieldLayout' => $layoutB]]],
        ['delete', []],
    ] as [$operation, $arguments]) {
        ($this->call)($operation, ['type' => 'entry-types', 'identifier' => $identifier, ...$arguments, 'expectedRevision' => $read['revision']])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', "The entry-types record has changed since revision {$read['revision']} was read, so nothing was changed. Read it again with configuration_get, redo your change on the current values, and pass the new revision.");
    }

    app(ProjectConfig::class)->reset();
    $current = ($this->operate)('get', 'entry-types', ['identifier' => $identifier]);

    expect($read['revision'])->toBe($created['revision'])
        ->and($current['revision'])->toBe($updated['revision'])->not->toBe($read['revision'])
        ->and($current['item']['fieldLayout']['config']['tabs'][0]['elements'][0]['fieldUid'])->toBe($layoutA['tabs'][0]['elements'][0]['fieldUid'])
        ->and(collect(($this->operate)('list', 'entry-types')['items'])->firstWhere('handle', 'article')['revision'])->toBe($current['revision']);

    $replaced = ($this->operate)('update', 'entry-types', ['identifier' => $identifier, 'attributes' => ['fieldLayout' => $layoutB], 'expectedRevision' => $current['revision']]);

    expect($replaced['item']['fieldLayout']['config']['tabs'][0]['elements'][0]['fieldUid'])->toBe($layoutB['tabs'][0]['elements'][0]['fieldUid'])
        ->and(($this->operate)('delete', 'entry-types', ['identifier' => $identifier, 'expectedRevision' => $replaced['revision']]))->toBe(['type' => 'entry-types', 'deleted' => true]);
});

it('manages workflows, keeping stages that aren’t replaced', function (): void {
    $group = UserGroup::factory()->create();
    $stage = ['name' => 'Editor review', 'type' => UserReviewStage::class, 'settings' => ['userGroups' => [$group->uid], 'approvalsRequired' => 1, 'approvalMode' => 'total']];
    $created = ($this->operate)('create', 'workflows', ['attributes' => ['name' => 'Review', 'stages' => [$stage]]])['item'];
    $updated = ($this->operate)('update', 'workflows', ['identifier' => ['id' => $created['id']], 'attributes' => ['name' => 'Legal review']])['item'];

    expect($created['stages'][0])->toMatchArray($stage)
        ->and($created['stages'][0]['uid'])->toBeString()
        ->and($updated)->toMatchArray(['id' => $created['id'], 'name' => 'Legal review', 'stages' => $created['stages']]);

    ($this->call)('update', ['type' => 'workflows', 'identifier' => ['id' => $created['id']], 'attributes' => ['stages' => [[...$stage, 'settings' => []]]]])
        ->assertJsonPath('result.isError', true);

    $entryType = ($this->operate)('create', 'entry-types', ['attributes' => ['name' => 'Article', 'handle' => 'article']])['item'];
    $section = ($this->operate)('create', 'sections', ['attributes' => [
        'name' => 'News',
        'handle' => 'news',
        'entryTypes' => [$entryType['id']],
        'siteSettings' => [['siteId' => Sites::getPrimarySite()->id, 'hasUrls' => false]],
        'workflow' => $created['id'],
    ]])['item'];

    expect($section['workflow'])->toBe($created['uid'])
        ->and(Section::query()->find($section['id'])->workflowId)->toBe($created['id']);

    ($this->call)('delete', ['type' => 'workflows', 'identifier' => ['id' => $created['id']]])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'This workflow cannot be deleted while it is assigned to a section.');

    ($this->call)('update', ['type' => 'sections', 'identifier' => ['id' => $section['id']], 'attributes' => ['workflow' => '00000000-0000-4000-8000-000000000000']])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'Workflow not found.');
    expect(Section::query()->find($section['id'])->workflowId)->toBe($created['id']);

    expect(($this->operate)('update', 'sections', ['identifier' => ['id' => $section['id']], 'attributes' => ['name' => 'Articles']])['item']['workflow'])->toBe($created['uid'])
        ->and(($this->operate)('update', 'sections', ['identifier' => ['id' => $section['id']], 'attributes' => ['workflow' => null]])['item']['workflow'])->toBeNull()
        ->and(($this->operate)('update', 'sections', ['identifier' => ['id' => $section['id']], 'attributes' => ['workflow' => $created['uid']]])['item']['workflow'])->toBe($created['uid']);

    ($this->operate)('update', 'sections', ['identifier' => ['id' => $section['id']], 'attributes' => ['workflow' => null]]);

    expect(Section::query()->find($section['id'])->workflowId)->toBeNull()
        ->and(($this->operate)('delete', 'workflows', ['identifier' => ['uid' => $created['uid']]]))->toBe(['type' => 'workflows', 'deleted' => true]);
});

it('sets and returns section site settings routes', function (): void {
    $entryType = ($this->operate)('create', 'entry-types', ['attributes' => ['name' => 'Article', 'handle' => 'article']])['item'];
    $siteId = Sites::getPrimarySite()->id;
    $section = ($this->operate)('create', 'sections', ['attributes' => [
        'name' => 'News',
        'handle' => 'news',
        'entryTypes' => [$entryType['id']],
        'siteSettings' => [['siteId' => $siteId, 'hasUrls' => true, 'uriFormat' => 'news/{slug}', 'route' => ConfiguredEntryController::class.'::show']],
    ]])['item'];
    $updated = ($this->operate)('update', 'sections', ['identifier' => ['id' => $section['id']], 'attributes' => [
        'siteSettings' => [['siteId' => $siteId, 'hasUrls' => true, 'uriFormat' => 'news/{slug}', 'template' => 'news/_entry']],
    ]])['item'];

    expect($section['siteSettings'][0])->toMatchArray(['route' => ConfiguredEntryController::class.'@show', 'template' => null])
        ->and($updated['siteSettings'][0])->toMatchArray(['route' => null, 'template' => 'news/_entry']);
});

it('explains that workflows require Craft Pro', function (): void {
    $group = UserGroup::factory()->create();
    $workflow = ($this->operate)('create', 'workflows', ['attributes' => ['name' => 'Review', 'stages' => [
        ['name' => 'Editor review', 'type' => UserReviewStage::class, 'settings' => ['userGroups' => [$group->uid], 'approvalsRequired' => 1, 'approvalMode' => 'total']],
    ]]])['item'];
    $entryType = ($this->operate)('create', 'entry-types', ['attributes' => ['name' => 'Article', 'handle' => 'article']])['item'];
    $sectionAttributes = fn (string $handle): array => [
        'name' => $handle,
        'handle' => $handle,
        'entryTypes' => [$entryType['id']],
        'siteSettings' => [['siteId' => Sites::getPrimarySite()->id, 'hasUrls' => false]],
        'workflow' => $workflow['uid'],
    ];
    $section = ($this->operate)('create', 'sections', ['attributes' => $sectionAttributes('news')])['item'];

    Edition::set(Edition::Team);

    $types = collect(($this->call)('schema')->json('result.structuredContent.types'))->keyBy('type');

    expect($types)->not->toHaveKey('asset-transformers')
        ->and($types['workflows'])->toBe(['type' => 'workflows', 'operations' => [], 'requiredEdition' => 'Craft Pro']);

    ($this->call)('list', ['type' => 'workflows'])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'The workflows configuration type requires Craft Pro. This site runs Craft Team.');

    foreach ([
        ['create', ['attributes' => $sectionAttributes('blog')]],
        ['update', ['identifier' => ['id' => $section['id']], 'attributes' => ['name' => 'Articles', 'workflow' => $workflow['id']]]],
    ] as [$operation, $arguments]) {
        ($this->call)($operation, ['type' => 'sections', ...$arguments])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', 'Workflows require Craft Pro.');
    }

    expect(Section::query()->where('handle', 'blog')->exists())->toBeFalse()
        ->and(Section::query()->find($section['id'])->only(['name', 'workflowId']))->toBe(['name' => 'news', 'workflowId' => $workflow['id']])
        ->and(($this->operate)('update', 'sections', ['identifier' => ['id' => $section['id']], 'attributes' => ['workflow' => null]])['item']['workflow'])->toBeNull()
        ->and(Section::query()->find($section['id'])->workflowId)->toBeNull();
});

it('manages CP navigations as the trees the navigation builder edits', function (): void {
    $editors = UserGroup::factory()->create(['name' => 'Editors', 'handle' => 'editors']);
    UserGroup::factory()->create(['name' => 'Authors', 'handle' => 'authors']);
    $navigations = app(CustomNavigations::class);

    $tree = ($this->operate)('get', 'cp-navigations', ['identifier' => ['userGroup' => 'default']])['item']['tree'];
    $first = $tree[0]['id'];
    $tree[0]['hidden'] = true;

    expect(($this->operate)('update', 'cp-navigations', ['identifier' => ['userGroup' => 'default'], 'attributes' => ['tree' => $tree]])['item']['changes'])->toBe('1 hidden')
        ->and($navigations->getDefault()['items'][$first])->toBe(['hidden' => true]);

    ($this->operate)('create', 'cp-navigations', ['attributes' => ['userGroup' => 'authors']]);
    $groupTree = ($this->operate)('get', 'cp-navigations', ['identifier' => ['userGroup' => 'authors']])['item']['tree'];
    $groupTree[0]['label'] = 'Home';
    $created = ($this->operate)('create', 'cp-navigations', ['attributes' => ['userGroup' => $editors->uid, 'tree' => $groupTree, 'position' => 1]])['item'];

    expect($created)->toMatchArray(['userGroup' => 'editors', 'position' => 1, 'changes' => '1 edited'])
        ->and($created['tree'][0]['label'])->toBe('Home')
        ->and(array_column(($this->operate)('list', 'cp-navigations')['items'], 'userGroup'))->toBe(['editors', 'authors', 'default']);

    ($this->call)('create', ['type' => 'cp-navigations', 'attributes' => ['userGroup' => 'editors']])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'The “Editors” user group already has a navigation. Update it instead.');

    expect(($this->operate)('update', 'cp-navigations', ['identifier' => ['userGroup' => 'editors'], 'attributes' => ['position' => 2]])['item']['position'])->toBe(2)
        ->and(($this->operate)('delete', 'cp-navigations', ['identifier' => ['userGroup' => 'editors']]))->toBe(['type' => 'cp-navigations', 'deleted' => true])
        ->and($navigations->getGroupNavigation($editors->uid))->toBeNull()
        ->and(($this->operate)('delete', 'cp-navigations', ['identifier' => ['userGroup' => 'default']]))->toBe(['type' => 'cp-navigations', 'deleted' => true])
        ->and($navigations->getDefault())->toBe([]);
});

it('builds user group CP navigations on the default navigation', function (): void {
    UserGroup::factory()->create(['handle' => 'editors']);
    $default = ($this->operate)('get', 'cp-navigations', ['identifier' => ['userGroup' => 'default']])['item']['tree'];
    $default[] = ['id' => 'custom-docs', 'kind' => 'item', 'source' => 'custom', 'type' => 'link', 'label' => 'Docs', 'url' => 'https://craftcms.com/docs'];
    ($this->operate)('update', 'cp-navigations', ['identifier' => ['userGroup' => 'default'], 'attributes' => ['tree' => $default]]);

    $created = ($this->operate)('create', 'cp-navigations', ['attributes' => ['userGroup' => 'editors']])['item'];
    $tree = $created['tree'];
    $docs = array_search('custom-docs', array_column($tree, 'id'), true);
    $tree[$docs]['hidden'] = true;
    $hidden = ($this->operate)('update', 'cp-navigations', ['identifier' => ['userGroup' => 'editors'], 'attributes' => ['tree' => $tree]])['item'];

    expect($created['changes'])->toBe('No changes')
        ->and($docs)->not->toBeFalse()
        ->and($hidden['changes'])->toBe('1 hidden')
        ->and(app(CustomNavigations::class)->getGroupNavigation(UserGroup::query()->where('handle', 'editors')->firstOrFail()->uid)['nav'])
        ->toBe(['items' => ['custom-docs' => ['hidden' => true]]]);

    $default[0]['label'] = 'Home';
    ($this->operate)('update', 'cp-navigations', ['identifier' => ['userGroup' => 'default'], 'attributes' => ['tree' => $default]]);

    expect(($this->operate)('get', 'cp-navigations', ['identifier' => ['userGroup' => 'editors']])['item']['tree'][0]['label'])->toBe('Home');
});

it('keeps user group navigations to Craft Pro and CP navigations to Craft Team', function (): void {
    UserGroup::factory()->create(['handle' => 'editors']);
    Edition::set(Edition::Team);

    expect(($this->operate)('get', 'cp-navigations', ['identifier' => ['userGroup' => 'default']])['item']['tree'])->not->toBeEmpty()
        ->and(array_column(($this->operate)('list', 'cp-navigations')['items'], 'userGroup'))->toBe(['default']);

    ($this->call)('create', ['type' => 'cp-navigations', 'attributes' => ['userGroup' => 'editors']])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'User group navigations require Craft Pro. This site runs Craft Team.');

    Edition::set(Edition::Solo);

    expect(collect(($this->call)('schema')->json('result.structuredContent.types'))->keyBy('type')['cp-navigations'])
        ->toBe(['type' => 'cp-navigations', 'operations' => [], 'requiredEdition' => 'Craft Team']);
});

it('refuses CP navigation links and ids the navigation builder would refuse', function (): void {
    $tree = ($this->operate)('get', 'cp-navigations', ['identifier' => ['userGroup' => 'default']])['item']['tree'];
    $tree[] = ['id' => 'custom-test', 'kind' => 'item', 'source' => 'custom', 'type' => 'link', 'label' => 'Bad', 'url' => 'javascript:alert(1)'];

    ($this->call)('update', ['type' => 'cp-navigations', 'identifier' => ['userGroup' => 'default'], 'attributes' => ['tree' => $tree]])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'The nav.'.(count($tree) - 1).'.url field is invalid.');

    $tree = array_slice($tree, 0, -1);
    $refuse = fn (array $node, string $error) => ($this->call)('update', ['type' => 'cp-navigations', 'identifier' => ['userGroup' => 'default'], 'attributes' => ['tree' => [...$tree, $node]]])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_starts_with($text, $error));

    $refuse(['id' => 'custom-news-page', 'kind' => 'item', 'source' => 'custom', 'type' => 'link', 'label' => 'News', 'url' => 'content/entries'], 'The navigation can’t have `custom-news-page`.');
    $refuse(['id' => 'docs', 'kind' => 'item', 'type' => 'link', 'label' => 'Docs', 'url' => 'https://craftcms.com/docs'], 'The navigation can’t have `docs`.');
    $refuse(['id' => 'custom-docs', 'kind' => 'item', 'source' => 'custom', 'type' => 'link', 'url' => 'https://craftcms.com/docs'], 'The navigation can’t have `custom-docs`.');
    $refuse(['id' => 'custom-docs', 'kind' => 'item', 'source' => 'custom', 'type' => 'link', 'label' => 'Docs', 'url' => 'https://craftcms.com/docs', 'userCondition' => ['class' => EntryCondition::class]], 'The condition isn’t valid.');

    expect(app(CustomNavigations::class)->getDefault())->toBe([]);
});

it('needs the whole CP navigation tree, so nodes left out keep their changes', function (): void {
    UserGroup::factory()->create(['handle' => 'editors']);
    $tree = ($this->operate)('get', 'cp-navigations', ['identifier' => ['userGroup' => 'default']])['item']['tree'];
    $tree[0]['label'] = 'Home';
    $tree[1]['hidden'] = true;
    $tree[] = ['id' => 'custom-docs', 'kind' => 'item', 'source' => 'custom', 'type' => 'link', 'label' => 'Docs', 'url' => 'https://craftcms.com/docs', 'userCondition' => [
        'class' => UserCondition::class,
        'conditionRules' => [['class' => AdminConditionRule::class, 'value' => true]],
    ]];
    ($this->operate)('update', 'cp-navigations', ['identifier' => ['userGroup' => 'default'], 'attributes' => ['tree' => $tree]]);
    ($this->operate)('create', 'cp-navigations', ['attributes' => ['userGroup' => 'editors']]);
    $saved = app(CustomNavigations::class)->getDefault();

    foreach (['default', 'editors'] as $userGroup) {
        ($this->call)('update', ['type' => 'cp-navigations', 'identifier' => ['userGroup' => $userGroup], 'attributes' => ['tree' => [[...$tree[0], 'label' => 'Start']]]])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_starts_with($text, 'The tree leaves out `') && str_contains($text, ' more. Pass the whole tree'));
    }

    expect($saved['items']['custom-docs']['userCondition']['conditionRules']['rules'][0])->toMatchArray(['class' => AdminConditionRule::class, 'value' => true])
        ->and(app(CustomNavigations::class)->getDefault())->toBe($saved)
        ->and(app(CustomNavigations::class)->getGroupNavigation(UserGroup::query()->where('handle', 'editors')->firstOrFail()->uid)['nav'])->toBe([]);

    // A custom node the navigation adds itself is removed by leaving it out.
    $removed = ($this->operate)('update', 'cp-navigations', ['identifier' => ['userGroup' => 'default'], 'attributes' => ['tree' => array_slice($tree, 0, -1)]])['item'];

    expect(array_column($removed['tree'], 'id'))->not->toContain('custom-docs');
});

it('separates a section lookup handle from its new handle and preserves section settings', function (): void {
    $entryType = ($this->operate)('create', 'entry-types', ['attributes' => ['name' => 'Article', 'handle' => 'article']])['item'];
    $section = ($this->operate)('create', 'sections', ['attributes' => [
        'name' => 'News',
        'handle' => 'news',
        'type' => 'structure',
        'entryTypes' => [$entryType['id']],
        'siteSettings' => [['siteId' => Sites::getPrimarySite()->id, 'hasUrls' => false]],
        'enableVersioning' => false,
        'maxLevels' => 3,
    ]])['item'];
    $entry = Entry::factory()->createElement(['sectionId' => $section['id'], 'typeId' => $entryType['id']]);
    $updated = ($this->operate)('update', 'sections', [
        'identifier' => ['handle' => 'news'],
        'attributes' => ['handle' => 'articles', 'name' => 'Articles'],
    ])['item'];
    $fetched = ($this->operate)('get', 'sections', ['identifier' => ['id' => $section['id']]])['item'];
    $blocked = ($this->operate)('delete', 'sections', ['identifier' => ['handle' => 'articles']]);
    ($this->operate)('delete', 'sections', ['identifier' => ['handle' => 'articles'], 'acknowledgement' => $blocked['acknowledgement']]);

    expect($updated)->toMatchArray([
        'id' => $section['id'],
        'handle' => 'articles',
        'name' => 'Articles',
        'type' => 'structure',
        'enableVersioning' => false,
        'maxLevels' => 3,
    ])
        ->and($fetched)->toBe($updated)
        ->and(EntryElement::find()->id($entry->id)->one())->toBeNull()
        ->and(EntryElement::find()->id($entry->id)->trashed()->one())->not->toBeNull();
});

it('accepts route URI lookups and preserves omitted route attributes while clearing an explicit site UID', function (): void {
    $site = Sites::getPrimarySite();
    $route = ($this->operate)('create', 'routes', ['attributes' => [
        'uriParts' => ['blog/', ['slug', '[^/]+']],
        'template' => 'blog/_entry',
        'siteUid' => $site->uid,
    ]])['item'];
    $updated = ($this->operate)('update', 'routes', [
        'identifier' => ['uri' => 'blog/{slug}'],
        'attributes' => ['template' => 'news/_entry', 'siteUid' => null],
    ])['item'];
    $fetched = ($this->operate)('get', 'routes', ['identifier' => ['uid' => $route['uid']]])['item'];

    expect($updated)->toMatchArray([
        'uri' => 'blog/{slug}',
        'uriParts' => ['blog/', ['slug', '[^/]+']],
        'template' => 'news/_entry',
        'siteUid' => null,
    ])->and($fetched)->toBe($updated);

    $controller = ($this->operate)('update', 'routes', [
        'identifier' => ['uri' => 'blog/{slug}'],
        'attributes' => ['route' => ProjectConfigRouteController::class.'@archive'],
    ])['item'];
    $template = ($this->operate)('update', 'routes', [
        'identifier' => ['uri' => 'blog/{slug}'],
        'attributes' => ['template' => 'news/_entry'],
    ])['item'];

    expect($controller)->toMatchArray(['route' => ProjectConfigRouteController::class.'@archive', 'uriParts' => ['blog/', ['slug', '[^/]+']]])
        ->and($controller)->not->toHaveKey('template')
        ->and($template)->toMatchArray(['template' => 'news/_entry'])
        ->and($template)->not->toHaveKey('route');

    ($this->operate)('delete', 'routes', ['identifier' => ['uri' => 'blog/{slug}']]);
    expect(($this->operate)('list', 'routes')['count'])->toBe(0);
});

it('passes site deletion options through to content transfer and protects populated site groups', function (): void {
    $primary = Sites::getPrimarySite();
    $site = ($this->operate)('create', 'sites', ['attributes' => [
        'name' => 'French', 'handle' => 'fr', 'language' => 'fr-FR', 'groupId' => $primary->groupId,
    ]])['item'];
    $entryType = ($this->operate)('create', 'entry-types', ['attributes' => ['name' => 'Article', 'handle' => 'article']])['item'];
    $section = ($this->operate)('create', 'sections', ['attributes' => [
        'name' => 'French news', 'handle' => 'frenchNews', 'entryTypes' => [$entryType['id']],
        'siteSettings' => [['siteId' => $site['id'], 'hasUrls' => false]],
    ]])['item'];
    $entry = new EntryElement(['sectionId' => $section['id'], 'typeId' => $entryType['id'], 'siteId' => $site['id'], 'title' => 'French news']);
    expect(Elements::saveElement($entry))->toBeTrue();
    ($this->operate)('update', 'sites', ['identifier' => ['handle' => 'fr'], 'attributes' => ['handle' => 'fr_ca']]);
    ($this->call)('delete', ['type' => 'site-groups', 'identifier' => ['id' => $primary->groupId]])
        ->assertJsonPath('result.isError', true);
    $delete = ['identifier' => ['handle' => 'fr_ca'], 'options' => ['transferContentTo' => $primary->id]];
    $blocked = ($this->operate)('delete', 'sites', $delete);
    ($this->operate)('delete', 'sites', [...$delete, 'acknowledgement' => $blocked['acknowledgement']]);

    expect(Sites::getSiteById($site['id']))->toBeNull()
        ->and(EntryElement::find()->id($entry->id)->siteId($primary->id)->one())->not->toBeNull();
});

it('returns usable operation schemas with the selected type’s lookup rules and validation constraints', function (): void {
    $schema = ($this->operate)('schema', 'routes', ['operation' => 'create'])['inputSchema'];
    $validator = app(SchemaValidator::class);

    expect($validator->validateAgainstJsonSchema([
        'type' => 'routes', 'attributes' => ['uriParts' => ['blog/', ['slug', '[^/]+']], 'template' => 'blog/_entry'],
    ], $schema))->toBe([])
        ->and($validator->validateAgainstJsonSchema([
            'type' => 'routes', 'attributes' => ['uriParts' => [['slug']], 'template' => 'blog/_entry'],
        ], $schema))->not->toBe([])
        ->and($validator->validateAgainstJsonSchema([
            'type' => 'routes', 'attributes' => ['uriParts' => ['blog'], 'template' => 'blog/_entry', 'siteUid' => 'invalid'],
        ], $schema))->not->toBe([]);

    $lookup = ($this->operate)('schema', 'site-groups', ['operation' => 'get'])['inputSchema'];
    expect($validator->validateAgainstJsonSchema(['type' => 'site-groups', 'identifier' => ['id' => 1]], $lookup))->toBe([])
        ->and($validator->validateAgainstJsonSchema(['type' => 'site-groups', 'identifier' => ['handle' => 'group']], $lookup))->not->toBe([])
        ->and($validator->validateAgainstJsonSchema(['type' => 'site-groups', 'identifier' => ['id' => 1, 'uid' => '00000000-0000-4000-8000-000000000000']], $lookup))->not->toBe([]);
});

it('rejects inputs outside the selected operation schema before modifying configuration', function (string $operation, array $arguments, string $message): void {
    ($this->call)($operation, $arguments)
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_contains($text, $message));

    expect(($this->operate)('list', 'routes')['count'])->toBe(0)
        ->and(($this->operate)('list', 'fields')['count'])->toBe(0);
})->with([
    'missing create value' => ['create', ['type' => 'routes', 'attributes' => ['template' => 'blog/_entry']], '/attributes'],
    'invalid URI tuple' => ['create', ['type' => 'routes', 'attributes' => ['uriParts' => [['slug']], 'template' => 'blog/_entry']], '/attributes/uriParts'],
    'unsupported lookup key' => ['get', ['type' => 'routes', 'identifier' => ['id' => 1]], '/identifier'],
    'invalid UID' => ['get', ['type' => 'fields', 'identifier' => ['uid' => 'invalid']], '/identifier/uid'],
    'ambiguous lookup' => ['delete', ['type' => 'fields', 'identifier' => ['id' => 1, 'handle' => 'summary']], '/identifier'],
    'changing field class' => ['update', ['type' => 'fields', 'identifier' => ['id' => 1], 'attributes' => ['type' => 'invalid']], '/attributes'],
    'unknown deletion option' => ['delete', ['type' => 'routes', 'identifier' => ['uri' => 'blog'], 'options' => ['hardDelete' => true]], '/options'],
    'invalid transform dimensions' => ['create', ['type' => 'image-transforms', 'attributes' => ['name' => 'Small', 'handle' => 'small', 'width' => 0]], '/attributes/width'],
]);

it('keeps read-only admin discovery usable while refusing configuration writes', function (): void {
    Cms::config()->allowAdminChanges(false);
    ($this->operate)('list', 'sites');
    $types = ($this->call)('schema')->assertJsonPath('result.isError', false)->json('result.structuredContent.types');
    expect($types)->not->toBeEmpty();

    foreach ($types as $type) {
        expect($type['operations'])->toBe(['list', 'get']);
    }

    McpRequest::send($this, 'tools/call', ['name' => 'configuration_create', 'arguments' => [
        'type' => 'site-groups', 'attributes' => ['name' => 'New group'],
    ]])->assertBadRequest()->assertJsonPath('error.message', 'Tool not found: "configuration_create".');
    ($this->call)('schema', ['type' => 'sites', 'operation' => 'delete'])->assertJsonPath('result.isError', true);

    expect(fn () => app(Configuration::class)->schema('sites', ConfigurationOperation::Delete))
        ->toThrow(ToolCallException::class, 'Admin changes are disabled.');
});

it('does not expose configuration to users without admin access', function (): void {
    $user = User::factory()->withPermissions(['accessCp', 'accessMcp'])->create(['admin' => false]);
    Passport::actingAs($user, ['mcp:admin'], 'craft-mcp');

    McpRequest::send($this, 'tools/call', ['name' => 'configuration_list', 'arguments' => ['type' => 'sites']])
        ->assertBadRequest()->assertJsonPath('error.message', 'Tool not found: "configuration_list".');
});

it('rejects nonexistent section sources and layout fields before saving', function (): void {
    $missing = '00000000-0000-4000-8000-000000000000';
    $entryType = ($this->operate)('create', 'entry-types', ['attributes' => ['name' => 'Article', 'handle' => 'article']])['item'];
    $section = ($this->operate)('create', 'sections', ['attributes' => [
        'name' => 'News',
        'handle' => 'news',
        'type' => 'channel',
        'entryTypes' => [$entryType['id']],
        'siteSettings' => [['siteId' => Sites::getPrimarySite()->id, 'hasUrls' => false]],
    ]])['item'];
    $rejects = fn (string $operation, array $arguments, string $message) => ($this->call)($operation, $arguments)
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_contains($text, $message));
    $entries = fn (array $sources, string $handle = 'related'): array => ['type' => 'fields', 'attributes' => [
        'type' => EntriesField::class,
        'name' => 'Related',
        'handle' => $handle,
        'settings' => ['sources' => $sources],
    ]];

    $rejects('create', $entries(['*', "section:$missing"]), "Source “section:{$missing}” doesn’t exist.");
    expect(FieldModel::query()->where('handle', 'related')->exists())->toBeFalse();

    $field = ($this->operate)('create', 'fields', $entries(["section:{$section['uid']}"]))['item'];
    ($this->operate)('create', 'fields', $entries(['*'], 'anything'));

    $rejects('update', ['type' => 'fields', 'identifier' => ['id' => $field['id']], 'attributes' => [
        'settings' => ['sources' => ["section:{$section['uid']}", 'section:archive']],
    ]], 'section:archive');
    FieldsService::refreshFields();
    expect(FieldsService::getFieldById($field['id'])->sources)->toBe(["section:{$section['uid']}"]);

    $layout = fn (string $fieldUid): array => ['tabs' => [['name' => 'Content', 'elements' => [
        ['type' => CustomField::class, 'fieldUid' => $field['uid']],
        ['type' => CustomField::class, 'fieldUid' => $fieldUid],
    ]]]];
    $rejects('update', ['type' => 'entry-types', 'identifier' => ['uid' => $entryType['uid']], 'attributes' => [
        'fieldLayout' => $layout($missing),
    ]], "Field “{$missing}” doesn’t exist.");
    expect(DB::table(Table::FIELDLAYOUTS)->pluck('config')->implode(','))->not->toContain($missing);
});

it('manages configuration types that plugins register, scoped to where their records live', function (): void {
    app(ConfigurationTypeRegistry::class)->register(new McpTestNotesType);

    $types = array_column(($this->operate)('schema', 'test-notes')['operations'], 'inputSchema', 'operation');
    $listed = ($this->call)('schema', [])->json('result.structuredContent.types');
    $uid = ($this->operate)('create', 'test-notes', ['scope' => ['storeId' => 2], 'attributes' => ['name' => 'Returns']])['item']['uid'];

    expect(array_column($listed, 'type'))->toContain('sections', 'test-notes')
        ->and($types['update']['properties']['scope']['required'])->toBe(['storeId'])
        ->and(array_keys($types['update']['properties']['identifier']['properties']))->toBe(['uid'])
        ->and(array_keys($types['update']['properties']['attributes']['properties']))->toBe(['name', 'body'])
        ->and(($this->operate)('list', 'test-notes', ['scope' => ['storeId' => 1]])['count'])->toBe(0)
        ->and(array_column(($this->operate)('list', 'test-notes', ['scope' => ['storeId' => 2]])['items'], 'uid'))->toBe([$uid]);

    ($this->call)('get', ['type' => 'test-notes', 'scope' => ['storeId' => 1], 'identifier' => ['uid' => $uid]])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'Note not found.');
    ($this->call)('list', ['type' => 'test-notes'])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_starts_with($text, 'Invalid test-notes list input'));
    ($this->call)('list', ['type' => 'unknown-type'])
        ->assertJsonPath('result.content.0.text', 'Unknown configuration type: unknown-type. Call configuration_schema for available types.');
});

it('checks revisions of plugin records under the type’s own lock', function (): void {
    app(ConfigurationTypeRegistry::class)->register(new McpTestNotesType);
    McpTestNotes::$notes = [1 => ['shipping' => ['storeId' => 1, 'name' => 'Shipping', 'body' => 'A']]];
    $scope = ['storeId' => 1];
    $identifier = ['uid' => 'shipping'];
    $read = ($this->operate)('get', 'test-notes', ['scope' => $scope, 'identifier' => $identifier]);
    McpTestNotes::$notes[1]['shipping']['body'] = 'B';

    ($this->call)('update', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier, 'attributes' => ['body' => 'C'], 'expectedRevision' => $read['revision']])
        ->assertJsonPath('result.content.0.text', "The test-notes record has changed since revision {$read['revision']} was read, so nothing was changed. Read it again with configuration_get, redo your change on the current values, and pass the new revision.");

    expect(McpTestNotes::$notes[1]['shipping']['body'])->toBe('B')
        ->and(McpTestNotes::$locked)->toBeFalse();

    $current = ($this->operate)('get', 'test-notes', ['scope' => $scope, 'identifier' => $identifier]);
    $updated = ($this->operate)('update', 'test-notes', ['scope' => $scope, 'identifier' => $identifier, 'attributes' => ['body' => 'C'], 'expectedRevision' => $current['revision']]);

    expect($updated['item'])->toBe(['storeId' => 1, 'name' => 'Shipping', 'body' => 'C'])
        ->and(McpTestNotes::$lockedDuringUpdate)->toBeTrue()
        ->and(McpTestNotes::$locked)->toBeFalse();

    McpTestNotes::$onRelease = function (): void {
        McpTestNotes::$notes[1]['shipping']['body'] = 'E';
    };
    $racing = ($this->operate)('update', 'test-notes', ['scope' => $scope, 'identifier' => $identifier, 'attributes' => ['body' => 'D'], 'expectedRevision' => $updated['revision']]);
    McpTestNotes::$onRelease = null;

    ($this->call)('update', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier, 'attributes' => ['body' => 'F'], 'expectedRevision' => $racing['revision']])
        ->assertJsonPath('result.isError', true);

    expect(McpTestNotes::$notes[1]['shipping']['body'])->toBe('E')
        ->and(($this->operate)('delete', 'test-notes', ['scope' => $scope, 'identifier' => $identifier, 'expectedRevision' => ($this->operate)('get', 'test-notes', ['scope' => $scope, 'identifier' => $identifier])['revision']]))
        ->toBe(['type' => 'test-notes', 'deleted' => true])
        ->and(McpTestNotes::$notes[1])->toBe([])
        ->and(McpTestNotes::$locked)->toBeFalse();
});

it('passes create and update attributes as one array to methods that take array $attributes', function (): void {
    app(ConfigurationTypeRegistry::class)->register(new McpTestNotesType('test-bags', McpTestBags::class, 'bag', 'bags', []));

    ($this->operate)('create', 'test-bags', ['attributes' => ['name' => 'Bag', 'size' => 3]]);

    expect(McpTestBags::$created)->toBe(['name' => 'Bag', 'size' => 3])
        ->and(($this->operate)('schema', 'test-bags', ['operation' => 'update'])['inputSchema']['properties']['attributes']['properties']['attributes']['type'])->toBe('string');
});

it('deletes configuration only once its deletion blockers are acknowledged', function (): void {
    $entryType = ($this->operate)('create', 'entry-types', ['attributes' => ['name' => 'Article', 'handle' => 'article']])['item'];
    $section = ($this->operate)('create', 'sections', ['attributes' => [
        'name' => 'Blog', 'handle' => 'blog', 'type' => 'channel', 'entryTypes' => [$entryType['id']],
        'siteSettings' => [['siteId' => Sites::getPrimarySite()->id, 'hasUrls' => false]],
    ]])['item'];
    $save = fn (string $title): Expectation => expect(Elements::saveElement(new EntryElement(['sectionId' => $section['id'], 'typeId' => $entryType['id'], 'title' => $title])))->toBeTrue();
    $save('First');
    $related = FieldsService::createField([
        'type' => EntriesField::class,
        'name' => 'Related',
        'handle' => 'related',
        'selectionCondition' => ['class' => EntryCondition::class, 'elementType' => EntryElement::class, 'conditionRules' => [
            ['class' => SectionConditionRule::class, 'operator' => 'in', 'values' => [$section['uid']]],
        ]],
    ]);
    expect(FieldsService::saveField($related))->toBeTrue();
    $delete = fn (?string $acknowledgement = null): array => ($this->operate)('delete', 'sections', array_filter([
        'identifier' => ['handle' => 'blog'],
        'acknowledgement' => $acknowledgement,
    ]));

    $refused = $delete();

    expect($refused)->toMatchArray(['type' => 'sections', 'deleted' => false])
        ->and($refused['blockers'][0])->toBe([
            'key' => 'elements',
            'summary' => 'The section contains 1 entry.',
            'items' => [['label' => 'Entries', 'count' => 1, 'description' => 'The section contains 1 entry.']],
        ])
        ->and(collect($refused['blockers'])->firstWhere('key', 'conditions'))->toBe([
            'key' => 'conditions',
            'summary' => '1 condition refers to it.',
            'items' => [[
                'label' => 'Related',
                'description' => 'The field’s selection condition will no longer limit entries to Blog.',
                'fix' => ['tool' => 'configuration_update', 'type' => 'fields', 'identifier' => ['uid' => $related->uid]],
            ]],
        ])
        ->and($delete('made-up')['deleted'])->toBeFalse()
        ->and(Section::query()->where('handle', 'blog')->exists())->toBeTrue();

    $save('Second');
    $changed = $delete($refused['acknowledgement']);

    expect($changed['deleted'])->toBeFalse()
        ->and($changed['blockers'][0]['summary'])->toBe('The section contains 2 entries.')
        ->and($delete($changed['acknowledgement']))->toBe(['type' => 'sections', 'deleted' => true]);
});

it('returns the deletion blockers that plugins register for image transforms', function (): void {
    ($this->operate)('create', 'image-transforms', ['attributes' => ['name' => 'Thumb', 'handle' => 'thumb', 'width' => 100]]);
    app(BlockerRegistry::class)->register('image-transform', fn (): array => [new McpTestTransformBlocker]);

    $refused = ($this->operate)('delete', 'image-transforms', ['identifier' => ['handle' => 'thumb']]);

    expect($refused['blockers'])->toBe([['summary' => 'Templates use the transform.']])
        ->and(($this->operate)('delete', 'image-transforms', ['identifier' => ['handle' => 'thumb'], 'acknowledgement' => $refused['acknowledgement']]))
        ->toBe(['type' => 'image-transforms', 'deleted' => true]);
});

it('returns the deletion blockers of plugin configuration types’ subjects', function (): void {
    app(ConfigurationTypeRegistry::class)->register(new McpTestNotesType('test-blocked-notes', subjectType: 'test-note'));
    app(SubjectTypeRegistry::class)->register('test-note', fn (int|string $uid) => McpTestNotes::$notes[1][$uid] ?? null);
    app(BlockerRegistry::class)->register('test-note', fn (array $note): array => $note['uid'] === 'returns' ? [new McpTestNoteBlocker] : []);
    McpTestNotes::$notes = [1 => ['returns' => ['uid' => 'returns', 'storeId' => 1, 'name' => 'Returns']]];
    $arguments = ['scope' => ['storeId' => 1], 'identifier' => ['uid' => 'returns']];

    $refused = ($this->operate)('delete', 'test-blocked-notes', $arguments);

    expect($refused)->toMatchArray(['deleted' => false, 'blockers' => [['summary' => 'Orders use the note.']]])
        ->and(McpTestNotes::$notes[1])->toHaveKey('returns')
        ->and(($this->operate)('delete', 'test-blocked-notes', [...$arguments, 'acknowledgement' => $refused['acknowledgement']]))
        ->toBe(['type' => 'test-blocked-notes', 'deleted' => true])
        ->and(McpTestNotes::$notes[1])->toBe([]);
});

it('warns about conditions that refer to fields removed from any of a plugin configuration type’s layouts', function (): void {
    // Forms have a layout for their own entries and another for submissions
    app(ConfigurationTypeRegistry::class)->register(new McpTestNotesType('test-forms', McpTestForms::class, 'form', 'forms', [], layoutElementTypes: [
        'fieldLayout' => EntryElement::class,
        'submissionFieldLayout' => Asset::class,
    ]));
    $summary = FieldsService::createField(['type' => PlainText::class, 'name' => 'Form Summary', 'handle' => 'formSummary']);
    expect(FieldsService::saveField($summary))->toBeTrue();
    $layout = FieldsService::createLayout(['type' => Asset::class, 'tabs' => [
        ['name' => 'Content', 'elements' => [['type' => CustomField::class, 'fieldUid' => $summary->uid]]],
    ]]);
    expect(FieldsService::saveLayout($layout))->toBeTrue();
    McpTestForms::$submissionLayoutId = $layout->id;
    $related = FieldsService::createField([
        'type' => AssetsField::class,
        'name' => 'Form Related',
        'handle' => 'formRelated',
        'selectionCondition' => ['class' => AssetCondition::class, 'elementType' => Asset::class, 'conditionRules' => [
            ['class' => TextFieldConditionRule::class, 'fieldUid' => $summary->uid, 'operator' => '=', 'value' => 'Yes'],
        ]],
    ]);
    expect(FieldsService::saveField($related))->toBeTrue();
    $update = fn (string $attribute): array => ($this->operate)('update', 'test-forms', [
        'identifier' => ['uid' => 'contact'],
        'attributes' => [$attribute => ['tabs' => [['name' => 'Content', 'elements' => []]]]],
    ]);

    expect($update('fieldLayout'))->not->toHaveKey('warnings')
        ->and($update('submissionFieldLayout')['warnings'] ?? null)->toBe([[
            'label' => 'Form Related',
            'description' => 'The field’s selection condition will no longer filter by Form Summary.',
            'fix' => ['tool' => 'configuration_update', 'type' => 'fields', 'identifier' => ['uid' => $related->uid]],
        ]]);
});

it('warns about conditions that refer to fields an entry type update removes from every entry layout', function (): void {
    $summary = FieldsService::createField(['type' => PlainText::class, 'name' => 'Summary', 'handle' => 'summary']);
    expect(FieldsService::saveField($summary))->toBeTrue();
    $withSummary = ['tabs' => [['name' => 'Content', 'elements' => [['type' => CustomField::class, 'fieldUid' => $summary->uid]]]]];
    $withoutSummary = ['tabs' => [['name' => 'Content', 'elements' => []]]];
    ($this->operate)('create', 'entry-types', ['attributes' => ['name' => 'Article', 'handle' => 'article', 'fieldLayout' => $withSummary]]);
    ($this->operate)('create', 'entry-types', ['attributes' => ['name' => 'Page', 'handle' => 'page', 'fieldLayout' => $withSummary]]);
    $related = FieldsService::createField([
        'type' => EntriesField::class,
        'name' => 'Related',
        'handle' => 'related',
        'selectionCondition' => ['class' => EntryCondition::class, 'elementType' => EntryElement::class, 'conditionRules' => [
            ['class' => TextFieldConditionRule::class, 'fieldUid' => $summary->uid, 'operator' => '=', 'value' => 'Yes'],
        ]],
    ]);
    expect(FieldsService::saveField($related))->toBeTrue();
    $update = fn (string $handle, array $attributes): array => ($this->operate)('update', 'entry-types', ['identifier' => ['handle' => $handle], 'attributes' => $attributes]);

    // The condition still finds the field in the other entry type’s layout until it leaves that one too
    expect($update('article', ['fieldLayout' => $withoutSummary]))->not->toHaveKey('warnings')
        ->and($update('page', ['name' => 'Page 2']))->not->toHaveKey('warnings')
        ->and($update('page', ['fieldLayout' => $withoutSummary])['warnings'] ?? null)->toBe([[
            'label' => 'Related',
            'description' => 'The field’s selection condition will no longer filter by Summary.',
            'fix' => ['tool' => 'configuration_update', 'type' => 'fields', 'identifier' => ['uid' => $related->uid]],
        ]]);
});

class McpTestNoteBlocker implements DeletionBlockerInterface
{
    public function isActive(): bool
    {
        return true;
    }

    public function getSummary(): string
    {
        return 'Orders use the note.';
    }

    public function getDetails(): ?string
    {
        return null;
    }

    public function getActions(): array
    {
        return [];
    }
}

class McpTestTransformBlocker implements DeletionBlockerInterface
{
    public function isActive(): bool
    {
        return true;
    }

    public function getSummary(): string
    {
        return 'Templates use the transform.';
    }

    public function getDetails(): ?string
    {
        return null;
    }

    public function getActions(): array
    {
        return [];
    }
}

class McpTestNotesType implements ConfigurationTypeInterface
{
    /**
     * @param  class-string  $capability
     * @param  list<string>  $scope
     * @param  array<string, class-string<ElementInterface>>  $layoutElementTypes
     */
    public function __construct(
        private readonly string $handle = 'test-notes',
        private readonly string $capability = McpTestNotes::class,
        private readonly string $itemKey = 'note',
        private readonly string $itemsKey = 'notes',
        private readonly array $scope = ['storeId'],
        private readonly ?string $subjectType = null,
        private readonly array $layoutElementTypes = [],
    ) {}

    public function handle(): string
    {
        return $this->handle;
    }

    public function capability(): string
    {
        return $this->capability;
    }

    public function itemKey(): string
    {
        return $this->itemKey;
    }

    public function itemsKey(): string
    {
        return $this->itemsKey;
    }

    public function lookupParameters(ConfigurationOperation $operation): array
    {
        return ['uid'];
    }

    public function scopeParameters(): array
    {
        return $this->scope;
    }

    public function acquireLock(): void
    {
        McpTestNotes::$locked = true;
    }

    public function releaseLock(): void
    {
        McpTestNotes::$locked = false;

        if (McpTestNotes::$onRelease) {
            (McpTestNotes::$onRelease)();
        }
    }

    public function revisionData(array $item): mixed
    {
        return $item;
    }

    public function notes(): array
    {
        return ['Test notes note.'];
    }

    public function deletionEffects(): array
    {
        return ['Deletes the note.'];
    }

    public function deletionSubject(array $item): ?array
    {
        return $this->subjectType !== null ? ['type' => $this->subjectType, 'id' => $item['uid']] : null;
    }

    public function fieldLayoutElementTypes(): array
    {
        return $this->layoutElementTypes;
    }
}

class McpTestNotes
{
    /** @var array<int, array<string, array<string, mixed>>> */
    public static array $notes = [];

    public static bool $locked = false;

    public static ?bool $lockedDuringUpdate = null;

    public static ?Closure $onRelease = null;

    public function list(int $storeId): array
    {
        $notes = array_values(self::$notes[$storeId] ?? []);

        return ['count' => count($notes), 'notes' => $notes];
    }

    public function get(int $storeId, ?string $uid = null): array
    {
        return ['note' => self::$notes[$storeId][$uid] ?? throw new ToolCallException('Note not found.')];
    }

    public function create(int $storeId, string $name, string $body = ''): array
    {
        $uid = 'note-'.(count(self::$notes[$storeId] ?? []) + 1);
        self::$notes[$storeId][$uid] = ['uid' => $uid, 'storeId' => $storeId, 'name' => $name, 'body' => $body];

        return $this->get($storeId, $uid);
    }

    public function update(int $storeId, ?string $uid = null, ?string $name = null, ?string $body = null): array
    {
        $note = $this->get($storeId, $uid)['note'];
        self::$lockedDuringUpdate = self::$locked;
        self::$notes[$storeId][$uid] = [...$note, ...array_filter(['name' => $name, 'body' => $body], fn (?string $value): bool => $value !== null)];

        return $this->get($storeId, $uid);
    }

    public function delete(int $storeId, ?string $uid = null): array
    {
        $this->get($storeId, $uid);
        unset(self::$notes[$storeId][$uid]);

        return ['deleted' => true];
    }
}

class McpTestBags
{
    /** @var array<string, mixed>|null */
    public static ?array $created = null;

    public function create(array $attributes = []): array
    {
        self::$created = $attributes;

        return ['bag' => $attributes];
    }

    public function update(string $attributes, ?string $uid = null): array
    {
        return ['bag' => ['uid' => $uid, 'attributes' => $attributes]];
    }
}

/** A form with field layouts for two element types, standing in for a plugin record that has several. */
class McpTestForms
{
    public static ?int $submissionLayoutId = null;

    public function get(?string $uid = null): array
    {
        return ['form' => ['uid' => $uid, 'fieldLayout' => ['id' => null], 'submissionFieldLayout' => ['id' => self::$submissionLayoutId]]];
    }

    public function update(
        ?string $uid = null,
        #[Schema(definition: FieldLayoutConfig::Schema)]
        ?array $fieldLayout = null,
        #[Schema(definition: FieldLayoutConfig::Schema)]
        ?array $submissionFieldLayout = null,
    ): array {
        return $this->get($uid);
    }
}
