# Craft CMS Canary

Craft CMS Canary is a build of Craft CMS with features that haven't shipped yet. Sites install it from the `6.x-canary` branch, which gets a new build each time a change lands.

Use it only in development environments. Canary builds are untested beyond CI, and their database changes may not be reversible.

## Installing Canary

```sh
composer require craftcms/cms:dev-6.x-canary
php artisan craft:up
```

If any of the site's plugins use the Yii2 adapter, also require it:

```sh
composer require craftcms/cms:dev-6.x-canary craftcms/yii2-adapter:dev-6.x-canary
```

Canary's branch is aliased to its release, such as `6.0.999.x-dev`, so plugins that require `craftcms/cms` or `craftcms/yii2-adapter` install against it. Canary builds bundle the control panel assets, so they replace `craftcms/cms-assets`.

## Updating

```sh
composer update craftcms/cms
php artisan craft:up
```

Add `craftcms/yii2-adapter` to the update if the project requires it.

Canary also updates itself while admin changes and updates are allowed. The scheduler checks Packagist every five minutes, or an open control panel does while the scheduler isn't running, and installs a new build at most once an hour. Admins can install one sooner from About Craft. Each update puts the site in maintenance mode, backs up the database, runs `composer update`, and runs migrations. If anything fails, it restores the database (once migrations have started) and the Composer files, and skips that build until a newer one is out. If it can't roll back, the site stays in maintenance mode, and the error says why. To turn auto-updates off, set the `CRAFT_CANARY_AUTO_UPDATES` environment variable to `false`.

## Experiments

Some Canary features are experiments: admins install them before they take effect, and uninstall them to remove them. Manage them from Settings → Experiments, or from the console:

```sh
php artisan craft:experiment:install myFeature
php artisan craft:experiment:uninstall myFeature
php artisan craft:experiment:uninstall --all
```

Both need `allowAdminChanges`, or `--force` in the console. Installing an experiment runs its migrations, and uninstalling it rolls them back, deleting any data it stored. Each environment installs its own: installed experiments are recorded in the database, not in project config, so deploying never installs one elsewhere.

To add an experiment, register it with `CraftCms\Cms\Experiment\Experiments::register()`, and give it a `migrationsPath` if it changes the database. Its migrations run on their own `experiment:{handle}` migration track, so each needs a `down()` that undoes exactly what its `up()` did. `assertExperimentRoundTrips()` in `tests/Pest.php` checks that. An experiment's change can later ship in a Craft release under another migration, so Craft's own migrations check for a change before making it (see `.ai/rules/migrations.md`).

## Switching back to Craft CMS

Uninstall every experiment first, with `php artisan craft:experiment:uninstall --all`. A database with none installed is one Craft CMS can run on.


Craft's migrations stay when a site leaves Canary, so the release you switch to has to include every one that ran.

To switch to the `craftcms/cms` branch Canary is based on, which always has them:

```sh
composer require craftcms/cms:6.x-dev
php artisan craft:up
```

