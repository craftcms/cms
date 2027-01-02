<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Time;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Mcp\Capabilities\Drafts;
use CraftCms\Cms\Mcp\Capabilities\Elements as ElementCapabilities;
use CraftCms\Cms\Mcp\Capabilities\Entries as EntryCapabilities;
use CraftCms\Cms\Mcp\Public\ElementQuery;
use CraftCms\Cms\Mcp\Schema\CustomFieldSchema;
use CraftCms\Cms\Mcp\Settings;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site as SiteModel;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\Tests\TestClasses\Field\BlocksField;
use CraftCms\Cms\User\Conditions\AdminConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\User\UserPermissions;
use CraftCms\Cms\Workflow\Models\Workflow;
use CraftCms\Cms\Workflow\UserReview\UserReviewStage;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Mcp\Server\Exception\ToolCallException;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    config()->set('passport.public_key', openssl_pkey_get_details(passportKey())['key']);

    $user = User::query()->firstOrFail();
    actingAs($user);
    app(Request::class)->setUserResolver(static fn (): User => $user);

    $field = Field::factory()->create([
        'name' => 'Summary',
        'handle' => 'summary',
        'type' => PlainText::class,
    ]);
    $fieldLayout = FieldLayout::factory()->forField($field, required: true)->create();
    $entryType = EntryType::factory()->withFieldLayout($fieldLayout)->create();
    $this->section = Section::factory()->withEntryTypes($entryType)->create([
        'handle' => 'articles',
    ]);

    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();
});

it('reads custom fields on demand and expands only one level of nested content', function (): void {
    $leafText = Field::factory()->create(['handle' => 'leafText', 'type' => PlainText::class]);
    $leafType = EntryType::factory()->withField($leafText)->create(['handle' => 'leaf', 'hasTitleField' => false, 'titleFormat' => '{id}']);
    $blockText = Field::factory()->create(['handle' => 'blockText', 'type' => PlainText::class]);
    $innerBlocks = Field::factory()->create([
        'handle' => 'innerBlocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$leafType->id]],
    ]);
    $blockType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new CustomField(config: ['fieldUid' => $blockText->uid]),
            new CustomField(config: ['fieldUid' => $innerBlocks->uid]),
        ]))
        ->create(['handle' => 'block', 'hasTitleField' => false, 'titleFormat' => '{id}']);
    $entry = EntryModel::factory()
        ->withField('teaser', PlainText::class, value: 'A short teaser')
        ->withField('blocks', Matrix::class, ['entryTypes' => [$blockType->id]], value: [
            'new1' => [
                'type' => 'block',
                'fields' => [
                    'blockText' => 'First level content',
                    'innerBlocks' => [
                        'new1' => ['type' => 'leaf', 'fields' => ['leafText' => 'Deeper content']],
                    ],
                ],
            ],
        ])
        ->createElementWithFields()->element;

    $block = $entry->getFieldValue('blocks')->one();
    expect($block->getFieldValue('innerBlocks')->one()->getFieldValue('leafText'))->toBe('Deeper content');

    $elements = app(ElementCapabilities::class);
    $listed = $elements->list(McpRequest::context('elements_list'), 'entries', ['id' => $entry->id])->structuredContent['elements'][0];

    expect($listed)->not->toHaveKeys(['teaser', 'blocks']);

    $detail = $elements->get('entries', id: $entry->id)['element'];
    expect($detail['teaser'])->toBe('A short teaser')
        ->and($detail)->not->toHaveKey('blocks')
        ->and($elements->get('entries', id: $entry->id, fields: [])['element'])->not->toHaveKeys(['teaser', 'blocks']);

    Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');
    $selected = McpRequest::send($this, 'tools/call', [
        'name' => 'elements_list',
        'arguments' => ['type' => 'entries', 'criteria' => ['id' => $entry->id], 'fields' => ['blocks']],
    ])->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent.elements.0');

    expect($selected)->not->toHaveKey('teaser')
        ->and($selected['blocks'])->toHaveCount(1)
        ->and($selected['blocks'][0]['blockText'])->toBe('First level content')
        ->and($selected['blocks'][0])->not->toHaveKey('innerBlocks');

    // The SDK passes a parameter’s default for an explicit null, and elements_list defaults to metadata only
    $all = McpRequest::send($this, 'tools/call', [
        'name' => 'elements_list',
        'arguments' => ['type' => 'entries', 'criteria' => ['id' => $entry->id], 'fields' => null],
    ])->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent.elements.0');

    expect($all['teaser'])->toBe('A short teaser')
        ->and($all)->not->toHaveKey('blocks');

    $leaf = $block->getFieldValue('innerBlocks')->one();
    $dotted = $elements->get('entries', id: $entry->id, fields: ['blocks.innerBlocks'])['element']['blocks'][0];

    expect($dotted['blockText'])->toBe('First level content')
        ->and($dotted['innerBlocks'])->toBe([['type' => Entry::class, 'id' => $leaf->id, 'status' => $leaf->getStatus(), 'title' => $leaf->title, 'entryType' => 'leaf']]);

    app()->instance(Settings::class, new Settings([
        'publicSiteHandles' => [Sites::getPrimarySite()->handle],
        'publicSectionHandles' => [$entry->getSection()->handle],
    ]));
    $public = app(ElementQuery::class);

    expect($public->query('entry', ['id' => $entry->id])['elements'][0])->not->toHaveKeys(['teaser', 'blocks'])
        ->and($public->query('entry', ['id' => $entry->id], fields: ['blocks'])['elements'][0]['blocks'])->toBe([]);

    app(Settings::class)->publicNestedEntryFieldHandles = ['blocks'];
    $publicBlock = $public->query('entry', ['id' => $entry->id], fields: ['blocks'])['elements'][0]['blocks'][0];

    expect($publicBlock['blockText'])->toBe('First level content')
        ->and($publicBlock)->not->toHaveKey('innerBlocks');
});

it('describes entries without their internal state', function (): void {
    $entry = EntryModel::factory()->createElement(['title' => 'Lighthouses']);

    $detail = app(ElementCapabilities::class)->get('entries', id: $entry->id)['element'];

    expect($detail)->toHaveKeys(['title', 'slug', 'status', 'enabled'])
        ->and($detail)->not->toHaveKeys(['forceSave', 'siteSettingsId', 'trackDraftChanges', 'ruleset']);
});

