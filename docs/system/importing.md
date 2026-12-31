# Importing Content

Craft can import entries, assets, users, and system messages from JSON, CSV, or XML files, whether they live in your project or at a URL.

<!-- more -->

Imports are organized into _import plans_. A plan is a named, ordered list of _steps_, and each step reads one source and imports its items into one kind of content. Plans can create new content, or find and update content that already exists.

You can build and run plans from the control panel, register them in code, or run one-off imports from the [command line](#command-line).

## Import Plans

Open **Import** in the control panel’s main navigation to see your plans. There are two kinds:

- **Editable plans** are created in the control panel and stored in the database. They can be edited, duplicated, reordered by dragging, and deleted.
- **Registered plans** are defined by plugins or modules [in code](../extend/importing.md#registering-import-plans). They can be run, but not edited.

To create a plan, choose **New import plan**, give it a name and handle, then add steps.

### Steps

Each step has…

- **Importer**: What the step imports, such as entries, assets, users, or system messages. Plugins can add more.
- **Importer settings**: Where the content goes, such as the site and section for entries, or the volume for assets.
- **Data Source**: A path relative to the project root, an aliased path like `@storage/imports/news.json`, or an `http://` or `https://` URL. Absolute filesystem paths are not allowed.
- **Batch size**: How many items each queue job imports. The default is 100; `0` imports everything in one job.

Steps run one after another, in the order they appear. An item that fails is logged and skipped, so one bad row doesn’t stop the rest of the import.

### Data Types

Craft reads a source according to its file extension:

- **JSON** (`.json`): A list of objects, or a file in Craft’s export format (see [Moving Content Between Environments](#moving-content-between-environments)).
- **CSV** (`.csv`, `.tsv`, `.txt`): The first row holds the column headings. Choose a **Column Delimiter** (comma, tab, semicolon, or pipe) and, optionally, a **List Separator** for columns that hold several values, like `Sports|Culture`.
- **XML** (`.xml`)

When more than one data type could read a file, the step asks which to use. For a URL without a recognizable extension, Craft uses the response’s `Content-Type`, unless you pick a data type yourself.

::: tip
Craft refuses URLs that resolve to private network addresses. To import from a service on your own network, list its hostname in the [`allowedPrivateHosts`](#configuration) security setting.
:::

### Mapping

Once a step has a source, press **Edit mapping** to decide where each incoming value goes. The **Mapping** tab lists every attribute and field the step can set:

- **Destination**: The attribute or field being set.
- **Incoming data**: The source column to read. Craft pre-selects the most likely column.
- **Preview**: The first item’s value, or the template it’s filled from.
- **When empty**: What to do when an item’s value is missing or empty. **Skip** leaves the existing value alone, **Erase existing value** clears it, and **Use a default value** sets one you choose. Not every destination offers all three.

Choose **Use template** to build a value from several columns with an [object template](object-templates.md), such as `{firstName} {lastName}`. Type `{` in the template field to pick from the source’s columns.

Matrix, Addresses, and other fields that hold nested content show a **Map field** button instead, which opens the same table for the nested content. Nested content can go as deep as your field layouts do. Each nested mapping has a **Keep existing nested elements missing from the imported data** option; without it, nested elements that aren’t in the incoming data are removed.

Relation fields can match related elements by something other than their ID, such as an entry’s slug or a user’s email, with the field’s **Match related elements by** setting. Values that don’t match anything are skipped and logged. Related elements are looked up in all of the field’s sources, and the field’s selection condition and custom sources’ conditions apply except for rules about the current user, such as **Viewable**, since imports usually run without one.

### Matching Existing Content

Open the **Matching** tab and tick one or more **Fields to match on** to update existing content instead of creating duplicates. For each item, Craft looks for an element whose matched values equal the incoming ones.

**What to do when matched** decides what happens next:

- **Create new ones and update existing ones** (the default): Matched items update the element they match, and the rest are created as new elements.
- **Only create new ones**: Items that match an existing element are skipped.
- **Only update existing ones**: Items that don’t match anything are skipped.

When no fields are matched on, every item is imported as new content.

Craft skips saving elements whose values wouldn’t change, so re-running a plan against the same data is cheap.

### Drafts

Entry steps have a **Save as unpublished draft** destination. When an item’s value for it is true (`1`, `true`, `yes`, or `on`), a new entry is created as an unpublished draft, and a matched unpublished draft stays a draft. An explicit false value (`0`, `false`, `no`, or `off`) publishes a matched draft. A missing or empty value leaves a matched draft unpublished. Matched entries that are already published are always updated in place.

## Running Imports

Choose **Run** from a plan’s action menu to queue it. A plan can only run once at a time; while it’s running, its progress follows you around the control panel.

**Import** → **Activity** lists past runs, with how many items each step created, updated, left unchanged, skipped, or failed, and the data each failed item had. The [activity](elements.md#activity) of an element that was changed by an import links back to the run.

Runs happen in the [queue](queue.md). If your queue workers run on more than one server, set [`importDisk`](#configuration) to a shared disk so they can all read a large source’s items.

If a run stops without finishing (for example, because a worker was killed), unlock its plan so it can run again:

```bash
php craft import:unlock-plan myPlanHandle
```

## Moving Content Between Environments

JSON files in Craft’s export format carry a header that describes how their content should be mapped and matched, along with the content itself. When a step reads one of these files and has no mapping yet, its mapping screen starts from the header’s suggestions, which match related content by readable values like slugs and usernames, rather than IDs that differ between environments.

## Permissions

The **Import** permissions group contains…

- **View import plans**
  - **Save import plans**
  - **Delete import plans**
  - **Run import plans**

::: warning
Import plans can create and update elements and other content regardless of the user’s other permissions. Only grant **Run import plans** to people you trust with all of it.
:::

Users who can view plans but not save them see plans and their mappings in read-only mode.

## Command Line

Each importer has a command that imports a source right away, without a plan or the queue:

```bash
php craft import:entries resources/import/news.json --site=default --section=news --entry-type=article
php craft import:assets resources/import/photos.csv --volume=uploads
php craft import:users https://example.com/members.json
php craft import:system-messages resources/import/messages.xml
```

Any missing arguments or options are prompted for. `--match-criteria` takes a JSON object of attributes to match existing content by, such as `--match-criteria='{"slug":"slug"}'`, and `--data-type` and `--data-type-settings` pick and configure the data type.

The commands don’t accept a mapping; incoming keys are matched to attributes and fields by name. Use a [transformer](../extend/importing.md#transformers) for anything more involved.

To run an existing plan from the command line, use `import:run-plan`:

```bash
php craft import:run-plan myPlanHandle
```

It queues the plan like the control panel does. Pass `--sync` to run it in the same process instead, or `--force` to run a plan that’s still marked as running after a run that didn’t finish.

## Configuration

- [`importDisk`](../reference/config/general.md): The filesystem disk where a large source’s items are stored while its queue jobs work through them. A local temp folder is used by default.
- [`importRunDelay`](../reference/config/general.md): How many seconds a run started from the control panel waits before the queue picks it up, so it can be canceled if it was started by mistake. Defaults to `5`.
- [`security.allowedPrivateHosts`](../reference/config/security.md): Hostnames that source URLs may resolve to private IP addresses for. Use exact hostnames, or a leading `*.` for subdomains. Loopback, link-local, and cloud metadata addresses are always refused.

Imports are logged to `storage/logs/import.log`.
