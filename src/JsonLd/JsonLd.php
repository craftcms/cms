<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\PageMeta\Breadcrumbs;
use CraftCms\Cms\PageMeta\Contracts\RecordsCalls;
use CraftCms\Cms\PageMeta\PageContext;
use Illuminate\Container\Attributes\Scoped;

/**
 * The JSON-LD graph of the page being rendered: `jsonLd` in Twig and the `JsonLd` facade in Blade.
 *
 * Craft adds the graph to every Twig page’s `<head>`, and to Blade pages whose layout prints `@craftHead`.
 *
 * ```twig
 * {% do jsonLd.add({'@type': 'Event', name: 'Launch party', startDate: entry.eventDate}) %}
 * {% do jsonLd.merge('article', {articleSection: entry.category.one().title}) %}
 * {% do jsonLd.remove('breadcrumb') %}
 * {% do jsonLd.disable() %}
 * ```
 *
 * Template changes apply in order, after `SchemaGraphResolving` listeners.
 *
 * @since 6.0.0
 */
#[Scoped]
class JsonLd implements RecordsCalls
{
    /**
     * The calls templates made, in order. They apply after `SchemaGraphResolving` listeners.
     *
     * @var list<array{0: 'add'|'merge'|'remove'|'disable', 1: mixed}>
     */
    private array $changes = [];

    /**
     * The number of calls made before each open template cache started recording, innermost last.
     *
     * @var list<int>
     */
    private array $recordingStarts = [];

    public function __construct(
        private readonly PageContext $page,
        private readonly SchemaGraphResolver $resolver,
        private readonly Breadcrumbs $breadcrumbs,
    ) {}

    public static function key(): string
    {
        return 'jsonLd';
    }

    /**
     * Adds a node to the page’s graph.
     *
     * @param  array<string, mixed>  $node  An array with an `@type`
     */
    public function add(array $node): void
    {
        // Template caches store calls, so keep the node in its JSON form
        $this->changes[] = ['add', SchemaGraph::node($node)];
    }

    /**
     * Sets properties on the nodes that match a key, a list key such as `author`, or an `@type`. A `null` value removes
     * the property.
     *
     * @param  array<string, mixed>  $properties
     */
    public function merge(string $keyOrType, array $properties): void
    {
        $this->changes[] = ['merge', [$keyOrType, array_map(SchemaGraph::value(...), $properties)]];
    }

    /**
     * Removes the nodes that match a key, a list key such as `author`, or an `@type`.
     */
    public function remove(string $keyOrType): void
    {
        $this->changes[] = ['remove', $keyOrType];
    }

    /**
     * Removes core’s graph and every node added so far. The page has no JSON-LD unless templates add nodes after this
     * call.
     */
    public function disable(): void
    {
        $this->changes[] = ['disable', null];
    }

    /**
     * Makes an element the page’s subject, for routes that load their element themselves. Open Graph tags and other
     * page metadata describe it too.
     */
    public function use(ElementInterface $element): void
    {
        $this->page->use($element);
    }

    /**
     * Returns the page’s breadcrumb trail, from the homepage to the page. The graph’s `BreadcrumbList` describes the
     * same trail, so templates can print it to match. The trail is empty when it has fewer than two items.
     *
     * ```twig
     * {% for crumb in jsonLd.breadcrumbs() %}
     *   {% if loop.last %}{{ crumb.name }}{% else %}<a href="{{ crumb.url }}">{{ crumb.name }}</a> /{% endif %}
     * {% endfor %}
     * ```
     *
     * @return list<array{name: string, url: string}>
     */
    public function breadcrumbs(): array
    {
        return $this->breadcrumbs->forElement($this->page->site(), $this->page->element());
    }

    /**
     * Returns the page’s graph as it would render now, with listeners’ and templates’ changes applied.
     */
    public function graph(): SchemaGraph
    {
        return $this->resolver->resolve($this->page->site(), $this->page->element(), $this->changes);
    }

    public function startRecording(): void
    {
        $this->recordingStarts[] = count($this->changes);
    }

    /**
     * Returns the calls made since the innermost recording started, and forgets them. The template cache replays them
     * when it ends, so outer caches record them too.
     */
    public function stopRecording(): array
    {
        $start = array_pop($this->recordingStarts) ?? count($this->changes);
        $calls = array_slice($this->changes, $start);
        $this->changes = array_slice($this->changes, 0, $start);

        return $calls;
    }

    public function replay(array $calls): void
    {
        foreach ($calls as [$method, $arguments]) {
            // Cached calls come from storage, so skip any with unexpected arguments
            match (true) {
                $method === 'add' && is_array($arguments) => $this->add($arguments),
                $method === 'merge' && is_array($arguments) && is_string($arguments[0] ?? null) && is_array($arguments[1] ?? null) => $this->merge($arguments[0], $arguments[1]),
                $method === 'remove' && is_string($arguments) => $this->remove($arguments),
                $method === 'disable' => $this->disable(),
                default => null,
            };
        }
    }
}
