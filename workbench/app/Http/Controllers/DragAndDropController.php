<?php

declare(strict_types=1);

namespace Workbench\App\Http\Controllers;

use CraftCms\Cms\Cp\Components\ElementSelect as ElementSelectComponent;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\LayoutElements\Heading;
use CraftCms\Cms\FieldLayout\LayoutElements\HorizontalRule;
use CraftCms\Cms\FieldLayout\LayoutElements\Tip;
use CraftCms\Cms\FieldLayout\LayoutElements\TitleField;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\EntryTypeSelect;
use CraftCms\Cms\Ui\Controls\FieldLayoutDesigner;
use CraftCms\Cms\Ui\Controls\GroupedEntryTypeManager;
use CraftCms\Cms\Ui\Controls\NestedElementBlocks;
use CraftCms\Cms\Ui\Controls\Table as TableControl;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Table as TableNode;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use function CraftCms\Cms\cp_url;

/**
 * Every drag-and-drop experience in the control panel, side by side, so they
 * can be made to look and behave the same: the pick-up style, the drop
 * indicator, the reorder button, and keyboard moves.
 *
 * Each example notes which drag implementation it runs on and whether it has
 * a `craft-reorder-button`, since that's where keyboard moves live.
 *
 * @phpstan-type Example array{
 *     title: string,
 *     description: string,
 *     engine: string,
 *     reorderButton: bool,
 *     payload?: mixed,
 *     html?: string,
 *     demo?: string,
 *     url?: string,
 * }
 */
class DragAndDropController
{
    /** Sample rows for the table and checkbox examples, in their default order. */
    private const array TableRows = [
        1 => 'Alpha',
        2 => 'Bravo',
        3 => 'Charlie',
        4 => 'Delta',
        5 => 'Echo',
    ];

    public function __construct(
        private readonly UiResolver $resolver,
    ) {}

