<?php

declare(strict_types=1);

namespace CraftCms\Cms\Config;

use CraftCms\Cms\MarkdownResponses\Postprocessors\CollapseBlankLines;
use CraftCms\Cms\MarkdownResponses\Postprocessors\DecodeHtmlEntities;
use CraftCms\Cms\MarkdownResponses\Preprocessors\RemoveNonContentElements;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Typecast;
use InvalidArgumentException;

/**
 * Settings for serving Markdown versions of front-end pages.
 *
 * @since 6.0.0
 */
class MarkdownResponsesConfig extends BaseConfig
{
    /** Whether Craft serves front-end pages as Markdown. */
    public bool $enabled = false;

    /** Whether a page's URL with `.md` appended returns the page as Markdown. */
    public bool $detectViaMdSuffix = true;

    /** Whether a request with an `Accept: text/markdown` header gets Markdown at the page's own URL. */
    public bool $detectViaAcceptHeader = true;

    /**
     * Craft redirects a request to the page's `.md` URL when its user agent contains one of these strings, ignoring case.
     *
     * @var list<string>
     */
    public array $detectViaUserAgents = [
        'ClaudeBot',
        'Claude-User',
        'Claude-SearchBot',
        'GPTBot',
        'ChatGPT-User',
        'OAI-SearchBot',
        'PerplexityBot',
        'Perplexity-User',
    ];

    /** The HTML to Markdown converter driver. */
    public string $driver = 'league';

    /**
     * Invokable classes that change the page HTML before conversion. They run in order.
     *
     * @var list<class-string>
     */
    public array $preprocessors = [
        RemoveNonContentElements::class,
    ];

    /**
     * Invokable classes that change the Markdown after conversion. They run in order.
     *
     * @var list<class-string>
     */
    public array $postprocessors = [
        DecodeHtmlEntities::class,
        CollapseBlankLines::class,
    ];

    /**
     * Site-relative URI patterns, such as `account/*`, that Craft never serves as Markdown.
     *
     * @var list<string>
     */
    public array $excludedUriPatterns = [];

    /** Whether Craft caches converted Markdown until an element on the page changes. */
    public bool $cache = true;

    /** The longest time, in seconds, that Craft caches converted Markdown. */
    public int $cacheDuration = 86400;

    /**
     * Query parameters left out of cache keys.
     *
     * @var list<string>
     */
    public array $ignoredQueryParams = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'gclid',
        'fbclid',
    ];

    /**
     * Signals for the `Content-Signal` header of Markdown responses, such as `['ai-train' => 'no', 'search' => 'yes']`.
     *
     * @var array<string, string>
     */
    public array $contentSignals = [];

    /** @param array<string, mixed>|string $value */
    public static function fromConfig(array|string $value): self
    {
        $value = is_array($value) ? $value : Json::decode($value);

        if (! is_array($value)) {
            throw new InvalidArgumentException('The Markdown responses configuration must be an array or a JSON object.');
        }

        Typecast::properties(self::class, $value);

        $config = self::create();

        foreach ($value as $property => $propertyValue) {
            if (property_exists($config, $property) && method_exists($config, $property)) {
                $config->{$property}($propertyValue);
            }
        }

        return $config;
    }

    public function enabled(bool $value = true): self
    {
        $this->enabled = $value;

        return $this;
    }

    public function detectViaMdSuffix(bool $value = true): self
    {
        $this->detectViaMdSuffix = $value;

        return $this;
    }

    public function detectViaAcceptHeader(bool $value = true): self
    {
        $this->detectViaAcceptHeader = $value;

        return $this;
    }

    /** @param list<string> $value */
    public function detectViaUserAgents(array $value): self
    {
        $this->detectViaUserAgents = array_values($value);

        return $this;
    }

    /**
     * Adds strings to `detectViaUserAgents` and keeps the ones it already has.
     */
    public function addUserAgents(string ...$values): self
    {
        $this->detectViaUserAgents = array_values(array_unique([...$this->detectViaUserAgents, ...$values]));

        return $this;
    }

    public function driver(string $value): self
    {
        $this->driver = $value;

        return $this;
    }

    /** @param list<class-string> $value */
    public function preprocessors(array $value): self
    {
        $this->preprocessors = array_values($value);

        return $this;
    }

    /**
     * Adds preprocessors to run after the ones already set.
     *
     * @param  class-string  ...$values
     */
    public function addPreprocessors(string ...$values): self
    {
        $this->preprocessors = array_values(array_unique([...$this->preprocessors, ...$values]));

        return $this;
    }

    /** @param list<class-string> $value */
    public function postprocessors(array $value): self
    {
        $this->postprocessors = array_values($value);

        return $this;
    }

    /**
     * Adds postprocessors to run after the ones already set.
     *
     * @param  class-string  ...$values
     */
    public function addPostprocessors(string ...$values): self
    {
        $this->postprocessors = array_values(array_unique([...$this->postprocessors, ...$values]));

        return $this;
    }

    /** @param list<string> $value */
    public function excludedUriPatterns(array $value): self
    {
        $this->excludedUriPatterns = array_values($value);

        return $this;
    }

    /**
     * Adds patterns to `excludedUriPatterns` and keeps the ones it already has.
     */
    public function addExcludedUriPatterns(string ...$values): self
    {
        $this->excludedUriPatterns = array_values(array_unique([...$this->excludedUriPatterns, ...$values]));

        return $this;
    }

    public function cache(bool $value = true): self
    {
        $this->cache = $value;

        return $this;
    }

    public function cacheDuration(int $value): self
    {
        $this->cacheDuration = $value;

        return $this;
    }

    /** @param list<string> $value */
    public function ignoredQueryParams(array $value): self
    {
        $this->ignoredQueryParams = array_values($value);

        return $this;
    }

    /**
     * Adds parameters to `ignoredQueryParams` and keeps the ones it already has.
     */
    public function addIgnoredQueryParams(string ...$values): self
    {
        $this->ignoredQueryParams = array_values(array_unique([...$this->ignoredQueryParams, ...$values]));

        return $this;
    }

    /** @param array<string, string> $value */
    public function contentSignals(array $value): self
    {
        $this->contentSignals = $value;

        return $this;
    }
}
