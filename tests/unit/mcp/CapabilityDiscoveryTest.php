<?php

namespace crafttests\unit\mcp;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\config\GeneralConfig;
use craft\db\Connection;
use craft\elements\User;
use craft\mcp\AdminInstructions;
use craft\mcp\attributes\PublicMcp;
use craft\mcp\attributes\RequiresAdminChanges;
use craft\mcp\attributes\RequiresPermission;
use craft\mcp\CapabilityDiscovery;
use craft\mcp\CapabilityRegistry;
use craft\mcp\EditionFeatures;
use craft\mcp\ElementQueryFactory;
use craft\mcp\events\CollectingServerInstructions;
use craft\mcp\events\DiscoveringCapability;
use craft\mcp\public\Access;
use craft\mcp\PublicCapabilityDiscovery;
use craft\mcp\PublicElementTypes;
use craft\mcp\Settings;
use craft\oauth\Resource;
use craft\services\Elements;
use craft\services\Mcp as McpService;
use craft\services\OAuth;
use craft\services\Users;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Discovery\DiscovererInterface;
use Mcp\Server\Capability\Discovery\DiscoveryState;
use Mcp\Server\Capability\Registry\ToolReference;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\TestCase;
use yii\base\Event;
use yii\console\Application;

/** Plugin capabilities must follow the same discovery gates as core capabilities. */
class CapabilityDiscoveryTest extends TestCase
{
    private mixed $originalApp;
    private array $aliases;
    private string $timezone;
    private CapabilityDiscovery $discovery;
    private GeneralConfig $config;
    private DiscoveryTestApplication $app;

    protected function setUp(): void
    {
        $this->originalApp = Craft::$app;
        $this->aliases = Craft::$aliases;
        $this->timezone = date_default_timezone_get();
        $this->app = new DiscoveryTestApplication(['id' => 'discovery-test', 'basePath' => dirname(__DIR__, 3) . '/src']);
        $this->app->identity = new DiscoveryTestUser(['active' => true]);
        $this->app->set('mcp', new McpService(['tokenScopes' => [McpService::SCOPE_ADMIN]]));
        $this->app->set('oauth', new class() extends OAuth {
            public function getResource(string $id): Resource
            {
                return (new McpService())->getOAuthResource();
            }
        });
        $this->config = new GeneralConfig(['allowAdminChanges' => false]);
        $registry = new CapabilityRegistry([PluginTools::class]);
        $empty = new class() implements DiscovererInterface {
            public function discover(string $basePath, array $directories, array $excludeDirs = [], array $namePatterns = self::DEFAULT_NAME_PATERNS): DiscoveryState
            {
                return new DiscoveryState();
            }
        };
        $this->discovery = new CapabilityDiscovery($this->config, $registry, $empty);
    }

    protected function tearDown(): void
    {
        Event::off(McpService::class, McpService::EVENT_DISCOVERING_CAPABILITY);
        Event::off(AdminInstructions::class, AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS);
        Craft::$app = $this->originalApp;
        Craft::$aliases = $this->aliases;
        date_default_timezone_set($this->timezone);
    }

    public function testPermissionsAndAdminChangesControlPluginDiscovery(): void
    {
        self::assertSame(['plugin_read'], $this->toolNames($this->discovery->discover(__DIR__, [])));

        $this->app->identity->allowed = ['editContent'];
        self::assertSame(['plugin_edit', 'plugin_read'], $this->toolNames($this->discovery->discover(__DIR__, [])));

        $this->app->identity->admin = true;
        $toolNames = $this->toolNames($this->discovery->discover(__DIR__, []));
        self::assertSame(['plugin_edit', 'plugin_read'], $toolNames);

        $this->config->allowAdminChanges = true;
        self::assertSame(['plugin_configure', 'plugin_edit', 'plugin_read'], $this->toolNames($this->discovery->discover(__DIR__, [])));
    }

    #[DataProvider('tokenScopeProvider')]
    public function testTokenScopeControlsDiscovery(?array $scopes, array $expected): void
    {
        $this->app->identity->admin = true;
        $this->config->allowAdminChanges = true;
        Craft::$app->get('mcp')->tokenScopes = $scopes;

        self::assertSame($expected, $this->toolNames($this->discovery->discover(__DIR__, [])));
        self::assertSame(['plugin_configure', 'plugin_edit', 'plugin_read'], $this->toolNames($this->discovery->discoverStdio(__DIR__, [])));
    }

    public static function tokenScopeProvider(): array
    {
        return [
            'no token' => [null, []],
            'read' => [[McpService::SCOPE_READ], ['plugin_read']],
            'write' => [[McpService::SCOPE_READ, McpService::SCOPE_WRITE], ['plugin_edit', 'plugin_read']],
            'write alone' => [[McpService::SCOPE_WRITE], ['plugin_edit', 'plugin_read']],
            'admin' => [[McpService::SCOPE_READ, McpService::SCOPE_WRITE, McpService::SCOPE_ADMIN], ['plugin_configure', 'plugin_edit', 'plugin_read']],
        ];
    }

