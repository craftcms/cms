# Importing

Plugins and modules can register import plans, make their own element types, models, and fields importable, and read new file formats.

<!-- more -->

This page covers the extension points of Craft’s [import](../system/importing.md) system. Register everything from your plugin or module’s `boot()` method, where Laravel injects the [registries](registries.md) and services you type-hint.

## Registering Import Plans

Plans registered in code show up in the control panel beside editable ones. They can be run, but not edited, and they’re never stored in the database.

```php
use CraftCms\Cms\Entry\Import\EntryImporter;
use CraftCms\Cms\Import\Data\ImportPlan;
use CraftCms\Cms\Import\ImportPlans;

public function boot(ImportPlans $importPlans): void
{
    $importPlans->register('news', fn () => new ImportPlan()
        ->name('News')
        ->steps([
            new EntryImporter()
                ->source('resources/import/news.json')
                ->site('default')
                ->section('news')
                ->entryType('article')
                ->matchCriteria(['slug' => 'slug']),
        ]));
}
```

Each step needs every setting its importer requires, such as an entry step’s site, section, and entry type. A plan with an invalid step is skipped and logged as a warning when plans are listed.

`register()` only stores the factory. Craft calls it through the container the first time it lists plans, so the factory can type-hint its own dependencies. The registered handle becomes the plan’s handle.

Registering a handle twice throws an exception. Call `remove()` with one or more handles to unregister plans, such as to replace one another package registered.

Steps in registered plans usually set no map: incoming keys are matched to attributes and fields by name, and a [transformer](#transformers) does the rest. A step can still set a `map()`, `matchCriteria()`, and `templates()`, just like a step saved from the control panel.

## Importers

Each step uses an _importer_, which decides what its items become. Built-in importers are `EntryImporter`, `AssetImporter`, `UserImporter`, and `SystemMessageImporter`.

To make your own element type importable, extend `CraftCms\Cms\Element\Import\ElementImporter`. For an Eloquent model, extend `CraftCms\Cms\Import\Importers\ModelImporter`. In both cases, implement `targetClass()`, and register the importer:

```php
use CraftCms\Cms\Import\ImporterTypes;

public function boot(ImporterTypes $importerTypes): void
{
    $importerTypes->register(Import\WidgetImporter::class);
}
```

An importer owns its settings: `settingsUi()` returns the [UI](cp.md) shown in a step’s slideout, and `getSettingsRules()` validates them. A model importer can set default match criteria in its constructor, the way `SystemMessageImporter` matches on `key` and `language`.

### Importable Properties

Mark an element property as importable with the `CraftCms\Cms\Support\Attributes\Importable` attribute. Its arguments control how the property appears on the mapping screen, such as whether it can be matched on (`canBeMatchCriteria`), cleared (`canBeCleared`), or only matched on (`canBeSet: false`), and whether it takes a list of values (`isList`).

Model importers don’t read the attribute. They offer the model’s database columns as destinations, and set them with Eloquent’s `fill()`, so the model’s `$fillable` or `$guarded` properties decide what can be imported.

### Fields

Custom field types decide how they accept imported values by overriding `normalizeValueForImport()`, and can add settings to their mapping row with `importMappingSettings()`.

Relation fields that extend `CraftCms\Cms\Field\BaseRelationField` look up related elements by the field’s **Match related elements by** setting, applying the field’s selection condition. Rules that depend on the current user, such as whether they may view an entry, are treated as met, since an import usually runs in a queue job or from the CLI with no user. If your element type has rules like that, implement `CraftCms\Cms\Element\Conditions\Contracts\CurrentUserConditionRuleInterface` on them, so imports skip them too. The interface adds no methods. To look up elements the same way in your own import code, run the query inside `CraftCms\Cms\Element\Conditions\ElementConditionGroup::withCurrentUserRulesMet()`.

To change how an existing field type is imported without touching the field type itself, register a field import handler. Handlers implement `CraftCms\Cms\Import\FieldHandlers\FieldImportHandlerInterface`, and are keyed by the field class they return from `fieldClass()`:

```php
use CraftCms\Cms\Import\FieldHandlers\FieldImportHandlers;

public function boot(FieldImportHandlers $handlers): void
{
    $handlers->register(Import\MyFieldImportHandler::class);
}
```

## Data Types

A data type reads one kind of file. Built-in data types read JSON, CSV (`.csv`, `.tsv`, and `.txt`), and XML. A data type implements `CraftCms\Cms\Import\DataTypes\DataTypeInterface`, entirely with static methods:

- `displayName()` and `extensions()` describe it.
- `matches()` receives the start of a file, and returns whether this data type can read it. It’s used when more than one data type claims an extension.
- `settingsUi()` and `getSettingsRules()` define its own settings, like CSV’s delimiter.
- `format()` parses the file into a list of items, and `getHeadings()` lists the columns offered on the mapping screen.
- `splitList()` splits a string into several values for fields that take more than one, or returns `null` if it doesn’t.

```php
use CraftCms\Cms\Import\DataTypes\DataTypes;

public function boot(DataTypes $dataTypes): void
{
    $dataTypes->register(Import\NdjsonDataType::class);
}
```

To replace a built-in data type, `remove()` it first.

## Transformers

A transformer reshapes each item before it’s imported. Extend `CraftCms\Cms\Element\Import\ElementImportTransformer` (or `EntryImportTransformer` for entries) for element importers, or `CraftCms\Cms\Import\Transformers\BaseImportTransformer` for model importers. Override `transform()`, which receives the item, the importer, and the element or model it’s about to be imported into: an existing one, if the item matched one, or a new one.

`ElementImportTransformer` also calls a `normalize{PropertyName}()` method for each property you define one for, and matches incoming keys to field handles loosely, so `Plain Text` and `plain_text` both reach a `plainText` field.

Override `additionalMatchCriteria()` to add criteria for finding an existing element, based on the item’s data.

Set a step’s transformer with `->transformer(MyTransformer::class)`, or pass `--transformer` to an [import command](../system/importing.md#command-line).

## Events

All of these live in the `CraftCms\Cms\Import\Events` namespace:

- `ImportPlanSaving` and `ImportPlanSaved`
- `ImportDispatching` and `ImportDispatched`
- `ItemImporting` and `ItemImported`
- `ImportStarted`, `ImportStepStarted`, `ImportChunkStarted`, `ImportChunkFinished`, `ImportStepFinished`, and `ImportFinished`

The `*ing` events are cancelable: set `$event->isValid = false` to stop the save, the dispatch, or the item. `ItemImporting` listeners can also rewrite the item’s `$data`.

Run events carry the plan and the run’s `runId`. Commands that import without a plan fire `ImportStarted`, `ImportStepStarted`, `ImportStepFinished`, and `ImportFinished` with no plan, and no chunk events.

## Commands

To add an import command for your own importer, extend `CraftCms\Cms\Import\Commands\ImportCommand` and implement `importerClass()`. Options are applied through the importer setter of the same name, so a `--widget-type` option calls `widgetType()`. Add options in `configure()`, and their prompts in `getAdditionalOptions()`.