    public function __invoke(Request $request): CpScreenResponse
    {
        $entryIds = Entry::find()->section('*')->status(null)->limit(5)->ids();

        return new CpScreenResponse()
            ->title('Drag and Drop')
            ->addCrumb('Workbench', 'workbench/drag-and-drop')
            ->inertiaPage('workbench/DragAndDrop', [
                'groups' => [
                    'Lists' => [
                        ...$this->elementSelects($entryIds),
                        $this->example('Sortable checkboxes', 'A sortable Choice control, as source table column settings use.',
                            'pragmatic-drag-and-drop (Lit ReorderableController, host-registered)', true,
                            payload: $this->control('sortable-checkboxes', 'Columns', Choice::make('choice')
                                ->sortable()
                                ->options(array_map(fn (string $label): array => ['label' => $label, 'value' => Str::slug($label)], array_values(self::TableRows)))
                                ->value(['alpha', 'bravo', 'charlie']))),
                        $this->example('Custom sources', 'The customize-sources modal’s page and source lists. Drag a source onto a page to move it there.',
                            'pragmatic-drag-and-drop (DragList)', true, demo: 'custom-sources'),
                        $this->example('Dashboard widgets', 'The dashboard’s widget settings popover.',
                            'pragmatic-drag-and-drop (DragList)', true, demo: 'widgets'),
                        $this->example('Long lists', 'Hundreds or thousands of items, to check that drags stay smooth.',
                            'pragmatic-drag-and-drop (DragList, SortableList)', true, demo: 'stress'),
                        $this->example('Routes', 'The routes settings page.',
                            'pragmatic-drag-and-drop (DragList)', true,
                            url: cp_url('settings/routes')),
                    ],
                    'Tables' => [
                        $this->example('Editable table', 'The Table control, as table fields and settings tables render it.',
                            'pragmatic-drag-and-drop (useDragAndDrop)', true,
                            payload: $this->control('editable-table', 'Table', TableControl::make('table')
                                ->columns([
                                    'name' => ['heading' => 'Name', 'type' => 'singleline'],
                                    'enabled' => ['heading' => 'Enabled', 'type' => 'checkbox'],
                                ])
                                ->allowAdd()
                                ->allowDelete()
                                ->allowReorder()
                                ->value(array_map(fn (string $name): array => ['name' => $name, 'enabled' => true], array_values(self::TableRows))))),
                        $this->example('Admin table', 'A reorderable Table node, as Sites, Volumes, and the control panel navigation settings use. The order is kept in the session.',
                            'pragmatic-drag-and-drop (useDragAndDrop)', true,
                            payload: $this->resolve('admin-table', Ui::make([
                                TableNode::make('admin-table')
                                    ->columns([['key' => 'name', 'label' => 'Name']])
                                    ->rows(array_map(
                                        fn (int $id): array => ['id' => $id, 'name' => self::TableRows[$id]],
                                        $this->tableOrder($request),
                                    ))
                                    ->reorderable(route('workbench.drag-and-drop.reorder')),
                            ]))),
                        $this->example('Element index (structure)', 'A structure source. Embedded indexes can’t reorder, so this one opens the real index.',
                            'pragmatic-drag-and-drop (useDragAndDrop tree, useStructureDrag)', true,
                            url: cp_url('content/entries/pages')),
                    ],
                    'Nested content' => [
                        $this->example('Matrix blocks', 'Nested entries as blocks.',
                            'pragmatic-drag-and-drop (DragList, SelectableCardList)', true,
                            payload: $this->matrix()),
                    ],
                    'Settings builders' => [
                        $this->example('Entry type select', 'Entry type chips, as a Matrix field’s settings render them.',
                            'pragmatic-drag-and-drop (SortableList)', true,
                            payload: $this->control('entry-type-select', 'Entry types', EntryTypeSelect::make('entryTypes')
                                ->allowOverrides()
                                ->value([2, 3, 4, 5]))),
                        $this->example('Grouped entry type manager', 'Entry type groups, and the chips within them.',
                            'pragmatic-drag-and-drop (SortableList)', true,
                            payload: $this->control('grouped-entry-type-manager', 'Grouped entry types', GroupedEntryTypeManager::make('groupedEntryTypeManager')
                                ->value([
                                    ['id' => 2, 'group' => 'Content'],
                                    ['id' => 3, 'group' => 'Content'],
                                    ['id' => 4, 'group' => 'Layout'],
                                    ['id' => 5, 'group' => 'Media'],
                                ]))),
                        $this->example('Field layout designer', 'Tabs, and the fields and UI elements within them, including from the library sidebar.',
                            'pragmatic-drag-and-drop (ElementSort, TabSort)', true,
                            payload: $this->control('field-layout-designer', 'Field layout', FieldLayoutDesigner::make('fieldLayoutDesigner')
                                ->elementType(Entry::class)
                                ->value([
                                    'uid' => '8c3d870b-fb40-4d02-b813-fb99ae33b6bf',
                                    'type' => Entry::class,
                                    'tabs' => [
                                        ['name' => 'Content', 'uid' => '0f7b7a52-3c35-4a5d-9a3b-0a4f0b1d7e01', 'elements' => [
                                            ['type' => TitleField::class, 'uid' => '0f7b7a52-3c35-4a5d-9a3b-0a4f0b1d7e11'],
                                            ['type' => Heading::class, 'heading' => 'Intro', 'uid' => '0f7b7a52-3c35-4a5d-9a3b-0a4f0b1d7e12'],
                                            ['type' => Tip::class, 'tip' => 'Keep it short.', 'uid' => '0f7b7a52-3c35-4a5d-9a3b-0a4f0b1d7e13'],
                                        ]],
                                        ['name' => 'Details', 'uid' => '0f7b7a52-3c35-4a5d-9a3b-0a4f0b1d7e02', 'elements' => [
                                            ['type' => Heading::class, 'heading' => 'Specs', 'uid' => '0f7b7a52-3c35-4a5d-9a3b-0a4f0b1d7e21'],
                                            ['type' => HorizontalRule::class, 'uid' => '0f7b7a52-3c35-4a5d-9a3b-0a4f0b1d7e22'],
                                        ]],
                                        ['name' => 'Meta', 'type' => 'sidebar', 'uid' => '0f7b7a52-3c35-4a5d-9a3b-0a4f0b1d7e03', 'elements' => [
                                            ['type' => Heading::class, 'heading' => 'Publishing', 'uid' => '0f7b7a52-3c35-4a5d-9a3b-0a4f0b1d7e31'],
                                        ]],
                                    ],
                                ]))),
                    ],
                    'Moving between containers' => [
                        $this->example('Assets to folders', 'Dragging assets and folders into another folder in the asset index.',
                            'pragmatic-drag-and-drop (useAssetMoveDrag)', false,
                            url: cp_url('assets')),
                    ],
                ],
            ]);
    }