it('manages entries through MCP', function (): void {
    $elements = app(ElementCapabilities::class);
    $fieldSchema = $elements->fieldSchema('entries', context: ['sectionId' => $this->section->id])['schema'];
    $createResult = $elements->create('entries', [
        'sectionId' => $this->section->id,
        'title' => 'First title',
        'enabled' => true,
    ], ['summary' => 'Original summary']);
    $created = $createResult['element'];
    $listed = $elements->list(McpRequest::context('elements_list'), 'entries', [
        'sectionId' => $this->section->id,
        'status' => null,
    ])->structuredContent;
    $updated = $elements->update('entries',
        id: $created['id'],
        attributes: ['title' => 'Updated title'],
        fields: ['summary' => 'Updated summary'],
    )['element'];
    $fetched = $elements->get('entries', uid: $created['uid'])['element'];
    $deleted = $elements->delete('entries', id: $created['id'], hardDelete: true);

    expect($fieldSchema)->toMatchArray([
        'type' => 'object',
        'properties' => [
            'summary' => [
                'type' => 'string',
                'title' => 'Summary',
            ],
        ],
        'required' => ['summary'],
        'additionalProperties' => false,
    ])
        ->and(array_keys($createResult))->toBe(['element'])
        ->and($created['authorId'])->toBe(User::query()->firstOrFail()->id)
        ->and($created['summary'])->toBe('Original summary')
        ->and($listed['elements'])->toHaveCount(1)
        ->and($listed['elements'][0])->toMatchArray([
            'id' => $created['id'],
            'sectionId' => $this->section->id,
            'title' => 'First title',
            'authorId' => User::query()->firstOrFail()->id,
        ])
        ->and($updated['title'])->toBe('Updated title')
        ->and($updated['summary'])->toBe('Updated summary')
        ->and($fetched)->toMatchArray([
            'id' => $created['id'],
            'uid' => $created['uid'],
            'title' => 'Updated title',
            'summary' => 'Updated summary',
        ])
        ->and($deleted)->toBe(['deleted' => true])
        ->and(Entry::find()->id($created['id'])->status(null)->one())->toBeNull();
});

it('requires paginated queries for large nested collections', function (): void {
    $blockType = EntryType::factory()->create(['handle' => 'limitBlock', 'hasTitleField' => false, 'titleFormat' => '{id}']);
    $blocks = [];

    foreach (range(1, 101) as $index) {
        $blocks["new$index"] = ['type' => 'limitBlock'];
    }

    $result = EntryModel::factory()
        ->withField('largeBlocks', Matrix::class, ['entryTypes' => [$blockType->id]], value: $blocks)
        ->createElementWithFields();
    $elements = app(ElementCapabilities::class);

    expect($elements->get('entries', id: $result->element->id)['element'])->not->toHaveKey('largeBlocks')
        ->and(fn () => $elements->get('entries', id: $result->element->id, fields: ['largeBlocks']))
        ->toThrow(ToolCallException::class, 'Too many nested elements to expand');

    $criteria = ['ownerId' => $result->element->id, 'fieldId' => $result->fields['largeBlocks']->id, 'limit' => 100];

    $firstPage = $elements->list(McpRequest::context('elements_list'), 'entries', $criteria)->structuredContent['elements'];
    $lastPage = $elements->list(McpRequest::context('elements_list'), 'entries', [...$criteria, 'offset' => 100])->structuredContent['elements'];

    expect($firstPage)->toHaveCount(100)
        ->and($lastPage)->toHaveCount(1)
        ->and(array_intersect(array_column($firstPage, 'id'), array_column($lastPage, 'id')))->toBe([]);

    $elements->delete('entries', id: $lastPage[0]['id'], hardDelete: true);

    expect($elements->get('entries', id: $result->element->id, fields: ['largeBlocks'])['element']['largeBlocks'])->toHaveCount(100);
});

it('accepts Matrix entries only in the format the field schema describes', function (): void {
    $richText = Field::factory()->create(['handle' => 'richText', 'type' => PlainText::class]);
    $blockType = EntryType::factory()->withField($richText)->create(['handle' => 'richText', 'hasTitleField' => false, 'titleFormat' => '{id}']);
    $contentBlocks = Field::factory()->create([
        'handle' => 'contentBlocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $section = Section::factory()->withEntryTypes(EntryType::factory()->withField($contentBlocks)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $elements = app(ElementCapabilities::class);
    $schema = $elements->fieldSchema('entries', context: ['sectionId' => $section->id])['schema']['properties']['contentBlocks'];
    $entries = [['richText' => ['richText' => '<p>Example body</p>']]];

    expect($schema['properties']['entries']['items']['properties'])->toHaveKey('richText');

    $created = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'News'], [
        'contentBlocks' => ['entries' => $entries, 'sortOrder' => ['new:1']],
    ])['element'];

    expect($elements->get('entries', id: $created['id'], fields: ['contentBlocks'])['element']['contentBlocks'])
        ->toHaveCount(1)
        ->sequence(fn ($block) => $block->richText->toBe('<p>Example body</p>'));

    expect(fn () => $elements->validate('entries', id: $created['id'], fields: [
        'contentBlocks' => ['entries' => [['body' => ['richText' => '<p>Example body</p>']]], 'sortOrder' => ['new:1']],
    ]))->toThrow(ToolCallException::class, 'Invalid fields: /contentBlocks/entries/0: Object contains unexpected additional properties: `body`');
});

