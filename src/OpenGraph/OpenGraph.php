<?php

declare(strict_types=1);

namespace CraftCms\Cms\OpenGraph;

use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\JsonLd\Vocabulary;
use CraftCms\Cms\PageMeta\Contracts\RecordsCalls;
use CraftCms\Cms\PageMeta\Data\EntryTypeSchema;
use CraftCms\Cms\PageMeta\Data\PageImage;
use CraftCms\Cms\PageMeta\MappedFields;
use CraftCms\Cms\PageMeta\PageContext;
use CraftCms\Cms\Support\Url;
use DateTimeInterface;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;

/**
 * The Open Graph and X card tags of the page being rendered: `og` in Twig and the `Og` facade in Blade.
 *
 * Pages get no tags until a template sets something. Once the page renders, Craft adds the tags to the `<head>` of
 * Twig pages and of Blade pages whose layout prints `@craftHead`. It fills in `og:url`, `og:site_name`, `og:locale`,
 * `og:type` and `twitter:card` when templates leave them out.
 *
 * ```twig
 * {% do og.set({
 *   title: entry.title,
 *   description: entry.summary,
 *   image: entry.heroImage.one(),
 *   twitter: {site: '@craftcms'},
 * }) %}
 * {% do og.fromElement(entry) %}
 * {% do og.tag('fb:app_id', '1234') %}
 * ```
 *
 * Later calls override earlier ones, so a layout can set site-wide values and the page template the rest.
 *
 * @since 6.0.0
 */
#[Scoped]
class OpenGraph implements RecordsCalls
{
    /**
     * The values set so far, normalized to strings and image arrays so template caches can store them.
     *
     * @var array<string, mixed>
     */
    private array $values = [];

    /**
     * Extra tags, indexed by property.
     *
     * @var array<string, list<string>>
     */
    private array $extraTags = [];

    private bool $used = false;

    /**
     * Calls recorded by each open template cache, innermost last.
     *
     * @var list<list<array{0: string, 1: mixed}>>
     */
    private array $recordings = [];

    public function __construct(
        private readonly PageContext $context,
    ) {}

    public static function key(): string
    {
        return 'openGraph';
    }

    /**
     * Sets tag values. A `null` value removes one that was set before.
     *
     * - `type`, `title`, `description`, `url`, `siteName` and `locale` set the matching `og:*` tags.
     * - `image` takes an asset, a URL, an array with `asset` or `url` plus `transform`, `alt`, `width` and `height`, or
     *   a list of these. Assets use the `images.shareTransform` config setting unless they set their own `transform`.
     *   Set `transform` to `false` to use the original image.
     * - `article` sets `article:*` tags: `publishedTime`, `modifiedTime`, `expirationTime`, `author`, `section` and
     *   `tag`.
     * - `twitter` sets `twitter:*` tags: `card`, `site`, `creator`, and `title`, `description` and `image` for X to
     *   use instead of the Open Graph ones.
     *
     * @param  array<string, mixed>  $values
     */
    public function set(array $values): void
    {
        $values = $this->normalize($values);
        $this->apply($values);
        $this->record('set', $values);
    }

    /**
     * Sets an extra tag, such as `fb:app_id` or `product:price:amount`. A list adds a tag per item, and `null` removes
     * the tag.
     *
     * @param  string|list<string>|null  $content
     */
    public function tag(string $property, string|array|null $content): void
    {
        $content = $content === null ? null : array_values(array_filter(array_map(strval(...), (array) $content), fn (string $value): bool => $value !== ''));
        $this->applyTag($property, $content);
        $this->record('tag', [$property, $content]);
    }

