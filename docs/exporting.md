# Exporting

## Exporting sensitive data

Exports leave out sensitive data unless someone chooses otherwise. This section covers how a column becomes sensitive, how an export masks it, and the one gap masking can't close: a transformer that reads items directly.

### Marking sensitive data

Exports treat a field as sensitive where it's marked as sensitive data. Turn on **This field contains sensitive data** in a field's settings to mark it everywhere it's used, or mark or unmark it in one field layout from the field's action menu in the field layout designer (**Mark as sensitive data**). A layout's mark wins over the field's setting, so a Notes field can be sensitive in an Orders layout and not in a Products layout. The user Email and Full Name fields and the address fields start marked. `BaseField::isSensitive()` returns the result.

A Matrix, Content Block or Addresses column holds nested elements, and their own layouts mark their sensitive data. The column stays in the export, and each nested element's marked fields are masked as each field's own settings say. The column's mask is **Use each field's setting**, or **Don't mask**, which leaves the nested fields unmasked. A field type with nested elements does the same in `serializeValueForExport()`, by passing `ExportColumn::masksSensitiveData($settings)` and `ExportColumn::nestedColumns($settings, $element)` to `ElementExportSource::fieldValues()` and `maskAttributes()`, and the export source marks its column with `masksNested()`.

An export source marks attributes that no field layout edits:

```php
ExportColumn::make('lastLoginAttemptIp', t('Last Login IP'))->sensitive();
```

### Masking

Only sensitive columns are masked. Each one has one `ExportMask`:

| Mask | What the export writes |
| --- | --- |
| `remove` | Empties each value, and keeps the column. The default for sensitive columns that aren't custom fields. |
| `redact` | `[redacted]` for each value that isn't empty. |
| `hash` | An HMAC-SHA256 of each value, keyed with a key derived from the app key. The same value hashes the same in every export until the app key changes, so masked rows can still be joined. |
| `none` | The value as it is. Other columns are always exported this way, whatever mask a plan sets for them. |

A sensitive custom field's column defaults to its layout's **Export Method**, or else the field's (`Field::$exportMask`), and offers only the masks its field type lists in `Field::exportMasks()`: Redact and Hash only for text fields, plus any the field type adds, such as `keepRegion` for Addresses fields. A mask a column doesn't offer falls back to its default. A field type's own mask reaches its `serializeValueForExport()` as `ExportColumn::fieldMask($settings)`, and the field applies it there, as `Addresses` keeps only each address's country and administrative area for `keepRegion`.

An export plan sets masks on its sensitive columns; the control panel shows a Mask setting only for those. A code-registered plan sets them the same way:

```php
new ExportPlan()
    ->name('Customers')
    ->handle('customers')
    ->source(new UserExportSource, columns: [
        ['key' => 'username'],
        ['key' => 'email', 'mask' => 'hash'],
        ['key' => 'notes', 'mask' => 'redact'],
    ]);
```

A plan that exports all columns can still list columns, to set their masks and header labels and put them first. Pass the step with `ExportColumnMode::All`:

```php
new ExportPlan()
    ->name('Customers')
    ->handle('customers')
    ->source(new ExportStep(new UserExportSource, ExportColumnMode::All, [
        ['key' => 'email', 'mask' => 'hash'],
    ]));
```

A plan also chooses which fields of nested elements to export, and how to mask them, for each field layout a column's nested elements use, such as each of a Matrix field's entry types. In the control panel, a column's **Choose fields** button opens them. A column's `nested` setting holds them, keyed by field layout UID, in the shape of the plan's own columns. A field's key is its handle, or a native field's attribute:

```php
['key' => 'contacts', 'nested' => [
    $entryType->getFieldLayout()->uid => ['columnMode' => 'chosen', 'columns' => [
        ['key' => 'title'],
        ['key' => 'phone', 'mask' => 'hash'],
    ]],
]]
```

The nested masks apply while the column's mask is **Use each field's setting**. A nested element's fields can hold nested elements too, and set `nested` the same way.

