<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Settings;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Components\CopyAttribute;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Data\EntryTypeIndexData;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Entry\Resources\EntryTypeResource;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Http\Requests\TableRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Http\ViewModels\EntryTypeEditViewModel;
use CraftCms\Cms\PageMeta\Data\EntryTypeSchema;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Ui\Controls\EntryTypeSelect as EntryTypeSelectControl;
use CraftCms\Cms\Ui\Enums\CreateActionPosition;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\View\HtmlStack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;
use function CraftCms\Cms\template;

/**
 * @since 6.0.0
 */
class EntryTypesController
{
    use RespondsWithFlash;

    private bool $readOnly;

    private FieldLayout $fieldLayout;

    public function __construct(
        Request $request,
        Fields $fields,
        GeneralConfig $generalConfig,
        private readonly EntryTypes $entryTypes,
    ) {
        $this->readOnly = ! $generalConfig->allowAdminChanges;

        if ($request->route()->getActionMethod() === 'store') {
            $this->fieldLayout = $fields->assembleLayoutFromPost();
            $this->fieldLayout->type = Entry::class;
        }
    }

    public function index(TableRequest $request): CpScreenResponse
    {
        [$pagination, $tableData] = $this->entryTypes->getTableData(
            page: $request->page(),
            limit: $request->limit(),
            searchTerm: $request->search(),
            orderBy: $request->orderBy(),
            sortDir: $request->sortDir(),
        );

        $rows = array_map(fn (EntryTypeIndexData $entryType): array => [
            'id' => $entryType->id,
            'name' => ['html' => $entryType->chip],
            'handle' => ['html' => CopyAttribute::make()->value($entryType->handle)->toHtml()],
            'usages' => ['html' => $entryType->usages],
            ...($this->readOnly ? [] : [
                '_deleteUrl' => route('craft.cp.settings.entry-types.destroy', ['entryType' => $entryType->id]),
                '_deleteConfirmMessage' => t('Are you sure you want to delete “{name}” and all entries of that type?', ['name' => Html::decode($entryType->title)]),
            ]),
        ], $tableData);

        $table = Table::make('entry-types')
            ->columns([
                ['key' => 'name', 'label' => t('Entry Type')],
                ['key' => 'handle', 'label' => t('Handle'), 'sortable' => true],
                ['key' => 'usages', 'label' => t('Usages'), 'sortable' => true],
            ])
            ->rows($rows)
            ->pagination($pagination)
            ->searchable()
            ->emptyMessage(t('No entry types exist yet.'))
            ->unless($this->readOnly, fn (Table $table): Table => $table
                ->createAction(t('New entry type'), route('craft.cp.settings.entry-types.create'))
                ->createActionPosition(CreateActionPosition::Header)
                ->deletable()
                ->deletionBlockers('entry-type'));

        return new CpScreenResponse()
            ->title(t('Entry Types'))
            ->crumbs([
                new ActionItem()->label(t('Settings'))->href(route('craft.cp.settings.index')),
                new ActionItem()->label(t('Entry Types')),
            ])
            ->ui(Ui::make([$table]));
    }

    public function create(): CpScreenResponse
    {
        $entryType = new EntryType;

        return new CpScreenResponse()
            ->title(t('Create a new entry type'))
            ->addCrumb(t('Settings'), 'settings')
            ->addCrumb(t('Entry Types'), 'settings/entry-types')
            ->addCrumb(t('Create a new entry type'))
            ->formAttributes([
                'action' => Url::cpUrl('settings/entry-types'),
            ])
            ->redirectUrl('settings/entry-types')
            ->inertiaPage('settings/entry-types/Edit', new EntryTypeEditViewModel(
                $entryType,
                brandNew: true,
                readOnly: $this->readOnly,
            ));
    }

