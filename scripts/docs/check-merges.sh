#!/usr/bin/env bash
# Fails when a merge in <range> brought another major's docs/ changes into a branch. Each major's branch keeps only its
# own docs in docs/, so a merge across majors, such as 5.13 into 6.x, restores docs/ before committing:
#
#   git merge --no-commit 5.13
#   git restore --source=HEAD --staged --worktree -- docs
#   git commit --no-edit
#
# Usage: scripts/docs/check-merges.sh <range>, such as origin/6.x..HEAD
set -euo pipefail

range=${1:?usage: scripts/docs/check-merges.sh <range>}

major_of() {
    { git show "$1:src/Cms.php"; git show "$1:src/config/app.php"; } 2>/dev/null |
        sed -nE "s/.*VERSION = '([0-9]+)\\..*/\\1/p; s/.*'version' => '([0-9]+)\\..*/\\1/p" | head -1 || true
}

failed=0
for merge in $(git rev-list --merges "$range"); do
    target=$(major_of "$merge^1")
    for parent in $(git rev-list --no-walk --parents "$merge" | cut -d' ' -f3-); do
        source=$(major_of "$parent")
        if [ -n "$target" ] && [ -n "$source" ] && [ "$source" != "$target" ] &&
            ! git diff --quiet "$merge^1" "$merge" -- docs; then
            echo "$(git log -1 --format='%h %s' "$merge") changed docs/ with $source.x docs. Restore docs/ from the $target.x side." >&2
            failed=1
        fi
    done
done
exit $failed
