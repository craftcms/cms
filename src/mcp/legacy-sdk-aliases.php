<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

/**
 * Keeps the class names that mcp/sdk 0.9 used working with mcp/sdk 0.10, which
 * moved them under the `Mcp\Server`, `Mcp\Client`, and `Mcp\Schema` namespaces.
 *
 * Aliases that plugins may name only in `catch` blocks, `instanceof` checks, or type declarations, which don't
 * trigger autoloading, are registered right away: exceptions, events, capability references, `DiscoveryState`,
 * `Server`, and `Client`. The rest are registered the first time their old name is used, matched
 * case-insensitively, as PHP class names are.
 *
 * @since 5.13.0
 * @deprecated in 5.13.0. Import the mcp/sdk 0.10 class names instead.
 */
(static function (): void {
    $aliases = [
        'Mcp\\Capability\\Attribute\\CompletionProvider' => \Mcp\Server\Capability\Attribute\CompletionProvider::class,
        'Mcp\\Capability\\Attribute\\McpPrompt' => \Mcp\Server\Capability\Attribute\McpPrompt::class,
        'Mcp\\Capability\\Attribute\\McpResource' => \Mcp\Server\Capability\Attribute\McpResource::class,
        'Mcp\\Capability\\Attribute\\McpResourceTemplate' => \Mcp\Server\Capability\Attribute\McpResourceTemplate::class,
        'Mcp\\Capability\\Attribute\\McpTool' => \Mcp\Server\Capability\Attribute\McpTool::class,
        'Mcp\\Capability\\Attribute\\Schema' => \Mcp\Server\Capability\Attribute\Schema::class,
        'Mcp\\Capability\\Completion\\EnumCompletionProvider' => \Mcp\Server\Capability\Completion\EnumCompletionProvider::class,
        'Mcp\\Capability\\Completion\\ListCompletionProvider' => \Mcp\Server\Capability\Completion\ListCompletionProvider::class,
        'Mcp\\Capability\\Completion\\ProviderInterface' => \Mcp\Server\Capability\Completion\ProviderInterface::class,
        'Mcp\\Capability\\Discovery\\CachedDiscoverer' => \Mcp\Server\Capability\Discovery\CachedDiscoverer::class,
        'Mcp\\Capability\\Discovery\\Discoverer' => \Mcp\Server\Capability\Discovery\Discoverer::class,
        'Mcp\\Capability\\Discovery\\DiscovererInterface' => \Mcp\Server\Capability\Discovery\DiscovererInterface::class,
        'Mcp\\Capability\\Discovery\\DiscoveryState' => \Mcp\Server\Capability\Discovery\DiscoveryState::class,
        'Mcp\\Capability\\Discovery\\DocBlockParser' => \Mcp\Server\Capability\Discovery\DocBlockParser::class,
        'Mcp\\Capability\\Discovery\\ElementMetadataResolver' => \Mcp\Server\Capability\Discovery\ElementMetadataResolver::class,
        'Mcp\\Capability\\Discovery\\HandlerResolver' => \Mcp\Server\Capability\Discovery\HandlerResolver::class,
        'Mcp\\Capability\\Discovery\\SchemaGenerator' => \Mcp\Server\Capability\Discovery\SchemaGenerator::class,
        'Mcp\\Capability\\Discovery\\SchemaGeneratorInterface' => \Mcp\Server\Capability\Discovery\SchemaGeneratorInterface::class,
        'Mcp\\Capability\\Discovery\\SchemaValidator' => \Mcp\Server\Capability\Discovery\SchemaValidator::class,
        'Mcp\\Capability\\Formatter\\PromptResultFormatter' => \Mcp\Server\Capability\Formatter\PromptResultFormatter::class,
        'Mcp\\Capability\\Formatter\\ResourceResultFormatter' => \Mcp\Server\Capability\Formatter\ResourceResultFormatter::class,
        'Mcp\\Capability\\Formatter\\ToolResultFormatter' => \Mcp\Server\Capability\Formatter\ToolResultFormatter::class,
        'Mcp\\Capability\\Registry' => \Mcp\Server\Capability\Registry::class,
        'Mcp\\Capability\\Registry\\Container' => \Mcp\Server\Capability\Registry\Container::class,
        'Mcp\\Capability\\Registry\\ElementReference' => \Mcp\Server\Capability\Registry\ElementReference::class,
        'Mcp\\Capability\\Registry\\InjectableParameters' => \Mcp\Server\Capability\Registry\InjectableParameters::class,
        'Mcp\\Capability\\Registry\\Loader\\ChainLoader' => \Mcp\Server\Capability\Registry\Loader\ChainLoader::class,
        'Mcp\\Capability\\Registry\\Loader\\DiscoveryLoader' => \Mcp\Server\Capability\Registry\Loader\DiscoveryLoader::class,
        'Mcp\\Capability\\Registry\\Loader\\ExplicitElementLoader' => \Mcp\Server\Capability\Registry\Loader\ExplicitElementLoader::class,
        'Mcp\\Capability\\Registry\\Loader\\LoaderInterface' => \Mcp\Server\Capability\Registry\Loader\LoaderInterface::class,
        'Mcp\\Capability\\Registry\\Loader\\ReflectedElementLoader' => \Mcp\Server\Capability\Registry\Loader\ReflectedElementLoader::class,
        'Mcp\\Capability\\Registry\\PromptReference' => \Mcp\Server\Capability\Registry\PromptReference::class,
        'Mcp\\Capability\\Registry\\ReferenceHandler' => \Mcp\Server\Capability\Registry\ReferenceHandler::class,
        'Mcp\\Capability\\Registry\\ReferenceHandlerInterface' => \Mcp\Server\Capability\Registry\ReferenceHandlerInterface::class,
        'Mcp\\Capability\\Registry\\ResourceReference' => \Mcp\Server\Capability\Registry\ResourceReference::class,
        'Mcp\\Capability\\Registry\\ResourceTemplateReference' => \Mcp\Server\Capability\Registry\ResourceTemplateReference::class,
        'Mcp\\Capability\\Registry\\ToolReference' => \Mcp\Server\Capability\Registry\ToolReference::class,
        'Mcp\\Capability\\RegistryInterface' => \Mcp\Server\Capability\RegistryInterface::class,
        'Mcp\\Capability\\Tool\\NameValidator' => \Mcp\Server\Capability\Tool\NameValidator::class,
        'Mcp\\Client' => \Mcp\Client\Client::class,
        'Mcp\\Event\\ClientResponseEvent' => \Mcp\Server\Event\ClientResponseEvent::class,
        'Mcp\\Event\\ErrorEvent' => \Mcp\Server\Event\ErrorEvent::class,
        'Mcp\\Event\\NotificationEvent' => \Mcp\Server\Event\NotificationEvent::class,
        'Mcp\\Event\\PromptListChangedEvent' => \Mcp\Server\Event\PromptListChangedEvent::class,
        'Mcp\\Event\\RequestEvent' => \Mcp\Server\Event\RequestEvent::class,
        'Mcp\\Event\\ResourceListChangedEvent' => \Mcp\Server\Event\ResourceListChangedEvent::class,
        'Mcp\\Event\\ResourceTemplateListChangedEvent' => \Mcp\Server\Event\ResourceTemplateListChangedEvent::class,
        'Mcp\\Event\\ResponseEvent' => \Mcp\Server\Event\ResponseEvent::class,
        'Mcp\\Event\\ServerRequestEvent' => \Mcp\Server\Event\ServerRequestEvent::class,
        'Mcp\\Event\\ToolListChangedEvent' => \Mcp\Server\Event\ToolListChangedEvent::class,
        'Mcp\\Exception\\BadMethodCallException' => \Mcp\Server\Exception\BadMethodCallException::class,
        'Mcp\\Exception\\ClientException' => \Mcp\Server\Exception\ClientException::class,
        'Mcp\\Exception\\ConfigurationException' => \Mcp\Server\Exception\ConfigurationException::class,
        'Mcp\\Exception\\ConnectionException' => \Mcp\Client\Exception\ConnectionException::class,
        'Mcp\\Exception\\ContainerException' => \Mcp\Server\Exception\ContainerException::class,
        'Mcp\\Exception\\ElicitationException' => \Mcp\Client\Exception\ElicitationException::class,
        'Mcp\\Exception\\Exception' => \Mcp\Server\Exception\Exception::class,
        'Mcp\\Exception\\ExceptionInterface' => \Mcp\Schema\Exception\ExceptionInterface::class,
        'Mcp\\Exception\\InvalidArgumentException' => \Mcp\Server\Exception\InvalidArgumentException::class,
        'Mcp\\Exception\\InvalidCursorException' => \Mcp\Server\Exception\InvalidCursorException::class,
        'Mcp\\Exception\\InvalidInputMessageException' => \Mcp\Schema\Exception\InvalidInputMessageException::class,
        'Mcp\\Exception\\LogicException' => \Mcp\Server\Exception\LogicException::class,
        'Mcp\\Exception\\MissingRequestMetaException' => \Mcp\Schema\Exception\MissingRequestMetaException::class,
        'Mcp\\Exception\\MissingRequiredClientCapabilityException' => \Mcp\Server\Exception\MissingRequiredClientCapabilityException::class,
        'Mcp\\Exception\\NotFoundExceptionInterface' => \Mcp\Server\Exception\NotFoundExceptionInterface::class,
        'Mcp\\Exception\\PromptGetException' => \Mcp\Server\Exception\PromptGetException::class,
        'Mcp\\Exception\\PromptNotFoundException' => \Mcp\Server\Exception\PromptNotFoundException::class,
        'Mcp\\Exception\\RegistryException' => \Mcp\Server\Exception\RegistryException::class,
        'Mcp\\Exception\\RequestCancelledException' => \Mcp\Client\Exception\RequestCancelledException::class,
        'Mcp\\Exception\\RequestException' => \Mcp\Client\Exception\RequestException::class,
        'Mcp\\Exception\\RequestStateException' => \Mcp\Server\Exception\RequestStateException::class,
        'Mcp\\Exception\\ResourceNotFoundException' => \Mcp\Server\Exception\ResourceNotFoundException::class,
        'Mcp\\Exception\\ResourceReadException' => \Mcp\Server\Exception\ResourceReadException::class,
        'Mcp\\Exception\\RootsException' => \Mcp\Client\Exception\RootsException::class,
        'Mcp\\Exception\\RuntimeException' => \Mcp\Server\Exception\RuntimeException::class,
        'Mcp\\Exception\\SamplingException' => \Mcp\Client\Exception\SamplingException::class,
        'Mcp\\Exception\\ServiceNotFoundException' => \Mcp\Server\Exception\ServiceNotFoundException::class,
        'Mcp\\Exception\\SessionLockException' => \Mcp\Server\Exception\SessionLockException::class,
        'Mcp\\Exception\\SessionLockTimeoutException' => \Mcp\Server\Exception\SessionLockTimeoutException::class,
        'Mcp\\Exception\\SessionStoreException' => \Mcp\Server\Exception\SessionStoreException::class,
        'Mcp\\Exception\\TimeoutException' => \Mcp\Client\Exception\TimeoutException::class,
        'Mcp\\Exception\\ToolCallException' => \Mcp\Server\Exception\ToolCallException::class,
        'Mcp\\Exception\\ToolNotFoundException' => \Mcp\Server\Exception\ToolNotFoundException::class,
        'Mcp\\Server' => \Mcp\Server\Server::class,
        'Mcp\\Server\\Stateless\\RequestMeta' => \Mcp\Schema\RequestMeta::class,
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
    $clientLogger = \Mcp\Server\Capability\Logger\ClientLogger::class;
    $legacyClientLogger = 'Mcp\\Capability\\Logger\\ClientLogger';

    if (class_exists($clientLogger, false)) {
        class_alias($clientLogger, $legacyClientLogger);

        return;
    }

    $aliasClientLogger = static function (string $class) use (&$aliasClientLogger, $clientLogger, $legacyClientLogger): void {
        if (strcasecmp($class, $legacyClientLogger) === 0) {
            class_exists($clientLogger);

            return;
        }

        if (strcasecmp($class, $clientLogger) !== 0) {
            return;
        }

        foreach (spl_autoload_functions() as $autoload) {
            if ($autoload !== $aliasClientLogger && !class_exists($clientLogger, false)) {
                $autoload($class);
            }
        }

        if (class_exists($clientLogger, false)) {
            class_alias($clientLogger, $legacyClientLogger, false);
        }
    };

    spl_autoload_register($aliasClientLogger, prepend: true);
})();
