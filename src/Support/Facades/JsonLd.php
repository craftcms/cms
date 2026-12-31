<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use CraftCms\Cms\JsonLd\JsonLd as JsonLdService;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void add(array $node)
 * @method static void merge(string $keyOrType, array $properties)
 * @method static void remove(string $keyOrType)
 * @method static void disable()
 * @method static void use(\CraftCms\Cms\Element\Contracts\ElementInterface $element)
 * @method static array breadcrumbs()
 * @method static \CraftCms\Cms\JsonLd\SchemaGraph graph()
 *
 * @see JsonLdService
 */
class JsonLd extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return JsonLdService::class;
    }
}
