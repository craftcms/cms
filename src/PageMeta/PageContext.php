<?php

declare(strict_types=1);

namespace CraftCms\Cms\PageMeta;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\PageMeta\Contracts\RecordsCalls;
use CraftCms\Cms\Route\MatchedElement;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Container\Attributes\Scoped;

/**
 * The site and element of the page being rendered. The element is the route’s matched element unless a template
 * chose another. JSON-LD and other page metadata describe it.
 *
 * @since 6.0.0
 */
#[Scoped]
class PageContext implements RecordsCalls
{
    private ?ElementInterface $subject = null;

    private bool $errorPage = false;

    /**
     * Calls recorded by each open template cache, innermost last.
     *
     * @var list<list<array{0: string, 1: mixed}>>
     */
    private array $recordings = [];

    /**
     * The subject when each recording started.
     *
     * @var list<ElementInterface|null>
     */
    private array $recordingStarts = [];

    public function __construct(
        private readonly Sites $sites,
    ) {}

    public static function key(): string
    {
        return 'page';
    }

    /**
     * Makes an element the page’s subject, for routes that load their element themselves.
     */
    public function use(ElementInterface $element): void
    {
        $this->subject = $element;

        // An unsaved element can’t be found again when a template cache is read
        if ($element->id !== null && $this->recordings !== []) {
            $this->recordings[array_key_last($this->recordings)][] = ['use', [$element::class, $element->id, $element->siteId]];
        }
    }

    /**
     * Returns the page’s subject, or `null` on error pages and pages with no element.
     */
    public function element(): ?ElementInterface
    {
        if ($this->errorPage) {
            return null;
        }

        return $this->subject ?? (MatchedElement::get() ?: null);
    }

    /**
     * Returns the site the page is in: the site of the element a template or the GraphQL API chose with `use()`, or
     * else the current site.
     */
    public function site(): Site
    {
        return $this->subject?->getSite() ?? $this->sites->getCurrentSite();
    }

    /**
     * Returns the page’s URL. That’s its element’s URL, or the site’s URL plus the request’s path for pages without an
     * element. It uses the site’s base URL rather than the request’s host, which a client controls.
     */
    public function url(?Site $site = null, ?ElementInterface $element = null): string
    {
        $site ??= $this->site();
        $element ??= $this->element();
        $path = request()->path();

        return $element?->getUrl() ?? Url::siteUrl($path === '/' ? '' : $path, siteId: $site->id);
    }

    /**
     * Returns whether a page rendered in the given template mode gets page metadata. Only site templates rendered for
     * site requests do. Control panel templates, headless installs and error pages don’t.
     */
    public function hasPageMeta(?TemplateMode $templateMode): bool
    {
        return $templateMode === TemplateMode::Site &&
            Cms::isInstalled() &&
            request()->isSiteRequest() &&
            ! Cms::config()->headlessMode &&
            ! $this->errorPage &&
            app(Experiments::class)->isInstalled('structuredData');
    }

    /**
     * Marks the page as an error page. Error pages can be served at an element’s URL, but they don’t describe it.
     *
     * @internal
     */
    public function markAsErrorPage(): void
    {
        $this->errorPage = true;
        $this->subject = null;
    }

    public function startRecording(): void
    {
        $this->recordings[] = [];
        $this->recordingStarts[] = $this->subject;
    }

    public function stopRecording(): array
    {
        if ($this->recordingStarts !== []) {
            $this->subject = array_pop($this->recordingStarts);
        }

        return array_pop($this->recordings) ?? [];
    }

    public function replay(array $calls): void
    {
        foreach ($calls as [$method, $arguments]) {
            if ($method !== 'use' || ! is_array($arguments)) {
                continue;
            }

            [$type, $id, $siteId] = $arguments;

            if (is_string($type) && is_a($type, ElementInterface::class, true)) {
                $element = $type::find()->id($id)->siteId($siteId)->status(null)->one();

                if ($element !== null) {
                    $this->use($element);
                }
            }
        }
    }
}
