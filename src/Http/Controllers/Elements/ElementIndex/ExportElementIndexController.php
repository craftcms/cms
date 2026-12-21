<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Elements\ElementIndex;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementExporters;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\ElementIndexes;
use CraftCms\Cms\Element\ElementIndexSourceSettings;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\Exporters\Raw;
use CraftCms\Cms\Element\Validation\Rules\ElementTypeRule;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Data\ExportStep;
use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Export\Enums\ExportRunTrigger;
use CraftCms\Cms\Export\Export;
use CraftCms\Cms\Export\ExportSourceTypes;
use CraftCms\Cms\Export\Formats\Xlsx;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Http\EmbeddedNestedElementScope;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\ViewModels\EmbeddedIndexViewModel;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use InvalidArgumentException;
use OverflowException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class ExportElementIndexController
{
    use RespondsWithFlash;

    public function __construct(
        private readonly ElementExporters $elementExporters,
        private readonly ElementIndexes $elementIndexes,
        private readonly ElementSources $elementSources,
        private readonly ExportSourceTypes $exportSourceTypes,
        private readonly Export $export,
    ) {}

    public function __invoke(ElementIndexRequest $request): Response
    {
        $validated = $request->validate([
            'elementType' => [
                'required',
                'string',
                new ElementTypeRule,
            ],
            'type' => ['sometimes', 'string'],
            'format' => ['sometimes', 'string'],
            'columns' => ['sometimes', 'array'],
            'columns.*' => ['string'],
            'includeSensitiveData' => ['sometimes', 'boolean'],
        ]);

        /** @var class-string<ElementInterface> $elementType */
        $elementType = $validated['elementType'];
        $context = $request->context();
        $embedded = $context === ElementSources::CONTEXT_EMBEDDED_INDEX;
        $nestedElementScope = $embedded ? $request->embeddedIndexScope() : null;
        $nested = $nestedElementScope instanceof EmbeddedNestedElementScope;

        if ($nested) {
            $nestedSource = $nestedElementScope->indexSource($elementType);
            $baseCriteria = $nestedSource->criteria;
            $criteria = $nestedElementScope->filterCriteria($request->criteria());

            // The scope keeps request criteria out, so the status menu's
            // Drafts and Trashed come from its value alone. They join the
            // scope's own criteria, which are applied again last.
            if (array_key_exists('status', $criteria)) {
                $statusSelection = $this->elementIndexes->statusSelection($elementType, $criteria['status']);
                $criteria['status'] = $statusSelection['status'] ?: null;
                $baseCriteria = [
                    ...$baseCriteria,
                    ...$this->elementIndexes->statusSelectionCriteria($statusSelection),
                ];
            }
            [$sourceKey, $source] = [$nestedSource::NESTED_KEY, $nestedSource->source];
        } elseif ($embedded) {
            [$sourceKey, $source] = [ElementIndexSourceSettings::NESTED_KEY, null];
            $baseCriteria = $criteria = [];
        } else {
            $baseCriteria = $request->baseCriteria();
            $criteria = $request->criteria();
            [$sourceKey, $source] = $this->elementIndexes->resolveSource(
                $elementType,
                $request->input('source'),
                $context,
            );
        }
        abort_if(! isset($sourceKey), 400, 'Request missing required body param');
        abort_if(! $request->isAdministrative(), 400, 'Request missing index context');

        $exporters = $request->isMobileBrowser()
            ? []
            : $this->elementExporters->availableExporters($elementType, $sourceKey);
        $type = $request->input('type', Raw::class);
        $usesPipeline = $exporters !== [] && in_array($type, [ElementExporters::VISIBLE_COLUMNS, ElementExporters::ALL_COLUMNS], true);
        $exporter = $usesPipeline ? null : $this->elementExporters->resolveExporter($exporters, $type);

        abort_if(! $usesPipeline && $exporter === null, 400, 'Element exporter is not supported by the element type');

        if ($embedded && ! $nested) {
            $query = EmbeddedIndexViewModel::listedQuery($request);

            if ($selectedIds = $request->array('criteria.id')) {
                $query->whereIn('elements.id', $selectedIds);
            }

            if ($limit = $request->integer('criteria.limit')) {
                $query->limit($limit);
            }
        } else {
            $query = $this->elementIndexes->buildQueryState(
                elementType: $elementType,
                source: $source,
                condition: $request->condition(),
                baseCriteria: $baseCriteria,
                criteria: $criteria,
                filterConditionConfig: $request->filterConditionConfig(),
                collapsedElementIds: $request->collapsedElementIds(),
            )['query'];
        }

        $sort = array_values(array_filter(
            $request->array('sort'),
            fn (mixed $item): bool => is_array($item) && is_string($item['field'] ?? null) && is_string($item['direction'] ?? null),
        ));

        if ($sort !== []) {
            $this->elementIndexes->applySort(
                elementType: $elementType,
                elementQuery: $query,
                sourceKey: $sourceKey,
                sort: $sort,
                reset: true,
                source: $source,
            );
        }

        if ($nested) {
            Typecast::configure($query, ElementHelper::cleanseQueryCriteria($baseCriteria));
        }

        // nested indexes list their own field layouts; other indexes those of their source
        $fieldLayouts = match (true) {
            $nested => $nestedSource->fieldLayouts ?: null,
            $embedded => null,
            default => $this->elementSources->getFieldLayoutsForSource($elementType, $sourceKey)->values()->all(),
        };

        $filename = $this->filename($elementType, $embedded ? null : $source, $request, $criteria);

        try {
            if ($exporter !== null) {
                return $this->elementExporters->export(
                    exporter: $exporter,
                    query: $query,
                    format: $request->input('format', 'csv'),
                    includeSensitiveData: $request->boolean('includeSensitiveData'),
                    fieldLayouts: $fieldLayouts,
                    filename: $filename,
                );
            }

            $source = ElementExportSource::forQuery(
                $query,
                $this->exportSourceTypes->forElementType($elementType) ?? ElementExportSource::class,
                $fieldLayouts,
            );

            $format = (string) $request->input('format', 'csv');
            $columns = $type === ElementExporters::VISIBLE_COLUMNS ? $request->array('columns') : null;
            $count = (int) $source->count();
            // sensitive data is removed unless someone who can export it asks for it
            $includeSensitiveData = $request->boolean('includeSensitiveData') && (bool) $request->craftUser()?->can('exportSensitiveData');
            $masks = $includeSensitiveData
                ? array_fill_keys(array_map(fn ($column): string => $column->key, $source->columns($columns)), ExportMask::None->value)
                : [];

            if ($count <= Export::DIRECT_EXPORT_LIMIT) {
                return $this->export->response(source: $source, format: $format, columns: $columns, masks: $masks, filename: $filename);
            }

            // too many to export within the request, so it's queued, and the user is told when it's ready
            if (is_a($this->export->format($format), Xlsx::class, true) && $count > Xlsx::ROW_LIMIT) {
                throw new OverflowException(Xlsx::rowLimitMessage());
            }

            $plan = new ExportPlan()
                ->name(t('{type} export', ['type' => $elementType::pluralDisplayName()]))
                ->format($format)
                ->source(new ExportStep(
                    $source,
                    $columns !== null || $masks !== [] ? ExportColumnMode::Chosen : ExportColumnMode::All,
                    $masks !== []
                        ? array_map(fn (string $key, string $mask): array => ['key' => $key, 'mask' => $mask], array_keys($masks), $masks)
                        : array_map(fn (string $key): array => ['key' => $key], $columns ?? []),
                ));
            $this->export->dispatchExport($plan, ExportRunTrigger::ElementIndex, $request->craftUser()?->id, filename: $filename);

            return $this->asSuccess(t('There are too many {type} to download straight away, so they’re being exported in the background. You’ll get a notification when the file is ready to download.', [
                'type' => $elementType::pluralLowerDisplayName(),
            ]));
        } catch (InvalidArgumentException|OverflowException $e) {
            abort(400, $e->getMessage());
        }
    }

    /**
     * Returns the export file's name, without its extension: the source's name when the index lists the source as it
     * is, or the element type's when a search, status or filter narrows it, followed by `-export-` and today's date,
     * such as `blog-export-2026-12-21`. Selecting elements or setting a limit doesn't change the name.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @param  array<string, mixed>|null  $source
     * @param  array<string, mixed>  $criteria
     */
    private function filename(string $elementType, ?array $source, ElementIndexRequest $request, array $criteria): string
    {
        $narrowed = trim((string) ($criteria['search'] ?? '')) !== ''
            || ! empty($criteria['status'])
            || ! empty($criteria['trashed'])
            || ! empty($criteria['drafts'])
            || ($request->condition()?->getConditionRules()->getRules() ?? []) !== []
            || ! empty($request->filterConditionConfig()['conditionRules'] ?? null);
        $name = ! $narrowed && is_string($source['label'] ?? null) ? Str::slug($source['label']) : '';

        if ($name === '') {
            $name = Str::slug($elementType::pluralLowerDisplayName());
        }

        return $name.'-export-'.now()->format('Y-m-d');
    }
}
