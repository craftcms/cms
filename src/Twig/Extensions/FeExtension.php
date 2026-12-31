<?php

declare(strict_types=1);

namespace CraftCms\Cms\Twig\Extensions;

use CraftCms\Cms\JsonLd\JsonLd;
use CraftCms\Cms\OpenGraph\OpenGraph;
use Illuminate\Support\Collection;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;

/**
 * @since 6.0.0
 */
class FeExtension extends AbstractExtension implements GlobalsInterface
{
    public function getGlobals(): array
    {
        return [
            '_globals' => Collection::make(),
            'jsonLd' => app(JsonLd::class),
            'og' => app(OpenGraph::class),
        ];
    }
}
