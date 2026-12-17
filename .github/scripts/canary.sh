#!/usr/bin/env bash
# Helpers for the Craft CMS Canary workflows.
#
#   canary.sh base-release   Prints the Craft release the code is based on (`VERSION` in src/Cms.php).
#   canary.sh set-replace    Sets the replaced craftcms/cms and craftcms/cms-assets versions in composer.json to
#                            the base release, so plugins that require craftcms/cms install against canary.
#   canary.sh next-version   Prints the next canary version: <base>-alpha.<YYYYMMDD>.<n>, where the date is UTC and
#                            n starts at 1 each day. Composer has no "canary" stability, so canaries are alphas of
#                            the craftcms/cms-canary package.
set -euo pipefail

base_release() {
  sed -n "s/.*const string VERSION = '\([^']*\)'.*/\1/p" src/Cms.php
}

case "${1:-}" in
  base-release)
    base_release
    ;;
  set-replace)
    release=$(base_release)
    sed -i -E "s#(\"craftcms/cms(-assets)?\": )\"[^\"]+\"#\1\"$release\"#" composer.json
    # Only the replace map should name these packages with a version
    test "$(grep -cE "\"craftcms/cms(-assets)?\": \"$release\"" composer.json)" -eq 2
    ;;
  next-version)
    release=$(base_release)
    base=${release%%-*}
    date=$(date -u +%Y%m%d)
    last=$(git ls-remote --tags origin "refs/tags/$base-alpha.$date.*" \
      | sed -nE 's#.*/[^/]+-alpha\.[0-9]{8}\.([0-9]+)$#\1#p' \
      | sort -n | tail -1)
    echo "$base-alpha.$date.$((${last:-0} + 1))"
    ;;
  *)
    echo "Usage: $0 base-release|set-replace|next-version" >&2
    exit 1
    ;;
esac
