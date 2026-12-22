<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\DeletionBlockers\Contracts\DeletionBlockerInterface;
use CraftCms\Cms\Element\DeletionBlockers\Contracts\ReplaceableDeletionBlockerInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element as BaseElement;
use CraftCms\Cms\Element\Elements as ElementService;
use CraftCms\Cms\Element\ElementTypes;
use CraftCms\Cms\Element\Events\DefineDeletionBlockers;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Entries as EntriesField;
use CraftCms\Cms\Http\PreviewRequestPreparer;
use CraftCms\Cms\Http\Routing\ActionRoute;
use CraftCms\Cms\Mcp\Elements\BaseElementAdapter;
use CraftCms\Cms\Mcp\Elements\ElementAdapterRegistry;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Section\Models\Section as SectionModel;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

beforeEach(function (): void {
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');

    $this->call = fn (string $tool, array $arguments): TestResponse => McpRequest::send($this, 'tools/call', [
        'name' => $tool,
        'arguments' => $arguments,
    ])->assertOk();
});

it('describes each element type through elements_schema and the element type resources', function (): void {
    $types = McpRequest::send($this, 'resources/read', ['uri' => 'craft://element-types'])->json('result.contents.0.text');
    $assets = McpRequest::send($this, 'resources/read', ['uri' => 'craft://element-types/assets'])->json('result.contents.0.text');
    $asset = McpRequest::send($this, 'resources/read', ['uri' => 'craft://element-types/asset'])->json('result.contents.0.text');

    expect(Json::decode($types)['types'])->toBe([
        ['type' => 'entries', 'name' => 'Entries', 'elementType' => Entry::class, 'schema' => 'craft://element-types/entries'],
        ['type' => 'assets', 'name' => 'Assets', 'elementType' => Asset::class, 'schema' => 'craft://element-types/assets'],
        ['type' => 'users', 'name' => 'Users', 'elementType' => UserElement::class, 'schema' => 'craft://element-types/users'],
        ['type' => 'addresses', 'name' => 'Addresses', 'elementType' => Address::class, 'schema' => 'craft://element-types/addresses'],
    ])
        ->and(Json::decode($assets))->not->toHaveKey('createAttributes')
        ->and(Json::decode($assets)['notes'][0])->toContain('assets_create')
        ->and($asset)->toBe($assets);

    ($this->call)('elements_schema', ['type' => 'entries'])
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.createAttributes.required', ['sectionId'])
        ->assertJsonPath('result.structuredContent.createAttributes.properties.slug.description', 'The entry’s slug.')
        ->assertJsonPath('result.structuredContent.createAttributes.properties.typeId.description', 'The ID of the entry type that contains the entry. New entries default to the section’s first entry type.')
        ->assertJsonPath('result.structuredContent.updateAttributes.properties.postDate.type', ['string', 'null'])
        ->assertJsonPath('result.structuredContent.attributes.properties.postDate.description', 'The entry’s post date.')
        ->assertJsonPath('result.structuredContent.attributes.properties.typeId.type', 'integer')
        ->assertJsonPath('result.structuredContent.criteria.properties.sectionId.description', 'Narrows the query results based on the sections the entries belong to, per the sections’ IDs.')
        ->assertJsonPath('result.structuredContent.criteria.properties.field.description', 'Narrows the query results based on the field the entries are contained by.')
        ->assertJsonPath('result.structuredContent.criteria.properties.status.anyOf.2.type', 'null')
        ->assertJsonPath('result.structuredContent.criteria.properties.level.anyOf.0.type', 'integer')
        ->assertJsonPath('result.structuredContent.attributes.properties.structureId.type', ['integer', 'null'])
        ->assertJsonPath('result.structuredContent.criteria.properties.status.description', 'Narrows the query results based on the entries’ statuses. Pass null to include all statuses.')
        ->assertJsonPath('result.structuredContent.criteria.properties.level.description', 'Narrows the query results based on the entries’ level within the structure.')
        ->assertJsonPath('result.structuredContent.criteria.properties.ancestorOf.description', 'Narrows the query results to only entries that are ancestors of another entry in its structure, provided by its ID.')
        ->assertJsonPath('result.structuredContent.duplicateModes', ['unpublished', 'canonical']);

    ($this->call)('elements_schema', ['type' => 'assets'])
        ->assertJsonPath('result.isError', false)
        ->assertJsonMissingPath('result.structuredContent.criteria.properties.level')
        ->assertJsonMissingPath('result.structuredContent.criteria.properties.drafts')
        ->assertJsonMissingPath('result.structuredContent.attributes.properties.structureId');
});

