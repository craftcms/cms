#!/usr/bin/env bash
# Lists craftcms/docs commits that changed a major's docset but haven't been pulled into a craftcms/cms commit yet.
#
# Usage: scripts/docs/unpulled.sh <major> [<rev>]
#
# <rev> defaults to HEAD. Pulled commits carry a `Docs-Commit: docs/<major>.x@<sha>` trailer naming the docset and the
# craftcms/docs commit they came from, so everything on craftcms/docs main's first-parent line after the newest one for
# this docset that changed docs/<major>.x/ is unpulled. Naming the docset keeps another major's pulls, which arrive
# through merges forward, from counting. Release syncs, which carry a `Cms-Tag:` trailer, came from craftcms/cms and are skipped.
#
# Prints one `<sha> <subject>` line per unpulled commit, oldest first. Exits with 0 when there are none, 1 when there are
# some, and 2 when <rev> has no pulled docs (its docset hasn't been imported).
#
# Set DOCS_GIT_DIR to an existing craftcms/docs clone with an up-to-date `main` branch to skip cloning one.
set -euo pipefail

major=${1:?usage: scripts/docs/unpulled.sh <major> [<rev>]}
rev=${2:-HEAD}

base=$(git log -1 --format=%B --grep="^Docs-Commit: docs/$major\.x@" "$rev" | sed -n "s|^Docs-Commit: docs/$major\.x@||p" | tail -1)
if [ -z "$base" ]; then
    echo "$rev has no pulled $major.x docs." >&2
    exit 2
fi

if [ -z "${DOCS_GIT_DIR:-}" ]; then
    DOCS_GIT_DIR=$(mktemp -d)
    trap 'rm -rf "$DOCS_GIT_DIR"' EXIT
    git clone -q --bare --filter=blob:none --single-branch --branch main https://github.com/craftcms/docs.git "$DOCS_GIT_DIR"
fi
if [ -d "$DOCS_GIT_DIR/.git" ]; then
    DOCS_GIT_DIR=$DOCS_GIT_DIR/.git
fi
docs() { git --git-dir="$DOCS_GIT_DIR" "$@"; }

if ! docs merge-base --is-ancestor "$base" main; then
    echo "craftcms/docs main doesn't contain $base, the last commit $rev pulled." >&2
    exit 2
fi

found=0
for sha in $(docs rev-list --reverse --first-parent "$base..main"); do
    # Compares trees only, so a blobless clone doesn't download any files
    if docs diff-tree -r --quiet "$sha^1" "$sha" -- "docs/$major.x" || docs log --format=%B "$sha^1..$sha" | grep -q '^Cms-Tag: '; then
        continue
    fi
    docs log -1 --format='%H %s' "$sha"
    found=1
done
exit $found
