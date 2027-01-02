<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\TestClasses\Asset;

use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Contracts\AssetTransformDriver;
use CraftCms\Cms\Asset\Data\AssetTransformDriverDefinition;
use CraftCms\Cms\Asset\Data\AssetTransformRequest;
use CraftCms\Cms\Asset\Data\AssetTransformResult;
use Throwable;

class ControlPanelAssetTransformDriver implements AssetTransformDriver
{
    public array $requests = [];

    public function __construct(
        private readonly ?Throwable $failure = null,
    ) {}

    public function register(): void
    {
        $driver = $this;
        app(AssetTransformers::class)->extend('test', fn (): static => $driver);
        defineAssetTransformer('test');
    }

    public function definition(): AssetTransformDriverDefinition
    {
        return new AssetTransformDriverDefinition;
    }

    public function transform(AssetTransformRequest $request): AssetTransformResult
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->requests[] = $request;

        return new AssetTransformResult(
            url: sprintf('/transforms/%sx%s.webp', $request->parameters['width'], $request->parameters['height']),
            mimeType: 'image/webp',
        );
    }
}
