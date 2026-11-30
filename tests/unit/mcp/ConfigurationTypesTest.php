<?php

namespace crafttests\unit\mcp;

use Craft;
use craft\elements\User;
use craft\mcp\configuration\ConfigurationTypeInterface;
use craft\mcp\configuration\ConfigurationTypeRegistry;
use craft\mcp\enums\ConfigurationOperation;
use craft\mcp\events\RegisteringConfigurationTypes;
use craft\mcp\ServerFactory;
use craft\test\TestCase;
use Mcp\Exception\ToolCallException;
use Mcp\Server\Transport\StdioTransport;
use yii\base\Event;

/** Exercises a plugin configuration type, stored outside project config, through the configuration tools. */
class ConfigurationTypesTest extends TestCase
{
    protected function _before(): void
    {
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        McpTestNotes::$notes = [];
        Event::on(ConfigurationTypeRegistry::class, ConfigurationTypeRegistry::EVENT_REGISTER_TYPES, function(RegisteringConfigurationTypes $event) {
            $event->types[] = new McpTestNotesType();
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

        $current = $this->callTool('configuration_get', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier])['structuredContent'];
        $updated = $this->callTool('configuration_update', ['type' => 'test-notes', 'scope' => $scope, 'identifier' => $identifier, 'attributes' => ['body' => 'C'], 'expectedRevision' => $current['revision']]);
        self::assertFalse($updated['isError'] ?? false, json_encode($updated));
        self::assertSame(['uid' => $identifier['uid'], 'storeId' => 1, 'name' => 'Shipping', 'body' => 'C'], $updated['structuredContent']['item']);
    }

    private function assertToolError(array $result, string $message): void
    {
        self::assertTrue($result['isError'] ?? false, json_encode($result));
        self::assertStringContainsString($message, $result['content'][0]['text']);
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
    public function handle(): string
    {
        return 'test-notes';
    }

    public function capability(): string
    {
        return McpTestNotes::class;
    }

    public function itemKey(): string
    {
        return 'note';
    }

    public function itemsKey(): string
    {
        return 'notes';
    }

    public function lookupParameters(ConfigurationOperation $operation): array
    {
        return ['uid'];
    }

    public function scopeParameters(): array
    {
        return ['storeId'];
    }

    public function revisionData(array $item): mixed
    {
        return McpTestNotes::$notes[$item['storeId']][$item['uid']] ?? null;
    }

    public function notes(): array
    {
        return ['Test notes note.'];
    }

    public function deletionEffects(): array
    {
        return ['Deletes the note.'];
    }
}

/** Notes stored in memory, per store, standing in for records outside project config. */
class McpTestNotes
{
    /** @var array<int, array<string, array<string, mixed>>> */
    public static array $notes = [];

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
        self::$notes[$storeId][$uid] = [...$note, ...array_filter(['name' => $name, 'body' => $body], fn($value) => $value !== null)];

        return $this->get($storeId, $uid);
    }

    public function delete(int $storeId, ?string $uid = null): array
    {
        $this->get($storeId, $uid);
        unset(self::$notes[$storeId][$uid]);

        return ['deleted' => true];
    }
}
