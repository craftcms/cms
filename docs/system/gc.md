# Garbage Collection

Craft occasionally runs a few garbage collection routines to remove stale data.

<!-- more -->

Examples of tasks include…

- **Pruning orphaned records** — Drafts, revisions, field layouts, nested elements, relations, search indexes;
- **Deleting stale data** — Old element activity and tracked changes, notifications, OAuth tokens;
- **Clearing files** — Trashed assets, empty temp folders, expired uploads;
- **Users** — 

::: warning
This list does not represent the actual order of tasks!
Refer to the implementation in `CraftCms\Cms\GarbageCollection\GarbageCollection::run()` for the current handling.
:::

On average, garbage collection runs once every 100,000 times the application is booted.
If your application has scheduling configured, Craft also registers garbage collection as a daily task.
Garbage collection cannot be completely disabled, but you can control when it happens by [invoking the `gc:run` command](#forcing-garbage-collection).

## Configuration

The special `garbageCollection` settings group gives you control over how aggressive garbage collection is:

`activityRetentionDuration` (Default: `0`, indefinite) — How long detailed [element activity](elements.md#activity) events are kept. Comments and workflow activity are retained indefinitely, regardless of this setting.
`purgePendingUsersDuration` (Default: `0`, indefinite) — Wait time for users to complete registration.
`purgeUnsavedDraftsDuration` (Default: `2592000`, 30 days) — Time before empty, [unsaved drafts](drafts-revisions.md#drafts) (often the byproduct of pressing **New entry** and then abandoning the fresh element) are deleted.
`softDeleteDuration` (Default: `2592000`, 30 days) — Generic waiting period for other trashed records, including elements, sections, volumes, fields, and structures.

::: tip
Config values are passed through `CraftCms\Cms\Support\Config::durationInSeconds()`, so duration strings like `P1M` can help self-document.
Integer values are treated as seconds.
:::

Element presence events (the data backing “currently editing” indicators in the control panel) older than one minute are always purged during garbage collection.

## Forcing Garbage Collection

You can force garbage collection to run at any time, from the console:

```bash
php craft gc:run
```

When run interactively, you will be asked whether Craft should delete all trashed items.
If you enter `yes` at that prompt, all of your database rows that have been soft-deleted will get hard-deleted immediately, even if they hadn’t waited the full soft delete duration (`gc.softDeleteDuration`) yet.

You can also force hard-deletion for all soft-deleted rows with the `--deleteAllTrashed` option:

```bash
php craft gc:run --deleteAllTrashed=1
```
