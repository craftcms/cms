<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Data;

use Closure;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\ExportPlans;
use CraftCms\Cms\Export\ExportSourceTypes;
use CraftCms\Cms\Export\Formats\Craft;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Sources\QueryExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Validation\Rules\HandleRule;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;
use Override;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * A named, handled export plan: one source, the columns it exports, and the format it writes them in.
 *
 * Plans are stored with their source as the only step of a list, in the shape of an import step, so they can gain
 * steps later.
 *
 * @since 6.0.0
 */
class ExportPlan extends Component
{
    public ?string $name = null;

    public ?string $handle = null;

    public ?string $description = null;

    /**
     * @var string The extension of the format the plan writes, such as `csv`.
     */
    public string $format = 'csv';

    /**
     * @var array<string, mixed> The format's settings, such as a CSV delimiter.
     */
    public array $formatSettings = [];

    public ?ExportStep $step = null;

    public ?string $uid = null;

    /**
     * Whether this plan is stored in the database, and so editable in the control panel. Plans registered in code,
     * with `ExportPlans::register()`, aren't.
     */
    public bool $editable = false;

    /**
     * Why the stored step couldn't be read, if it couldn't, such as a source whose settings name a deleted section.
     */
    public ?string $stepError = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [])
    {
        $steps = $config['steps'] ?? null;
        unset($config['steps']);

        if (is_string($steps)) {
            $steps = Json::decode($steps);
        }

        if (isset($config['formatSettings']) && is_string($config['formatSettings'])) {
            $config['formatSettings'] = Json::decode($config['formatSettings']) ?? [];
        }

        $config['formatSettings'] ??= [];

        parent::__construct($config);

        if (is_array($steps) && $steps !== []) {
            $this->steps($steps);
        }
    }

    #[Override]
    public function fields(): array
    {
        return [
            ...array_diff_key(parent::fields(), ['step' => true]),
            'steps' => fn (self $plan): array => $plan->serializeSteps(),
        ];
    }

    public function name(?string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function handle(?string $handle): self
    {
        $this->handle = $handle;

        return $this;
    }

    public function description(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function format(string $format, array $settings = []): self
    {
        $this->format = strtolower($format);
        $this->formatSettings = $settings;

        return $this;
    }

    /**
     * Sets the plan's source, as an export step or a source with the step's other options.
     *
     * ```php
     * new ExportPlan()->name('News')->source(new EntryExportSource(['section' => 'news']), columns: [['key' => 'title']]);
     * ```
     *
     * `$columns` lists the columns to export, in order; without it, the plan exports all the source's columns.
     *
     * @param  list<array{key: string, label?: string|null, settings?: array<string, mixed>, mask?: string, nested?: array<string, mixed>}>|null  $columns
     * @param  class-string<BaseExportTransformer>|BaseExportTransformer|null  $transformer
     */
    public function source(
        ExportSource|ExportStep $source,
        ?array $columns = null,
        string|BaseExportTransformer|null $transformer = null,
        ?int $batchSize = null,
    ): self {
        $this->step = $source instanceof ExportStep ? $source : new ExportStep(
            source: $source,
            columnMode: $columns !== null ? ExportColumnMode::Chosen : ExportColumnMode::All,
            columns: $columns ?? [],
            transformer: $transformer,
            batchSize: $batchSize,
        );
        $this->stepError = null;

        return $this;
    }

    /**
     * Sets the plan's step from its stored list of steps. Only the first is used.
     *
     * @param  list<array<string, mixed>|ExportStep>  $steps
     */
    public function steps(array $steps): self
    {
        $step = array_first($steps) ?? null;
        $this->step = null;
        $this->stepError = null;

        if ($step instanceof ExportStep) {
            $this->step = $step;
        } elseif (is_array($step)) {
            try {
                $this->step = ExportStep::fromArray($step);
            } catch (Throwable $e) {
                $this->stepError = $e->getMessage();
            }
        }

        return $this;
    }

    /**
     * Returns the plan's step in its stored shape, as a list of steps.
     *
     * @return list<array<string, mixed>>
     */
    public function serializeSteps(): array
    {
        return $this->step === null ? [] : [$this->step->toArray()];
    }

    #[Override]
    public function getRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'handle' => [
                'required',
                'string',
                'max:255',
                new HandleRule(reservedWords: ['id', 'dateCreated', 'dateUpdated', 'uid', 'title', 'new', 'runs', 'activity']),
                Rule::unique(Table::EXPORT_PLANS, 'handle')->ignore($this->uid, 'uid')->withoutTrashed('dateDeleted'),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (in_array($value, app(ExportPlans::class)->registeredHandles(), true)) {
                        $fail(t('A plan registered in code already uses this handle.'));
                    }
                },
            ],
            'description' => ['nullable', 'string'],
            'format' => ['required', 'string', Rule::in(app(ExportFormats::class)->extensions())],
        ];
    }

    /**
     * Validates the step: that it has a source, that editable plans use a registered one, and its settings against
     * the source's rules, as `settings.<setting>`. Format settings are checked against the format's rules as
     * `formatSettings.<setting>`.
     */
    #[Override]
    public function afterValidate(?Validator $validator = null): void
    {
        if ($validator === null) {
            return;
        }

        $errors = $validator->errors();

        if ($this->step === null || $this->stepError !== null) {
            $errors->add('type', $this->stepError ?? t('An export plan needs a source.'));
        }

        if ($this->step !== null) {
            $source = $this->step->source;

            // a query can read any table, so only code can export one
            if ($this->editable && ($source instanceof QueryExportSource || app(ExportSourceTypes::class)->types()->doesntContain($source::class))) {
                $errors->add('type', t('Choose a source to export.'));
            }

            $settingsValidator = ValidatorFacade::make($source->settings(), $source::getSettingsRules());

            foreach ($settingsValidator->errors()->messages() as $attribute => $messages) {
                $errors->add("settings.$attribute", ...$messages);
            }

            if ($this->step->columnMode === ExportColumnMode::Chosen && $this->step->columns === []) {
                $errors->add('columns', t('Choose at least one column.'));
            }

            // a file has one header row, so two columns can't share a label
            $labels = $this->step->labels();
            $columnsByLabel = [];

            foreach ($source->columns($this->step->columnKeys()) as $column) {
                $label = $labels[$column->key] ?? $column->label;
                $other = $columnsByLabel[ExportSource::labelKey($label)] ??= $column;

                if ($other !== $column) {
                    $errors->add("columns.$column->key.label", t('“{label}” is already the header label of the {column} column. Give each column its own header label.', [
                        'label' => trim($label),
                        'column' => $other->label,
                    ]));
                }
            }

            if ($this->step->batchSize !== null && $this->step->batchSize < 1) {
                $errors->add('batchSize', t('Batch size must be at least 1.'));
            }

            try {
                $this->step->transformerInstance();
            } catch (InvalidArgumentException $e) {
                $errors->add('transformer', $e->getMessage());
            }
        }

        $formatClass = app(ExportFormats::class)->get($this->format);

        if ($formatClass !== null) {
            if ($this->step !== null && is_a($formatClass, Craft::class, true) && ($error = Craft::sourceError($this->step->source)) !== null) {
                $errors->add('format', $error);
            }

            $formatValidator = ValidatorFacade::make($this->formatSettings, $formatClass::getSettingsRules());

            foreach ($formatValidator->errors()->messages() as $attribute => $messages) {
                $errors->add("formatSettings.$attribute", ...$messages);
            }
        }
    }

    public function isEditable(): bool
    {
        return $this->editable;
    }

    public function getCpEditUrl(): ?string
    {
        if (! $this->handle || ! currentUser()?->can('viewExportPlans')) {
            return null;
        }

        return Url::cpUrl("export/$this->handle");
    }
}