it('rejects element tool inputs that the type does not accept', function (string $tool, array $arguments, string $message): void {
    ($this->call)($tool, $arguments)
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_contains($text, $message));
})->with([
    'unknown type' => ['elements_get', ['type' => 'widgets', 'id' => 1], 'Unsupported element type [widgets]. Supported types: entries, assets, users, addresses.'],
    'criteria of the wrong type' => ['elements_list', ['type' => 'entries', 'criteria' => ['sectionId' => 'news']], 'Invalid criteria for entries: /sectionId:'],
    'missing create attribute' => ['elements_create', ['type' => 'entries', 'attributes' => ['title' => 'No section']], 'Invalid attributes for entries:'],
    'undeclared update attribute' => ['elements_update', ['type' => 'addresses', 'id' => 1, 'attributes' => ['id' => 2]], 'Invalid attributes for addresses: Object contains unexpected additional properties: `id`'],
    'context for a type with one layout' => ['elements_field_schema', ['type' => 'users', 'context' => ['sectionId' => 1]], 'Users do not accept a field-schema context.'],
    'asset creation without a file' => ['elements_create', ['type' => 'assets', 'attributes' => ['title' => 'Logo']], 'Create assets with assets_create, which accepts the file to upload.'],
]);

it('manages element types that plugins register with an adapter', function (): void {
    app(ElementTypes::class)->register(TestMcpPluginElement::class);
    app(ElementAdapterRegistry::class)->register(TestMcpPluginElementAdapter::class);

    $created = ($this->call)('elements_create', ['type' => 'widgets', 'attributes' => ['title' => 'Sprocket']])
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent.element');

    ($this->call)('elements_update', ['type' => 'widgets', 'id' => $created['id'], 'attributes' => ['title' => 'Cog']])
        ->assertJsonPath('result.isError', false);
    ($this->call)('elements_list', ['type' => 'widgets'])
        ->assertJsonPath('result.structuredContent.count', 1)
        ->assertJsonPath('result.structuredContent.elements.0.id', $created['id']);
    ($this->call)('elements_get', ['type' => 'widgets', 'id' => $created['id']])
        ->assertJsonPath('result.structuredContent.element.title', 'Cog');
    ($this->call)('elements_update', ['type' => 'widgets', 'id' => $created['id'], 'attributes' => ['slug' => 'cog']])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'Invalid attributes for widgets: Object contains unexpected additional properties: `slug`. Call elements_schema for the accepted attributes.');
    ($this->call)('elements_schema', ['type' => 'widgets'])
        ->assertJsonPath('result.structuredContent.criteria.properties.level.anyOf.0.type', 'integer')
        ->assertJsonPath('result.structuredContent.attributes.properties.structureId.type', ['integer', 'null'])
        ->assertJsonMissingPath('result.structuredContent.criteria.properties.revisions');
    ($this->call)('elements_delete', ['type' => 'widgets', 'id' => $created['id']])
        ->assertJsonPath('result.structuredContent.deleted', true);

    expect(TestMcpPluginElement::find()->id($created['id'])->exists())->toBeFalse();
});

it('deletes elements only once the deletion blockers are acknowledged', function (): void {
    $target = EntryModel::factory()->createElement();
    EntryModel::factory()->withField('links', EntriesField::class, value: [$target->id])->createElementWithFields();

    $refused = ($this->call)('elements_delete', ['type' => 'entries', 'id' => $target->id])
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');

    expect($refused)->toMatchArray(['deleted' => false, 'blockers' => [['summary' => 'The entry is related by 1 other entry.', 'replaceable' => true]]])
        ->and(($this->call)('elements_delete', ['type' => 'entries', 'id' => $target->id, 'acknowledgement' => 'made-up'])->json('result.structuredContent.deleted'))->toBeFalse()
        ->and(Entry::find()->id($target->id)->status(null)->exists())->toBeTrue();

    ($this->call)('elements_delete', ['type' => 'entries', 'id' => $target->id, 'acknowledgement' => $refused['acknowledgement']])
        ->assertJsonPath('result.structuredContent', ['deleted' => true]);

    expect(Entry::find()->id($target->id)->status(null)->exists())->toBeFalse();
});