    /**
     * Sets the title, description, image and type from an element. It reads the fields the element’s entry type maps to
     * the schema.org `headline` or `name`, `description` and `image` properties. Entries whose schema type is an
     * `Article` also get their post and update dates. The element defaults to the page’s element.
     */
    public function fromElement(?ElementInterface $element = null): void
    {
        $element ??= $this->context->element();

        if ($element === null) {
            return;
        }

        $mapped = MappedFields::forElement($element);
        $isArticle = $element instanceof Entry &&
            app(Vocabulary::class)->isA(EntryTypeSchema::forEntryType($element->getType())->type, 'Article');

        $this->set(array_filter([
            'type' => $isArticle ? 'article' : 'website',
            'title' => self::first($mapped['headline'] ?? $mapped['name'] ?? null) ?? ($element->title ?: null),
            'description' => self::first($mapped['description'] ?? null),
            'image' => $mapped['image'] ?? null,
            'url' => $element->getUrl(),
            'article' => $isArticle ? [
                'publishedTime' => $element->postDate,
                'modifiedTime' => $element->dateUpdated,
            ] : null,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * Returns whether a template has set any tags. Only then does the page get them.
     */
    public function isUsed(): bool
    {
        return $this->used;
    }

    /**
     * Returns the normalized values templates set.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * Returns the extra tags templates set, indexed by property.
     *
     * @return array<string, list<string>>
     */
    public function extraTags(): array
    {
        return $this->extraTags;
    }

    public function startRecording(): void
    {
        $this->recordings[] = [];
    }

    /**
     * Stops the innermost recording and returns its calls. The calls stay applied, so replaying them when the template
     * cache is written changes nothing.
     */
    public function stopRecording(): array
    {
        return array_pop($this->recordings) ?? [];
    }

    public function replay(array $calls): void
    {
        foreach ($calls as [$method, $arguments]) {
            if ($method === 'set' && is_array($arguments)) {
                $this->apply($arguments);
                $this->record('set', $arguments);
            } elseif ($method === 'tag' && is_array($arguments) && is_string($arguments[0] ?? null)) {
                $this->applyTag($arguments[0], is_array($arguments[1] ?? null) ? $arguments[1] : null);
                $this->record('tag', $arguments);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function apply(array $values): void
    {
        $this->used = true;

        foreach ($values as $key => $value) {
            if (in_array($key, ['article', 'twitter'], true) && is_array($value)) {
                $value = array_filter([...(is_array($this->values[$key] ?? null) ? $this->values[$key] : []), ...$value], fn (mixed $item): bool => $item !== null);
            }

            if ($value === null || $value === []) {
                unset($this->values[$key]);
            } else {
                $this->values[$key] = $value;
            }
        }
    }

    /**
     * @param  list<string>|null  $content
     */
    private function applyTag(string $property, ?array $content): void
    {
        $this->used = true;

        if ($content === null || $content === []) {
            unset($this->extraTags[$property]);
        } else {
            $this->extraTags[$property] = $content;
        }
    }

    /**
     * Converts template values to strings and image arrays, and drops unknown keys.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function normalize(array $values): array
    {
        $normalized = [];

        foreach ($values as $key => $value) {
            $normalized[$key] = match ($key) {
                'type', 'title', 'description', 'url', 'siteName', 'locale' => self::text($value),
                'image' => $value === null ? null : $this->images($value),
                'article' => is_array($value) ? $this->article($value) : null,
                'twitter' => is_array($value) ? $this->twitter($value) : null,
                default => throw new \InvalidArgumentException("Unknown Open Graph value: $key"),
            };

            if ($key === 'url' && is_string($normalized[$key])) {
                $normalized[$key] = Url::absoluteUrl($normalized[$key], $this->context->site()->getBaseUrl());
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string|list<string>|null>
     */
    private function article(array $values): array
    {
        $article = [];

        foreach ($values as $key => $value) {
            $article[$key] = match ($key) {
                'publishedTime', 'modifiedTime', 'expirationTime' => $value instanceof DateTimeInterface ? $value->format(DATE_ATOM) : self::text($value),
                'author', 'tag' => $value === null ? null : self::texts($value),
                'section' => self::text($value),
                default => throw new \InvalidArgumentException("Unknown Open Graph article value: $key"),
            };
        }

        return $article;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function twitter(array $values): array
    {
        $twitter = [];

        foreach ($values as $key => $value) {
            $twitter[$key] = match ($key) {
                'card', 'site', 'creator', 'title', 'description' => self::text($value),
                'image' => $value === null ? null : ($this->images($value)[0] ?? null),
                default => throw new \InvalidArgumentException("Unknown X card value: $key"),
            };
        }

        return $twitter;
    }

    /**
     * @return list<array{url: string, width?: int, height?: int, alt?: string, type?: string}>
     */
    private function images(mixed $value): array
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }

        if (is_array($value) && array_is_list($value)) {
            return array_values(array_merge(...array_map($this->images(...), $value)));
        }

        $image = match (true) {
            $value instanceof Asset => $this->assetImage($value),
            $value instanceof PageImage => $value->asset !== null ? $this->assetImage($value->asset) : self::pageImage($value),
            is_string($value) && $value !== '' => ['url' => $value],
            is_array($value) && ($value['asset'] ?? null) instanceof Asset => $this->assetImage($value['asset'], $value['transform'] ?? null),
            is_array($value) && is_string($value['url'] ?? null) => ['url' => $value['url']],
            default => null,
        };

        if ($image === null) {
            return [];
        }

        if (is_array($value)) {
            foreach (['width', 'height'] as $dimension) {
                if (is_numeric($value[$dimension] ?? null)) {
                    $image[$dimension] = (int) $value[$dimension];
                }
            }

            if (is_string($value['alt'] ?? null)) {
                $image['alt'] = $value['alt'];
            }
        }

        $image['url'] = Url::absoluteUrl($image['url'], $this->context->site()->getBaseUrl());

        return [$image];
    }

    /**
     * @param  array<string, mixed>|string|ImageTransform|false|null  $transform
     * @return array{url: string, width?: int, height?: int, alt?: string, type?: string}|null
     */
    private function assetImage(Asset $asset, array|string|ImageTransform|false|null $transform = null): ?array
    {
        if ($asset->kind !== 'image') {
            return null;
        }

        $transform = $transform === false ? null : ($transform ?? Cms::config()->images->shareTransform);
        // Crawlers and page caches keep the first URL they get, so generate the file now instead of returning the
        // lazy generate-transform action URL
        $image = app(AssetTransformers::class)->withImmediateTransforms(fn (): ?\CraftCms\Cms\PageMeta\Data\PageImage => PageImage::fromAsset($asset, $transform));

        return $image !== null ? self::pageImage($image) : null;
    }

    /**
     * @return array{url: string, width?: int, height?: int, alt?: string, type?: string}
     */
    private static function pageImage(PageImage $image): array
    {
        return array_filter([
            'url' => $image->url,
            'width' => $image->width,
            'height' => $image->height,
            'alt' => $image->alt,
            'type' => $image->mimeType,
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private static function first(mixed $value): ?string
    {
        return self::text(is_array($value) ? ($value[0] ?? null) : $value);
    }

    /**
     * @return list<string>
     */
    private static function texts(mixed $value): array
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }

        return array_values(array_filter(array_map(self::text(...), is_array($value) ? $value : [$value]), fn (?string $text): bool => $text !== null));
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null || (! is_scalar($value) && ! $value instanceof \Stringable)) {
            return null;
        }

        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }

    /**
     * Records a call in the innermost template cache.
     */
    private function record(string $method, mixed $arguments): void
    {
        if ($this->recordings !== []) {
            $this->recordings[array_key_last($this->recordings)][] = [$method, $arguments];
        }
    }
}