it('accepts times of day for Time fields in Matrix entries', function (): void {
    $time = Field::factory()->create(['handle' => 'startsAt', 'type' => Time::class]);
    $blockType = EntryType::factory()->withField($time)->create(['handle' => 'slot', 'hasTitleField' => false, 'titleFormat' => '{id}']);
    $slots = Field::factory()->create([
        'handle' => 'slots',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $section = Section::factory()->withEntryTypes(EntryType::factory()->withField($slots)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $elements = app(ElementCapabilities::class);
    $schema = $elements->fieldSchema('entries', context: ['sectionId' => $section->id])['schema']['properties']['slots'];

    expect($schema['properties']['entries']['items']['properties']['slot']['properties']['startsAt'])->not->toHaveKey('format');

    $id = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], [
        'slots' => ['entries' => [['slot' => ['startsAt' => '16:30']]]],
    ])['element']['id'];

    expect(Entry::find()->id($id)->one()->getFieldValue('slots')->all()[0]->getFieldValue('startsAt')?->format('H:i'))->toBe('16:30')
        ->and(fn () => $elements->update('entries', id: $id, fields: [
            'slots' => ['entries' => [['slot' => ['startsAt' => 'not-a-time']]]],
        ]))->toThrow(ToolCallException::class, 'startsAt: The value couldn’t be parsed.');
});

it('takes integer amounts in the minor unit for Money fields in Matrix entries', function (): void {
    $price = Field::factory()->create(['handle' => 'price', 'type' => Money::class, 'settings' => ['currency' => 'USD']]);
    $blockType = EntryType::factory()->withField($price)->create(['handle' => 'item', 'hasTitleField' => false, 'titleFormat' => '{id}']);
    $items = Field::factory()->create([
        'handle' => 'items',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $section = Section::factory()->withEntryTypes(EntryType::factory()->withField($items)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $elements = app(ElementCapabilities::class);
    $schema = $elements->fieldSchema('entries', context: ['sectionId' => $section->id])['schema']['properties']['items'];

    expect($schema['properties']['entries']['items']['properties']['item']['properties']['price'])
        ->toBe(['type' => ['integer', 'null'], 'description' => 'An integer amount in the minor unit of USD. For example, 1234 is 12.34 USD.']);

    $id = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], [
        'items' => ['entries' => [['item' => ['price' => 1250]]]],
    ])['element']['id'];

    expect(Entry::find()->id($id)->one()->getFieldValue('items')->all()[0]->getFieldValue('price')?->getAmount())->toBe('1250')
        ->and(fn () => $elements->update('entries', id: $id, fields: [
            'items' => ['entries' => [['item' => ['price' => 12.5]]]],
        ]))->toThrow(ToolCallException::class, 'Invalid fields: /items/entries/0/item/price: ');
});

it('adds new Matrix entries after the existing ones when sortOrder is omitted', function (): void {
    $text = Field::factory()->create(['handle' => 'text', 'type' => PlainText::class]);
    $blockType = EntryType::factory()->withField($text)->create(['handle' => 'note', 'hasTitleField' => false, 'titleFormat' => '{id}']);
    $notes = Field::factory()->create([
        'handle' => 'notes',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $section = Section::factory()->withEntryTypes(EntryType::factory()->withField($notes)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $elements = app(ElementCapabilities::class);
    $texts = fn (int $id): array => array_map(
        fn (Entry $entry): ?string => $entry->getFieldValue('text'),
        Entry::find()->id($id)->one()->getFieldValue('notes')->all(),
    );

    // A caller-chosen key and an entry without an ID are both kept, in the order given.
    $id = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], ['notes' => ['entries' => [
        ['note' => ['id' => 'new1', 'text' => 'First']],
        ['note' => ['text' => 'Second']],
    ]]])['element']['id'];

    expect($texts($id))->toBe(['First', 'Second']);

    $elements->update('entries', id: $id, fields: ['notes' => ['entries' => [
        ['note' => ['id' => 'new1', 'text' => 'Third']],
    ]]]);

    expect($texts($id))->toBe(['First', 'Second', 'Third'])
        ->and(fn () => $elements->update('entries', id: $id, fields: ['notes' => [
            'sortOrder' => ['new1'],
            'entries' => [
                ['note' => ['id' => 'new1', 'text' => 'Listed']],
                ['note' => ['id' => 'new2', 'text' => 'Unlisted']],
            ],
        ]]))->toThrow(ToolCallException::class, 'notes: Add new2 to `sortOrder`');
});

it('updates one Matrix entry, leaving the other entries and its other values as they were', function (string $identity): void {
    $text = Field::factory()->create(['handle' => 'text', 'type' => PlainText::class]);
    $blockType = EntryType::factory()->withField($text)->create(['handle' => 'note', 'hasTitleField' => true]);
    $notes = Field::factory()->create([
        'handle' => 'notes',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $section = Section::factory()->withEntryTypes(EntryType::factory()->withField($notes)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $elements = app(ElementCapabilities::class);
    $owner = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], ['notes' => [
        'entries' => [
            ['note' => ['title' => 'First', 'text' => 'First text']],
            ['note' => ['title' => 'Second', 'text' => 'Second text']],
        ],
        'sortOrder' => ['new:1', 'new:2'],
    ]])['element'];
    [$first, $second] = Entry::find()->id($owner['id'])->one()->getFieldValue('notes')->all();

    $elements->update('entries', id: $owner['id'], fields: ['notes' => [
        'entries' => [['note' => ['id' => $second->{$identity}, 'text' => 'New text']]],
    ]]);

    $entries = Entry::find()->id($owner['id'])->one()->getFieldValue('notes')->all();

    expect(array_map(fn (Entry $entry): array => [$entry->title, $entry->getFieldValue('text')], $entries))->toBe([
        ['First', 'First text'],
        ['Second', 'New text'],
    ])->and(array_map(fn (Entry $entry): int => $entry->id, $entries))->toBe([$first->id, $second->id]);
})->with(['id', 'uid']);

it('sets a link’s enabled advanced attributes and keeps the ones an update leaves out', function (): void {
    $field = Field::factory()->create([
        'handle' => 'link',
        'type' => Link::class,
        'settings' => ['showLabelField' => true, 'advancedFields' => ['target', 'title'], 'fullGraphqlData' => true],
    ]);
    $section = Section::factory()->withEntryTypes(EntryType::factory()->withField($field)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $elements = app(ElementCapabilities::class);
    $id = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Linked'], ['link' => [
        'type' => 'url',
        'value' => 'https://example.com',
        'label' => 'Example',
        'target' => '_blank',
        'title' => 'Example site',
    ]])['element']['id'];

    expect(fn () => $elements->update('entries', id: $id, fields: ['link' => ['type' => 'url', 'value' => 'https://example.com', 'class' => 'button']]))
        ->toThrow(ToolCallException::class, 'class');

    $elements->update('entries', id: $id, fields: ['link' => ['type' => 'url', 'value' => 'https://example.com/new', 'label' => 'Edited']]);
    $link = Entry::find()->id($id)->one()->getFieldValue('link');

    expect($link->getUrl())->toBe('https://example.com/new')
        ->and($link->getLabel())->toBe('Edited')
        ->and($link->target)->toBe('_blank')
        ->and($link->title)->toBe('Example site');

    $elements->update('entries', id: $id, fields: ['link' => ['type' => 'url', 'value' => 'https://example.com/new', 'target' => null, 'title' => 'New title']]);
    $link = Entry::find()->id($id)->one()->getFieldValue('link');

    expect($link->target)->toBeNull()
        ->and($link->title)->toBe('New title');
});

it('keeps the advanced attributes an update leaves out of links in Matrix entries, and lists only the enabled ones', function (): void {
    $field = Field::factory()->create([
        'handle' => 'link',
        'type' => Link::class,
        'settings' => ['advancedFields' => ['target', 'title'], 'fullGraphqlData' => false],
    ]);
    $blockType = EntryType::factory()->withField($field)->create(['handle' => 'cta', 'hasTitleField' => false]);
    $blocks = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $section = Section::factory()->withEntryTypes(EntryType::factory()->withField($blocks)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $elements = app(ElementCapabilities::class);
    $owner = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], ['blocks' => [
        'entries' => [['cta' => ['link' => ['type' => 'url', 'value' => 'https://example.com', 'target' => '_blank', 'title' => 'Example site']]]],
    ]])['element'];
    [$block] = Entry::find()->id($owner['id'])->one()->getFieldValue('blocks')->all();
    $schema = $elements->fieldSchema('entries', id: $owner['id'])['schema']['properties']['blocks'];

    expect(array_keys($schema['properties']['entries']['items']['properties']['cta']['properties']['link']['properties']))
        ->toBe(['type', 'value', 'label', 'target', 'title']);

    $elements->update('entries', id: $owner['id'], fields: ['blocks' => [
        'entries' => [['cta' => ['id' => $block->id, 'link' => ['type' => 'url', 'value' => 'https://example.com/new']]]],
    ]]);
    $link = Entry::find()->id($owner['id'])->one()->getFieldValue('blocks')->one()->getFieldValue('link');

    expect($link->getUrl())->toBe('https://example.com/new')
        ->and($link->target)->toBe('_blank')
        ->and($link->title)->toBe('Example site');
});

it('keeps the advanced attributes an update leaves out of links in Content Blocks within Matrix entries', function (): void {
    $field = Field::factory()->create([
        'handle' => 'link',
        'type' => Link::class,
        'settings' => ['advancedFields' => ['target'], 'fullGraphqlData' => true],
    ]);
    $details = Field::factory()->create([
        'handle' => 'details',
        'type' => ContentBlock::class,
        'settings' => [
            'fieldLayouts' => [
                Str::uuid()->toString() => [
                    'tabs' => [[
                        'uid' => Str::uuid()->toString(),
                        'name' => 'Content',
                        'elements' => [['uid' => Str::uuid()->toString(), 'type' => CustomField::class, 'fieldUid' => $field->uid]],
                    ]],
                ],
            ],
        ],
    ]);
    Fields::refreshFields();
    $blockType = EntryType::factory()->withField($details)->create(['handle' => 'cta', 'hasTitleField' => false]);
    $blocks = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $section = Section::factory()->withEntryTypes(EntryType::factory()->withField($blocks)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $elements = app(ElementCapabilities::class);
    $owner = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], ['blocks' => [
        'entries' => [['cta' => ['details' => ['link' => ['type' => 'url', 'value' => 'https://example.com', 'target' => '_blank']]]]],
    ]])['element'];
    [$block] = Entry::find()->id($owner['id'])->one()->getFieldValue('blocks')->all();

    $elements->update('entries', id: $owner['id'], fields: ['blocks' => [
        'entries' => [['cta' => ['id' => $block->id, 'details' => ['link' => ['type' => 'url', 'value' => 'https://example.com/new']]]]],
    ]]);
    $link = Entry::find()->id($owner['id'])->one()->getFieldValue('blocks')->one()->getFieldValue('details')->getFieldValue('link');

    expect($link->getUrl())->toBe('https://example.com/new')
        ->and($link->target)->toBe('_blank');
});

