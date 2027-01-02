<?php

declare(strict_types=1);

use CraftCms\Cms\Ai\Assistant\AssistantAgent;
use CraftCms\Cms\Ai\Assistant\McpTools;
use CraftCms\Cms\Ai\Http\Controllers\AssistantController;
use CraftCms\Cms\Ai\Http\Controllers\SkillsController;
use CraftCms\Cms\Ai\Models\AgentSkill;
use CraftCms\Cms\Ai\Settings;
use CraftCms\Cms\Ai\Tasks\Assistant;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Str;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Skills\Skill;
use Laravel\Passport\Passport;
use Symfony\Component\Yaml\Yaml;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    config(['ai.providers' => ['anthropic' => ['driver' => 'anthropic', 'key' => 'sk-test']]]);
    app()->instance(Settings::class, new Settings([
        'defaults' => ['text' => ['provider' => 'anthropic']],
    ]));
    Edition::set(Edition::Pro);

    actingAs(UserModel::factory()->create(['admin' => true])->asElement());
});

/**
 * Signs an MCP client in with write access, as a user who can edit the primary site.
 *
 * @param  list<string>  $permissions
 */
function mcpUser(array $permissions): void
{
    enableMcp();
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    $user = UserModel::factory()->withPermissions(['accessCp', 'useCraftMcp', 'accessMcp', 'editSite:'.Sites::getPrimarySite()->uid, ...$permissions])->create(['admin' => false]);
    Passport::actingAs($user, ['mcp:write'], 'craft-mcp');
}

function skill(string $title): AgentSkill
{
    return AgentSkill::query()->create([
        'title' => $title,
        'description' => "Use for $title.",
        'body' => "Instructions for $title.",
    ]);
}

it('creates, edits, and deletes skills from the utility, refusing a title another skill has', function (): void {
    postJson(action([SkillsController::class, 'store']), [
        'title' => 'Voice',
        'description' => 'Use when writing copy.',
        'body' => 'Write in a warm, plain voice.',
    ])->assertOk()->assertJsonPath('skill.title', 'Voice');

    $skill = AgentSkill::query()->sole();

    postJson(action([SkillsController::class, 'store']), [
        'title' => 'Voice',
        'description' => 'Another voice.',
        'body' => 'Write in another voice.',
    ])->assertJsonValidationErrors('title');

    patchJson(action([SkillsController::class, 'update'], ['skillId' => $skill->id]), [
        'title' => 'Voice',
        'description' => 'Use when writing copy.',
        'body' => 'Write in a calm voice.',
    ])->assertOk();

    expect($skill->fresh()->body)->toBe('Write in a calm voice.');

    getJson(action([SkillsController::class, 'index']))
        ->assertOk()
        ->assertJsonPath('skills.0.body', 'Write in a calm voice.');

    deleteJson(action([SkillsController::class, 'destroy'], ['skillId' => $skill->id]))->assertOk();

    expect(AgentSkill::query()->exists())->toBeFalse();
});

it('goes on to edit a skill created from a page, so saving again updates it', function (): void {
    post(action([SkillsController::class, 'store']), [
        'title' => 'Voice',
        'description' => 'Use when writing copy.',
        'body' => 'Write in a warm, plain voice.',
    ])->assertRedirect(Url::cpUrl('ai-skills/'.AgentSkill::query()->sole()->id));
});

it('only lets users who can use the utility manage skills', function (): void {
    $skill = skill('Voice');
    actingAs(UserModel::factory()->withPermissions(['accessCp', 'accessUtilities', Assistant::PERMISSION])->create(['admin' => false])->asElement());

    postJson(action([SkillsController::class, 'store']), ['title' => 'Teaser', 'description' => 'Use for teasers.', 'body' => 'Write a teaser.'])->assertForbidden();
    deleteJson(action([SkillsController::class, 'destroy'], ['skillId' => $skill->id]))->assertForbidden();
    getJson(action([SkillsController::class, 'index']))->assertForbidden();

    expect(AgentSkill::query()->pluck('title')->all())->toBe(['Voice']);
});

it('offers the skills whose titles match what the user typed after /', function (): void {
    skill('Teaser');
    skill('Alt text');
    skill('Translation');

    getJson(action([AssistantController::class, 'skills'], ['query' => '/te']))
        ->assertOk()
        ->assertJsonPath('*.label', ['Alt text', 'Teaser']);
});

