#!/usr/bin/env bash
# Helpers for the Craft CMS Canary workflows. See .github/README.md.
#
#   canary.sh version [previous]  Prints the build's version, <prefix>-<YYYYMMDD>.<n>. The prefix is the base release
#                                 (`VERSION` in src/Cms.php) while it's a pre-release, such as 6.0.0-beta.4, and the
#                                 next minor's alpha once it's stable, such as 6.1.0-alpha after 6.0.0. The date is
#                                 UTC, and n follows the previous build's version on the same day, otherwise 1.
#   canary.sh alias               Prints the branch alias for craftcms/cms and craftcms/yii2-adapter, such as
#                                 6.0.999.x-dev, which satisfies ^6.0 without colliding with a real 6.0 branch.
#   canary.sh build <version>     Turns the checkout into a build: sets Cms::CANARY_VERSION, bundles the built assets
#                                 in place of craftcms/cms-assets, and sets the branch aliases.
set -euo pipefail

cd "$(dirname "$0")/../.."

base_release() {
  sed -n "s/.*const string VERSION = '\([^']*\)'.*/\1/p" src/Cms.php
}

# The release whose code canary builds lead up to: the base while it's a pre-release, otherwise the next minor
target() {
  local release
  release=$(base_release)
  if [[ $release == *-* ]]; then
    echo "$release"
  else
    IFS=. read -r major minor _ <<< "$release"
    echo "$major.$((minor + 1)).0-alpha"
  fi
}

case "${1:-}" in
  version)
    prefix="$(target)-$(date -u +%Y%m%d)"
    previous=${2:-}
    if [[ $previous == "$prefix".* ]]; then
      echo "$prefix.$((${previous##*.} + 1))"
    else
      echo "$prefix.1"
    fi
    ;;
  alias)
    IFS=.- read -r major minor _ <<< "$(target)"
    echo "$major.$minor.999.x-dev"
    ;;
  build)
    version=${2:?Usage: $0 build <version>}
    alias=$("$0" alias)

    sed -i -E "s/(const string CANARY_VERSION = ).*;/\1'$version';/" src/Cms.php
    grep -q "const string CANARY_VERSION = '$version';" src/Cms.php

    # The build carries its own assets, so it replaces craftcms/cms-assets rather than requiring it
    jq --arg alias "$alias" '
      del(.require["craftcms/cms-assets"])
      | .replace["craftcms/cms-assets"] = "self.version"
      | .extra["branch-alias"]["dev-6.x-canary"] = $alias
    ' composer.json > composer.json.tmp
    mv composer.json.tmp composer.json
    # Dist archives skip export-ignored paths, which would leave the assets out
    sed -i '\#^/cms-assets export-ignore$#d' .gitattributes

    # The adapter's releases require craftcms/cms at their own version, so its canary branch needs the same alias
    jq --arg alias "$alias" '.extra["branch-alias"]["dev-6.x-canary"] = $alias' \
      yii2-adapter/composer.json > yii2-adapter/composer.json.tmp
    mv yii2-adapter/composer.json.tmp yii2-adapter/composer.json
    ;;
  *)
    echo "Usage: $0 version [previous]|alias|build <version>" >&2
    exit 1
    ;;
esac