it('replaces relations to a deleted element with another element the user can edit', function (): void {
    $target = EntryModel::factory()->createElement();
    $replacement = EntryModel::factory()->createElement();
    $result = EntryModel::factory()->withField('links', EntriesField::class, value: [$target->id])->createElementWithFields();
    $relatedIds = fn (): array => DB::table(Table::RELATIONS)
        ->where('sourceId', $result->element->id)
        ->where('fieldId', $result->fields->get('links')->id)
        ->pluck('targetId')
        ->all();

    ($this->call)('elements_delete', ['type' => 'entries', 'id' => $target->id, 'replaceRelationsWith' => $target->id])
        ->assertJsonPath('result.isError', true);
    ($this->call)('elements_delete', ['type' => 'entries', 'id' => $target->id, 'hardDelete' => true, 'replaceRelationsWith' => $replacement->id])
        ->assertJsonPath('result.content.0.text', 'replaceRelationsWith can’t be combined with hardDelete.');
    ($this->call)('elements_delete', ['type' => 'entries', 'id' => $target->id, 'replaceRelationsWith' => $replacement->id])
        ->assertJsonPath('result.structuredContent', ['deleted' => true]);

    expect($relatedIds())->toBe([$replacement->id]);
});

it('resolves every replaceable blocker when replacing references, and dispatches their jobs after the delete', function (): void {
    $target = EntryModel::factory()->createElement();
    $replacement = EntryModel::factory()->createElement();
    McpTestReplaceFormReferences::$replaced = [];

    // A plugin keeps references to entries in its own table, and other plugin data refers to them too
    Event::listen(function (DefineDeletionBlockers $event) use ($target): void {
        if ($event->elements->ids()->all() === [$target->id]) {
            $event->blockers[] = new McpTestFormReferencesBlocker([$target->id]);
            $event->blockers[] = new McpTestReportsBlocker;
        }
    });

    expect(($this->call)('elements_delete', ['type' => 'entries', 'id' => $target->id])->json('result.structuredContent.blockers'))->toBe([
        ['summary' => '1 form redirects to the entry.', 'replaceable' => true],
        ['summary' => 'Reports include the entry.'],
    ]);

    // Replacing references takes care of the plugin’s blocker, but not of blockers it can’t replace
    $refused = ($this->call)('elements_delete', ['type' => 'entries', 'id' => $target->id, 'replaceRelationsWith' => $replacement->id])
        ->json('result.structuredContent');

    expect($refused['blockers'])->toBe([['summary' => 'Reports include the entry.']])
        ->and(McpTestReplaceFormReferences::$replaced)->toBe([]);

    ($this->call)('elements_delete', ['type' => 'entries', 'id' => $target->id, 'replaceRelationsWith' => $replacement->id, 'acknowledgement' => $refused['acknowledgement']])
        ->assertJsonPath('result.structuredContent', ['deleted' => true]);

    expect(McpTestReplaceFormReferences::$replaced)->toBe([[[$target->id], $replacement->id, false]]);
});

it('transfers a deleted user’s entries to another user when asked', function (): void {
    $author = User::factory()->createElement();
    $admin = User::query()->firstOrFail();
    $entry = EntryModel::factory()
        ->hasAttached(User::query()->find($author->id), ['sortOrder' => 0], 'authors')
        ->createElement();

    expect(($this->call)('elements_delete', ['type' => 'users', 'id' => $author->id])->json('result.structuredContent.blockers.0.summary'))
        ->toBe('1 entry has the user assigned as an author.');

    ($this->call)('elements_delete', ['type' => 'entries', 'id' => $entry->id, 'transferContentTo' => $admin->id])
        ->assertJsonPath('result.content.0.text', 'transferContentTo only applies to users.');
    ($this->call)('elements_delete', ['type' => 'users', 'id' => $author->id, 'transferContentTo' => $admin->id])
        ->assertJsonPath('result.structuredContent', ['deleted' => true]);

    expect(Entry::find()->id($entry->id)->status(null)->one()->getAuthorIds())->toBe([$admin->id]);
});