    public function edit(Request $request, ?EntryTypeModel $entryType = null): CpScreenResponse
    {
        $entryType ??= EntryTypeModel::find($request->input('entryTypeId'));

        abort_if($entryType === null, 404, 'Entry type not found');

        $entryTypeData = $this->entryTypes->getEntryTypeById($entryType->id);

        abort_if($entryTypeData === null, 404, 'Entry type not found');

        $response = new CpScreenResponse()
            ->editUrl($entryTypeData->getCpEditUrl())
            ->title(trim($entryTypeData->name) ?: t('Edit Entry Type'))
            ->addCrumb(t('Settings'), 'settings')
            ->addCrumb(t('Entry Types'), 'settings/entry-types')
            ->addCrumb($entryTypeData->name)
            ->redirectUrl('settings/entry-types')
            ->inertiaPage('settings/entry-types/Edit', new EntryTypeEditViewModel(
                $entryTypeData,
                brandNew: false,
                readOnly: $this->readOnly,
            ));

        if (! $this->readOnly) {
            $response->formAttributes([
                'action' => Url::cpUrl('settings/entry-types'),
            ]);

            if ($entryTypeData->id) {
                $response->addAltAction(t('Delete'), [
                    'variant' => 'danger',
                    'action' => [
                        'type' => 'http',
                        'method' => 'DELETE',
                        'url' => action([self::class, 'destroy'], [$entryTypeData->id]),
                        'body' => [
                            'redirect' => Crypt::encrypt(action([self::class, 'index'])),
                        ],
                        'confirm' => t('Are you sure you want to delete “{name}” and all entries of that type?', [
                            'name' => $entryTypeData->getUiLabel(),
                        ]),
                        'deletionBlockers' => ['type' => 'entry-type', 'id' => $entryTypeData->id],
                    ],
                ]);
            }
        }

        return $response;
    }

    public function renderUi(Request $request): JsonResponse
    {
        $data = $request->validate([
            'values' => ['required', 'array'],
            'values.entryTypeId' => ['nullable', 'integer'],
            'values.name' => ['nullable', 'string'],
            'values.handle' => ['nullable', 'string'],
            'values.description' => ['nullable', 'string'],
            'values.icon' => ['nullable', 'string'],
            'values.color' => ['nullable', Rule::enum(Color::class)],
            'values.uiLabelFormat' => ['nullable', 'string'],
            'values.titleTranslationMethod' => ['nullable', Rule::enum(TranslationMethod::class)],
            'values.titleTranslationKeyFormat' => ['nullable', 'string'],
            'values.titleFormat' => ['nullable', 'string'],
            'values.allowLineBreaksInTitles' => ['required', 'boolean'],
            'values.showSlugField' => ['required', 'boolean'],
            'values.slugTranslationMethod' => ['nullable', Rule::enum(TranslationMethod::class)],
            'values.slugTranslationKeyFormat' => ['nullable', 'string'],
            'values.showStatusField' => ['required', 'boolean'],
            'values.showPostDateField' => ['required', 'boolean'],
            'values.showExpiryDateField' => ['required', 'boolean'],
            'values.schema' => ['sometimes', 'array'],
            'values.schema.properties' => ['nullable', 'array'],
            'values.schema.properties.*' => ['array'],
            'values.schema.properties.*.property' => ['nullable', 'string'],
            'values.fieldLayout' => ['present', 'array'],
            'scope' => ['present', 'array', 'size:0'],
        ]);

        $entryType = new EntryType;
        $entryType->getFieldLayout()->setTabs($data['values']['fieldLayout']['tabs'] ?? []);

        return new JsonResponse([
            'ui' => new EntryTypeEditViewModel(
                $entryType,
                brandNew: ! isset($data['values']['entryTypeId']),
                values: $data['values'],
            )->ui(),
        ]);
    }

