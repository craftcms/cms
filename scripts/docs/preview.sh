#!/usr/bin/env bash
# Previews docs/ inside craftcms/docs, which holds the theme and the other docsets, at http://localhost:8080/docs/.
#
# Usage: scripts/docs/preview.sh [dev|build]
#
# `dev` (the default) runs the VuePress dev server with docs/ linked in as docs/<major>.x/, so edits show up as you save.
# `build` copies docs/ in and runs craftcms/docs' textlint and production build, the way CI checks pull requests.
#
# craftcms/docs is cloned into .docs-preview/, and updated on each run. It runs VuePress 1, which needs Node 16.
# Set DOCS_REF to preview against a craftcms/docs branch other than main.
set -euo pipefail

mode=${1:-dev}
cd "$(dirname "$0")/../.."
root=$PWD
# The major comes from src/Cms.php on 6.x and later, and src/config/app.php before that
major=$({ sed -nE "s/.*VERSION = '([0-9]+)\..*/\1/p" src/Cms.php; sed -nE "s/.*'version' => '([0-9]+)\..*/\1/p" src/config/app.php; } 2>/dev/null | head -1 || true)
ref=${DOCS_REF:-main}
clone=.docs-preview

if [ ! -d "$clone/.git" ]; then
    git clone -q --filter=blob:none https://github.com/craftcms/docs.git "$clone"
fi
git -C "$clone" fetch -q origin "$ref"
git -C "$clone" checkout -q -f FETCH_HEAD
git -C "$clone" clean -q -fdx -e node_modules

rm -rf "${clone:?}/docs/$major.x"
if [ "$mode" = build ]; then
    cp -R docs "$clone/docs/$major.x"
else
    ln -s "$root/docs" "$clone/docs/$major.x"
fi

cd "$clone"
# browserslist would otherwise find craftcms/cms's own config in a folder above the clone
export BROWSERSLIST=defaults
npm ci --no-audit --no-fund --loglevel=error
case "$mode" in
    dev) npm run docs:dev ;;
    build) npx textlint "docs/$major.x/**" && npm run docs:build ;;
    *) echo "usage: scripts/docs/preview.sh [dev|build]" >&2 && exit 2 ;;
esac