it('saves drafts for any adapter whose element type has drafts', function (): void {
    app(ElementAdapterRegistry::class)->register(TestMcpDraftEntryAdapter::class);
    $section = SectionModel::factory()->withEntryTypes(EntryTypeModel::factory()->create())->create();

    $created = ($this->call)('elements_create', ['type' => 'test-entries', 'attributes' => ['sectionId' => $section->id, 'title' => 'MCP draft'], 'asUnpublishedDraft' => true])
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');
    $updated = ($this->call)('elements_update', ['type' => 'test-entries', 'id' => $created['element']['id'], 'attributes' => ['title' => 'MCP draft 2']])
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');

    expect($created['savedAsDraft'])->toBeTrue()
        ->and($created['instructions'])->toStartWith('The entry was saved as an unpublished draft')
        ->and($updated['savedAsDraft'])->toBeTrue()
        ->and($updated['element']['id'])->toBe($created['element']['id'])
        ->and(Entry::find()->id($created['element']['id'])->drafts()->status(null)->one()->title)->toBe('MCP draft 2')
        ->and(Entry::find()->drafts()->draftOf(false)->title('MCP draft*')->status(null)->count())->toBe(1);
});

class TestMcpDraftEntryAdapter extends BaseElementAdapter
{
    public static function handle(): string
    {
        return 'test-entries';
    }

    public static function elementType(): string
    {
        return Entry::class;
    }

    protected function createAttributesSchema(): array
    {
        return ['type' => 'object', 'properties' => ['sectionId' => ['type' => 'integer'], 'title' => ['type' => 'string']]];
    }

    protected function updateAttributesSchema(): array
    {
        return ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]];
    }
}

class TestMcpPluginElement extends BaseElement
{
    #[Override]
    public static function displayName(): string
    {
        return 'Widget';
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return 'Widgets';
    }

    #[Override]
    public static function hasStructures(): bool
    {
        return true;
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return true;
    }

    #[Override]
    public function canView(UserElement $user): bool
    {
        return true;
    }

    #[Override]
    public function canSave(UserElement $user): bool
    {
        return true;
    }

    #[Override]
    public function canDelete(UserElement $user): bool
    {
        return true;
    }
}

class TestMcpPluginElementAdapter extends BaseElementAdapter
{
    public static function handle(): string
    {
        return 'widgets';
    }

    public static function elementType(): string
    {
        return TestMcpPluginElement::class;
    }

    protected function createAttributesSchema(): array
    {
        return $this->updateAttributesSchema();
    }

    protected function updateAttributesSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['title' => ['type' => 'string']],
            'additionalProperties' => false,
        ];
    }
}

it('explains when the edition’s user limit prevents creating users', function (): void {
    Edition::set(Edition::Team);
    User::factory()->count(5 - User::query()->count())->create();

    ($this->call)('elements_create', ['type' => 'users', 'attributes' => ['email' => 'new@example.com', 'username' => 'new']])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'This site has reached the Craft Team limit of 5 users. Upgrading to Craft Pro would allow more users.');

    expect(McpRequest::send($this, 'tools/call', ['name' => 'info_get'])->json('result.structuredContent.instructions'))
        ->toContain('- More than 5 users (Craft Pro): elements_create with type: users');
});

it('gets preview URLs that show disabled entries and drafts as they are saved', function (): void {
    $entryType = EntryTypeModel::factory()->create();
    $section = SectionModel::factory()->withEntryTypes($entryType)->create([
        'previewTargets' => [['label' => 'Primary entry page', 'urlFormat' => '{url}', 'refresh' => '1']],
    ]);
    SectionSiteSettings::query()->where('sectionId', $section->id)->update(['hasUrls' => true, 'uriFormat' => 'news/{slug}']);
    Sections::refreshSections();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'MCP preview', 'slug' => 'mcp-preview']);
    $entry->enabled = false;
    app(ElementService::class)->saveElement($entry);
    $draft = app(Drafts::class)->createDraft($entry, User::query()->firstOrFail()->id, name: 'MCP draft');

    $tokenRoute = function (string $url): array|false {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

        return app(RouteTokens::class)->getTokenRoute($params[Cms::config()->routing->tokenParam]);
    };
    $previewRoute = ActionRoute::uriForSegments(['preview', 'preview'], false);

    $result = ($this->call)('elements_preview_url', ['type' => 'entries', 'id' => $entry->id])
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');

    expect($result['targets'][0]['label'])->toBe('Primary entry page')
        ->and($result['targets'][0]['url'])->toStartWith($entry->getUrl().'?')
        ->and($tokenRoute($result['targets'][0]['url']))->toBe([$previewRoute, [
            'elementType' => Entry::class,
            'canonicalId' => $entry->id,
            'siteId' => $entry->siteId,
            'draftId' => null,
        ]])
        ->and(strtotime($result['expires_at']))->toBeGreaterThan(time());

    // With no user in the token, the preview shows the disabled entry as it's saved
    app(PreviewRequestPreparer::class)->prepare($tokenRoute($result['targets'][0]['url'])[1]);
    expect(app(ElementService::class)->getPlaceholderElement($entry->id, $entry->siteId)?->id)->toBe($entry->id);

    // A draft's URL previews the draft, not its canonical entry
    $draftUrl = ($this->call)('elements_preview_url', ['type' => 'entries', 'id' => $draft->id])
        ->json('result.structuredContent.targets.0.url');
    expect($tokenRoute($draftUrl)[1]['draftId'])->toBe($draft->draftId);

    // Users have no URLs
    ($this->call)('elements_preview_url', ['type' => 'users', 'id' => User::query()->firstOrFail()->id])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'This user has no URL to preview.');

    // Users who can't view the entry can't get a URL for it
    Passport::actingAs(User::factory()->withPermissions(['accessCp', 'accessMcp'])->create(['admin' => false]), ['mcp:admin'], 'craft-mcp');
    ($this->call)('elements_preview_url', ['type' => 'entries', 'id' => $entry->id])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'Entry not found.');
});

