# Exporting personal data

Exports leave out personal data unless someone chooses otherwise. This page covers how a column becomes personal, how an export masks it, and the one gap masking can't close: a transformer that reads items directly.

## Marking personal data

Exports treat a field as personal where it's marked as sensitive data. Turn on **This field contains sensitive data** in a field's settings to mark it everywhere it's used, or mark or unmark it in one field layout from the field's action menu in the field layout designer (**Mark as sensitive data**). A layout's mark wins over the field's setting, so a Notes field can be personal in an Orders layout and not in a Products layout. The user Email and Full Name fields and the address fields start marked. `BaseField::isSensitive()` returns the result.

A Matrix, Content Block or Addresses column holds nested elements, and their own layouts mark their personal data. The column stays in the export, and its mask applies to the marked fields of each nested element: with Remove, an entry's marked fields are emptied in its `fields`, and with Hash they're hashed. A field type with nested elements does the same in `serializeValueForExport()`, by passing `ExportColumn::personalDataMask($settings)` to `ElementExportSource::fieldValues()` and `maskAttributes()`, and the export source marks its column with `masksNested()`.

An export source marks attributes that no field layout edits:

```php
ExportColumn::make('lastLoginAttemptIp', t('Last Login IP'))->personal();
```

## Masking

Each column has one `ExportMask`:

| Mask | What the export writes |
| --- | --- |
| `remove` | Empties each value, and keeps the column. The default for personal columns. |
| `redact` | `[redacted]` for each value that isn't empty. |
| `hash` | An HMAC-SHA256 of each value, keyed with a key derived from the app key. The same value hashes the same in every export until the app key changes, so masked rows can still be joined. |
| `none` | The value as it is. The default for other columns. |

An export plan sets masks on its chosen columns. A code-registered plan sets them the same way:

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

Plans that export all columns, or an element index source's columns, remove the data in every personal column.

Only users with the `exportPersonalData` permission can save a plan that leaves a personal column unmasked, or tick **Include personal data** in an element index's export menu. When someone without the permission runs a plan that leaves a personal column unmasked, the run removes that column's data. Command-line runs have no user, so they follow the plan as saved, and the `craft:export:*` commands take masks with `--masks='{"email":"none"}'`.

## Element exporters

The Raw and Expanded exporters in element index menus, and exporters plugins add, also leave out personal data unless someone with `exportPersonalData` ticks **Include personal data**. They can't redact or hash, as their rows have no fixed columns, so they remove the data and keep the keys. Expanded removes only the marked fields of nested elements. Other exporters build a nested field's value in their own shape, which Craft can't read, so Craft empties the whole value when any of its nested elements hold personal data.

Craft removes personal data from the rows of formattable exporters, whose `export()` returns rows. It empties the values under personal columns' keys, such as `email`, and personal custom fields' values in raw rows' `content`. An exporter that writes its own file (`isFormattable()` returns `false`) has to remove it itself, for each row it writes:

```php
public function export(ElementQueryInterface $query): mixed
{
    return Json::encode(array_map($this->removePersonalData(...), $query->asArray()->all()));
}
```

`removePersonalData()` comes with `CraftCms\Cms\Element\Exporters\ElementExporter`. An exporter that implements `ElementExporterInterface` without extending it can call `ElementExporters::removePersonalData($row, $keys)` with the keys from `ElementExportSource::personalDataKeys()`.

## Transformers can read what masking hides

The export masks each row before it passes the row to the transformer, so a transformer that renames keys still gets masked values. The transformer also gets `$item`, the element or model the row came from, and anything it reads from `$item` is unmasked:

```php
public function transform(array $row, mixed $item, ExportSource $source): array
{
    // $row['email'] is masked, but $item->email is not
    return [...$row, 'contact' => $item->email];
}
```

Transformers are developer code, so Craft doesn't block this. A transformer that reads personal data from `$item` should mask it, or leave it out.
