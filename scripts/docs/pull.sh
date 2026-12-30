#!/usr/bin/env bash
# Applies craftcms/docs commits that changed a major's docset (docs/<major>.x/) to this branch's docs/ folder, one
# commit per craftcms/docs commit, and pushes them. Run by .github/workflows/docs-pull.yml.
#
# Usage: DOCS_GIT_DIR=<craftcms/docs clone> scripts/docs/pull.sh <major> <branch>
#
# Each commit keeps the craftcms/docs author and gets a `Docs-Commit: docs/<major>.x@<sha>` trailer, which scripts/docs/unpulled.sh uses to
# find where the next pull starts. A pull request merged into craftcms/docs becomes one commit, credited to the author of
# its last commit. When a commit doesn't apply cleanly, such as when this branch moved the page, the commits before it
# are pushed, and the conflicting one goes to a docs-pull/<major>.x pull request for a person to resolve.
set -euo pipefail

major=${1:?usage: scripts/docs/pull.sh <major> <branch>}
branch=${2:?usage: scripts/docs/pull.sh <major> <branch>}
pr_branch="docs-pull/$major.x"
trailer="docs/$major.x@"
script_dir=$(dirname "$0")
docs() { git --git-dir="$DOCS_GIT_DIR/.git" "$@"; }

# The commit a craftcms/docs commit's changes get pulled from, the same as in scripts/docs/unpulled.sh. A release sync
# came from craftcms/cms, so a merge with one only adds what came after it, such as commits a person added to its PR.
pull_base() {
    local sync
    sync=$(docs log -1 --format=%H --grep="^Cms-Tag: $major\\." "$1^1..$1")
    echo "${sync:-$1^1}"
}

if [ ! -f docs/sidebar.js ]; then
    echo "$branch has no $major.x docset to pull into yet."
    exit 0
fi

# An open pull request holds a conflict a person is resolving, and the commits after it have to wait for it
open_pr=$(gh pr list --head "$pr_branch" --state open --json number -q '.[].number')
if [ -n "$open_pr" ]; then
    echo "Waiting for #$open_pr to merge before pulling more $major.x docs."
    exit 0
fi

set +e
unpulled=$("$script_dir/unpulled.sh" "$major" HEAD)
status=$?
set -e
if [ "$status" = 0 ]; then
    echo "$branch already has every craftcms/docs $major.x change."
    exit 0
elif [ "$status" != 1 ]; then
    exit "$status"
fi

# The craftcms/docs objects let `git apply -3` merge with the version each patch was made from
git fetch -q "$DOCS_GIT_DIR" main

pushed=$(git rev-parse HEAD)
while read -r sha _; do
    subject=$(docs log -1 --format=%s "$sha")
    if docs rev-parse -q --verify "$sha^2" >/dev/null; then
        author=$(docs log -1 --format='%an <%ae>' "$sha^2")
        pr=$(sed -nE 's/^Merge pull request #([0-9]+).*/\1/p' <<<"$subject")
        title=$(docs log -1 --format=%b "$sha" | sed '/^$/d' | head -1)
        if [ -n "$pr" ] && [ -n "$title" ]; then
            subject="$title (craftcms/docs#$pr)"
        fi
    else
        author=$(docs log -1 --format='%an <%ae>' "$sha")
    fi

    if docs diff --binary --relative="docs/$major.x" "$(pull_base "$sha")" "$sha" | git apply -3 --index --directory=docs; then
        # Empty when this branch already has the change, which still needs recording as pulled
        git commit -q --allow-empty --author="$author" -m "$subject" --trailer "Docs-Commit: $trailer$sha"
        continue
    fi

    # Pushes what applied cleanly, then commits the conflict, markers and all, for a person to resolve
    git push -q origin "HEAD:$branch"
    git add -A docs
    git commit -q --allow-empty --author="$author" -m "$subject" --trailer "Docs-Commit: $trailer$sha"
    git push -q -f origin "HEAD:refs/heads/$pr_branch"
    gh pr create --base "$branch" --head "$pr_branch" \
        --title "Pull $subject from craftcms/docs" \
        --body "[craftcms/docs@${sha:0:7}](https://github.com/craftcms/docs/commit/$sha) changed the $major.x docs in a way that doesn't apply cleanly to \`docs/\` on \`$branch\`.

Resolve the conflict markers on this branch, or apply the change by hand if the commit is empty, and merge it with a merge commit so its \`Docs-Commit:\` trailer stays. Later craftcms/docs changes get pulled once it's merged."
    exit 0
done <<<"$unpulled"

if [ "$(git rev-parse HEAD)" != "$pushed" ]; then
    git push -q origin "HEAD:$branch"
fi