    public function testPublicPluginToolRequiresExplicitApproval(): void
    {
        $settings = new Settings(['publicEnabled' => true]);
        $access = new Access($settings, new PublicElementTypes(new ElementQueryFactory(new Elements(['bulkOpDb' => new Connection()]))));
        $public = new PublicCapabilityDiscovery($this->discovery, $access);
        self::assertSame([], $this->toolNames($public->discover(__DIR__, [])));

        $settings->publicTools = ['plugin_public'];
        self::assertSame(['plugin_public'], $this->toolNames($public->discover(__DIR__, [])));
        self::assertNotContains('plugin_public', $this->toolNames($this->discovery->discover(__DIR__, [])));
    }

    public function testPluginsCanHideCapabilitiesFromUsers(): void
    {
        $this->app->identity->allowed = ['editContent'];
        $users = [];
        Event::on(McpService::class, McpService::EVENT_DISCOVERING_CAPABILITY, function (DiscoveringCapability $event) use (&$users): void {
            $users[] = $event->user;
            if ($event->reference instanceof ToolReference && $event->reference->tool->name === 'plugin_edit' && !$event->user?->can('accessCp')) {
                $event->allowed = false;
            }
        });

        self::assertSame(['plugin_read'], $this->toolNames($this->discovery->discover(__DIR__, [])));
        self::assertSame(['plugin_read'], $this->toolNames($this->discovery->discoverStdio(__DIR__, [])));
        self::assertContains($this->app->identity, $users);

        $this->app->identity->allowed[] = 'accessCp';
        self::assertSame(['plugin_edit', 'plugin_read'], $this->toolNames($this->discovery->discover(__DIR__, [])));
        self::assertSame(['plugin_edit', 'plugin_read'], $this->toolNames($this->discovery->discoverStdio(__DIR__, [])));
    }

    public function testPluginsCannotHideApprovedPublicCapabilities(): void
    {
        Event::on(McpService::class, McpService::EVENT_DISCOVERING_CAPABILITY, function (DiscoveringCapability $event): void {
            $event->allowed = false;
        });
        $settings = new Settings(['publicEnabled' => true, 'publicTools' => ['plugin_public']]);
        $access = new Access($settings, new PublicElementTypes(new ElementQueryFactory(new Elements(['bulkOpDb' => new Connection()]))));

        self::assertSame(['plugin_public'], $this->toolNames((new PublicCapabilityDiscovery($this->discovery, $access))->discover(__DIR__, [])));
    }

    public function testServerInstructionsOnlyPointToInfoGetForControlPanelUsers(): void
    {
        $instructions = new AdminInstructions(
            new ElementQueryFactory(new Elements(['bulkOpDb' => new Connection()])),
            new EditionFeatures(new Users()),
        );
        Event::on(AdminInstructions::class, AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS, function (CollectingServerInstructions $event): void {
            $event->instructions[] = 'Start with account.get.';
        });

        $brief = $instructions->brief();
        self::assertStringNotContainsString('info_get', $brief);
        self::assertStringEndsWith("\n\nStart with account.get.", $brief);

        $this->app->identity->allowed = ['accessCp'];
        $brief = $instructions->brief();
        self::assertStringStartsWith('Call info_get', $brief);
        self::assertStringEndsWith("\n\nStart with account.get.", $brief);
    }

    public function testServerInstructionsIncludeConfiguredInstructionsForAllUsers(): void
    {
        $instructions = new AdminInstructions(
            new ElementQueryFactory(new Elements(['bulkOpDb' => new Connection()])),
            new EditionFeatures(new Users()),
        );
        $this->app->getConfig()->getMcp()
            ->instructions('Internal editorial notes.')
            ->serverInstructions(' Content is in Norwegian. ');
        Event::on(AdminInstructions::class, AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS, function (CollectingServerInstructions $event): void {
            $event->instructions[] = 'Start with account.get.';
        });

        $brief = $instructions->brief();
        self::assertStringEndsWith("authorization.\n\nContent is in Norwegian.\n\nStart with account.get.", $brief);
        self::assertStringNotContainsString('Internal editorial notes.', $brief);

        $this->app->identity->allowed = ['accessCp'];
        $brief = $instructions->brief();
        self::assertStringStartsWith('Call info_get', $brief);
        self::assertStringEndsWith("authorization.\n\nContent is in Norwegian.\n\nStart with account.get.", $brief);
        self::assertStringNotContainsString('Internal editorial notes.', $brief);
    }

    public function testPluginToolsCanUseMcpSdk09ClassNames(): void
    {
        $state = (new CapabilityRegistry([LegacyPluginTools::class]))->definitions();
        self::assertSame(['legacy_fail', 'legacy_greet'], $this->toolNames($state));

        $this->expectException(ToolCallException::class);
        (new LegacyPluginTools())->fail();
    }