it('sets full links in the “URL only” GraphQL mode, and only changes the URL when given a string', function (): void {
    $field = Field::factory()->create([
        'handle' => 'link',
        'type' => Link::class,
        'settings' => ['showLabelField' => true, 'advancedFields' => ['target'], 'fullGraphqlData' => false],
    ]);
    $section = Section::factory()->withEntryTypes(EntryType::factory()->withField($field)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $elements = app(ElementCapabilities::class);
    $id = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Linked'], ['link' => 'https://example.com'])['element']['id'];
    $elements->update('entries', id: $id, fields: ['link' => ['type' => 'url', 'value' => 'https://example.com', 'label' => 'Example', 'target' => '_blank']]);
    $entry = Entry::find()->id($id)->one();

    expect($entry->getFieldValue('link')->getLabel())->toBe('Example')
        ->and($entry->getFieldValue('link')->target)->toBe('_blank');

    $elements->update('entries', id: $id, fields: ['link' => 'https://example.com/new']);
    $link = Entry::find()->id($id)->one()->getFieldValue('link');

    expect($link->getUrl())->toBe('https://example.com/new')
        ->and($link->getLabel())->toBe('Example')
        ->and($link->target)->toBe('_blank');

    // Element reference tags are kept as they’re given, rather than rendered as URLs
    $reference = sprintf('{entry:%s@%s:url}', $id, $entry->siteId);
    $elements->update('entries', id: $id, fields: ['link' => $reference]);

    expect(Entry::find()->id($id)->one()->getFieldValue('link')->serialize())->toMatchArray(['type' => 'entry', 'value' => $reference]);
});

it('only shows and accepts the custom fields the user can see', function (): void {
    $secret = Field::factory()->create(['handle' => 'secret', 'type' => PlainText::class]);
    $teaser = Field::factory()->create(['handle' => 'teaser', 'type' => PlainText::class]);
    // Only shown to users who aren’t admins.
    $hidden = new CustomField(config: ['fieldUid' => $secret->uid])->userCondition([
        'class' => UserCondition::class,
        'conditionRules' => [['class' => AdminConditionRule::class, 'value' => false]],
    ]);
    $layout = FieldLayout::factory()->withContentTab([new CustomField(config: ['fieldUid' => $teaser->uid]), $hidden])->create();
    $section = Section::factory()->withEntryTypes(EntryType::factory()->withFieldLayout($layout)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $elements = app(ElementCapabilities::class);
    $id = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Entry'], ['teaser' => 'Teaser'])['element']['id'];
    $entry = Entry::find()->id($id)->one();
    $entry->setFieldValue('secret', 'Hidden value');
    app(Elements::class)->saveElement($entry);

    expect($elements->get('entries', id: $entry->id)['element'])->toHaveKey('teaser')->not->toHaveKey('secret')
        ->and($elements->fieldSchema('entries', id: $entry->id)['schema']['properties'])->toHaveKey('teaser')->not->toHaveKey('secret')
        ->and(fn () => $elements->update('entries', id: $entry->id, fields: ['secret' => 'Changed']))
        ->toThrow(ToolCallException::class);

    expect(Entry::find()->id($entry->id)->one()->getFieldValue('secret'))->toBe('Hidden value');
});

it('sets entry post and expiry dates from date strings, and rejects invalid ones', function (): void {
    $elements = app(ElementCapabilities::class);
    $created = $elements->create('entries', [
        'sectionId' => $this->section->id,
        'title' => 'Dated',
        'postDate' => '2026-01-15T10:00:00+02:00',
        'expiryDate' => '2027-01-15T00:00:00Z',
    ], ['summary' => 'Summary'])['element'];
    $entry = Entry::find()->id($created['id'])->status(null)->one();

    expect($entry->postDate->getTimestamp())->toBe(strtotime('2026-01-15T08:00:00Z'))
        ->and($entry->expiryDate->getTimestamp())->toBe(strtotime('2027-01-15T00:00:00Z'));

    $elements->update('entries', id: $created['id'], attributes: ['expiryDate' => null]);

    expect(Entry::find()->id($created['id'])->status(null)->one()->expiryDate)->toBeNull()
        ->and(fn () => $elements->update('entries', id: $created['id'], attributes: ['postDate' => 'not-a-date']))
        ->toThrow(ToolCallException::class, '/postDate');
});

it('creates live entries only for users who can save entries in the section', function (): void {
    $uid = $this->section->uid;
    $user = User::factory()->withPermissions([])->create(['admin' => false]);
    $permissions = app(UserPermissions::class);
    $permissions->saveUserPermissions($user->id, ['accessCp', 'accessMcp', "viewEntries:$uid", "createEntries:$uid"]);
    Passport::actingAs($user, ['mcp:write'], 'craft-mcp');
    $create = fn (string $title, array $arguments = []) => McpRequest::send($this, 'tools/call', [
        'name' => 'elements_create',
        'arguments' => ['type' => 'entries', 'attributes' => ['sectionId' => $this->section->id, 'title' => $title], 'fields' => ['summary' => 'Summary'], ...$arguments],
    ])->assertOk();
    $find = fn (string $title) => Entry::find()->sectionId($this->section->id)->title($title)->drafts(null)->status(null)->one();

    // “Create entries” alone only allows drafts
    $create('Live')
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_contains($text, 'asUnpublishedDraft'));
    expect($find('Live'))->toBeNull();

    $create('Draft', ['asUnpublishedDraft' => true])->assertJsonPath('result.isError', false);
    expect($find('Draft')?->getIsUnpublishedDraft())->toBeTrue();

    // With “Save entries”, the user can create live entries they author, but not ones authored by someone else
    $permissions->saveUserPermissions($user->id, ['accessCp', 'accessMcp', "viewEntries:$uid", "createEntries:$uid", "saveEntries:$uid", "viewPeerEntries:$uid"]);

    $create('Live')->assertJsonPath('result.isError', false);
    expect($find('Live'))->not->toBeNull()
        ->and($find('Live')->getIsDraft())->toBeFalse();

    $create('Peer', ['attributes' => ['sectionId' => $this->section->id, 'title' => 'Peer', 'authorId' => User::query()->firstOrFail()->id]])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_contains($text, 'not authorized to create live entries'));
    expect($find('Peer'))->toBeNull();
});