it('offers the assistant every skill to load, and follows the skills the user chose', function (): void {
    $loadable = skill('Voice');
    $chosen = skill('Teaser');
    AssistantAgent::fake(['Done.']);

    postJson(action([AssistantController::class, 'run']), [
        'threadId' => (string) Str::uuid(),
        'runId' => (string) Str::uuid(),
        'messages' => [['id' => (string) Str::uuid(), 'role' => 'user', 'content' => 'Write a teaser']],
        'forwardedProps' => ['context' => [
            ['type' => 'craft:skill', 'ref' => 'ref-1', 'skillId' => $chosen->id],
        ]],
    ])->assertOk()->streamedContent();

    AssistantAgent::assertPrompted(function (AgentPrompt $prompt) use ($loadable, $chosen): bool {
        $descriptions = collect($prompt->agent->skills())->mapWithKeys(fn (Skill $skill): array => [$skill->name => $skill->description]);
        $instructions = $prompt->agent->instructions();

        return $descriptions->all() == [$loadable->name() => $loadable->description, $chosen->name() => $chosen->description]
            && str_contains($instructions, "<skill_content name=\"{$chosen->name()}\">\n{$chosen->body}")
            && ! str_contains($instructions, $loadable->body);
    });
});

it('shows the chat which skill the model loaded, by its title, while the model gets its instructions', function (): void {
    $skill = skill('Voice');
    $threadId = (string) Str::uuid();
    AssistantAgent::fake([new ToolCall('call_1', 'LoadSkill', ['name' => $skill->name()]), 'Done.']);

    $content = postJson(action([AssistantController::class, 'run']), [
        'threadId' => $threadId,
        'runId' => (string) Str::uuid(),
        'messages' => [['id' => (string) Str::uuid(), 'role' => 'user', 'content' => 'Write a teaser']],
    ])->assertOk()->streamedContent();

    preg_match_all('/^data: (.+)$/m', $content, $lines);
    $result = collect($lines[1])->map(fn (string $line): mixed => Json::decode($line))->firstWhere('type', 'TOOL_CALL_RESULT');
    $stored = ConversationMessage::query()->where('role', 'assistant')->sole()->tool_results[0]['result'];
    $reloaded = getJson(action([AssistantController::class, 'show'], ['threadId' => $threadId]))->json('messages.1.parts.0.output');

    expect(Json::decode($result['content']))->toBe(['skill' => 'Voice'])
        ->and(Json::decode($reloaded))->toBe(['skill' => 'Voice'])
        ->and($stored)->toContain($skill->body);
});

it('shows the chat the error when the model loads a skill that doesn’t exist, rather than a loaded skill', function (): void {
    skill('Voice');
    AssistantAgent::fake([new ToolCall('call_1', 'LoadSkill', ['name' => 'deleted-999']), 'Done.']);

    $content = postJson(action([AssistantController::class, 'run']), [
        'threadId' => (string) Str::uuid(),
        'runId' => (string) Str::uuid(),
        'messages' => [['id' => (string) Str::uuid(), 'role' => 'user', 'content' => 'Write a teaser']],
    ])->assertOk()->streamedContent();

    preg_match_all('/^data: (.+)$/m', $content, $lines);
    $result = collect($lines[1])->map(fn (string $line): mixed => Json::decode($line))->firstWhere('type', 'TOOL_CALL_RESULT');

    expect($result['content'])->toContain('deleted-999')
        ->and(json_decode($result['content'], true))->not->toHaveKey('skill');
});

it('lets MCP clients create, edit, and delete skills, refusing a title another skill has', function (): void {
    mcpUser(['accessUtilities', 'utility:ai-guidance']);
    $voice = skill('Voice');

    $created = McpRequest::send($this, 'tools/call', ['name' => 'skills_create', 'arguments' => ['title' => 'Teaser', 'description' => 'Use for teasers.', 'instructions' => 'Write a teaser.']])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.instructions', 'Write a teaser.');

    expect($created->json('result.structuredContent.cpEditUrl'))->toBe(Url::cpUrl('ai-skills/'.$created->json('result.structuredContent.id')));
    McpRequest::send($this, 'tools/call', ['name' => 'skills_update', 'arguments' => ['id' => $voice->id, 'description' => 'Use for anything written.']])
        ->assertOk()
        ->assertJsonPath('result.isError', false);

    expect(AgentSkill::query()->orderBy('title')->pluck('description', 'title')->all())->toBe([
        'Teaser' => 'Use for teasers.',
        'Voice' => 'Use for anything written.',
    ])
        ->and($voice->refresh()->body)->toBe('Instructions for Voice.');

    McpRequest::send($this, 'tools/call', ['name' => 'skills_update', 'arguments' => ['id' => $voice->id, 'title' => 'Teaser']])
        ->assertOk()
        ->assertJsonPath('result.isError', true);
    McpRequest::send($this, 'tools/call', ['name' => 'skills_delete', 'arguments' => ['id' => $voice->id]])
        ->assertOk()
        ->assertJsonPath('result.structuredContent', ['deleted' => true, 'id' => $voice->id]);

    expect(AgentSkill::query()->pluck('title')->all())->toBe(['Teaser']);
});

