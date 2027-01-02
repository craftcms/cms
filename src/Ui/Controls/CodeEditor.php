<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Controls;

use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\Contracts\ReadableValueControl;
use CraftCms\Cms\Ui\Contracts\WritableValueControl;
use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * A code editor Control for JSON, JavaScript, or CSS, drawn by the
 * `<craft-code-editor>` element. Its value is a plain string or null. JSON
 * values are validated, and validated and autocompleted against the
 * `schema()` when there is one.
 *
 * @since 6.0.0
 */
class CodeEditor extends Control implements ReadableValueControl, WritableValueControl
{
    private const array LANGUAGES = ['json', 'javascript', 'css'];

    private ?string $language = null;

    /** @var array<string,mixed>|null */
    private ?array $schema = null;

    private int $rows = 12;

    public static function renderHtml(ControlPayload $control, mixed $value, array $attributes, UiHtmlRenderer $renderer): string
    {
        $textarea = Html::tag('textarea', Html::encode((string) ($value ?? '')), [
            'id' => $attributes['id'],
            'name' => $attributes['name'],
            'rows' => $control->props['rows'] ?? 12,
            'disabled' => $attributes['disabled'],
            'readonly' => $attributes['readonly'],
            'required' => $attributes['required'],
            'aria' => [
                'describedby' => $attributes['aria']['describedby'] ?? null,
                'invalid' => $attributes['aria']['invalid'] ?? null,
            ],
        ]);

        return Html::tag('craft-code-editor', $textarea, [
            'slot' => 'input',
            'language' => $control->props['language'] ?? null,
            'schema' => isset($control->props['schema']) ? Json::encode($control->props['schema']) : null,
            'readonly' => $attributes['readonly'] || $attributes['disabled'],
        ]);
    }

    public function component(): string
    {
        return 'craft:code-editor';
    }

    /**
     * Sets the language to highlight: `json`, `javascript`, `css`, or `null` for plain text.
     */
    public function language(?string $language): static
    {
        if ($language !== null && ! in_array($language, self::LANGUAGES, true)) {
            throw new InvalidArgumentException("Unsupported code editor language: $language");
        }

        $this->language = $language;

        return $this;
    }

    /**
     * Sets the JSON schema that JSON values are validated and autocompleted against.
     *
     * @param  array<string,mixed>|null  $schema
     */
    public function schema(?array $schema): static
    {
        $this->schema = $schema;

        return $this;
    }

    public function rows(int $rows): static
    {
        $this->rows = $rows;

        return $this;
    }

    #[\Override]
    public function inputSchema(): array
    {
        return ['type' => 'string'];
    }

    #[\Override]
    public function props(mixed $value = null): array
    {
        return Arr::whereNotNull([
            'language' => $this->language,
            'schema' => $this->schema,
            'rows' => $this->rows !== 12 ? $this->rows : null,
        ]);
    }
}