Only users with the `exportSensitiveData` permission can save a plan that leaves a sensitive column or nested field unmasked, or tick **Include sensitive data** in an element index's export menu. When someone without the permission runs a plan that leaves a sensitive column or nested field unmasked, the run masks it with its default. Command-line runs have no user, so they follow the plan as saved, and the `craft:export:*` commands take masks with `--masks='{"email":"none"}'`.

### Element exporters

The Raw and Expanded exporters in element index menus, and exporters plugins add, also leave out sensitive data unless someone with `exportSensitiveData` ticks **Include sensitive data**. They can't redact or hash, as their rows have no fixed columns, so they remove the data and keep the keys. Expanded removes only the marked fields of nested elements. Other exporters build a nested field's value in their own shape, which Craft can't read, so Craft empties the whole value when any of its nested elements hold sensitive data.

Craft removes sensitive data from the rows of formattable exporters, whose `export()` returns rows. It empties the values under sensitive columns' keys, such as `email`, and sensitive custom fields' values in raw rows' `content`. An exporter that writes its own file (`isFormattable()` returns `false`) has to remove it itself, for each row it writes:

```php
public function export(ElementQueryInterface $query): mixed
{
    return Json::encode(array_map($this->removeSensitiveData(...), $query->asArray()->all()));
}
```

`removeSensitiveData()` comes with `CraftCms\Cms\Element\Exporters\ElementExporter`. An exporter that implements `ElementExporterInterface` without extending it can call `ElementExporters::removeSensitiveData($row, $keys)` with the keys from `ElementExportSource::sensitiveDataKeys()`.

### Transformers can read what masking hides

The export masks each row before it passes the row to the transformer, so a transformer that renames keys still gets masked values. The transformer also gets `$item`, the element or model the row came from, and anything it reads from `$item` is unmasked:

```php
public function transform(array $row, mixed $item, ExportSource $source): array
{
    // $row['email'] is masked, but $item->email is not
    return [...$row, 'contact' => $item->email];
}
```

Transformers are developer code, so Craft doesn't block this. A transformer that reads sensitive data from `$item` should mask it, or leave it out.

## Moving content between environments

The Craft format (`craft.json`) writes a file that Import reads, to move content from one environment to another. It's a JSON object with a `craft` header and the rows as `items`:

```json
{
    "craft": {
        "formatVersion": 1,
        "source": "entries",
        "site": "default",
        "section": "news",
        "map": {"uid": "uid", "title": "title", "authorIds": "authors", "body": "fields.body"},
        "matchCriteria": {"slug": "slug"},
        "fieldSettings": {"authorIds": {"matchBy": "username"}}
    },
    "items": [
        {"uid": "…", "title": "…", "authors": [{"uid": "…", "username": "jo"}], "fields": {"body": "…"}}
    ]
}
```

Items hold custom field values under `fields`, and container fields hold their nested elements in the flat `type` + `fields` shape. The file never holds IDs, because they differ between environments. An item, and each element it refers to (related elements, authors, a parent), carries its UID and a readable key: a slug, a username or a filename. Unpublished drafts have `saveAsDraft: true`, so Import creates them as drafts.

The header suggests how Import maps the items (`map`), matches them (`matchCriteria`) and looks up what they refer to (`fieldSettings`), all by the readable keys. Import's mapping screen starts from these suggestions when a step reading the file has no mapping yet, and the person importing can change them.

Import can match by UID too, and creates an element when nothing matches, as it does for any match. It gives each element it creates a new UID, though, so importing the same file again finds nothing by UID and creates the elements again. That's why the header suggests the readable keys, which find what an earlier import created. Matching by UID suits environments whose content has the same UIDs, such as one copied from the other. Content an item refers to that can't be found is left out, and the import log says so. Export what the content depends on, such as users and assets, and import it first, in earlier Import steps.

An Assets field refers to each file by its UID and filename, with its folder path and public URL. Import downloads the file from that URL. A volume without public URLs gives no URL, so the export writes the filename only and warns about it: on the run in the Export area, and in the `craft:export:*` commands' output.

Sensitive data is masked in the Craft format as in any other.
