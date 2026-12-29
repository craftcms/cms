<?php

namespace crafttests\unit\mcp;

use Craft;
use craft\elements\Asset;
use craft\elements\conditions\assets\AssetCondition;
use craft\elements\deletionblockers\DeletionBlockerInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\DefineDeletionBlockersEvent;
use craft\events\RegisterDeletionSubjectTypesEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets as AssetsField;
use craft\fields\conditions\TextFieldConditionRule;
use craft\fields\PlainText;
use craft\mcp\configuration\ConfigurationTypeInterface;
use craft\mcp\configuration\ConfigurationTypeRegistry;
use craft\mcp\enums\ConfigurationOperation;
use craft\mcp\enums\ConfigurationType;
use craft\mcp\events\RegisteringConfigurationTypes;
use craft\mcp\schema\ConfigurationSchema;
use craft\mcp\schema\FieldLayoutConfig;
use craft\mcp\ServerFactory;
use craft\services\DeletionBlockers;
use craft\test\TestCase;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Transport\StdioTransport;
use yii\base\BaseObject;
use yii\base\Event;

/** Exercises a plugin configuration type, stored outside project config, through the configuration tools. */
class ConfigurationTypesTest extends TestCase
{
    protected function _before(): void
    {
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        McpTestNotes::$notes = [];
        McpTestNotes::$locked = false;
        McpTestNotes::$lockedDuringUpdate = null;
        McpTestNotes::$onRelease = null;
        McpTestBags::$created = null;
        Event::on(ConfigurationTypeRegistry::class, ConfigurationTypeRegistry::EVENT_REGISTER_TYPES, function (RegisteringConfigurationTypes $event): void {
            $event->types[] = new McpTestNotesType();
            $event->types[] = new McpTestNotesType('test-bags', McpTestBags::class, 'bag', 'bags', []);
            $event->types[] = new McpTestNotesType('test-blocked-notes', subjectType: 'test-note');
            $event->types[] = new McpTestNotesType('test-forms', McpTestForms::class, 'form', 'forms', [], layoutElementTypes: ['fieldLayout' => Entry::class, 'submissionFieldLayout' => Asset::class]);
        });
    }

    protected function _after(): void
    {
        Event::off(ConfigurationTypeRegistry::class, ConfigurationTypeRegistry::EVENT_REGISTER_TYPES);
        Craft::$app->getUser()->setIdentity(null);
    }

    public function testPluginTypesJoinTheConfigurationSchema(): void
    {
        $types = array_column($this->callTool('configuration_schema', [])['structuredContent']['types'], 'type');
        self::assertContains('sections', $types);
        self::assertContains('test-notes', $types);

        $schema = $this->callTool('configuration_schema', ['type' => 'test-notes', 'operation' => 'update'])['structuredContent'];
        $input = $schema['inputSchema'];
        self::assertSame(['storeId'], $input['properties']['scope']['required']);
        self::assertSame(['uid'], array_keys($input['properties']['identifier']['properties']));
        self::assertSame(['name', 'body'], array_keys($input['properties']['attributes']['properties']));
        self::assertContains('Test notes note.', $schema['notes']);
    }

    public function testScopeSelectsWhereRecordsLive(): void
    {
        $created = $this->callTool('configuration_create', ['type' => 'test-notes', 'scope' => ['storeId' => 2], 'attributes' => ['name' => 'Returns']]);
        self::assertFalse($created['isError'] ?? false, json_encode($created));
        $uid = $created['structuredContent']['item']['uid'];

        self::assertSame(0, $this->callTool('configuration_list', ['type' => 'test-notes', 'scope' => ['storeId' => 1]])['structuredContent']['count']);
        self::assertSame([$uid], array_column($this->callTool('configuration_list', ['type' => 'test-notes', 'scope' => ['storeId' => 2]])['structuredContent']['items'], 'uid'));
        $this->assertToolError($this->callTool('configuration_get', ['type' => 'test-notes', 'scope' => ['storeId' => 1], 'identifier' => ['uid' => $uid]]), 'Note not found.');
        $this->assertToolError($this->callTool('configuration_list', ['type' => 'test-notes']), 'Invalid test-notes list input');
    }

