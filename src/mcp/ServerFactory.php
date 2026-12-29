<?php

namespace craft\mcp;

use Craft;
use Mcp\Server\Builder;
use Mcp\Server\Capability\Discovery\DiscovererInterface;
use Mcp\Server\Server;

class ServerFactory
{
    public function __construct(
        private readonly CapabilityDiscovery $capabilities,
        private readonly CapabilityContainer $container,
        private readonly PublicCapabilityDiscovery $publicCapabilities,
        private readonly StdioCapabilityDiscovery $stdioCapabilities,
        private readonly AdminInstructions $instructions,
    ) {
    }

    public function authenticated(): Server
    {
        $scopes = Craft::$app->get('mcp')->tokenScopes ?? [];
        sort($scopes);

        return $this->builder($this->capabilities, $this->instructions->brief())
            ->setSession(new SessionStore(Craft::$app->getCache(), ['authenticated', Craft::$app->getUser()->getId(), $scopes]))
            ->build();
    }

    public function public(): Server
    {
        return $this->builder($this->publicCapabilities, 'Use craft_context_get for approved public content and supported query criteria. Then query it with craft_query.')
            ->setSession(new SessionStore(Craft::$app->getCache(), ['public']))
            ->build();
    }

    public function preflight(): Server
    {
        return $this->builder($this->capabilities)->build();
    }

    public function stdio(): Server
    {
        return $this->builder($this->stdioCapabilities, $this->instructions->brief())
            ->setEventDispatcher(new StdioEventDispatcher())
            ->build();
    }

    private function builder(DiscovererInterface $discoverer, ?string $instructions = null): Builder
    {
        return (new Builder())
            ->setServerInfo('Craft CMS', Craft::$app->getVersion(), 'Craft CMS MCP server')
            ->setContainer($this->container)
            ->setDiscoverer($discoverer)
            ->setInstructions($instructions)
            ->setLogger(new Logger())
            ->setDiscovery(basePath: __DIR__ . '/capabilities', scanDirs: ['.']);
    }
}
