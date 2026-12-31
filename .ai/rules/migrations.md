---
paths:
  - 'src/Database/Migrations/**'
---

# Migrations

## Add a migration file; there's no schema version to bump
Add core migrations in `src/Database/Migrations/`. Craft detects pending migrations from the migration files themselves, so a new file is all an existing installation needs. Craft has no schema version, and plugins don't need to raise theirs either.

## Never edit or rename a migration after it ships
Craft records each migration it runs by filename, so an installation that ran a migration never runs it again, even if the file changes. Once a migration has shipped in a release or a canary build, put further changes in a new migration.

## Check what exists before changing it
An installation may already have a core migration's change, because an experiment's migrations made it first (see `CraftCms\Cms\Experiment\Experiments`), possibly under another filename. So every core migration checks before it changes something: `Schema::hasTable()` before creating a table, `Schema::hasColumn()` before adding or dropping a column, `Schema::hasIndex()` before adding or dropping an index, and the current project config value before setting one. Skip a change that's already there rather than failing on it.

## Give experiment migrations a working `down()`
Uninstalling an experiment rolls its migrations back, and a site can only switch back to `craftcms/cms` once every experiment is gone without a trace. So each experiment migration's `down()` undoes exactly what its `up()` did. Test each experiment with `assertExperimentRoundTrips()` from `tests/Pest.php`; the experiments test file already runs it on every registered experiment.

## Make project config changes through `changeProjectConfig()`
A migration that changes the project config should extend `CraftCms\Cms\Database\Migration` and make the changes in a `changeProjectConfig()` callback. Craft records the migration in `system.configMigrations`, and environments that run it later with that project config skip the callback instead of making the changes twice. Don't check `system.schemaVersion` to decide this; Craft 6 no longer writes it, except to read what Craft 5 project configs recorded.
