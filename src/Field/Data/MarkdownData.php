<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Data;

use CraftCms\Cms\Shared\Contracts\Serializable;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\HtmlSanitizers;
use CraftCms\Cms\Support\Facades\Markdown as MarkdownFacade;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Twig\Attributes\AllowedInSandbox;
use CraftCms\Cms\Twig\Contracts\SafeHtml;
use Illuminate\Contracts\Support\Htmlable;

/**
 * @since 6.0.0
 */
readonly class MarkdownData implements Htmlable, SafeHtml, Serializable
{
    public function __construct(
        private string $raw,
        private string $flavor,
        private bool $encode = false,
        private bool $inlineOnly = false,
        private bool $sanitizeHtml = false,
        private ?string $htmlSanitizer = null,
        private ?int $htmlSanitizerInputLimit = null,
    ) {}

    public function __toString(): string
    {
        return $this->getHtml();
    }

    #[AllowedInSandbox]
    public function getRaw(): string
    {
        return $this->raw;
    }

    #[AllowedInSandbox]
    public function getMarkdown(): string
    {
        return $this->raw;
    }

    #[AllowedInSandbox]
    public function getFlavor(): string
    {
        return $this->flavor;
    }

    #[AllowedInSandbox]
    public function getHtml(): string
    {
        $html = $this->renderMarkdown();

        if (! $this->sanitizeHtml) {
            return $html;
        }

        $sanitizer = $this->htmlSanitizerInputLimit !== null
            ? HtmlSanitizers::withMaxInputLength($this->htmlSanitizerName(), $this->htmlSanitizerInputLimit)
            : null;

        return HtmlSanitizers::sanitize($html, $sanitizer ?? $this->htmlSanitizerName());
    }

    /**
     * Returns whether the rendered HTML is longer than the HTML sanitizer reads, so sanitizing it would cut it short.
     */
    public function exceedsHtmlSanitizerInputLimit(): bool
    {
        if (! $this->sanitizeHtml) {
            return false;
        }

        $config = HtmlSanitizers::config($this->htmlSanitizerName());

        // Sanitizers registered as instances don't expose their limit.
        if ($config === null) {
            return false;
        }

        $limit = $this->htmlSanitizerInputLimit ?? $config->getMaxInputLength();

        return $limit !== -1 && strlen($this->renderMarkdown()) > $limit;
    }

    private function renderMarkdown(): string
    {
        $markdown = Elements::parseRefs($this->raw);

        if ($this->encode) {
            $markdown = Html::encode($markdown);
        }

        return $this->inlineOnly
            ? MarkdownFacade::parseParagraph($markdown, $this->flavor)
            : MarkdownFacade::parse($markdown, $this->flavor);
    }

    /**
     * Falls back to the default sanitizer if the configured one is no longer registered, such as after its plugin was removed.
     */
    private function htmlSanitizerName(): ?string
    {
        return $this->htmlSanitizer !== null && HtmlSanitizers::has($this->htmlSanitizer)
            ? $this->htmlSanitizer
            : null;
    }

    #[AllowedInSandbox]
    public function toHtml(): string
    {
        return $this->getHtml();
    }

    public function serialize(): string
    {
        return $this->raw;
    }
}
