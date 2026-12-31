<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use CraftCms\Cms\OpenGraph\OpenGraph;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void set(array $values)
 * @method static void tag(string $property, string|array|null $content)
 * @method static void fromElement(\CraftCms\Cms\Element\Contracts\ElementInterface|null $element = null)
 * @method static bool isUsed()
 *
 * @see OpenGraph
 */
class Og extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return OpenGraph::class;
    }
}
