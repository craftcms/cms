---
name: managing-experiment-prs
description: Manages Craft CMS feature pull requests that also ship to Craft CMS Canary as experiments, over their whole life, whether the feature ends up merging into its release branch or not. Covers making a feature an experiment, bringing over later changes, fixing an experiment that Canary sync broke, graduating it once the feature merges, and cancelling or reviving it. Use when asked to make a PR or feature an experiment, open or update an experiment PR, add a migration to a feature that's an experiment, resolve a Canary sync that breaks an experiment, or graduate, cancel or revive an experiment.
---

# Managing experiment PRs

A feature can ship to Craft CMS Canary before it's done, as an experiment that admins install and uninstall from Settings → Experiments. It then has two pull requests:

- **The feature PR** targets its release branch. It's an ordinary Craft PR: no experiment code, release notes as usual, and it never mentions Canary.
- **The experiment PR** targets `6.x-canary-src`, from `experiment/<handle>`. It's the feature branch plus one wiring commit that makes the feature an experiment.

The feature branch stays the source of truth for the feature. The experiment branch only adds the wiring.

Read `.github/README.md` on `6.x-canary-src` for how Canary builds, syncs and switches back. The experiment API is `CraftCms\Cms\Experiment\Experiments`, which only exists on `6.x-canary-src`. `experiment/import` (#21919) is the first experiment, and its wiring commit, `4d715b07ea` ("Make importing an experiment"), is the model for new ones. Copy only its gating and registration: the rest of that commit set up the experiments API, which is already in place.

Run Artisan commands through `php vendor/bin/testbench`, such as `php vendor/bin/testbench craft:up`.

## Before you start

A feature can only be an experiment when all of these hold. Check them before step 1.

- **The feature PR targets the branch Canary is based on**, as the README's Versions table names it: `6.x` until 6.0.0 ships, then the next minor's branch. Merging a branch based on anything else into `6.x-canary-src` would bring that branch's other commits with it. When Canary moves to a new branch, retarget open feature PRs to it, as the `pr` skill describes.
- **Both branches are in craftcms/cms**, so the experiment branch can merge the feature branch.
- **Nobody rebases or force-pushes the feature branch once the experiment PR merges.** `6.x-canary-src` then has its old commits, and rebased copies would conflict with them. Bring the release branch in with a merge instead.
- **The feature PR merges with a merge commit, never squashed or rebased.** Then its commits are already ancestors of `6.x-canary-src`, and Canary sync brings in only what's new. A squashed copy would bring the feature's migrations back into `src/Database/Migrations/` beside the moved ones.

### Features in cms-internal

A feature developed in craftcms/cms-internal, with its PR targeting `6.x-internal`, has to move to craftcms/cms before it can be an experiment. An experiment makes the feature public: its code lands on a public branch, and its name, description and links appear on every Canary site's Experiments page. So moving it is a decision for the person who kept it private. Ask them before pushing it anywhere.

Once they agree:

1. Check that the feature branch has no commits from `6.x-internal` or any other cms-internal branch that craftcms/cms lacks. These are unpublished security fixes, which must stay private until their advisories are published.
   ```sh
   git fetch origin && git fetch internal
   comm -12 <(git rev-list origin/6.x..internal/<branch> | sort) <(git rev-list origin/6.x..internal/6.x-internal | sort)
   git log --oneline origin/6.x..internal/<branch>
   ```
   The `comm` output must be empty, and the log must show only the feature's own commits. If either shows something else, stop: the branch can't move until those fixes are published, or until the feature is rebuilt from `origin/6.x` without them.
2. Merge `origin/6.x` into it, push it to craftcms/cms as `feature/<name>`, and open its PR there against `6.x`. Carry over the description, and link the old PR only by number, without its title or details. Close the cms-internal PR, saying where the feature moved.
3. From then on, the feature branch merges `6.x`, never `6.x-internal`. Graduation waits for the feature PR's merge into the release branch, and Canary sync only sees that branch. A merge into `6.x-internal` would reach it only when the next security release merges forward.

Feedback links must be public too. A link to a cms-internal PR shows a 404 to everyone outside the team.

The experiment can be prepared before the feature moves, while its owner decides, as long as nothing is pushed. Build the experiment branch from the local feature branch, but write the public names, `feature/<name>` and `origin/feature/<name>`, in links and merge commit messages, so nothing needs rewriting once the branch is public. Leave out the "Share feedback" link until the public feature PR exists.

The person who opens the experiment PR owns the experiment, including its updates, graduation or cancellation. The feature PR's author owns the feature branch; ask before pushing to it.

GitHub deletes a PR's branch when it merges, so `experiment/<handle>` only exists while an experiment PR is open. Always start it fresh from `origin/6.x-canary-src`, as the steps below do, and refer to the feature branch as `origin/feature/<name>`.

## Rules for the feature itself

These apply to the feature branch, because its code and migrations run on Canary sites before they run anywhere else.

- **Migrations only make changes their `down()` can cleanly undo.** New tables are simplest. Changes to core tables are fine when dropping them restores the table exactly, such as a new column on `entrytypes`, or a new index or foreign key. Make new core columns nullable or give them a default: sites should uninstall every experiment before switching back to `craftcms/cms`, but an admin who skips that keeps the column, and `craftcms/cms` must still be able to insert rows without it. Don't rename, drop or retype core columns, add constraints that existing rows or `craftcms/cms` could violate, or rewrite existing data, since `down()` can't reliably take those back. If the finished feature needs one of those, add it as [Graduating](#graduating) describes.
- **Every migration checks before every change**, in `up()` and in `down()`: `Schema::hasTable()`, `hasColumn()` and `hasIndex()`. The same file runs on the experiment's track first and on Craft's track later. `.ai/rules/migrations.md` on `6.x-canary-src` has the details (`git show origin/6.x-canary-src:.ai/rules/migrations.md`); the release branch's copy doesn't.
- **Every migration has a `down()` that undoes exactly what its `up()` did.** Uninstalling the experiment runs it.
- **Migrations don't change project config.** Installed experiments are recorded per environment, but `project.yaml` deploys to environments that never installed the experiment, and uninstalling can't take the change back there. If the feature itself writes project config, such as a new field type's settings, say so in the experiment's description, since those changes spread the same way.

  The exception is a migration whose `up()` does nothing and whose `down()` removes the feature's content from project config, such as layout elements of its type, so uninstalling leaves layouts as `craftcms/cms` expects them. Write the feature's class names in it as strings, not `::class` or `instanceof`, since a cancellation's cleanup migration runs it after the classes are gone. Make it skip quietly when there's nothing to remove. Don't set each changed path with `ProjectConfig::set()`: when several paths under one item change in a request, `handleChangeEvent()` only applies the first to the database. Update the database rows directly, then write the changed top-level keys back with events muted, as `2026_09_27_000000_migrate_field_layout_element_types` does, and check that `craft:project-config:diff` shows nothing pending. Say in the description that uninstalling removes that content and that the change deploys with `project.yaml`. At graduation, delete this migration instead of moving it back, and say so in the graduation PR.
- **Never edit or rename a migration once the experiment PR merges.** Canary sites recorded it by filename. Put further changes in a new migration.
- **Release notes go in the feature PR only.** Canary has no changelog.

## Starting an experiment

1. Open the feature PR from `feature/<name>` (or the branch it already has) against its release branch, as usual.
2. Pick a camelCase handle, such as `entryWorkflows`. It names the experiment's migration track, `experiment:<handle>`.
3. Decide where feedback goes, such as the feature PR or a discussion in craftcms/cms. That URL, and the feature's docs once they exist, become the experiment's `links`. Until the docs are published, link the page on the feature branch, such as `https://github.com/craftcms/cms/blob/feature/<name>/docs/<page>.md`. That link breaks when the feature PR merges and GitHub deletes its branch, until the experiment graduates.

   Readers see that page as GitHub renders it, so make it read well there: use GitHub's heading slugs for anchors, avoid VuePress components such as `<Journey>`, and don't link to generated reference pages, such as `reference/config/general.md#<setting>`, whose content comes from includes GitHub doesn't render. Describe the setting on the page itself instead.
4. Check for an open Canary sync PR first: `gh pr list -R craftcms/cms --base 6.x-canary-src --head sync/6.x-canary-src`. If it conflicts, `6.x-canary-src` is behind its release branch, and your merge would inherit the sync's conflicts. Wait for it to merge, and ask the user who's resolving it if nobody is. Then create the experiment branch from the feature branch and merge `6.x-canary-src` into it:
   ```sh
   git fetch origin
   git switch -c experiment/<handle> origin/feature/<name>
   git merge origin/6.x-canary-src
   ```
5. Add the wiring commit, "Make <feature> an experiment":
   - Move each of the feature's migrations, unchanged and with the same filename, from `src/Database/Migrations/` to `src/Experiment/Migrations/<Name>/` with `git mv`. Keeping the name and contents lets git follow the move in later merges, and leaves the files identical to the release branch's once the experiment graduates. It doesn't stop sites from running them again: graduation runs them on Craft's track, which is why they must check before every change.
   - Remove everything the feature's migrations add from `src/Database/Migrations/Install.php`: its tables, its columns on core tables, and every index and foreign key on either, so fresh installs only get them by installing the experiment. PHPStan reads the schema from the install path, so a model property backed by a removed core column, such as `EntryType::$schema`, then needs a `@property` docblock on the model, as `ImportPlan` has.
   - Register the experiment in `src/Experiment/ExperimentsServiceProvider.php`, with its name, a description of what to try, `migrationsPath` (left out when the feature has no migrations, so the runtime gates below are all it needs), and `links` keyed by their labels, such as `'Share feedback'` and `'Documentation'`. If uninstalling could break work in progress, such as queued jobs that write to the feature's tables, add an `uninstallBlocker` that returns why it can't be uninstalled yet. Add each experiment's `register()` call as its own block at the end of `boot()`, so experiments merging at the same time conflict as little as possible.
   - Gate where the feature starts, not every line, so the wiring stays small and survives merges. Admins pass every permission check, so permissions alone don't gate anything:
     - Routes: add `RequireExperiment::class.':<handle>'` to each route's existing `middleware()` call rather than wrapping them in a new group, which would re-indent them and conflict with every later merge.
     - Console commands: `use RequiresExperiment;` with an `experiment()` method returning the handle. It fails before the command prompts for anything.
     - Nav items, permissions, field types, element actions, event handlers, and anything else that reads the feature's tables, such as garbage collection: `app(Experiments::class)->isInstalled('<handle>')`.
     - MCP tools: Craft finds them by scanning a directory, so there's no registration to wrap. Hide them with a `DiscoveringCapability` listener in `ExperimentsServiceProvider` while the experiment isn't installed.
     - GraphQL: leave the feature's queries out of `getQueries()` and its schema permissions out of `Gql.php` with the same check, and hide fields it adds to existing types with a `GqlTypeFieldsResolving` listener.
     - Config settings: when the feature is also off until a setting turns it on, such as `markdownResponses->enabled`, installing the experiment doesn't turn it on. Put the experiment check beside the config check, and name the setting in the experiment's description, so admins know to set it.
6. Run `vendor/bin/pest tests/Feature/Experiment/ExperimentsTest.php`, which runs `assertExperimentRoundTrips()` on every registered experiment, then the feature's tests. The test database installs every registered experiment, so they run as they do for an admin who installed it. Then check by hand that uninstalling it (`php vendor/bin/testbench craft:experiment:uninstall <handle> --force`) 404s the routes and hides the rest. For a feature with no routes, such as a new field layout element, confirm its entry point is gone, such as its entry in the field layout designer's library, and that content saved while it was installed still renders or was removed, as the description says.
7. Open the experiment PR into `6.x-canary-src`, titled `[6.x-canary-src] <feature> experiment`, following the `pr` skill apart from release notes. Link the feature PR and where feedback goes, and say what to try.
8. Merge it with a merge commit, never squashed. The feature commits then stay ancestors of `6.x-canary-src`, so the feature PR's merge syncs in cleanly later. The push starts a Canary build; check that it publishes with `gh run list -w canary-release.yml`.

## Updating the experiment

Make changes on the feature branch, then bring them over. That includes bug fixes found on Canary: unless the bug only exists in the experiment's wiring, fix it on the feature branch first, then bring it over in an update PR. A fix made only on Canary leaves the bug in the feature PR, and the two copies of the fix can drift apart.

```sh
git fetch origin
git switch -C experiment/<handle> origin/6.x-canary-src
git merge origin/feature/<name>
```

Check every merge for:

- **New migrations.** Git leaves a new file in `src/Database/Migrations/`, where Canary would run it on Craft's track. Move it into `src/Experiment/Migrations/<Name>/` in the merge commit.
- **The feature's schema in `Install.php`.** When the feature branch adds or changes its tables, its core columns, or their indexes or foreign keys in `src/Database/Migrations/Install.php`, those changes merge back in, and fresh installs would get them without installing the experiment. Remove them again in the merge commit, so the experiment's migrations stay the only place they're created.
- **Changes to a moved migration.** Git usually follows the rename. A change to a migration that already merged into `6.x-canary-src` breaks the rule above; move it to a new migration on the feature branch.
- **New entry points** that need a gate.
- **Moved docs.** When the feature branch moves a page within `docs/`, such as `docs/sitemaps.md` to `docs/system/sitemaps.md`, update the experiment's Documentation link in the merge commit.
- **New Composer dependencies.** Git conflicts on `composer.lock`, or merges it into a lock that doesn't match. Take `6.x-canary-src`'s `composer.lock` and `composer.json`, add the feature's new requirement to `composer.json`, then run `COMPOSER_ROOT_VERSION=6.x-dev composer update <package> --with-dependencies`. Without `COMPOSER_ROOT_VERSION`, Composer can guess the root version from the branch name, and `craftcms/cms-assets`, which requires `self.version`, resolves to `dev-experiment/<handle>`. Then check that `git diff origin/6.x-canary-src -- composer.lock` only adds the new packages and changes `content-hash`. Bring the dependency in the same way when starting an experiment.

Open a PR from `experiment/<handle>` into `6.x-canary-src` for each round of changes, titled `[6.x-canary-src] Update the <feature> experiment`, and merge it with a merge commit.

## When Canary sync breaks the experiment

Canary sync merges the release branch into `6.x-canary-src`, so the experiment meets release branch changes before the feature PR does, and long before it if the feature branch is far behind.

- **A clean sync** pushes straight to `6.x-canary-src` and publishes a build. No CI runs on that push, so nothing reports the break: it shows up in CI on the next PR into `6.x-canary-src`, or on Canary sites.
- **A conflicting sync** opens a `sync/6.x-canary-src` PR instead. That branch holds only the release branch, not `6.x-canary-src`.

Either way, fix it on the feature branch first:

1. Merge the release branch into the feature branch, and fix the break there. The release branch has the change the feature has to work with, so the fix must hold on top of it.
2. After a clean sync, bring the fix over with an update PR, as [Updating the experiment](#updating-the-experiment) describes.
3. After a conflicting sync, merge `origin/6.x-canary-src` and then `origin/feature/<name>` into the sync branch, checking the merge as an update. Resolve what's left, and merge the sync PR with a merge commit once its CI passes.

When the break is in Canary's own code, such as the experiment's wiring or the experiments API, fix it on `6.x-canary-src` the same way, without touching the feature branch.

## Graduating

When the feature PR merges into its release branch, Canary sync brings that merge into `6.x-canary-src`, ungated and without CI. The experiment's wiring is still there, so it stays an experiment until it graduates.

### Before the feature PR merges

Anything the sync brings in beyond the last update lands outside the experiment. A migration the feature branch gained since then would run on Craft's track on every Canary site, before its tables exist, and get recorded as run, so it never runs again. So:

1. Bring the feature branch's final head into Canary with an update PR, and merge it.
2. Don't push to the feature branch after that, except the release branch merges and conflict resolutions the feature PR needs. If it gains a migration, update the experiment again first.
3. If the finished feature needs changes that don't belong in an experiment, because `down()` couldn't undo them, and they don't depend on anything the experiment's migrations add, add them now, in a migration on the feature branch that never goes into the experiment. It reaches Canary on Craft's track with the feature PR's merge, as it does every other site.

   A change that depends on what the experiment's migrations add, such as a foreign key from a core table to one of the feature's tables, or a backfill of a core column the experiment added, can't go in yet: until graduation, those tables and columns only exist on sites that installed the experiment, so the migration would fail on the others, or skip for good if it checks first. Put it in a follow-up PR into the release branch, and merge that PR only after the experiment graduates, so they're created on Craft's track before it runs.

### After the sync

Graduate right after the sync that brings in the feature PR's merge. If that sync conflicts, merge `origin/6.x-canary-src` into the sync branch, resolve the feature's files to the release branch's version, and do the steps below on the sync branch instead of a new one.

1. On a branch from `6.x-canary-src`, move the experiment's migrations back to `src/Database/Migrations/` with `git mv`, unchanged.
2. Remove the gates and the registration, and put the feature's tables, core columns, indexes and foreign keys back in `Install.php`.
3. Compare the feature's files with the release branch: `git diff origin/<release-branch> -- <paths>`. Files only the feature touches match exactly. Shared files, such as `Install.php`, routes and service providers, may still differ by Canary's own code and other experiments' wiring, but not by anything of this feature's.
4. Add a cleanup migration to `src/Database/Migrations/`, as [Cleanup migrations](#cleanup-migrations) describes. It must not roll anything back or touch the feature's tables:

   ```php
   public function up(): void
   {
       DB::table(Table::MIGRATIONS)->where('track', 'experiment:<handle>')->delete();

       if (Schema::hasTable(Table::EXPERIMENTS)) {
           DB::table(Table::EXPERIMENTS)->where('handle', '<handle>')->delete();

           if (! DB::table(Table::EXPERIMENTS)->exists()) {
               Schema::drop(Table::EXPERIMENTS);
           }
       }
   }
   ```

   Without it, sites that installed the experiment keep a handle that's no longer registered, and `craft:experiment:uninstall --all` refuses to run, which blocks switching back to `craftcms/cms`.
5. Check it: install the experiment on `6.x-canary-src` (`php vendor/bin/testbench craft:experiment:install <handle> --force`), switch to the graduation branch, and run `php vendor/bin/testbench craft:up`. The feature's tables and data are unchanged, and the `experiment:<handle>` migration rows, the `experiments` row, and an empty `experiments` table are gone. On a database that never installed the experiment, `craft:up` creates the feature's tables. Tests don't cover this: the test database records Craft's migrations as run instead of running them.
6. Open the PR into `6.x-canary-src` as `[6.x-canary-src] Graduate the <feature> experiment`, and merge it with a merge commit.

Sites that installed the experiment then run the moved migrations on Craft's track. They're defensive, so they skip what the experiment already made.

## Cancelling

When the feature won't ship, or won't ship as it is, take it out of Canary and roll it back on every site that installed it.

1. On a branch from `6.x-canary-src`, undo the feature's own changes, including its update PRs', file by file in a new commit, along with its gates and registration. In shared files, keep Canary's own code and other experiments' wiring. Don't revert the experiment PR's merge commit: that wouldn't undo the update PRs, and a removal commit says what happened.
2. Keep the experiment's migrations in `src/Experiment/Migrations/<Name>/`, and everything they use, such as `Table` constants the feature added. The cleanup migration runs their `down()` methods, on sites that update much later too, so they stay for good.
3. Add a cleanup migration to `src/Database/Migrations/`, as [Cleanup migrations](#cleanup-migrations) describes, that rolls back the experiment's track, then removes its rows:

   ```php
   <?php

   declare(strict_types=1);

   use CraftCms\Cms\Database\Migration;
   use CraftCms\Cms\Database\Migrator;
   use CraftCms\Cms\Database\Table;
   use Illuminate\Support\Facades\DB;
   use Illuminate\Support\Facades\Schema;

   return new class extends Migration
   {
       public function up(): void
       {
           $path = dirname(__DIR__, 2).'/Experiment/Migrations/<Name>';
           $migrator = app(Migrator::class)->track('experiment:<handle>')->setPaths([$path]);

           if ($migrator->repositoryExists()) {
               $migrator->reset([$path]);
           }

           // reset() skips migrations whose files are gone, and leaves their rows
           DB::table(Table::MIGRATIONS)->where('track', 'experiment:<handle>')->delete();

           if (Schema::hasTable(Table::EXPERIMENTS)) {
               DB::table(Table::EXPERIMENTS)->where('handle', '<handle>')->delete();

               if (! DB::table(Table::EXPERIMENTS)->exists()) {
                   Schema::drop(Table::EXPERIMENTS);
               }
           }
       }

       public function down(): void
       {
       }
   };
   ```

   Running a track's migrator from inside a Craft migration works: on `experiment:import`, this dropped the tables, cleared the track's rows and the `experiments` table, and left the schema as it was before the install. Unlike uninstalling, it doesn't check the experiment's `uninstallBlocker`, so check the same condition at the start of `up()`, inside the `repositoryExists()` check, since the feature's tables only exist where it was installed. Query the tables or the queue directly: step 1 removed the feature's code, so a call like `app(Import::class)->runningImports()` would fail. If work could still be running against the feature's tables, such as an import in progress, throw an exception that says what to wait for. An auto-update then rolls back and never tries that build again, so the site gets the cancellation with the next Canary build after the work finishes, or when someone runs `composer update` and `craft:up` by hand. Until the work finishes, `craft:up` fails with that message. Once nothing is running, delete the feature's pending jobs from the queue before `reset()`, or they fail once the tables are gone. Nothing new can start after that, since the update removes the feature's code.
4. Check it: install the experiment on `6.x-canary-src` (`php vendor/bin/testbench craft:experiment:install <handle> --force`), switch to the cancellation branch, run `php vendor/bin/testbench craft:up`, and confirm the feature's tables, its `experiment:<handle>` rows, and its `experiments` row are gone.
5. Open the PR into `6.x-canary-src` as `[6.x-canary-src] Cancel the <feature> experiment`, and merge it with a merge commit.
6. Close the feature PR if the feature is done for, and say why wherever the experiment's feedback went. If it stays open, assign yourself to it with `gh pr edit <number> --add-assignee @me`, so you revive or graduate the experiment if it merges after all.

### Reviving a cancelled experiment

Merging the feature branch or the feature PR again brings in only the commits `6.x-canary-src` doesn't have yet, not the feature the removal took out. Those commits then conflict with the removal, or arrive ungated, with any new migration running on Craft's track against tables that no longer exist. Canary sync does the same when the feature PR merges into its release branch after all.

So revert the removal commit first, or restore the feature's files explicitly, then bring the feature branch over with an update PR, or graduate if the feature PR has merged. Leave the cleanup migration in place. Sites that updated past the cancellation already ran it, and installing the experiment again starts from a clean track. Sites that skipped every build in between run it once on their next update, which uninstalls the experiment there; their admins can install it again.

## Cleanup migrations

Graduating and cancelling each add a migration to `src/Database/Migrations/` that only exists on `6.x-canary-src`, the only Craft-track migrations the release branch never gets.

- **Name it with a timestamp earlier than the release branch's newest migration**, which `git ls-tree --name-only origin/<release-branch> src/Database/Migrations/ | sort | tail -1` shows. Laravel runs every migration it hasn't recorded, whatever its date. But Craft records the newest migration it ran, and refuses to run on a codebase whose newest migration sorts before it, with a "does not support backtracking" error. A later name would keep every Canary site from switching back to the release branch until the release branch gets a later migration.
- Make it an anonymous class extending `CraftCms\Cms\Database\Migration`, as the cancellation sample shows, with an empty `down()`, since the experiment no longer exists to reinstall.
- Never edit or rename it once it merges, like any other migration.
