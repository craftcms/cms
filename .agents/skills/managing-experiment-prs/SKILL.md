---
name: managing-experiment-prs
description: Manages Craft CMS feature pull requests that also ship to Craft CMS Canary as experiments, from the release-branch PR and its experiment PR into 6.x-canary-src through new commits, graduation and cancellation. Use when asked to make a feature an experiment, open or update an experiment PR, add a migration to a feature that's an experiment, or graduate or cancel an experiment.
---

# Managing experiment PRs

A feature can ship to Craft CMS Canary before it's done, as an experiment that admins install and uninstall from Settings → Experiments. It then has two pull requests:

- **The feature PR** targets its release branch, usually the next minor's (`6.x` until 6.0.0 ships, then `6.1`). It's an ordinary Craft PR: no experiment code, release notes as usual, and it never mentions Canary.
- **The experiment PR** targets `6.x-canary-src`, from `experiment/<handle>`. It's the feature branch plus one wiring commit that makes the feature an experiment.

Read `.github/README.md` on `6.x-canary-src` for how Canary builds, syncs and switches back. The experiment API is `CraftCms\Cms\Experiment\Experiments`, which only exists on `6.x-canary-src`.

## Rules for the feature itself

These apply to the feature branch, because its code and migrations run on Canary sites before they run anywhere else.

- **Migrations add, they don't change core tables.** Store the feature's data in new tables, keyed to core rows with foreign keys that cascade on delete, not in new columns on `entries`, `elements` and the like. Don't rename or drop core columns, and don't add constraints to core tables. A Canary site that switches back to `craftcms/cms` with the experiment still installed keeps every change it made, and only new tables are harmless there. If the finished feature needs core columns, add them in a later migration on the feature branch after the experiment graduates.
- **Every migration checks before every change**, in `up()` and in `down()`: `Schema::hasTable()`, `hasColumn()`, `hasIndex()`, and the current project config value. The same file runs on the experiment's track first and on Craft's track later.
- **Every migration has a `down()` that undoes exactly what its `up()` did.** Uninstalling the experiment runs it.
- **Never edit or rename a migration once the experiment PR merges.** Canary sites recorded it by filename. Put further changes in a new migration.
- **Release notes go in the feature PR only.** Canary has no changelog.

## Starting an experiment

1. Open the feature PR from `feature/<name>` (or the branch it already has) against its release branch, as usual.
2. Pick a camelCase handle, such as `entryWorkflows`. It names the experiment's migration track, `experiment:<handle>`.
3. Decide where feedback goes, such as the feature PR or a discussion in craftcms/cms. That URL, and the feature's docs once they exist, become the experiment's `links`.
4. Create the experiment branch from the feature branch and merge `6.x-canary-src` into it:
   ```sh
   git switch -c experiment/<handle> feature/<name>
   git merge origin/6.x-canary-src
   ```
5. Add the wiring commit, "Make <feature> an experiment". `experiment/import` is the first one; follow it.
   - Move each of the feature's migrations, unchanged and with the same filename, from `src/Database/Migrations/` to `src/Experiment/Migrations/<Name>/` with `git mv`. Keeping the filename is what lets the migration graduate. Remove the feature's tables from `src/Database/Migrations/Install.php`, so fresh installs only get them by installing the experiment.
   - Register the experiment in `src/Experiment/ExperimentsServiceProvider.php`, with its name, a description of what to try, `migrationsPath`, and `links` keyed by their labels, such as `'Share feedback'` and `'Documentation'`. If uninstalling could break work in progress, such as queued jobs that write to the feature's tables, add an `uninstallBlocker` that returns why it can't be uninstalled yet.
   - Gate where the feature starts, not every line, so the wiring stays small and survives merges. Admins pass every permission check, so permissions alone don't gate anything:
     - Routes: add `RequireExperiment::class.':<handle>'` to each route's existing `middleware()` call rather than wrapping them in a new group, which would re-indent them and conflict with every later merge.
     - Console commands: `use RequiresExperiment;` with an `experiment()` method returning the handle. It fails before the command prompts for anything.
     - Nav items, permissions, field types, element actions, event handlers, and anything else that reads the feature's tables, such as garbage collection: `app(Experiments::class)->isInstalled('<handle>')`.