it('limits an admin’s client without full access to the user attributes non-admins may set', function (): void {
    Edition::set(Edition::Pro);
    $admin = User::query()->where('admin', true)->firstOrFail();
    $target = User::factory()->create();
    Passport::actingAs($admin, ['mcp:read', 'mcp:write'], 'craft-mcp');

    foreach ([['admin' => true], ['newPassword' => 'Changed-password-1'], ['username' => 'renamed'], ['email' => 'renamed@example.com']] as $attributes) {
        ($this->call)('elements_update', ['type' => 'users', 'id' => $target->id, 'attributes' => $attributes])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', 'You are not authorized to set restricted user attributes: '.array_key_first($attributes).'.');
    }

    ($this->call)('elements_create', ['type' => 'users', 'attributes' => ['email' => 'mcp-admin@example.com', 'username' => 'mcp-admin', 'admin' => true]])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'You are not authorized to set restricted user attributes: admin.');

    $saved = User::query()->findOrFail($target->id);
    expect($saved->admin)->toBeFalsy()
        ->and($saved->password)->toBe($target->password)
        ->and($saved->username)->toBe($target->username)
        ->and($saved->email)->toBe($target->email)
        ->and(User::query()->where('username', 'mcp-admin')->exists())->toBeFalse();

    // Attributes any user with the right permissions may set still work
    ($this->call)('elements_update', ['type' => 'users', 'id' => $target->id, 'attributes' => ['firstName' => 'Renamed']])
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.element.firstName', 'Renamed');

    // With full access, the admin can set them
    Passport::actingAs($admin, ['mcp:admin'], 'craft-mcp');
    ($this->call)('elements_update', ['type' => 'users', 'id' => $target->id, 'attributes' => ['admin' => true]])
        ->assertJsonPath('result.isError', false);
    expect(User::query()->findOrFail($target->id)->admin)->toBeTruthy();
});

/** References to entries that a plugin keeps in its own table, which it can move to another entry. */
class McpTestFormReferencesBlocker implements ReplaceableDeletionBlockerInterface
{
    /** @param  int[]  $elementIds */
    public function __construct(private readonly array $elementIds) {}

    public function getReplacementJobs(ElementInterface $replacement): array
    {
        return [new McpTestReplaceFormReferences($this->elementIds, $replacement->id)];
    }

    public function isActive(): bool
    {
        return true;
    }

    public function getSummary(): string
    {
        return '1 form redirects to the entry.';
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

class McpTestReplaceFormReferences
{
    /** @var list<array{int[], int, bool}> */
    public static array $replaced = [];

    /** @param  int[]  $oldIds */
    public function __construct(private readonly array $oldIds, private readonly int $newId) {}

    public function handle(): void
    {
        // Records whether the target still exists, as jobs run once it's deleted
        self::$replaced[] = [$this->oldIds, $this->newId, Entry::find()->id($this->oldIds)->status(null)->exists()];
    }
}

class McpTestReportsBlocker implements DeletionBlockerInterface
{
    public function isActive(): bool
    {
        return true;
    }

    public function getSummary(): string
    {
        return 'Reports include the entry.';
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