it('filters listed entries by view or save permission', function (): void {
    Edition::set(Edition::Pro);
    $uid = $this->section->uid;
    $elements = app(ElementCapabilities::class);
    $writer = User::factory()->withPermissions([])->create(['admin' => false]);
    app(UserPermissions::class)->saveUserPermissions($writer->id, ['accessCp', 'accessMcp', "viewEntries:$uid", "viewPeerEntries:$uid", "saveEntries:$uid"]);
    $own = $elements->create('entries', ['sectionId' => $this->section->id, 'title' => 'Own', 'authorId' => $writer->id], ['summary' => 'Own'])['element']['id'];
    $peer = $elements->create('entries', ['sectionId' => $this->section->id, 'title' => 'Peer'], ['summary' => 'Peer'])['element']['id'];

    Passport::actingAs($writer, ['mcp:write'], 'craft-mcp');
    $call = fn (string $tool, array $arguments) => McpRequest::send($this, 'tools/call', ['name' => $tool, 'arguments' => $arguments])
        ->assertOk()
        ->assertJsonPath('result.isError', false);
    $list = fn (array $criteria): array => collect($call('elements_list', [
        'type' => 'entries',
        'criteria' => ['sectionId' => $this->section->id, ...$criteria],
    ])->json('result.structuredContent.elements'))->pluck('id')->sort()->values()->all();

    $call('elements_schema', ['type' => 'entries'])
        ->assertJsonPath('result.structuredContent.criteria.properties.editable.description', 'Whether to only return entries that the user has permission to view.')
        ->assertJsonPath('result.structuredContent.criteria.properties.savable.description', 'Whether to only return entries that the user has permission to save.');

    expect($list(['editable' => true]))->toBe([$own, $peer])
        ->and($list(['savable' => true]))->toBe([$own])
        ->and($list(['savable' => false]))->toBe([$peer]);
});

it('saves new entries as drafts for users who can only create entries in a section that requires approval', function (): void {
    Edition::set(Edition::Pro);
    $workflow = Workflow::query()->create([
        'uid' => Str::uuid7()->toString(),
        'name' => 'Editorial review',
        'stages' => [[
            'uid' => Str::uuid7()->toString(),
            'name' => 'Editor approval',
            'type' => UserReviewStage::class,
            'settings' => ['approvalsRequired' => 1, 'userGroups' => []],
        ]],
    ]);
    Section::query()->whereKey($this->section->id)->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $uid = $this->section->uid;
    $user = User::factory()->withPermissions([])->create(['admin' => false]);
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessCp', 'accessMcp', "viewEntries:$uid", "createEntries:$uid"]);
    Passport::actingAs($user, ['mcp:write'], 'craft-mcp');

    McpRequest::send($this, 'tools/call', [
        'name' => 'elements_create',
        'arguments' => ['type' => 'entries', 'attributes' => ['sectionId' => $this->section->id, 'title' => 'Reviewed'], 'fields' => ['summary' => 'Summary']],
    ])
        ->assertOk()
        ->assertJsonPath('result.isError', false);

    $entry = Entry::find()->sectionId($this->section->id)->title('Reviewed')->drafts(null)->status(null)->one();
    expect($entry?->getIsUnpublishedDraft())->toBeTrue();

    McpRequest::send($this, 'tools/call', [
        'name' => 'elements_create',
        'arguments' => ['type' => 'entries', 'attributes' => ['sectionId' => $this->section->id, 'title' => 'Disabled', 'enabled' => false], 'fields' => ['summary' => 'Summary']],
    ])
        ->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_contains($text, 'asUnpublishedDraft'));

    expect(Entry::find()->sectionId($this->section->id)->title('Disabled')->drafts(null)->status(null)->one())->toBeNull();
});

