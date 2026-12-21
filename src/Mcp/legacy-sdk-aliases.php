<?php

declare(strict_types=1);
use Mcp\Client\Client;
use Mcp\Client\Exception\ConnectionException;
use Mcp\Client\Exception\ElicitationException;
use Mcp\Client\Exception\RequestCancelledException;
use Mcp\Client\Exception\RequestException;
use Mcp\Client\Exception\RootsException;
use Mcp\Client\Exception\SamplingException;
use Mcp\Client\Exception\TimeoutException;
use Mcp\Schema\Exception\ExceptionInterface;
use Mcp\Schema\Exception\InvalidInputMessageException;
use Mcp\Schema\Exception\MissingRequestMetaException;
use Mcp\Schema\RequestMeta;
use Mcp\Server\Capability\Attribute\CompletionProvider;
use Mcp\Server\Capability\Attribute\McpPrompt;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Capability\Completion\EnumCompletionProvider;
use Mcp\Server\Capability\Completion\ListCompletionProvider;
use Mcp\Server\Capability\Completion\ProviderInterface;
use Mcp\Server\Capability\Discovery\CachedDiscoverer;
use Mcp\Server\Capability\Discovery\Discoverer;
use Mcp\Server\Capability\Discovery\DiscovererInterface;
use Mcp\Server\Capability\Discovery\DiscoveryState;
use Mcp\Server\Capability\Discovery\DocBlockParser;
use Mcp\Server\Capability\Discovery\ElementMetadataResolver;
use Mcp\Server\Capability\Discovery\HandlerResolver;
use Mcp\Server\Capability\Discovery\SchemaGenerator;
use Mcp\Server\Capability\Discovery\SchemaGeneratorInterface;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Capability\Formatter\PromptResultFormatter;
use Mcp\Server\Capability\Formatter\ResourceResultFormatter;
use Mcp\Server\Capability\Formatter\ToolResultFormatter;
use Mcp\Server\Capability\Logger\ClientLogger;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\Container;
use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\InjectableParameters;
use Mcp\Server\Capability\Registry\Loader\ChainLoader;
use Mcp\Server\Capability\Registry\Loader\DiscoveryLoader;
use Mcp\Server\Capability\Registry\Loader\ExplicitElementLoader;
use Mcp\Server\Capability\Registry\Loader\LoaderInterface;
use Mcp\Server\Capability\Registry\Loader\ReflectedElementLoader;
use Mcp\Server\Capability\Registry\PromptReference;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\Registry\ResourceReference;
use Mcp\Server\Capability\Registry\ResourceTemplateReference;
use Mcp\Server\Capability\Registry\ToolReference;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Capability\Tool\NameValidator;
use Mcp\Server\Event\ClientResponseEvent;
use Mcp\Server\Event\ErrorEvent;
use Mcp\Server\Event\NotificationEvent;
use Mcp\Server\Event\PromptListChangedEvent;
use Mcp\Server\Event\RequestEvent;
use Mcp\Server\Event\ResourceListChangedEvent;
use Mcp\Server\Event\ResourceTemplateListChangedEvent;
use Mcp\Server\Event\ResponseEvent;
use Mcp\Server\Event\ServerRequestEvent;
use Mcp\Server\Event\ToolListChangedEvent;
use Mcp\Server\Exception\BadMethodCallException;
use Mcp\Server\Exception\ClientException;
use Mcp\Server\Exception\ConfigurationException;
use Mcp\Server\Exception\ContainerException;
use Mcp\Server\Exception\Exception;
use Mcp\Server\Exception\InvalidArgumentException;
use Mcp\Server\Exception\InvalidCursorException;
use Mcp\Server\Exception\LogicException;
use Mcp\Server\Exception\MissingRequiredClientCapabilityException;
use Mcp\Server\Exception\NotFoundExceptionInterface;
use Mcp\Server\Exception\PromptGetException;
use Mcp\Server\Exception\PromptNotFoundException;
use Mcp\Server\Exception\RegistryException;
use Mcp\Server\Exception\RequestStateException;
use Mcp\Server\Exception\ResourceNotFoundException;
use Mcp\Server\Exception\ResourceReadException;
use Mcp\Server\Exception\RuntimeException;
use Mcp\Server\Exception\ServiceNotFoundException;
use Mcp\Server\Exception\SessionLockException;
use Mcp\Server\Exception\SessionLockTimeoutException;
use Mcp\Server\Exception\SessionStoreException;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Exception\ToolNotFoundException;
use Mcp\Server\Server;

/**
 * Keeps the class names that mcp/sdk 0.9 used working with mcp/sdk 0.10, which
 * moved them under the `Mcp\Server`, `Mcp\Client`, and `Mcp\Schema` namespaces.
 *
 * Aliases that plugins may name only in `catch` blocks, `instanceof` checks, or type declarations, which don't
 * trigger autoloading, are registered right away: exceptions, events, capability references, `DiscoveryState`,
 * `Server`, and `Client`. The rest are registered the first time their old name is used, matched
 * case-insensitively, as PHP class names are.
 *
 * @deprecated in 6.0.0. Import the mcp/sdk 0.10 class names instead.
 */
