<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Controls;

/**
 * An export plan's columns, or the fields of a column's nested elements: a table of them, where each column of nested
 * elements, such as a Matrix field, has a button that opens its own fields' table in a slideout.
 *
 * A row's `nested` value holds how its nested fields are exported, as `ExportColumn::NESTED` describes. The slideout
 * is fetched from `nestedUrl`, posting `nestedRequest` with the row's path and `nested` value.
 *
 * @since 6.0.0
 */
class ExportColumns extends Table
{
    /** @var array<string, string> */
    private array $nestedRows = [];

    private ?string $nestedUrl = null;

    /** @var array<string, mixed> */
    private array $nestedRequest = [];

    /** @var array<string, array{layouts: list<string>, usedIn: string|null, exportAs: array<string, list<array{label: string, value: string}>>|null, mask: array<string, list<array{label: string, value: string}>>}> */
    private array $layoutRows = [];

    /** @var array{names: list<array{value: string, label: string}>, owner: string, allLabel: string, help: string, varies: string}|null */
    private ?array $layouts = null;

    private ?string $layoutSettingsUrl = null;

    public function component(): string
    {
        return 'craft:export-columns';
    }

    /**
     * Sets the rows whose nested fields can be chosen, with the title of each one's slideout, keyed by row key.
     *
     * @param  array<string, string>  $rows
     */
    public function nestedRows(array $rows): static
    {
        $this->nestedRows = $rows;

        return $this;
    }

    /**
     * Sets where a row's slideout is fetched from, and what's posted with its path and `nested` value.
     *
     * @param  array<string, mixed>  $request
     */
    public function nestedUrl(string $url, array $request): static
    {
        $this->nestedUrl = $url;
        $this->nestedRequest = $request;

        return $this;
    }

    /**
     * Sets the rows of fields in the source's field layouts, whose Export As setting and mask are set per layout, in
     * the row's `layouts` value, keyed by layout UID. Each row lists the layouts it's in, a “Used in” note unless
     * every layout has it, and each layout's options. A row in several layouts sets them in a slideout fetched from
     * `$settingsUrl`.
     *
     * `$layouts` holds the layouts' names, and the wording of the filter and help text, when there are several.
     *
     * @param  array<string, array{layouts: list<string>, usedIn: string|null, exportAs: array<string, list<array{label: string, value: string}>>|null, mask: array<string, list<array{label: string, value: string}>>}>  $rows
     * @param  array{names: list<array{value: string, label: string}>, owner: string, allLabel: string, help: string, varies: string}|null  $layouts
     */
    public function layouts(array $rows, ?array $layouts, string $settingsUrl): static
    {
        $this->layoutRows = $rows;
        $this->layouts = $layouts;
        $this->layoutSettingsUrl = $settingsUrl;

        return $this;
    }

    #[\Override]
    public function props(mixed $value = null): array
    {
        return [
            ...parent::props($value),
            'nestedRows' => $this->nestedRows,
            'nestedUrl' => $this->nestedUrl,
            'nestedRequest' => $this->nestedRequest,
            'layoutRows' => $this->layoutRows,
            'layouts' => $this->layouts,
            'layoutSettingsUrl' => $this->layoutSettingsUrl,
        ];
    }
}