/**
 * Creates a section whose entries have a `blocks` Matrix field of `block` entries, which have a `text` field and an
 * `innerBlocks` Matrix field of `block` entries too.
 *
 * @param  array<string, mixed>  $blocksSettings
 */
function mcpNestedBlocksSection(array $blocksSettings = [], SiteModel ...$sites): Section
{
    $text = Field::factory()->create(['handle' => 'text', 'type' => PlainText::class]);
    $blockType = EntryType::factory()->create(['handle' => 'block', 'hasTitleField' => false, 'titleFormat' => '{id}']);
    $innerBlocks = Field::factory()->create([
        'handle' => 'innerBlocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $blockType->update(['fieldLayoutId' => FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $text->uid]),
        new CustomField(config: ['fieldUid' => $innerBlocks->uid]),
    ])->create()->id]);
    $blocks = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id], ...$blocksSettings],
    ]);
    $section = Section::factory()->withSites(...$sites)->withEntryTypes(EntryType::factory()->withField($blocks)->create())->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    return $section;
}

/** @return list<string|null> */
function mcpNestedTexts(int $ownerId, string $field = 'blocks'): array
{
    return array_map(
        static fn (Entry $entry): ?string => $entry->getFieldValue('text'),
        mcpNestedEntries($ownerId, $field),
    );
}

/** @return list<Entry> */
function mcpNestedEntries(int $ownerId, string $field = 'blocks'): array
{
    $owner = Entry::find()->id($ownerId)->drafts(null)->status(null)->one();

    return array_values(Entry::find()->owner($owner)->field($field)->drafts(null)->status(null)->all());
}

it('applies the nested element safeguards to fields that aren’t Matrix', function (): void {
    $text = Field::factory()->create(['handle' => 'text', 'type' => PlainText::class]);
    EntryType::factory()->create([
        'handle' => 'block',
        'fieldLayoutId' => FieldLayout::factory()->withContentTab([new CustomField(config: ['fieldUid' => $text->uid])])->create()->id,
    ]);
    $blocks = Field::factory()->create(['handle' => 'blocks', 'type' => BlocksField::class]);
    $entryType = EntryType::factory()->withField($blocks)->create();
    $section = Section::factory()->withEntryTypes($entryType)->create();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $entry = new Entry(['sectionId' => $section->id, 'typeId' => $entryType->id]);
    $schema = app(CustomFieldSchema::class);
    $given = [['block' => ['text' => 'First']], ['block' => ['text' => 'Second']]];

    expect($schema->prepareValues($entry, ['blocks' => ['blocks' => $given]])['blocks']['sortOrder'])->toBe(['new:1', 'new:2'])
        ->and(fn () => $schema->prepareValues($entry, ['blocks' => ['sortOrder' => ['new:1'], 'blocks' => $given]]))
        ->toThrow(ToolCallException::class, 'blocks: Add new:2 to `sortOrder`, which lists the blocks to keep in order')
        ->and($schema->forElement($entry)['properties']['blocks']['properties'])->toHaveKey('delete');
});

it('deletes Matrix entries only when they’re listed in delete', function (): void {
    $section = mcpNestedBlocksSection();
    $elements = app(ElementCapabilities::class);
    $id = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], ['blocks' => ['entries' => [
        ['block' => ['text' => 'First']],
        ['block' => ['text' => 'Second']],
        ['block' => ['text' => 'Third']],
    ]]])['element']['id'];
    [$first, $second, $third] = mcpNestedEntries($id);

    expect(fn () => $elements->update('entries', id: $id, fields: ['blocks' => ['sortOrder' => [$second->id, $third->id]]]))
        ->toThrow(ToolCallException::class, "blocks: `sortOrder` leaves out existing entries $first->id.")
        ->and(fn () => $elements->update('entries', id: $id, fields: ['blocks' => ['sortOrder' => [$second->uid, $third->id]]]))
        ->toThrow(ToolCallException::class, "leaves out existing entries $first->id.")
        ->and(fn () => $elements->update('entries', id: $id, fields: ['blocks' => ['sortOrder' => [$first->id, $second->id, $third->id], 'delete' => [$first->id]]]))
        ->toThrow(ToolCallException::class, "$first->id can’t be listed in both `sortOrder` and `delete`.")
        ->and(fn () => $elements->update('entries', id: $id, fields: ['blocks' => ['delete' => [999999]]]))
        ->toThrow(ToolCallException::class, '`delete` lists 999999, which aren’t entries in this field.');

    // Values that name no entries keep them all
    $elements->update('entries', id: $id, fields: ['blocks' => ['delete' => []]]);
    $elements->update('entries', id: $id, fields: ['blocks' => []]);
    expect(mcpNestedTexts($id))->toBe(['First', 'Second', 'Third']);

    $elements->update('entries', id: $id, fields: ['blocks' => ['delete' => [$second->id]]]);
    expect(mcpNestedTexts($id))->toBe(['First', 'Third']);

    // Entries given by UUID are checked like IDs
    $elements->update('entries', id: $id, fields: ['blocks' => [
        'delete' => [$first->uid],
        'entries' => [['block' => ['id' => "uid:$third->uid", 'text' => 'Edited']]],
    ]]);
    expect(mcpNestedTexts($id))->toBe(['Edited'])
        ->and(array_column(mcpNestedEntries($id), 'id'))->toBe([$third->id]);

    $elements->update('entries', id: $id, fields: ['blocks' => [
        'sortOrder' => ['new1'],
        'delete' => [$third->id],
        'entries' => [['block' => ['id' => 'new1', 'text' => 'Replacement']]],
    ]]);
    expect(mcpNestedTexts($id))->toBe(['Replacement']);
});

