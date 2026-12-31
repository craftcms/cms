<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd;

use CraftCms\Cms\Support\Json;
use DateTimeInterface;
use JsonSerializable;
use Stringable;

/**
 * A page’s JSON-LD graph. Its nodes are keyed by name, such as `webpage` or `article`. {@see SchemaGraphResolver} lists
 * core’s keys.
 *
 * Each node is an array with an `@type`, such as `['@type' => 'Recipe', 'name' => 'Bread']`. The graph stores values
 * in their JSON form. Dates become ATOM strings, and other objects with a string form, such as elements, become that
 * string. The graph leaves out properties whose value is `null` or an empty string.
 *
 * @since 6.0.0
 */
class SchemaGraph implements JsonSerializable
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private array $nodes = [];

    /**
     * Adds a node, or replaces the node with the same key.
     *
     * @param  array<string, mixed>  $node
     */
    public function set(string $key, array $node): static
    {
        $this->nodes[$key] = self::node($node);

        return $this;
    }

    /**
     * Adds a node, keyed by its `@id`, or by its `@type` when it has none.
     *
     * @param  array<string, mixed>  $node
     */
    public function add(array $node): static
    {
        $node = self::node($node);
        $key = $base = is_string($node['@id'] ?? null) ? $node['@id'] : implode(',', (array) ($node['@type'] ?? 'node'));

        for ($i = 2; isset($this->nodes[$key]); $i++) {
            $key = "$base:$i";
        }

        $this->nodes[$key] = $node;

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $key): ?array
    {
        return $this->nodes[$key] ?? null;
    }

    /**
     * Removes the nodes that match a key, a list key such as `author`, or an `@type`.
     */
    public function remove(string $keyOrType): static
    {
        foreach ($this->nodes as $key => $node) {
            if (self::matches($key, $node, $keyOrType)) {
                unset($this->nodes[$key]);
            }
        }

        return $this;
    }

    /**
     * Sets properties on the nodes that {@see remove()} matches. A `null` value removes the property.
     *
     * @param  array<string, mixed>  $properties
     */
    public function merge(string $keyOrType, array $properties): static
    {
        foreach ($this->nodes as $key => $node) {
            if (self::matches($key, $node, $keyOrType)) {
                $this->nodes[$key] = self::node([...$node, ...$properties]);
            }
        }

        return $this;
    }

    public function clear(): static
    {
        $this->nodes = [];

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->nodes === [];
    }

    /**
     * @return array{'@context': string, '@graph': list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@graph' => array_values($this->nodes),
        ];
    }

    /**
     * @return array{'@context': string, '@graph': list<array<string, mixed>>}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Returns the graph as JSON that’s safe inside a `<script>` tag, with `<` and `>` escaped.
     */
    public function toJson(): string
    {
        return (string) Json::encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
    }

    /**
     * Returns a node in its stored form. Its values are in their JSON form, its own `@context` and empty properties are
     * dropped, and its `@type` and `@id` come first.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    public static function node(array $node): array
    {
        $node = (array) self::value($node);
        unset($node['@context']);

        return array_merge(array_intersect_key(['@type' => null, '@id' => null], $node), $node);
    }

    /**
     * Returns a value in its JSON form, at any depth.
     */
    public static function value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
            $value instanceof Stringable => (string) $value,
            is_array($value) && array_is_list($value) => array_values(array_filter(
                array_map(self::value(...), $value),
                fn (mixed $item): bool => $item !== null && $item !== '',
            )),
            is_array($value) => array_filter(
                array_map(self::value(...), $value),
                fn (mixed $item): bool => $item !== null && $item !== '',
            ),
            default => $value,
        };
    }

    /**
     * Returns whether a node matches a key, a list key, or an `@type`.
     *
     * @param  array<string, mixed>  $node
     */
    private static function matches(string $key, array $node, string $keyOrType): bool
    {
        // Nodes in a list have keys like `author:0`. Other keys, such as `@id`s, can contain colons too
        return $key === $keyOrType ||
            (str_starts_with($key, "$keyOrType:") && ctype_digit(substr($key, strlen($keyOrType) + 1))) ||
            in_array($keyOrType, (array) ($node['@type'] ?? []), true);
    }
}