    public function testRevisionsCoverRecordsOutsideProjectConfig(): void
    {
        $scope = ['storeId' => 1];
        $created = $this->callTool('configuration_create', ['type' => 'test-notes', 'scope' => $scope, 'attributes' => ['name' => 'Shipping', 'body' => 'A']])['structuredContent'];
        $identifier = ['uid' => $created['item']['uid']];
        $read = $this->callTool('configuration_get', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier])['structuredContent'];
        self::assertSame($created['revision'], $read['revision']);

        // Someone else changes the stored record, outside MCP.
        McpTestNotes::$notes[1][$identifier['uid']]['body'] = 'B';

        $refused = $this->callTool('configuration_update', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier, 'attributes' => ['body' => 'C'], 'expectedRevision' => $read['revision']]);
        $this->assertToolError($refused, 'The test-notes record has changed since revision');
        self::assertSame('B', McpTestNotes::$notes[1][$identifier['uid']]['body']);
        self::assertFalse(McpTestNotes::$locked, 'A refused change releases the type’s lock.');

        $current = $this->callTool('configuration_get', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier])['structuredContent'];
        $updated = $this->callTool('configuration_update', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier, 'attributes' => ['body' => 'C'], 'expectedRevision' => $current['revision']]);
        self::assertFalse($updated['isError'] ?? false, json_encode($updated));
        self::assertSame(['uid' => $identifier['uid'], 'storeId' => 1, 'name' => 'Shipping', 'body' => 'C'], $updated['structuredContent']['item']);
        self::assertTrue(McpTestNotes::$lockedDuringUpdate, 'The type’s lock is held while the checked change is saved.');
        self::assertFalse(McpTestNotes::$locked, 'The type’s lock is released after the change.');

        // Another writer that was waiting on the lock changes the record as soon as it's released.
        McpTestNotes::$onRelease = fn (): string => McpTestNotes::$notes[1][$identifier['uid']]['body'] = 'E';
        $racing = $this->callTool('configuration_update', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier, 'attributes' => ['body' => 'D'], 'expectedRevision' => $updated['structuredContent']['revision']])['structuredContent'];
        self::assertSame('D', $racing['item']['body']);
        McpTestNotes::$onRelease = null;

        $stale = $this->callTool('configuration_update', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier, 'attributes' => ['body' => 'F'], 'expectedRevision' => $racing['revision']]);
        $this->assertToolError($stale, 'The test-notes record has changed since revision');
        self::assertSame('E', McpTestNotes::$notes[1][$identifier['uid']]['body']);
    }

    public function testPluginTypesDeleteWithoutBlockers(): void
    {
        // Plugin records don't need a `uid` or `id` field.
        McpTestNotes::$notes[2]['returns'] = ['storeId' => 2, 'name' => 'Returns'];
        $scope = ['storeId' => 2];
        $identifier = ['uid' => 'returns'];
        $read = $this->callTool('configuration_get', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier])['structuredContent'];

        $deleted = $this->callTool('configuration_delete', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier, 'expectedRevision' => $read['revision']]);
        self::assertFalse($deleted['isError'] ?? false, json_encode($deleted));
        self::assertSame(['type' => 'test-notes', 'deleted' => true], $deleted['structuredContent']);
        self::assertSame([], McpTestNotes::$notes[2]);
        self::assertFalse(McpTestNotes::$locked, 'The type’s lock is released after the delete.');
    }

    public function testPluginTypesReturnTheirSubjectsBlockers(): void
    {
        McpTestNotes::$notes[1]['returns'] = ['uid' => 'returns', 'storeId' => 1, 'name' => 'Returns'];
        $registerHandler = function (RegisterDeletionSubjectTypesEvent $event): void {
            $event->types['test-note'] = ['find' => fn (string $uid) => McpTestNotes::$notes[1][$uid] ?? null];
        };
        $defineHandler = function (DefineDeletionBlockersEvent $event): void {
            if ($event->type === 'test-note' && $event->subject['uid'] === 'returns') {
                $event->blockers[] = new McpTestNoteBlocker();
            }
        };
        Event::on(DeletionBlockers::class, DeletionBlockers::EVENT_REGISTER_SUBJECT_TYPES, $registerHandler);
        Event::on(DeletionBlockers::class, DeletionBlockers::EVENT_DEFINE_BLOCKERS, $defineHandler);
        $arguments = ['type' => 'test-blocked-notes', 'scope' => ['storeId' => 1], 'identifier' => ['uid' => 'returns']];

        try {
            $refused = $this->callTool('configuration_delete', $arguments)['structuredContent'];
            self::assertSame([['summary' => 'Orders use the note.']], $refused['blockers']);
            self::assertFalse($refused['deleted']);
            self::assertArrayHasKey('returns', McpTestNotes::$notes[1]);

            $deleted = $this->callTool('configuration_delete', [...$arguments, 'acknowledgement' => $refused['acknowledgement']]);
            self::assertSame(['type' => 'test-blocked-notes', 'deleted' => true], $deleted['structuredContent'], json_encode($deleted));
            self::assertSame([], McpTestNotes::$notes[1]);
        } finally {
            Event::off(DeletionBlockers::class, DeletionBlockers::EVENT_REGISTER_SUBJECT_TYPES, $registerHandler);
            Event::off(DeletionBlockers::class, DeletionBlockers::EVENT_DEFINE_BLOCKERS, $defineHandler);
        }
    }

    public function testPluginTypesWarnAboutConditionsForFieldsTheirLayoutsRemove(): void
    {
        $summary = new PlainText(['name' => 'Form Summary', 'handle' => 'formSummary']);
        self::assertTrue(Craft::$app->getFields()->saveField($summary), json_encode($summary->getErrors()));
        $layout = Craft::$app->getFields()->createLayout(['type' => Asset::class, 'tabs' => [
            ['name' => 'Content', 'elements' => [['type' => CustomField::class, 'fieldUid' => $summary->uid]]],
        ]]);
        self::assertTrue(Craft::$app->getFields()->saveLayout($layout));
        McpTestForms::$submissionLayoutId = $layout->id;
        $related = new AssetsField(['name' => 'Form Related', 'handle' => 'formRelated']);
        $related->setSelectionCondition(['class' => AssetCondition::class, 'elementType' => Asset::class, 'conditionRules' => [
            ['class' => TextFieldConditionRule::class, 'fieldUid' => $summary->uid, 'operator' => '=', 'value' => 'Yes'],
        ]]);
        self::assertTrue(Craft::$app->getFields()->saveField($related), json_encode($related->getErrors()));

        try {
            // Forms have a layout for their own entries and another for submissions, and the update only changes the second
            $updated = $this->callTool('configuration_update', ['type' => 'test-forms', 'identifier' => ['uid' => 'contact'], 'attributes' => ['submissionFieldLayout' => ['tabs' => [['name' => 'Content', 'elements' => []]]]]]);
            self::assertSame([[
                'label' => 'Form Related',
                'description' => 'The field’s selection condition will no longer filter by Form Summary.',
                'fix' => ['tool' => 'configuration_update', 'type' => 'fields', 'identifier' => ['uid' => $related->uid]],
            ]], $updated['structuredContent']['warnings'] ?? null, json_encode($updated));
        } finally {
            Craft::$app->getFields()->deleteField($related);
            Craft::$app->getFields()->deleteLayoutById($layout->id);
            Craft::$app->getFields()->deleteField($summary);
        }
    }

    public function testArgumentsStillAcceptFiveArguments(): void
    {
        $arguments = Craft::$app->get('mcp')->getCapabilityContainer()->get(ConfigurationSchema::class)
            ->arguments(ConfigurationType::Sections, ConfigurationOperation::Update, ['handle' => 'news'], ['name' => 'News'], []);

        self::assertSame(['currentHandle' => 'news', 'name' => 'News'], $arguments);
    }

    public function testArrayAttributesParametersReceiveTheAttributes(): void
    {
        $created = $this->callTool('configuration_create', ['type' => 'test-bags', 'attributes' => ['name' => 'Bag', 'size' => 3]]);
        self::assertFalse($created['isError'] ?? false, json_encode($created));
        self::assertSame(['name' => 'Bag', 'size' => 3], McpTestBags::$created);

        // A scalar parameter named attributes is an attribute like any other.
        $update = $this->callTool('configuration_schema', ['type' => 'test-bags', 'operation' => 'update'])['structuredContent']['inputSchema'];
        self::assertSame('string', $update['properties']['attributes']['properties']['attributes']['type']);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function assertToolError(array $result, string $message): void
    {
        self::assertTrue($result['isError'] ?? false, json_encode($result));
        self::assertStringContainsString($message, (string) $result['content'][0]['text']);
    }

    private function callTool(string $name, array $arguments): array
    {
        $input = tmpfile();
        foreach ([
            ['jsonrpc' => '2.0', 'id' => 'init', 'method' => 'initialize', 'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object)[],
                'clientInfo' => ['name' => 'configuration-types-test', 'version' => '1.0'],
            ]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 'call', 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object)$arguments]],
        ] as $message) {
            fwrite($input, json_encode($message) . "\n");
        }
        rewind($input);
        $outputPath = tempnam(sys_get_temp_dir(), 'craft-mcp-stdio-');

        Craft::$app->get('mcp')->getCapabilityContainer()->get(ServerFactory::class)->stdio()->run(new StdioTransport($input, fopen($outputPath, 'w')));

        foreach (array_filter(explode("\n", (string)file_get_contents($outputPath))) as $line) {
            $response = json_decode($line, true);
            if (($response['id'] ?? null) === 'call') {
                unlink($outputPath);
                return $response['result'] ?? $response;
            }
        }

        unlink($outputPath);
        self::fail('The MCP server did not respond to the tool call.');
    }
}

