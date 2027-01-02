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
use CraftCms\Cms\Http\EmbeddedNestedElementScope;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\ViewModels\EmbeddedIndexViewModel;
use CraftCms\Cms\Support\Typecast;
use Symfony\Component\HttpFoundation\Response;

/**
 * @since 6.0.0
 */
class ExportElementIndexController
{
    public function __construct(
        private readonly ElementExporters $elementExporters,
        private readonly ElementIndexes $elementIndexes,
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
            $baseCriteria = [];
            $criteria = [];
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
        $exporter = $this->elementExporters->resolveExporter(
            $exporters,
            $request->input('type', Raw::class),
        );

        abort_if($exporter === null, 400, 'Element exporter is not supported by the element type');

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

        return $this->elementExporters->export(
            exporter: $exporter,
            query: $query,
            format: $request->input('format', 'csv'),
        );
    }
}
