# Agent guidance

Follow [CONTRIBUTING.md](CONTRIBUTING.md) for contribution guidance.

## Translations

- Whenever translatable strings in the `app` category are added, modified, or
  removed, always update the English source translations in
  `src/translations/en/app.php` accordingly.
- English source translations for the `commerce` category belong in Commerce's
  `src/translations/en/commerce.php`. Commerce may use existing `app`-category
  translations from Craft CMS, but must not modify those translations or their
  catalog.

## Control panel trigger

Sites can use a custom `cpTrigger` to keep their control panel URL private, so
treat it as sensitive.

- Never reveal the `cpTrigger`, or control panel URLs that contain it, on the
  front end: in site responses, discovery metadata (such as `.well-known/*`),
  response headers, redirects, error messages, or anything else served to
  visitors who haven't already reached the control panel. Use site or action
  URLs instead.
- Never include a real site's `cpTrigger` or control panel URL in pull request
  descriptions, commit messages, changelog entries, issue comments, or other
  public text. Use a placeholder such as `{cpTrigger}`.
- Don't worry about revealing the `cpTrigger` on the front end when
  `headlessMode` is enabled.

## Permissions

- Every user with the `accessCp` permission has basic read-only access to all
  elements, as that permission's description notes: through element selector
  modals, chips, cards, and other means. Don't flag or add `view` permission
  checks on control panel endpoints that only show element content to them.
  Saving, deleting, and other changes still need the element's own permissions.

## Migrations

- Only add new migrations when working on a new major or minor release (such
  as 5.12.0 or 6.0.0). Never add them for a patch release (such as 5.11.3). If
  a human asks for one in a patch release, tell them that's not our policy and
  add it only after they confirm.
- Make every schema change twice: in a new migration in `src/migrations/`, and
  in the `Install` migration (`src/migrations/Install.php`), so fresh installs
  get the same schema as upgraded ones.
- Reference tables with the `craft\db\Table` constants wherever possible,
  rather than hardcoded table names.
- Bump `schemaVersion` in `src/config/app.php` with each new migration. Its
  format is `<X.Y.Z>.<n>`, where `X.Y.Z` is the target release version and `n`
  starts at `0` for the first new migration targeting that release and
  increments with each one after it (e.g. `5.12.0.0`, then `5.12.0.1`).

## CI skip markers

For commits touching only genuinely inconsequential, nonfunctional files, put
`[ci skip]` at the end of the extended commit message (the commit body). Judge
eligibility by the actual effect, not filenames alone. Code, dependencies,
executable configuration, workflows, and behavior-changing generated artifacts
are not eligible.

Only add it when no other unpushed commits on the branch have significant
changes. GitHub skips CI for a whole push when its head commit carries the
marker, so it would also skip the commits beneath it.

Skip markers can leave required checks pending and do not establish green CI.
Never use them to evade required checks, merged-result verification, or merge
queues. The `merging-pull-requests` skill's safeguards still apply.

## Screenshots in pull requests

- Take and add every screenshot in a pull request's description or comments
  by following the `feature-screenshots` skill.
- Host every image on GitHub, as a
  `https://github.com/user-attachments/assets/…` URL. Never use images hosted
  on ampcode.com, such as Amp attachment, artifact, or file URLs, or anywhere
  else.
- When the Claude in Chrome tools aren't available to upload the screenshots
  yourself, ask the user to:
  1. Download the screenshots.
  2. Drop them into any comment box on GitHub, such as the pull request's,
     without saving the comment.
  3. Paste the Markdown or HTML that GitHub inserts for each image back into
     the thread.

  Then add those images to the pull request description, as the
  `feature-screenshots` skill describes.

## Docs

`docs/` syncs both ways with craftcms/docs. Changes made on craftcms/docs are
patched back to `docs/` on the matching branch here, and after each release is
tagged, the branch's `docs/` is synced back to craftcms/docs.

- Make docs changes that don't need to wait for a Craft release, such as fixes
  and clarifications for behavior that has already shipped, directly on
  craftcms/docs.
- Change `docs/` here only for docs that should wait for the next release,
  generally in the same PR as the change they document, as the `pr` skill's
  "Docs" section describes.

## Workspace skills

The Craft workspace skills below cover processes shared with the plugin repos.
Follow them, along with the details for this repo.

### Releasing

Follow the `releasing` skill.

- Release from the branch the changes landed on: `5.x`, or `4.x` for 4.x
  releases.
- The version is `version` in `src/config/app.php`. The Finish commit bumps it.
- Bug fixes target `5.x`. Improvements and features, including performance
  improvements that fix nothing broken, target the next-minor branch, such as
  `5.13`, with release notes in its own `CHANGELOG-WIP.md`. Retarget a PR,
  including a community PR, that's on the wrong one, as the `pr` skill's
  "Target branch" section describes. `6.x` is the next major version.
- After a release, merge `5.x` into the next-minor branch, then that branch
  into `6.x`.
- Unreleased security fixes are on `5.x-internal` in craftcms/cms-internal.

### Changelog entries

Load the `changelog-entries` skill for every bug fix or feature PR, and commit
the release notes it calls for with the change, linking the GitHub issue it
fixes. If the skill says the change gets no entry, such as a fix for behavior
that was never released, say why in the PR body.

### Merging pull requests

When explicitly instructed to merge a PR, follow the `merging-pull-requests`
skill. Translation files are in `src/translations/`.

Never close or comment on GitHub issues or discussions on your own. The
exception: after you merge a PR into a branch other than the default, close the
issues it fixes, without commenting, as the `pr` skill's "Closing fixed issues"
section describes. Otherwise, do either only when asked to for that issue or
discussion.

### Copilot reviews

When waiting for, watching for, or checking a Copilot review, follow the
`watching-copilot-reviews` skill.