    public function store(Request $request): Response
    {
        $request->validate([
            'schema' => ['sometimes', 'array'],
            'schema.type' => ['nullable', 'string'],
            'schema.properties' => ['nullable', 'array'],
            'schema.properties.*.property' => ['nullable', 'string'],
            'schema.properties.*.field' => ['nullable', 'string'],
            'schema.authors' => ['nullable', 'boolean'],
            'color' => ['nullable', Rule::when($request->input('color') !== '__blank__', [Rule::enum(Color::class)])],
        ]);

        $entryTypeId = $request->input('entryTypeId');

        if ($entryTypeId) {
            $entryTypeId = (int) $entryTypeId;
            abort_if(($entryType = $this->entryTypes->getEntryTypeById($entryTypeId)) === null, 400, "Invalid entry type ID: $entryType");

            $saveAsNew = $request->boolean('saveAsNew');
            if ($saveAsNew) {
                $originalEntryType = $entryType;
                $entryType = clone $entryType;
                $entryType->id = $entryType->uid = null;
            }
        } else {
            $entryType = new EntryType;
            $saveAsNew = false;
        }

        // Set the simple stuff
        $entryType->name = $request->input('name', $entryType->name);
        $entryType->handle = $request->input('handle', $entryType->handle);
        $entryType->description = $request->input('description', $entryType->description);
        $entryType->icon = $request->input('icon', $entryType->icon);
        $color = $request->input('color', $entryType->color?->value);
        $entryType->color = $color && $color !== '__blank__' ? Color::from($color) : null;
        $entryType->uiLabelFormat = $request->input('uiLabelFormat', $entryType->uiLabelFormat) ?? '{title}';
        $entryType->titleTranslationMethod = $request->enum('titleTranslationMethod', TranslationMethod::class, $entryType->titleTranslationMethod);
        $entryType->titleTranslationKeyFormat = $request->input('titleTranslationKeyFormat', $entryType->titleTranslationKeyFormat);
        $entryType->titleFormat = $request->input('titleFormat', $entryType->titleFormat);
        $entryType->allowLineBreaksInTitles = $request->boolean('allowLineBreaksInTitles', $entryType->allowLineBreaksInTitles);
        $entryType->showSlugField = $request->boolean('showSlugField', $entryType->showSlugField);
        $entryType->slugTranslationMethod = $request->enum('slugTranslationMethod', TranslationMethod::class, $entryType->slugTranslationMethod);
        $entryType->slugTranslationKeyFormat = $request->input('slugTranslationKeyFormat', $entryType->slugTranslationKeyFormat);
        $entryType->showStatusField = $request->boolean('showStatusField', $entryType->showStatusField);
        $entryType->showPostDateField = $request->boolean('showPostDateField', $entryType->showPostDateField);
        $entryType->showExpiryDateField = $request->boolean('showExpiryDateField', $entryType->showExpiryDateField);

        if (is_array($schema = $request->input('schema'))) {
            $entryType->schema = self::postedSchema($schema);
        }

        // If we're duplicating the entry type and the handle hasn't changed, find a unique one
        if ($saveAsNew && $entryType->handle === ($originalEntryType->handle ?? null)) {
            if (preg_match('/^(.*?)(\d+)$/', (string) $entryType->handle, $match)) {
                $baseHandle = $match[1];
                $i = (int) $match[2];
            } else {
                $baseHandle = $entryType->handle;
                $i = 1;
            }
            do {
                $testHandle = sprintf('%s%s', $baseHandle, ++$i);
                if (! $this->entryTypes->getEntryTypeByHandle($testHandle)) {
                    $entryType->handle = $testHandle;
                    break;
                }
            } while (true);
        }

        $entryType->setFieldLayout($this->fieldLayout);

        if ($saveAsNew) {
            $this->fieldLayout->resetUids();
        }

        if (! $this->entryTypes->saveEntryType($entryType)) {
            throw ValidationException::withMessages($entryType->errors()->getMessages());
        }

        return $this->asModelSuccess(
            $entryType,
            t('Entry type saved.'),
            'entryType',
            // A "save as new" submit should land on the newly-created entry type
            // rather than the posted (original) redirect.
            redirect: $saveAsNew ? Url::cpUrl("settings/entry-types/{$entryType->id}") : null,
        );
    }

    public function destroy(Request $request, ?EntryTypeModel $entryType = null): Response
    {
        $entryType ??= EntryTypeModel::find($request->input('entryTypeId'));

        abort_if($entryType === null, 404, 'Entry type not found');

        $entryTypeData = $this->entryTypes->getEntryTypeById($entryType->id);

        abort_if($entryTypeData === null, 404, 'Entry type not found');

        if (! $this->entryTypes->deleteEntryType($entryTypeData)) {
            return $this->asFailure(t('Couldn’t delete “{name}”.', [
                'name' => $entryTypeData->getUiLabel(),
            ]));
        }

        return $this->asSuccess(t('“{name}” deleted.', [
            'name' => $entryTypeData->getUiLabel(),
        ]), redirect: action([self::class, 'index']));
    }