    /** Saves the admin table's new order to the session, rather than anywhere real. */
    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'list'],
            'ids.*' => ['required', 'integer', 'distinct', 'in:'.implode(',', array_keys(self::TableRows))],
        ]);

        $request->session()->put('workbench.dragAndDrop.tableOrder', $data['ids']);

        return new JsonResponse(['message' => 'New order saved.']);
    }

    /** @return list<int> */
    private function tableOrder(Request $request): array
    {
        $order = $request->session()->get('workbench.dragAndDrop.tableOrder', []);

        return array_values(array_unique([
            ...array_intersect($order, array_keys(self::TableRows)),
            ...array_keys(self::TableRows),
        ]));
    }

    /**
     * Each view mode of the Vue element select, plus a server-rendered chip list.
     *
     * @param  list<int>  $entryIds
     * @return list<Example>
     */
    private function elementSelects(array $entryIds): array
    {
        $examples = [];
        $engines = [
            ElementSelect::VIEW_MODE_LIST => ['Chips', 'pragmatic-drag-and-drop (DragList, ElementChips)'],
            ElementSelect::VIEW_MODE_LIST_INLINE => ['Inline chips', 'pragmatic-drag-and-drop (DragList, ElementChips)'],
            ElementSelect::VIEW_MODE_THUMBS => ['Thumbnails', 'pragmatic-drag-and-drop (DragList, ElementThumbs)'],
            ElementSelect::VIEW_MODE_CARDS => ['Cards', 'pragmatic-drag-and-drop (DragList, SelectableCardList)'],
            ElementSelect::VIEW_MODE_CARDS_GRID => ['Card grid', 'pragmatic-drag-and-drop (DragList, SelectableCardList)'],
        ];

        foreach ($engines as $viewMode => [$label, $engine]) {
            $examples[] = $this->example("Relation field: {$label}", 'An Entries field, as an element’s edit page renders it.', $engine, true,
                payload: $this->control("element-select-{$viewMode}", 'Entries', ElementSelect::make('entries')
                    ->elementType(Entry::class)
                    ->sources(['*'])
                    ->viewMode($viewMode)
                    ->value($entryIds)));
        }

        $examples[] = $this->example('Relation field: server-rendered chips', 'The ElementSelect component, as templates and plugins render a relation field.',
            'pragmatic-drag-and-drop (SortableList)', true,
            html: ElementSelectComponent::make()
                ->name('dragAndDrop[entriesHtml]')
                ->elementType(Entry::class)
                ->sources(['*'])
                ->elements(Entry::find()->id($entryIds)->fixedOrder()->status(null)->all())
                ->toHtml());

        return $examples;
    }

    private function matrix(): mixed
    {
        $ids = ['first-block', 'second-block', 'third-block'];

        return $this->control('matrix', 'Matrix', NestedElementBlocks::make('matrix')
            ->entryTypes(['text' => 'Text'])
            ->uis(array_combine($ids, array_map(
                fn (string $id): Ui => Ui::make([Field::make('Heading', Text::make('heading')->value(Str::headline($id)))]),
                $ids,
            )))
            ->value([
                'entries' => array_combine($ids, array_map(
                    fn (string $id): array => ['type' => 'text', 'heading' => Str::headline($id)],
                    $ids,
                )),
                'sortOrder' => $ids,
            ]));
    }

    /** @return Example */
    private function example(
        string $title,
        string $description,
        string $engine,
        bool $reorderButton,
        mixed $payload = null,
        ?string $html = null,
        ?string $demo = null,
        ?string $url = null,
    ): array {
        return array_filter(
            compact('title', 'description', 'engine', 'reorderButton', 'payload', 'html', 'demo', 'url'),
            fn (mixed $value): bool => $value !== null,
        );
    }

    private function control(string $key, string $label, mixed $control): mixed
    {
        return $this->resolve($key, $this->ui($label, $control));
    }

    private function ui(string $label, mixed $control): Ui
    {
        return Ui::make([Field::make($label, $control)]);
    }

    private function resolve(string $key, Ui $ui): mixed
    {
        return $this->resolver->resolve($ui, new UiContext(namespace: ['dragAndDrop', $key]));
    }
}