(static function (): void {
    $aliases = [
        'Mcp\\Capability\\Attribute\\CompletionProvider' => CompletionProvider::class,
        'Mcp\\Capability\\Attribute\\McpPrompt' => McpPrompt::class,
        'Mcp\\Capability\\Attribute\\McpResource' => McpResource::class,
        'Mcp\\Capability\\Attribute\\McpResourceTemplate' => McpResourceTemplate::class,
        'Mcp\\Capability\\Attribute\\McpTool' => McpTool::class,
        'Mcp\\Capability\\Attribute\\Schema' => Schema::class,
        'Mcp\\Capability\\Completion\\EnumCompletionProvider' => EnumCompletionProvider::class,
        'Mcp\\Capability\\Completion\\ListCompletionProvider' => ListCompletionProvider::class,
        'Mcp\\Capability\\Completion\\ProviderInterface' => ProviderInterface::class,
        'Mcp\\Capability\\Discovery\\CachedDiscoverer' => CachedDiscoverer::class,
        'Mcp\\Capability\\Discovery\\Discoverer' => Discoverer::class,
        'Mcp\\Capability\\Discovery\\DiscovererInterface' => DiscovererInterface::class,
        'Mcp\\Capability\\Discovery\\DiscoveryState' => DiscoveryState::class,
        'Mcp\\Capability\\Discovery\\DocBlockParser' => DocBlockParser::class,
        'Mcp\\Capability\\Discovery\\ElementMetadataResolver' => ElementMetadataResolver::class,
        'Mcp\\Capability\\Discovery\\HandlerResolver' => HandlerResolver::class,
        'Mcp\\Capability\\Discovery\\SchemaGenerator' => SchemaGenerator::class,
        'Mcp\\Capability\\Discovery\\SchemaGeneratorInterface' => SchemaGeneratorInterface::class,
        'Mcp\\Capability\\Discovery\\SchemaValidator' => SchemaValidator::class,
        'Mcp\\Capability\\Formatter\\PromptResultFormatter' => PromptResultFormatter::class,
        'Mcp\\Capability\\Formatter\\ResourceResultFormatter' => ResourceResultFormatter::class,
        'Mcp\\Capability\\Formatter\\ToolResultFormatter' => ToolResultFormatter::class,
        'Mcp\\Capability\\Registry' => Registry::class,
        'Mcp\\Capability\\Registry\\Container' => Container::class,
        'Mcp\\Capability\\Registry\\ElementReference' => ElementReference::class,
        'Mcp\\Capability\\Registry\\InjectableParameters' => InjectableParameters::class,
        'Mcp\\Capability\\Registry\\Loader\\ChainLoader' => ChainLoader::class,
        'Mcp\\Capability\\Registry\\Loader\\DiscoveryLoader' => DiscoveryLoader::class,
        'Mcp\\Capability\\Registry\\Loader\\ExplicitElementLoader' => ExplicitElementLoader::class,
        'Mcp\\Capability\\Registry\\Loader\\LoaderInterface' => LoaderInterface::class,
        'Mcp\\Capability\\Registry\\Loader\\ReflectedElementLoader' => ReflectedElementLoader::class,
        'Mcp\\Capability\\Registry\\PromptReference' => PromptReference::class,
        'Mcp\\Capability\\Registry\\ReferenceHandler' => ReferenceHandler::class,
        'Mcp\\Capability\\Registry\\ReferenceHandlerInterface' => ReferenceHandlerInterface::class,
        'Mcp\\Capability\\Registry\\ResourceReference' => ResourceReference::class,
        'Mcp\\Capability\\Registry\\ResourceTemplateReference' => ResourceTemplateReference::class,
        'Mcp\\Capability\\Registry\\ToolReference' => ToolReference::class,
        'Mcp\\Capability\\RegistryInterface' => RegistryInterface::class,
        'Mcp\\Capability\\Tool\\NameValidator' => NameValidator::class,
        'Mcp\\Client' => Client::class,
        'Mcp\\Event\\ClientResponseEvent' => ClientResponseEvent::class,
        'Mcp\\Event\\ErrorEvent' => ErrorEvent::class,
        'Mcp\\Event\\NotificationEvent' => NotificationEvent::class,
        'Mcp\\Event\\PromptListChangedEvent' => PromptListChangedEvent::class,
        'Mcp\\Event\\RequestEvent' => RequestEvent::class,
        'Mcp\\Event\\ResourceListChangedEvent' => ResourceListChangedEvent::class,
        'Mcp\\Event\\ResourceTemplateListChangedEvent' => ResourceTemplateListChangedEvent::class,
        'Mcp\\Event\\ResponseEvent' => ResponseEvent::class,
        'Mcp\\Event\\ServerRequestEvent' => ServerRequestEvent::class,
        'Mcp\\Event\\ToolListChangedEvent' => ToolListChangedEvent::class,
        'Mcp\\Exception\\BadMethodCallException' => BadMethodCallException::class,
        'Mcp\\Exception\\ClientException' => ClientException::class,
        'Mcp\\Exception\\ConfigurationException' => ConfigurationException::class,
        'Mcp\\Exception\\ConnectionException' => ConnectionException::class,
        'Mcp\\Exception\\ContainerException' => ContainerException::class,
        'Mcp\\Exception\\ElicitationException' => ElicitationException::class,
        'Mcp\\Exception\\Exception' => Exception::class,
        'Mcp\\Exception\\ExceptionInterface' => ExceptionInterface::class,
        'Mcp\\Exception\\InvalidArgumentException' => InvalidArgumentException::class,
        'Mcp\\Exception\\InvalidCursorException' => InvalidCursorException::class,
        'Mcp\\Exception\\InvalidInputMessageException' => InvalidInputMessageException::class,
        'Mcp\\Exception\\LogicException' => LogicException::class,
        'Mcp\\Exception\\MissingRequestMetaException' => MissingRequestMetaException::class,
        'Mcp\\Exception\\MissingRequiredClientCapabilityException' => MissingRequiredClientCapabilityException::class,
        'Mcp\\Exception\\NotFoundExceptionInterface' => NotFoundExceptionInterface::class,
        'Mcp\\Exception\\PromptGetException' => PromptGetException::class,
        'Mcp\\Exception\\PromptNotFoundException' => PromptNotFoundException::class,
        'Mcp\\Exception\\RegistryException' => RegistryException::class,
        'Mcp\\Exception\\RequestCancelledException' => RequestCancelledException::class,
        'Mcp\\Exception\\RequestException' => RequestException::class,
        'Mcp\\Exception\\RequestStateException' => RequestStateException::class,
        'Mcp\\Exception\\ResourceNotFoundException' => ResourceNotFoundException::class,
        'Mcp\\Exception\\ResourceReadException' => ResourceReadException::class,
        'Mcp\\Exception\\RootsException' => RootsException::class,
        'Mcp\\Exception\\RuntimeException' => RuntimeException::class,
        'Mcp\\Exception\\SamplingException' => SamplingException::class,
        'Mcp\\Exception\\ServiceNotFoundException' => ServiceNotFoundException::class,
        'Mcp\\Exception\\SessionLockException' => SessionLockException::class,
        'Mcp\\Exception\\SessionLockTimeoutException' => SessionLockTimeoutException::class,
        'Mcp\\Exception\\SessionStoreException' => SessionStoreException::class,
        'Mcp\\Exception\\TimeoutException' => TimeoutException::class,
        'Mcp\\Exception\\ToolCallException' => ToolCallException::class,
        'Mcp\\Exception\\ToolNotFoundException' => ToolNotFoundException::class,
        'Mcp\\Server' => Server::class,
        'Mcp\\Server\\Stateless\\RequestMeta' => RequestMeta::class,
    ];

    $eager = [
        'Mcp\\Server',
        'Mcp\\Client',
        'Mcp\\Capability\\Discovery\\DiscoveryState',
        'Mcp\\Capability\\Registry',
        'Mcp\\Capability\\RegistryInterface',
    ];
    $lazy = [];

    foreach ($aliases as $alias => $class) {
        if (
            in_array($alias, $eager, true) ||
            str_starts_with($alias, 'Mcp\\Exception\\') ||
            str_starts_with($alias, 'Mcp\\Event\\') ||
            str_starts_with($alias, 'Mcp\\Capability\\Registry\\')
        ) {
            class_alias($class, $alias);
        } else {
            $lazy[strtolower($alias)] = $class;
        }
    }

    spl_autoload_register(static function (string $alias) use ($lazy): void {
        $class = $lazy[strtolower($alias)] ?? null;

        if ($class !== null) {
            class_alias($class, $alias);
        }
    });

    // ClientLogger extends psr/log's AbstractLogger, which can't load while Composer's older psr/log is loaded during
    // its scripts, so alias the old name as soon as mcp/sdk loads ClientLogger instead.
    $legacyClientLogger = 'Mcp\\Capability\\Logger\\ClientLogger';

    if (class_exists(ClientLogger::class, false)) {
        class_alias(ClientLogger::class, $legacyClientLogger);

        return;
    }

    $aliasClientLogger = static function (string $class) use (&$aliasClientLogger, $legacyClientLogger): void {
        if (strcasecmp($class, $legacyClientLogger) === 0) {
            class_exists(ClientLogger::class);

            return;
        }

        if (strcasecmp($class, ClientLogger::class) !== 0) {
            return;
        }

        foreach (spl_autoload_functions() as $autoload) {
            if ($autoload !== $aliasClientLogger && ! class_exists(ClientLogger::class, false)) {
                $autoload($class);
            }
        }

        if (class_exists(ClientLogger::class, false)) {
            class_alias(ClientLogger::class, $legacyClientLogger, false);
        }
    };

    spl_autoload_register($aliasClientLogger, prepend: true);
})();
