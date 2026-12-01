<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Operations;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use Illuminate\Container\Attributes\Scoped;
use InvalidArgumentException;

/**
 * @internal
 *
 * @since 6.0.0
 */
#[Scoped]
class ElementPlaceholders
{
    /** @var array<int, array<int, ElementInterface>>|null */
    private ?array $elements = null;

    /** @var array<int, array<int, ElementInterface>> */
    private array $replacements = [];

    /** @var array<string, array<int, ElementInterface>> */
    private array $uris = [];

    /**
     * Stores a placeholder element.
     *
     * Element queries return a placeholder in place of the element it stands
     * in for, even when the element itself wouldn't match the query, and URI
     * lookups return it for its URI. With `$replaceOnly`, element queries only
     * return it in place of the element when the element matches, and URI
     * lookups only find it through the element.
     */
    public function setPlaceholderElement(ElementInterface $element, bool $replaceOnly = false): void
    {
        if (! $element->id || ! $element->siteId) {
            throw new InvalidArgumentException('Placeholder element is missing an ID');
        }

        if ($replaceOnly) {
            $this->replacements[$element->getCanonicalId()][$element->siteId] = $element;

            return;
        }

        $this->elements[$element->getCanonicalId()][$element->siteId] = $element;

        if ($element->uri) {
            $this->uris[$element->uri][$element->siteId] = $element;
        }
    }

    /**
     * The placeholders element queries return even when the elements they
     * stand in for don't match.
     *
     * @return ElementInterface[]
     */
    public function getPlaceholderElements(): array
    {
        if (! isset($this->elements)) {
            return [];
        }

        return array_merge(...$this->elements);
    }

    public function getPlaceholderElement(int $sourceId, int $siteId): ?ElementInterface
    {
        return $this->elements[$sourceId][$siteId] ?? $this->replacements[$sourceId][$siteId] ?? null;
    }

    public function getPlaceholderByUri(string $uri, int $siteId): ?ElementInterface
    {
        return $this->uris[$uri][$siteId] ?? null;
    }
}