    /**
     * `catch` blocks, `instanceof` checks, and type declarations don't trigger autoloading, so they must work in a fresh process where
     * nothing has used the mcp/sdk 0.9 names yet.
     */
    public function testMcpSdk09NamesWorkInCatchAndInstanceofOnFirstUse(): void
    {
        $code = <<<'PHP'
            require $argv[1];
            try {
                throw new Mcp\Server\Exception\ToolCallException('x');
            } catch (Mcp\Exception\ToolCallException) {
                echo 'caught,';
            }
            try {
                throw new Mcp\Client\Exception\ConnectionException('x');
            } catch (Mcp\Exception\ExceptionInterface) {
                echo 'caught,';
            }
            $tool = new Mcp\Schema\Tool(name: 't', title: null, inputSchema: ['type' => 'object'], description: null, annotations: null);
            echo (new Mcp\Server\Capability\Registry\ToolReference($tool, fn() => null)) instanceof Mcp\Capability\Registry\ToolReference ? 'instanceof,' : 'missed,';
            echo new Mcp\Server\Capability\Discovery\DiscoveryState() instanceof Mcp\Capability\Discovery\DiscoveryState ? 'state,' : 'missed,';
            echo (new ReflectionClass(Mcp\Server\Event\ToolListChangedEvent::class))->newInstanceWithoutConstructor() instanceof Mcp\Event\ToolListChangedEvent ? 'event,' : 'missed,';
            $takesServer = fn(Mcp\Server $server): string => 'server,';
            echo $takesServer((new ReflectionClass(Mcp\Server\Server::class))->newInstanceWithoutConstructor());
            $registry = (new ReflectionClass(Mcp\Server\Capability\Registry::class))->newInstanceWithoutConstructor();
            $takesRegistry = fn(Mcp\Capability\RegistryInterface $registry): string => 'registry,';
            echo $registry instanceof Mcp\Capability\Registry ? $takesRegistry($registry) : 'missed,';
            $logger = (new ReflectionClass(Mcp\Server\Capability\Logger\ClientLogger::class))->newInstanceWithoutConstructor();
            $takesLogger = fn(Mcp\Capability\Logger\ClientLogger $logger): string => 'logger,';
            echo $logger instanceof Mcp\Capability\Logger\ClientLogger ? $takesLogger($logger) : 'missed,';
            echo class_exists('Mcp\Capability\Attribute\MCPTool') ? 'case' : 'missed';
            PHP;

        $output = shell_exec(sprintf('%s -r %s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($code), escapeshellarg(dirname(__DIR__, 3) . '/vendor/autoload.php')));
        self::assertSame('caught,caught,instanceof,state,event,server,registry,logger,case', $output);
    }

    /**
     * Composer's phar loads psr/log 1.x before its scripts require a project's autoloader.
     */
    public function testAutoloaderLoadsAfterAnOlderPsrLogHasLoaded(): void
    {
        $code = <<<'PHP'
            namespace Psr\Log {
                interface LoggerInterface
                {
                    public function emergency($message, array $context = array());
                }
            }
            namespace {
                require $argv[1];
                echo 'loaded';
            }
            PHP;

        $output = shell_exec(sprintf('%s -r %s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($code), escapeshellarg(dirname(__DIR__, 3) . '/vendor/autoload.php')));
        self::assertSame('loaded', $output);
    }

    private function toolNames(DiscoveryState $state): array
    {
        $names = array_map(static fn ($reference): string => $reference->tool->name, array_values($state->getTools()));
        sort($names);
        return $names;
    }
}

class DiscoveryTestApplication extends Application
{
    public DiscoveryTestUser $identity;
    private ?\craft\services\Config $configService = null;

    public function getConfig(): \craft\services\Config
    {
        return $this->configService ??= new \craft\services\Config();
    }

    public function getIsInstalled(): bool
    {
        return false;
    }

    public function getUser(): object
    {
        return new class($this->identity) {
            public function __construct(private readonly User $identity)
            {
            }
            public function getIdentity(): User
            {
                return $this->identity;
            }
        };
    }
}

class DiscoveryTestUser extends User
{
    public array $allowed = [];

    public function __construct($config = [])
    {
        foreach ($config as $name => $value) {
            $this->$name = $value;
        }
    }

    public function can(string $permission): bool
    {
        return $this->admin || in_array($permission, $this->allowed, true);
    }
}

class PluginTools
{
    #[McpTool(name: 'plugin_read', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function read(): string
    {
        return 'read';
    }

    #[McpTool(name: 'plugin_edit')]
    #[RequiresPermission('editContent')]
    public function edit(): string
    {
        return 'edited';
    }

    #[McpTool(name: 'plugin_configure')]
    #[RequiresAdminChanges]
    public function configure(): string
    {
        return 'configured';
    }

    #[McpTool(name: 'plugin_public')]
    #[PublicMcp]
    public function publicInfo(): string
    {
        return 'public';
    }
}

/**
 * A plugin capability that still imports the mcp/sdk 0.9 class names.
 */
class LegacyPluginTools
{
    #[\Mcp\Capability\Attribute\McpTool(name: 'legacy_greet')]
    public function greet(string $name): string
    {
        return "Hello, $name!";
    }

    #[\Mcp\Capability\Attribute\McpTool(name: 'legacy_fail')]
    public function fail(): string
    {
        throw new \Mcp\Exception\ToolCallException('Legacy tool failed.');
    }
}