it('only links MCP clients to edit skills if the user can use the control panel', function (): void {
    enableMcp();
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    $user = UserModel::factory()->withPermissions(['useCraftMcp', 'accessMcp', 'accessUtilities', 'utility:ai-guidance'])->create(['admin' => false]);
    Passport::actingAs($user, ['mcp:write'], 'craft-mcp');

    McpRequest::send($this, 'tools/call', ['name' => 'skills_create', 'arguments' => ['title' => 'Teaser', 'description' => 'Use for teasers.', 'instructions' => 'Write a teaser.']])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.title', 'Teaser')
        ->assertJsonPath('result.structuredContent.cpEditUrl', null);
});

it('only offers MCP clients the skills to manage, and links to edit them, if the user can use the utility', function (): void {
    mcpUser([]);
    skill('Voice');

    $tools = array_column(McpRequest::tools($this), 'name');

    McpRequest::send($this, 'tools/call', ['name' => 'skills_list', 'arguments' => []])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.skills.0.cpEditUrl', null);
    expect($tools)->toContain('skills_list')
        ->not->toContain('skills_create')
        ->not->toContain('skills_update')
        ->not->toContain('skills_delete');
});

it('serves skills through the MCP skills extension, as SKILL.md files that match their entries', function (): void {
    mcpUser([]);
    // The slug is cut after its 50th character, a hyphen, and the description needs quoting in YAML.
    $skill = AgentSkill::query()->create([
        'title' => str_repeat('a', 49).' Bcd',
        'description' => 'Use for: "quoted" #tags, and more.',
        'body' => "# Heading\n\n---\n\nBody.",
    ]);
    $name = str_repeat('a', 49)."-$skill->id";
    $uri = "skill://$name/SKILL.md";

    // An empty object, which says the server doesn’t read directories.
    expect(McpRequest::send($this, 'server/discover')->assertOk()->getContent())->toContain('"io.modelcontextprotocol/skills":{}');

    $listed = McpRequest::send($this, 'skills/list')
        ->assertOk()
        ->assertJsonPath('result.resultType', 'complete')
        ->assertJsonPath('result.ttlMs', 0)
        ->assertJsonPath('result.cacheScope', 'private')
        ->json('result.skills');

    expect($listed)->toHaveCount(1)
        ->and($listed[0]['uri'])->toBe($uri)
        ->and($listed[0]['frontmatter'])->toBe(['name' => $name, 'description' => 'Use for: "quoted" #tags, and more.'])
        ->and($name)->toMatch('/^[a-z0-9]+(-[a-z0-9]+)*$/')
        ->and(strlen($name))->toBeLessThanOrEqual(64);

    $read = McpRequest::send($this, 'resources/read', ['uri' => $uri])
        ->assertOk()
        ->assertJsonPath('result.contents.0.uri', $uri)
        ->assertJsonPath('result.contents.0.mimeType', 'text/markdown')
        ->json('result.contents.0.text');

    expect($listed[0]['resources'])->toBe([[
        'uri' => $uri,
        'digest' => 'sha256:'.hash('sha256', $read),
        'size' => strlen($read),
    ]])
        ->and(preg_match('/\A---\n(.*?)\n---\n\n(.*)\z/s', $read, $matches))->toBe(1)
        ->and(Yaml::parse($matches[1]))->toBe($listed[0]['frontmatter'])
        ->and($matches[2])->toBe("# Heading\n\n---\n\nBody.\n");

    McpRequest::send($this, 'skills/get', ['uri' => $uri])
        ->assertOk()
        ->assertJsonPath('result.skill', $listed[0])
        ->assertJsonPath('result.cacheScope', 'private');

    // Renaming a skill moves it to a new URI, and the old one no longer serves it.
    $skill->update(['title' => 'Voice']);

    McpRequest::send($this, 'skills/get', ['uri' => $uri])
        ->assertJsonPath('error.code', -32602);
    McpRequest::send($this, 'resources/read', ['uri' => $uri])
        ->assertJsonPath('error.code', -32602);
    McpRequest::send($this, 'skills/get', ['uri' => "skill://voice-$skill->id/SKILL.md"])
        ->assertOk()
        ->assertJsonPath('result.skill.frontmatter.name', "voice-$skill->id");
});

it('lets the assistant manage skills, but not load them as MCP clients do', function (): void {
    request()->setUserResolver(static fn () => auth()->user());
    $tools = app(McpTools::class);

    expect($tools->call('skills_create', ['title' => 'Teaser', 'description' => 'Use for teasers.', 'instructions' => 'Write a teaser.']))->not->toStartWith('Error:')
        ->and($tools->call('skills_list', []))->toStartWith('Error: There’s no tool called skills_list.')
        ->and(AgentSkill::query()->pluck('title')->all())->toBe(['Teaser']);
});
