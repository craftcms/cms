---
name: managing-experiment-prs
description: Manages Craft CMS feature pull requests that also ship to Craft CMS Canary as experiments, over their whole life, whether the feature ends up merging into its release branch or not. Covers making a feature an experiment, bringing over later changes, fixing an experiment that Canary sync broke, graduating it once the feature merges, and cancelling or reviving it. Use when asked to make a PR or feature an experiment, open or update an experiment PR, add a migration to a feature that's an experiment, resolve a Canary sync that breaks an experiment, or graduate, cancel or revive an experiment.
---

# Managing experiment PRs

A feature can ship to Craft CMS Canary before it's done, as an experiment that admins install and uninstall from Settings → Experiments. It then has two pull requests:

- **The feature PR** targets its release branch. It's an ordinary Craft PR: no experiment code, release notes as usual, and it never mentions Canary.
- **The experiment PR** targets `6.x-canary-src`, from `experiment/<handle>`. It's the feature branch plus one wiring commit that makes the feature an experiment.

The feature branch stays the source of truth for the feature. The experiment branch only adds the wiring.

Read `.github/README.md` on `6.x-canary-src` for how Canary builds, syncs and switches back. The experiment API is `CraftCms\Cms\Experiment\Experiments`, which only exists on `6.x-canary-src`. `experiment/import` (#21919) is the first experiment; its wiring commit, "Make importing an experiment", is the model for new ones.

## Before you start

A feature can only be an experiment when all of these hold. Check them before step 1.

- **The feature PR targets the branch Canary is based on**: the `CANARY_UPSTREAM_BRANCH` repository variable, which is `6.x` until 6.0.0 ships and then the next minor's branch. Merging a branch based on anything else into `6.x-canary-src` would bring that branch's other commits with it. When Canary moves to a new branch, retarget open feature PRs to it, as the `pr` skill describes.
- **Both branches are in craftcms/cms**, so the experiment branch can merge the feature branch.
- **Nobody rebases or force-pushes the feature branch once the experiment PR merges.** `6.x-canary-src` then has its old commits, and rebased copies would conflict with them. Bring the release branch in with a merge instead.
- **The feature PR merges with a merge commit, never squashed or rebased.** Then its commits are already ancestors of `6.x-canary-src`, and Canary sync brings in only what's new. A squashed copy would bring the feature's migrations back into `src/Database/Migrations/` beside the moved ones.

The person who opens the experiment PR owns the experiment branch, and its updates, graduation or cancellation. The feature PR's author owns the feature branch; ask before pushing to it.

## Rules for the feature itself

These apply to the feature branch, because its code and migrations run on Canary sites before they run anywhere else.

- **Migrations add, they don't change core tables.** Store the feature's data in new tables, keyed to core rows with foreign keys that cascade on delete, not in new columns on `entries`, `elements` and the like. Don't rename or drop core columns, and don't add constraints to core tables. A Canary site that switches back to `craftcms/cms` with the experiment still installed keeps every change it made, and only new tables are harmless there. If the finished feature needs core columns, add them in a later migration on the feature branch after the experiment graduates.
- **Every migration checks before every change**, in `up()` and in `down()`: `Schema::hasTable()`, `hasColumn()`, `hasIndex()`, and the current project config value. The same file runs on the experiment's track first and on Craft's track later. `.ai/rules/migrations.md` has the details.
- **Every migration has a `down()` that undoes exactly what its `up()` did.** Uninstalling the experiment runs it.
- **Migrations don't change project config.** Installed experiments are recorded per environment, but `project.yaml` deploys to environments that never installed the experiment, and uninstalling can't take the change back there. If the feature itself writes project config, such as a new field type's settings, say so in the experiment's description, since those changes spread the same way.
- **Never edit or rename a migration once the experiment PR merges.** Canary sites recorded it by filename. Put further changes in a new migration.
- **Release notes go in the feature PR only.** Canary has no changelog.

## Starting an experiment

1. Open the feature PR from `feature/<name>` (or the branch it already has) against its release branch, as usual.
2. Pick a camelCase handle, such as `entryWorkflows`. It names the experiment's migration track, `experiment:<handle>`.
3. Decide where feedback goes, such as the feature PR or a discussion in craftcms/cms. That URL, and the feature's docs once they exist, become the experiment's `links`. Until the docs are published, link the page on the feature branch, such as `https://github.com/craftcms/cms/blob/feature/<name>/docs/<page>.md`.
4. Create the experiment branch from the feature branch and merge `6.x-canary-src` into it:
   ```sh
   git switch -c experiment/<handle> feature/<name>
   git merge origin/6.x-canary-src
   ```
5. Add the wiring commit, "Make <feature> an experiment":
   - Move each of the feature's migrations, unchanged and with the same filename, from `src/Database/Migrations/` to `src/Experiment/Migrations/<Name>/` with `git mv`. Keeping the filename is what lets the migration graduate. Remove the feature's tables from `src/Database/Migrations/Install.php`, so fresh installs only get them by installing the experiment.
   - Register the experiment in `src/Experiment/ExperimentsServiceProvider.php`, with its name, a description of what to try, `migrationsPath`, and `links` keyed by their labels, such as `'Share feedback'` and `'Documentation'`. If uninstalling could break work in progress, such as queued jobs that write to the feature's tables, add an `uninstallBlocker` that returns why it can't be uninstalled yet. Add each experiment's `register()` call as its own block at the end of `boot()`, so experiments merging at the same time conflict as little as possible.
   - Gate where the feature starts, not every line, so the wiring stays small and survives merges. Admins pass every permission check, so permissions alone don't gate anything:
     - Routes: add `RequireExperiment::class.':<handle>'` to each route's existing `middleware()` call rather than wrapping them in a new group, which would re-indent them and conflict with every later merge.
     - Console commands: `use RequiresExperiment;` with an `experiment()` method returning the handle. It fails before the command prompts for anything.
     - Nav items, permissions, field types, element actions, event handlers, and anything else that reads the feature's tables, such as garbage collection: `app(Experiments::class)->isInstalled('<handle>')`.
6. Run `tests/Feature/Experiment/ExperimentsTest.php`, which runs `assertExperimentRoundTrips()` on every registered experiment, then the feature's tests. The test database installs every registered experiment, so they run as they do for an admin who installed it. Then check by hand that uninstalling it 404s the routes and hides the rest.
7. Open the experiment PR into `6.x-canary-src`, titled `[6.x-canary-src] <feature> experiment`, following the `pr` skill apart from release notes. Link the feature PR and where feedback goes, and say what to try.
8. Merge it with a merge commit, never squashed. The feature commits then stay ancestors of `6.x-canary-src`, so the feature PR's merge syncs in cleanly later. The push starts a Canary build; check that it publishes.

## Updating the experiment

Make changes on the feature branch, then bring them over. That includes bug fixes found on Canary: unless the bug only exists in the experiment's wiring, fix it on the feature branch first, merge that into `experiment/<handle>`, then merge the experiment branch into `6.x-canary-src`. A fix made only on Canary leaves the bug in the feature PR, and the two copies of the fix can drift apart.

```sh
git switch experiment/<handle>
git merge feature/<name>
```

Check every merge for:

- **New migrations.** Git leaves a new file in `src/Database/Migrations/`, where Canary would run it on Craft's track. Move it into `src/Experiment/Migrations/<Name>/` in the merge commit.
- **The feature's tables in `Install.php`.** When the feature branch adds or changes its tables, indexes or foreign keys in `src/Database/Migrations/Install.php`, those changes merge back in, and fresh installs would get them without installing the experiment. Remove them again in the merge commit, so the experiment's migrations stay the only place they're created.
- **Changes to a moved migration.** Git usually follows the rename. A change to a migration that already merged into `6.x-canary-src` breaks the rule above; move it to a new migration on the feature branch.
- **New entry points** that need a gate.

Open a PR from `experiment/<handle>` into `6.x-canary-src` for each round of changes, and merge it with a merge commit.

## When Canary sync breaks the experiment

Canary sync merges the release branch into `6.x-canary-src`, so the experiment meets release branch changes before the feature PR does, and long before it if the feature branch is far behind. When that breaks the experiment, the sync either opens a `sync/6.x-canary-src` PR for a conflict, or its CI fails on the feature's tests.

1. Merge the release branch into the feature branch, and fix the break there. The release branch has the change the feature has to work with, so the fix must hold on top of it.
2. Merge the feature branch into `experiment/<handle>`, checking it as [Updating the experiment](#updating-the-experiment) describes.
3. Merge `experiment/<handle>` into the sync PR's branch, resolve any conflict that's left, and merge the sync PR with a merge commit once its CI passes.

When the break is in Canary's own code, such as the experiment's wiring or the experiments API, fix it on the sync PR's branch instead.

## Graduating

When the feature PR merges into its release branch, Canary sync brings that merge into `6.x-canary-src`. The experiment's wiring is still there, so it stays an experiment until it graduates. Graduate right after that sync: anything the feature branch gained since the experiment's last update arrives with it, ungated and outside the experiment's track.

If the sync conflicts over the feature's files, graduate in the sync PR itself: resolve those files to the release branch's version, then do the steps below on the sync branch.

1. On a branch from `6.x-canary-src`, move the experiment's migrations back to `src/Database/Migrations/` with `git mv`, unchanged.
2. Remove the gates and the registration, and put the feature's tables back in `Install.php`.
3. Check that the result matches the release branch for the feature's files: `git diff origin/<release-branch> -- <paths>` shows nothing.
4. Add a cleanup migration to `src/Database/Migrations/`. It only exists on `6.x-canary-src`, so it isn't one of the feature's files. It must not roll anything back or touch the feature's tables:
   - Delete the `<handle>` row from the `experiments` table, if the table exists.
   - Delete the `migrations` rows whose `track` is `experiment:<handle>`.
   - Drop the `experiments` table if no rows are left.
   - Leave `down()` empty, since the experiment no longer exists to reinstall.

   Without it, sites that installed the experiment keep a handle that's no longer registered, and `craft:experiment:uninstall --all` refuses to run, which blocks switching back to `craftcms/cms`.
5. Open the PR into `6.x-canary-src` as "Graduate the <feature> experiment", and merge it with a merge commit.

Sites that installed the experiment then run the moved migrations on Craft's track. They're defensive, so they skip what the experiment already made.

## Cancelling

When the feature won't ship, or won't ship as it is, take it out of Canary and roll it back on every site that installed it.

1. On a branch from `6.x-canary-src`, remove the feature's code, gates and registration in a new commit. Don't revert the experiment PR's merge commit; a removal commit says what happened, and both leave the same history behind.
2. Keep the experiment's migrations in `src/Experiment/Migrations/<Name>/`, and everything they use, such as `Table` constants the feature added. The cleanup migration runs their `down()` methods, on sites that update much later too, so they stay for good.
3. Add a cleanup migration to `src/Database/Migrations/` that rolls back the experiment's track, then removes its `experiments` row:

   ```php
   public function up(): void
   {
       $path = dirname(__DIR__, 2).'/Experiment/Migrations/<Name>';
       $migrator = app(Migrator::class)->track('experiment:<handle>')->setPaths([$path]);

       if ($migrator->repositoryExists()) {
           $migrator->reset([$path]);
       }

       if (Schema::hasTable(Table::EXPERIMENTS)) {
           DB::table(Table::EXPERIMENTS)->where('handle', '<handle>')->delete();

           if (! DB::table(Table::EXPERIMENTS)->exists()) {
               Schema::drop(Table::EXPERIMENTS);
           }
       }
   }
   ```

   Leave `down()` empty. `Migrator` is `CraftCms\Cms\Database\Migrator`. Running a track's migrator from inside a Craft migration works: on `experiment:import`, this dropped the tables, cleared the track's rows and the `experiments` table, and left the schema as it was before the install.
4. Check it before opening the PR: install the experiment on `6.x-canary-src`, switch to the cancellation branch, run `craft:up`, and confirm the feature's tables, its `experiment:<handle>` rows, and its `experiments` row are gone.
5. Open the PR into `6.x-canary-src` as "Cancel the <feature> experiment", and merge it with a merge commit.
6. Close the feature PR if the feature is done for, and say why wherever the experiment's feedback went.

### Reviving a cancelled experiment

The feature commits stay ancestors of `6.x-canary-src` after the removal, so merging the feature branch or the feature PR again only brings in commits made after the removal, not the feature itself. That's also true when the feature PR merges into its release branch after all: Canary sync won't bring the feature back.

So revert the removal commit first, or restore the feature's files explicitly, then merge the feature branch again, or graduate if the feature PR has merged. Leave the cleanup migration in place. Sites that updated past the cancellation already ran it, and installing the experiment again starts from a clean track. Sites that skipped every build in between run it once on their next update, which uninstalls the experiment there; their admins can install it again.
