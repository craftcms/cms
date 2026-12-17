#!/usr/bin/env bash
# Helpers for the Craft CMS Canary workflows.
#
#   canary.sh base-release   Prints the Craft release the code is based on (`VERSION` in src/Cms.php).
#   canary.sh set-replace    Sets the replaced craftcms/cms and craftcms/cms-assets versions in composer.json to
#                            the base release, so plugins that require craftcms/cms install against canary.
#   canary.sh next-version   Prints the next canary version, <prefix>.<YYYYMMDD>.<n>, where the date is UTC and n
#                            starts at 1 each day. The prefix is the base release while it's a pre-release, such as
#                            6.0.0-beta.4. Composer allows four numeric parts at most, so once the base release is
#                            stable, such as 6.0.0, the prefix is the next minor's alpha, 6.1.0-alpha.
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
    if [[ $release == *-* ]]; then
      prefix=$release
    else
      IFS=. read -r major minor _ <<< "$release"
      prefix="$major.$((minor + 1)).0-alpha"
    fi
    date=$(date -u +%Y%m%d)
    last=$(git ls-remote --tags origin "refs/tags/$prefix.$date.*" \
      | sed -nE 's#.*\.[0-9]{8}\.([0-9]+)$#\1#p' \
      | sort -n | tail -1)
    echo "$prefix.$date.$((${last:-0} + 1))"
    ;;
  *)
    echo "Usage: $0 base-release|set-replace|next-version" >&2
    exit 1
    ;;
esac