6. Run `tests/Feature/Experiment/ExperimentsTest.php`, which runs `assertExperimentRoundTrips()` on every registered experiment, then the feature's tests. The test database installs every registered experiment, so they run as they do for an admin who installed it. Then check by hand that uninstalling it 404s the routes and hides the rest.
7. Open the experiment PR into `6.x-canary-src`, titled `[6.x-canary-src] <feature> experiment`. Link the feature PR and where feedback goes, and say what to try.
8. Merge it with a merge commit, never squashed. The feature commits then stay ancestors of `6.x-canary-src`, so the feature PR's merge syncs in cleanly later.

## Updating the experiment

The feature branch stays the source of truth. Make changes there, then bring them over.

This includes bug fixes found on Canary, such as when Canary sync merges a release branch change that breaks the feature. Unless the bug only exists in the experiment's wiring, fix it on the feature branch first, merge that into `experiment/<handle>`, then merge the experiment branch into `6.x-canary-src`. A fix made only on Canary leaves the bug in the feature PR, and the two copies of the fix can drift apart.

```sh
git switch experiment/<handle>
git merge feature/<name>
```

Check every merge for:

- **New migrations.** Git leaves a new file in `src/Database/Migrations/`, where Canary would run it on Craft's track. Move it into the experiment's `migrations/` folder in the merge commit.
- **The feature's tables in `Install.php`.** When the feature branch adds or changes its tables, indexes or foreign keys in `src/Database/Migrations/Install.php`, those changes merge back in, and fresh installs would get them without installing the experiment. Remove them again in the merge commit, so the experiment's migrations stay the only place they're created.
- **Changes to a moved migration.** Git usually follows the rename. A change to a migration that already merged into `6.x-canary-src` breaks the rule above; move it to a new migration on the feature branch.
- **New entry points** that need a gate.

Open a PR from `experiment/<handle>` into `6.x-canary-src` for each round of changes, and merge it with a merge commit.

## Graduating

When the feature PR merges into its release branch, Canary sync brings that merge into `6.x-canary-src`. The experiment's wiring is still there, so it stays an experiment until it graduates:

1. On a branch from `6.x-canary-src`, move the experiment's migrations back to `src/Database/Migrations/` with `git mv`, unchanged.
2. Remove the gates and the registration, and put the feature's tables back in `Install.php`.
3. Check that the result matches the release branch for the feature's files: `git diff origin/<release-branch> -- <paths>` shows nothing.
4. Add a cleanup migration to `src/Database/Migrations/`. It only exists on `6.x-canary-src`, so it isn't one of the feature's files. It must not roll anything back or touch the feature's tables:
   - Delete the `<handle>` row from the `experiments` table, if the table exists.
   - Delete the `migrations` rows whose `track` is `experiment:<handle>`.
   - Drop the `experiments` table if no rows are left.
   - Leave `down()` empty, since the experiment no longer exists to reinstall.

   Without it, sites that installed the experiment keep a handle that's no longer registered, and `craft:experiment:uninstall --all` refuses to run, which blocks switching back to `craftcms/cms`.
5. Open the PR into `6.x-canary-src` as "Graduate the <feature> experiment".

Sites that installed the experiment then run the moved migrations on Craft's track. They're defensive, so they skip what the experiment already made.

## Cancelling

When the feature won't ship, remove it from Canary with a new commit on a branch from `6.x-canary-src`: the feature's code, its gates and its registration. Prefer this to reverting the experiment PR's merge commit, which reads as undoing the merge rather than ending the experiment.

Either way, the feature commits stay ancestors of `6.x-canary-src`, so a later merge of the feature branch or the feature PR only brings in commits made after the removal, not the feature itself. To revive the experiment, revert the removal commit first, or restore the feature's files explicitly, then merge the feature branch again.

Sites that installed the experiment still have its tables and its rows on `experiment:<handle>`. Before removing it, ask how they should get cleaned up; don't delete the migrations, since nothing could roll them back afterward.

Close the feature PR, and say why wherever the experiment's feedback went.