it('applies the same Matrix rules within nested Matrix fields', function (): void {
    $section = mcpNestedBlocksSection();
    $elements = app(ElementCapabilities::class);
    $id = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], ['blocks' => ['entries' => [
        ['block' => ['text' => 'Column', 'innerBlocks' => ['entries' => [
            ['block' => ['text' => 'A']],
            ['block' => ['text' => 'B']],
        ]]]],
    ]]])['element']['id'];
    [$column] = mcpNestedEntries($id);
    [$a, $b] = mcpNestedEntries($column->id, 'innerBlocks');
    $update = fn (array $inner, int|string|null $columnId = null): array => $elements->update('entries', id: $id, fields: [
        'blocks' => ['entries' => [['block' => ['id' => $columnId ?? $column->id, 'innerBlocks' => $inner]]]],
    ]);

    // The parent entry can be given by ID or UUID
    foreach ([$column->id, "uid:$column->uid"] as $columnId) {
        expect(fn () => $update(['sortOrder' => [$b->id]], $columnId))
            ->toThrow(ToolCallException::class, "blocks[$column->id].innerBlocks: `sortOrder` leaves out existing entries $a->id.");
    }

    $update([
        'sortOrder' => [$b->id, 'new1'],
        'delete' => [$a->id],
        'entries' => [['block' => ['id' => 'new1', 'text' => 'C']]],
    ]);

    expect(mcpNestedTexts($column->id, 'innerBlocks'))->toBe(['B', 'C'])
        ->and(mcpNestedTexts($id))->toBe(['Column']);

    $schema = $elements->fieldSchema('entries', context: ['sectionId' => $section->id])['schema']['properties']['blocks'];

    expect($schema['properties'])->toHaveKey('delete')
        ->and($schema['properties']['entries']['items']['properties']['block']['properties']['innerBlocks']['properties'])->toHaveKey('delete');
});

it('returns the nested entries of the Matrix fields it saved', function (): void {
    $section = mcpNestedBlocksSection();
    $elements = app(ElementCapabilities::class);
    $owner = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], [
        'blocks' => ['entries' => [['block' => ['text' => 'Live']]]],
    ])['element'];
    [$nested] = $owner['blocks'];

    expect($nested['entryType'])->toBe('block')
        ->and($nested['id'])->toBe(mcpNestedEntries($owner['id'])[0]->id);

    // A draft saves its own copy of a nested entry it changes, which clients need the ID of to keep editing it
    $draftId = app(Drafts::class)->create(type: 'entries', id: $owner['id'])['draft']['id'];
    [$copy] = $elements->update('entries', id: $draftId, fields: [
        'blocks' => ['entries' => [['block' => ['id' => (string) $nested['id'], 'text' => 'Draft']]]],
    ])['element']['blocks'];

    expect($copy['id'])->not->toBe($nested['id'])
        ->and(Entry::find()->id($copy['id'])->drafts(null)->status(null)->one()->getFieldValue('text'))->toBe('Draft')
        ->and(Entry::find()->id($nested['id'])->status(null)->one()->getFieldValue('text'))->toBe('Live');
});

it('lists an owner’s nested entries by their position', function (): void {
    $section = mcpNestedBlocksSection();
    $elements = app(ElementCapabilities::class);
    $id = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], ['blocks' => ['entries' => [
        ['block' => ['text' => 'A']],
        ['block' => ['text' => 'B']],
        ['block' => ['text' => 'C']],
    ]]])['element']['id'];
    [$a, $b, $c] = array_column(mcpNestedEntries($id), 'id');
    $elements->update('entries', id: $id, fields: ['blocks' => ['sortOrder' => [$c, $a, $b]]]);

    $list = fn (array $criteria): array => array_column(
        $elements->list(McpRequest::context('elements_list'), 'entries', $criteria)->structuredContent['elements'],
        'id',
    );

    expect($list(['ownerId' => $id]))->toBe([$c, $a, $b])
        // Queries that don’t join the owners table still list
        ->and($list(['sectionId' => $section->id]))->toBe([$id]);
});

it('moves nested entries within their field and into other owners', function (): void {
    $section = mcpNestedBlocksSection();
    $elements = app(ElementCapabilities::class);
    $entries = app(EntryCapabilities::class);
    $ownerId = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], ['blocks' => ['entries' => [
        ['block' => ['text' => 'A']],
        ['block' => ['text' => 'B', 'innerBlocks' => ['entries' => [
            ['block' => ['text' => 'X', 'innerBlocks' => ['entries' => [['block' => ['text' => 'X1']]]]]],
            ['block' => ['text' => 'Y']],
        ]]]],
    ]]])['element']['id'];
    [$a, $b] = array_column(mcpNestedEntries($ownerId), 'id');
    [$x] = array_column(mcpNestedEntries($b, 'innerBlocks'), 'id');

    // A dot path returns the whole tree along it in one call
    $tree = $elements->get('entries', id: $ownerId, fields: ['blocks.innerBlocks.innerBlocks'])['element'];
    expect($tree['blocks'][1]['innerBlocks'][0]['innerBlocks'][0])->toMatchArray(['entryType' => 'block'])
        ->and(Entry::find()->id($tree['blocks'][1]['innerBlocks'][0]['innerBlocks'][0]['id'])->one()->getFieldValue('text'))->toBe('X1');

    // Within a field, the entry keeps its ID
    $moved = $entries->moveNested(id: $b, ownerId: $ownerId, position: ['index' => 0]);
    expect($moved['id'])->toBe($b)
        ->and(array_column($moved['entries'], 'id'))->toBe([$b, $a]);

    // Into another owner, a copy with its nested entries replaces it
    $moved = $entries->moveNested(id: $x, ownerId: $b, toOwnerId: $ownerId, toField: 'blocks', position: ['before' => $a]);
    expect($moved['id'])->not->toBe($x)
        ->and(array_column($moved['entries'], 'id'))->toBe([$b, $moved['id'], $a])
        ->and(mcpNestedTexts($moved['id'], 'innerBlocks'))->toBe(['X1'])
        ->and(mcpNestedTexts($b, 'innerBlocks'))->toBe(['Y'])
        ->and(Entry::find()->id($x)->status(null)->exists())->toBeFalse();

    // In a draft, only the draft changes
    $draftId = app(Drafts::class)->create(type: 'entries', id: $ownerId)['draft']['id'];
    $entries->moveNested(id: $a, ownerId: $draftId, position: ['index' => 0]);
    expect(mcpNestedTexts($draftId))->toBe(['A', 'B', 'X'])
        ->and(mcpNestedTexts($ownerId))->toBe(['B', 'X', 'A']);

    // Out of a nested entry the draft has its own copy of, only the draft changes too
    $draftB = $elements->update('entries', id: $draftId, fields: [
        'blocks' => ['entries' => [['block' => ['id' => (string) $b, 'text' => 'B']]]],
    ])['element']['blocks'][1]['id'];
    [$y] = array_column(mcpNestedEntries($draftB, 'innerBlocks'), 'id');
    $entries->moveNested(id: $y, ownerId: $draftB, toOwnerId: $draftId, toField: 'blocks');

    expect(mcpNestedTexts($draftId))->toBe(['A', 'B', 'X', 'Y'])
        ->and(mcpNestedTexts($ownerId))->toBe(['B', 'X', 'A'])
        ->and(mcpNestedTexts($b, 'innerBlocks'))->toBe(['Y'])
        ->and(fn () => $entries->moveNested(id: $b, ownerId: $ownerId, toOwnerId: $b, toField: 'innerBlocks'))
        ->toThrow(ToolCallException::class, 'into itself')
        ->and(fn () => $entries->moveNested(id: $b, ownerId: $ownerId, position: ['after' => 999999]))
        ->toThrow(ToolCallException::class, 'Entry 999999 isn’t in the target field.');
});