class McpTestNotesType implements ConfigurationTypeInterface
{
    /**
     * @param class-string $capability
     * @param list<string> $scope
     */
    public function __construct(
        private readonly string $handle = 'test-notes',
        private readonly string $capability = McpTestNotes::class,
        private readonly string $itemKey = 'note',
        private readonly string $itemsKey = 'notes',
        private readonly array $scope = ['storeId'],
        private readonly ?string $subjectType = null,
        private readonly array $layoutElementTypes = [],
    ) {
    }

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
        return McpTestNotes::$notes[$item['storeId'] ?? 0][$item['uid'] ?? ''] ?? null;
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

/** Notes stored in memory, per store, standing in for records outside project config. */
class McpTestNotes
{
    /** @var array<int, array<string, array<string, mixed>>> */
    public static array $notes = [];
    public static bool $locked = false;
    public static ?bool $lockedDuringUpdate = null;
    /** @var callable|null */
    public static $onRelease;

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
        $uid = 'note-' . (count(self::$notes[$storeId] ?? []) + 1);
        self::$notes[$storeId][$uid] = ['uid' => $uid, 'storeId' => $storeId, 'name' => $name, 'body' => $body];

        return $this->get($storeId, $uid);
    }

    public function update(int $storeId, ?string $uid = null, ?string $name = null, ?string $body = null): array
    {
        $note = $this->get($storeId, $uid)['note'];
        self::$lockedDuringUpdate = self::$locked;
        self::$notes[$storeId][$uid] = [...$note, ...array_filter(['name' => $name, 'body' => $body], fn ($value): bool => $value !== null)];

        return $this->get($storeId, $uid);
    }

    public function delete(int $storeId, ?string $uid = null): array
    {
        $this->get($storeId, $uid);
        unset(self::$notes[$storeId][$uid]);

        return ['deleted' => true];
    }
}

/** Takes its attributes as a single array, like the Sites capability. */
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

class McpTestNoteBlocker extends BaseObject implements DeletionBlockerInterface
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