Replace `6.x` with the branch named in [Versions](#versions), and require `craftcms/yii2-adapter` at the same branch if the project requires it. Once a Craft release includes every migration Canary ran, you can require that release instead, such as `craftcms/cms:^6.1.0`.

If you switch to a release that's missing a migration Canary ran, `craft:up` and the control panel stop with a "does not support backtracking" error instead of touching the database. Switch to the branch instead.

## Versions

`Cms::CANARY_VERSION` identifies each build, such as `6.0.0-beta.4+20261219.a1b2c3d`. The control panel shows it in place of Craft's version. The date is in UTC, and the hash is the `6.x-canary-src` commit the build was made from, so `https://github.com/craftcms/cms/commit/a1b2c3d` shows its code. Builds aren't tagged, so no version constraint can install one by accident.

The first part is `VERSION` in `src/Cms.php` on the branch Canary is based on, so it says which Craft release the build includes. The branch alias says which release Canary leads up to: once the base is stable, such as `6.0.3`, it's the next minor's, so plugins that require that minor install against Canary.

Canary is based on the `craftcms/cms` branch for the next release:

| Newest Craft release | Canary is based on | Canary versions | Branch alias |
| --- | --- | --- | --- |
| `6.0.0-beta.7` | `6.x` | `6.0.0-beta.7+YYYYMMDD.<commit>` | `6.0.999.x-dev` |
| `6.0.3` | `6.1` | `6.0.3+YYYYMMDD.<commit>` | `6.1.999.x-dev` |

Feature pull requests target the next minor release's branch, so Canary needs the same code.

## Release notes

Canary has no changelog. A feature gets its release notes in the pull request that merges it into its release branch, so pull requests into `6.x-canary-src` don't add any.

To see what changed between two builds, compare the source commits at the end of their versions, such as https://github.com/craftcms/cms/compare/a1b2c3d...0f9e8d7. When a newer build is available, or one was just installed, About Craft links to that comparison.

## How features reach Canary

Changes land on `6.x-canary-src` through pull requests. `6.x-canary` is only for builds; nothing else pushes to it.

A feature that's also open as a pull request against its release branch merges into `6.x-canary-src` with a merge commit, so its commits are already there when the release branch's pull request merges.

`6.x-canary-src` never merges into a release branch.

The [`managing-experiment-prs`](../.agents/skills/managing-experiment-prs/SKILL.md) skill covers an experiment's whole life: making a feature an experiment, updating it, graduating it once the feature ships, and cancelling it.

## Workflows

### Canary release

[`canary-release.yml`](workflows/canary-release.yml) runs on every push to `6.x-canary-src`, one at a time. It builds the control panel assets, then force-pushes a single commit to `6.x-canary` on top of the commit it built. That commit adds the assets, sets `Cms::CANARY_VERSION`, replaces `craftcms/cms-assets`, and sets the branch alias, using [`canary.sh`](scripts/canary.sh).

Each build replaces the last, so every commit sites can install has assets that match its code, and old builds' assets don't pile up in the repository's history. A project whose lock file pins an old build can fail to install it once GitHub prunes that commit; update it to the current build.

The workflow also publishes `yii2-adapter/` to `craftcms/yii2-adapter`'s `6.x-canary` branch with the same alias, after the build. The adapter's releases require `craftcms/cms` at exactly their own version, so they can't install next to Canary.

### Canary sync

[`canary-sync.yml`](workflows/canary-sync.yml) merges the branch Canary is based on into `6.x-canary-src` each time a push to that branch changes what builds are made of, then starts a release. Pushes that only change docs, tests or tooling wait for the next one that does, since each build makes Canary sites update themselves; the list of paths is in the workflow. It only runs for the branch named by the `CANARY_UPSTREAM_BRANCH` repository variable, and you can run it with `gh workflow run canary-sync.yml --ref 6.x`. The Actions tab only offers Run workflow for workflows on the default branch.

When a merge conflicts, it opens a `sync/6.x-canary-src` pull request for a person to resolve instead. Until that pull request merges, Canary gets none of the release branch's changes, and new experiments should wait for it, since their merges would inherit its conflicts. Check for one with `gh pr list --base 6.x-canary-src --head sync/6.x-canary-src`.

### Moving to the next minor release

When Craft tags a stable release, such as `6.0.0`, and gets a branch for the next minor release, such as `6.1`:

1. Set the `CANARY_UPSTREAM_BRANCH` repository variable to the new branch, under Settings → Secrets and variables → Actions → Variables.
2. Run Canary sync with `gh workflow run canary-sync.yml --ref <branch>`.
3. Update the branch names in [Switching back to Craft CMS](#switching-back-to-craft-cms) and [Versions](#versions).

The new branch already contains the old one's fixes, because they merge forward, so the sync merges cleanly unless Canary's own changes conflict. The next build moves the branch alias to the new minor release on its own.

## Secrets

The Canary workflows use these repository secrets:

- `GH_ACCESS_TOKEN`, which publishes the adapter's `6.x-canary` branch to `craftcms/yii2-adapter`, as it does for the adapter's other branches.
- `CRAFT_FONTAWESOME_TOKEN`, to install Font Awesome Pro when building assets.

Both workflows push to this repository with their own token. Those pushes don't start other workflows, so Canary sync starts the release itself. The rulesets on `6.x-canary` and `6.x-canary-src` need to let GitHub Actions push.
