<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd\Events;

use CraftCms\Cms\JsonLd\SchemaContext;
use CraftCms\Cms\JsonLd\SchemaGraph;

/**
 * The event that is triggered after core builds a page’s JSON-LD graph. Listeners can change or remove core’s nodes
 * and add their own. A graph with no nodes renders no script.
 *
 * Templates’ `jsonLd` calls apply after listeners.
 *
 * ```php
 * Event::listen(function (SchemaGraphResolving $event) {
 *     $event->graph->merge('article', ['genre' => 'Recipes']);
 * });
 * ```
 *
 * @since 6.0.0
 */
class SchemaGraphResolving
{
    public function __construct(
        public readonly SchemaGraph $graph,
        public readonly SchemaContext $context,
    ) {}
}