it('moves nested entries in the given site', function (): void {
    $site = SiteModel::factory()->create();
    // The field doesn’t propagate, so entries added in the other site exist only there
    $section = mcpNestedBlocksSection(['propagationMethod' => 'none'], $site);
    $elements = app(ElementCapabilities::class);
    $ownerId = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'])['element']['id'];
    $elements->update('entries', id: $ownerId, siteId: $site->id, fields: ['blocks' => ['entries' => [
        ['block' => ['text' => 'A']],
        ['block' => ['text' => 'B']],
    ]]]);
    $owner = Entry::find()->id($ownerId)->siteId($site->id)->one();
    [$a, $b] = Entry::find()->owner($owner)->field('blocks')->status(null)->ids();

    $moved = app(EntryCapabilities::class)->moveNested(id: $b, ownerId: $ownerId, position: ['index' => 0], siteId: $site->id);

    expect(array_column($moved['entries'], 'id'))->toBe([$b, $a]);
});

it('moves nested entries of entries that require approval only within drafts', function (): void {
    Edition::set(Edition::Pro);
    $section = mcpNestedBlocksSection();
    $elements = app(ElementCapabilities::class);
    $ownerId = $elements->create('entries', ['sectionId' => $section->id, 'title' => 'Owner'], ['blocks' => ['entries' => [
        ['block' => ['text' => 'A']],
        ['block' => ['text' => 'B']],
    ]]])['element']['id'];
    [$a, $b] = array_column(mcpNestedEntries($ownerId), 'id');
    $workflow = Workflow::query()->create([
        'uid' => Str::uuid7()->toString(),
        'name' => 'Editorial review',
        'stages' => [[
            'uid' => Str::uuid7()->toString(),
            'name' => 'Editor approval',
            'type' => UserReviewStage::class,
            'settings' => ['approvalsRequired' => 1, 'userGroups' => []],
        ]],
    ]);
    Section::query()->whereKey($section->id)->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();

    expect(fn () => app(EntryCapabilities::class)->moveNested(id: $b, ownerId: $ownerId, position: ['index' => 0]))
        ->toThrow(ToolCallException::class, "Entry $ownerId requires approval.")
        ->and(mcpNestedTexts($ownerId))->toBe(['A', 'B']);

    $draftId = app(Drafts::class)->create(type: 'entries', id: $ownerId)['draft']['id'];
    app(EntryCapabilities::class)->moveNested(id: $b, ownerId: $draftId, position: ['index' => 0]);

    expect(mcpNestedTexts($draftId))->toBe(['B', 'A'])
        ->and(mcpNestedTexts($ownerId))->toBe(['A', 'B']);
});

it('requires save permissions to create live entries', function (): void {
    config()->set('passport.public_key', openssl_pkey_get_details(passportKey())['key']);
    $sectionUid = $this->section->uid;
    $basePermissions = ['accessCp', 'accessMcp', "viewEntries:$sectionUid", "createEntries:$sectionUid"];
    $user = User::factory()->withPermissions($basePermissions)->create(['admin' => false]);
    $call = function (string $title, array $arguments = []) use ($user): array {
        Passport::actingAs($user->refresh(), ['mcp:admin'], 'craft-mcp');

        return McpRequest::send($this, 'tools/call', ['name' => 'elements_create', 'arguments' => [
            'type' => 'entries',
            ...$arguments,
            'attributes' => ['sectionId' => $this->section->id, 'title' => $title, ...($arguments['attributes'] ?? [])],
            'fields' => ['summary' => 'Summary'],
        ]])->assertOk()->json('result');
    };

    $denied = $call('Live entry');
    $draft = $call('Unpublished draft', ['asUnpublishedDraft' => true]);

    expect($denied['isError'])->toBeTrue()
        ->and($denied['content'][0]['text'])->toContain('asUnpublishedDraft')
        ->and(Entry::find()->sectionId($this->section->id)->title('Live entry')->status(null)->drafts(null)->exists())->toBeFalse()
        ->and($draft['isError'])->toBeFalse()
        ->and(Entry::find()->id($draft['structuredContent']['element']['id'])->drafts()->status(null)->one()?->getIsUnpublishedDraft())->toBeTrue();

    app(UserPermissions::class)->saveUserPermissions($user->id, [...$basePermissions, "saveEntries:$sectionUid"]);
    $live = $call('Live entry');

    expect($live['isError'])->toBeFalse()
        ->and(Entry::find()->id($live['structuredContent']['element']['id'])->status(null)->one()?->getIsDraft())->toBeFalse();

    app(UserPermissions::class)->saveUserPermissions($user->id, [
        ...$basePermissions, "saveEntries:$sectionUid", "viewPeerEntries:$sectionUid", "changeAuthorForPeerEntries:$sectionUid",
    ]);
    $peer = $call('Peer entry', ['attributes' => ['authorId' => User::query()->firstOrFail()->id]]);

    expect($peer['isError'])->toBeTrue()
        ->and($peer['content'][0]['text'])->toContain('not authorized to create live entries')
        ->and(Entry::find()->sectionId($this->section->id)->title('Peer entry')->status(null)->drafts(null)->exists())->toBeFalse();
});