    public function renderSelect(Request $request, HtmlStack $HtmlStack): JsonResponse
    {
        $data = $request->validate([
            'value' => ['present', 'array'],
            'allowOverrides' => ['required', 'boolean'],
            'create' => ['required', 'boolean'],
            'name' => ['required', 'string'],
            'disabled' => ['required', 'boolean'],
            'extraValueKeys' => ['sometimes', 'array'],
            'extraValueKeys.*' => ['string'],
        ]);

        $html = EntryTypeSelectControl::selectHtml(
            $data['value'],
            $data['allowOverrides'],
            $data['create'],
            $data['name'],
            $data['disabled'],
            $data['extraValueKeys'] ?? [],
        );

        return new JsonResponse([
            'html' => $html,
            'headHtml' => $HtmlStack->headHtml(),
            'bodyHtml' => $HtmlStack->bodyHtml(),
        ]);
    }

    public function renderOverrideSettings(Request $request, HtmlStack $HtmlStack): JsonResponse
    {
        $entryType = $this->entryTypeForSelectInput($request);
        $entryType->name = $request->input('name', $entryType->name);
        $entryType->handle = $request->input('handle', $entryType->handle);
        $entryType->description = $request->input('description', $entryType->description);

        $namespace = Str::random(10, extendedChars: false);

        $html = InputNamespace::namespaceInputs(
            fn (): string => template('settings/entry-types/_selection-settings', [
                'entryType' => $entryType,
            ]),
            $namespace,
        );

        return new JsonResponse([
            'settingsHtml' => $html,
            'namespace' => $namespace,
            'headHtml' => $HtmlStack->headHtml(),
            'bodyHtml' => $HtmlStack->bodyHtml(),
        ]);
    }

    public function applyOverrideSettings(Request $request): Response
    {
        $request->validate([
            'settings' => ['nullable'],
            'settingsNamespace' => ['required'],
        ]);

        $entryType = $this->entryTypeForSelectInput($request);
        $settingsStr = $request->input('settings', '');
        parse_str((string) $settingsStr, $postedSettings);

        $settingsNamespace = $request->input('settingsNamespace');
        $settings = array_filter(Arr::get($postedSettings, $settingsNamespace, []));

        if ($settings !== []) {
            foreach ($settings as $key => $value) {
                $entryType->{$key} = $value;
            }

            $entryType->validateHandleUniqueness = false;

            if (! $entryType->validate(array_keys($settings))) {
                return $this->asModelFailure($entryType, t('Couldn’t apply changes.'), 'entryType');
            }
        }

        $chipHtml = app(ElementHtml::class)->chipHtml($entryType, [
            'showHandle' => true,
            'showIndicators' => true,
            'showDescription' => true,
        ]);

        return new JsonResponse([
            'entryType' => EntryTypeResource::make($entryType)->additional([
                'id' => $entryType->id,
                'name' => $entryType->name,
                'handle' => $entryType->handle,
                'description' => $entryType->description,
            ]),
            'config' => [
                'id' => $entryType->id,
                'name' => $entryType->name,
                'handle' => $entryType->handle,
                'description' => $entryType->description,
            ],
            'chipHtml' => $chipHtml,
        ]);
    }

    /**
     * Converts the posted JSON-LD settings to their stored form, which maps each property to a field. Incomplete rows
     * and default values are dropped. `EntryTypeRules` validates the type and properties.
     *
     * @param  array{type?: ?string, properties?: ?list<array{property?: ?string, field?: ?string}>, authors?: mixed}  $posted
     * @return array{type?: string, properties?: array<string, string>, authors?: true}
     */
    private static function postedSchema(array $posted): array
    {
        $properties = collect($posted['properties'] ?? [])
            ->filter(fn (array $row): bool => filled($row['property'] ?? null) && filled($row['field'] ?? null))
            ->mapWithKeys(fn (array $row): array => [$row['property'] => $row['field']])
            ->all();

        return array_filter([
            'type' => ($posted['type'] ?? null) !== EntryTypeSchema::DEFAULT_TYPE ? ($posted['type'] ?? null) : null,
            'properties' => $properties ?: null,
            'authors' => filter_var($posted['authors'] ?? false, FILTER_VALIDATE_BOOLEAN) ?: null,
        ]);
    }

    private function entryTypeForSelectInput(Request $request): EntryType
    {
        $request->validate(['id' => ['required', 'integer']]);

        $id = (int) $request->input('id');
        $original = $this->entryTypes->getEntryTypeById($id);

        abort_if($original === null, 400, "Invalid entry type ID: $id");

        $entryType = clone $original;
        $entryType->original = $original;

        return $entryType;
    }
}
