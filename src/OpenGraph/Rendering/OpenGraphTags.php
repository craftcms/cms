<?php

declare(strict_types=1);

namespace CraftCms\Cms\OpenGraph\Rendering;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\OpenGraph\Events\OpenGraphTagsRendering;
use CraftCms\Cms\OpenGraph\OpenGraph;
use CraftCms\Cms\PageMeta\PageContext;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Twig\Events\PageEnded;
use CraftCms\Cms\View\Enums\Position;
use CraftCms\Cms\View\HtmlStack;

/**
 * Adds the Open Graph and X card `<meta>` tags to the `<head>` of pages whose templates set any with {@see OpenGraph}.
 *
 * @since 6.0.0
 */
readonly class OpenGraphTags
{
    public function __construct(
        private OpenGraph $openGraph,
        private PageContext $page,
        private HtmlStack $htmlStack,
    ) {}

    public function handle(PageEnded $event): void
    {
        if (! $this->page->hasPageMeta($event->templateMode) || ! $this->openGraph->isUsed()) {
            return;
        }

        $tags = $this->renderedTags();

        if ($tags !== []) {
            $this->htmlStack->html(
                collect($tags)->map(fn (array $tag): string => Html::tag('meta', '', $tag))->implode("\n"),
                Position::Head,
                OpenGraph::key(),
            );
        }
    }

    /**
     * Returns the tags `og.fromElement()` would give an element’s page, after `OpenGraphTagsRendering` listeners. The
     * GraphQL API uses this for headless sites.
     *
     * @return list<array<string, string>>
     */
    public static function forElement(ElementInterface $element): array
    {
        // A page context of its own, so elements described in the same request don’t share tags
        $page = new PageContext(app(Sites::class));
        $page->use($element);
        $openGraph = new OpenGraph($page);
        $openGraph->fromElement($element);

        return new self($openGraph, $page, app(HtmlStack::class))->renderedTags();
    }

    /**
     * Returns the tags after `OpenGraphTagsRendering` listeners change them.
     *
     * @return list<array<string, string>>
     */
    private function renderedTags(): array
    {
        event($rendering = new OpenGraphTagsRendering($this->tags()));

        return $rendering->tags;
    }

    /**
     * Returns the page’s tags as `<meta>` attributes, in order, with defaults for what templates left out.
     *
     * @return list<array<string, string>>
     */
    public function tags(): array
    {
        $values = $this->openGraph->values();
        $site = $this->page->site();
        $images = $values['image'] ?? [];
        $twitter = $values['twitter'] ?? [];
        $tags = [];

        $og = [
            'og:type' => $values['type'] ?? 'website',
            'og:title' => $values['title'] ?? null,
            'og:description' => $values['description'] ?? null,
            'og:url' => $values['url'] ?? $this->page->url(),
            'og:site_name' => $values['siteName'] ?? $site->getName(),
            'og:locale' => $values['locale'] ?? str_replace('-', '_', $site->getLanguage()),
        ];

        foreach ($og as $property => $content) {
            $tags[] = self::property($property, $content);
        }

        foreach ($images as $image) {
            $tags = [...$tags, ...self::image('og:image', $image, 'property')];
        }

        foreach ($values['article'] ?? [] as $key => $content) {
            $property = 'article:'.strtolower((string) preg_replace('/[A-Z]/', '_$0', $key));

            foreach ((array) $content as $item) {
                $tags[] = self::property($property, $item);
            }
        }

        $tags[] = self::name('twitter:card', $twitter['card'] ?? (($twitter['image'] ?? $images[0] ?? null) !== null ? 'summary_large_image' : 'summary'));

        foreach (['site', 'creator', 'title', 'description'] as $key) {
            $tags[] = self::name("twitter:$key", $twitter[$key] ?? null);
        }

        if (isset($twitter['image'])) {
            $tags = [...$tags, ...self::image('twitter:image', $twitter['image'], 'name')];
        }

        foreach ($this->openGraph->extraTags() as $property => $contents) {
            foreach ($contents as $content) {
                $tags[] = str_starts_with($property, 'twitter:') ? self::name($property, $content) : self::property($property, $content);
            }
        }

        return array_values(array_filter($tags));
    }

    /**
     * @param  array{url: string, width?: int, height?: int, alt?: string, type?: string}  $image
     * @return list<array<string, string>|null>
     */
    private static function image(string $prefix, array $image, string $attribute): array
    {
        $tag = fn (string $property, mixed $content): ?array => $attribute === 'name' ? self::name($property, $content) : self::property($property, $content);

        // X has no type, width or height tags
        $structured = $attribute === 'name' ? ['alt'] : ['type', 'width', 'height', 'alt'];

        return [
            $tag($prefix, $image['url']),
            ...array_map(fn (string $key): ?array => $tag("$prefix:$key", $image[$key] ?? null), $structured),
        ];
    }

    /**
     * @return array<string, string>|null
     */
    private static function property(string $property, mixed $content): ?array
    {
        return $content !== null && $content !== '' ? ['property' => $property, 'content' => (string) $content] : null;
    }

    /**
     * @return array<string, string>|null
     */
    private static function name(string $name, mixed $content): ?array
    {
        return $content !== null && $content !== '' ? ['name' => $name, 'content' => (string) $content] : null;
    }
}
