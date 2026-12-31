#!/usr/bin/env bash
# Helpers for the Craft CMS Canary workflows. See .github/README.md.
#
#   canary.sh version             Prints the build's version, <base>+<YYYYMMDD>.<commit>: the base release (`VERSION`
#                                 in src/Cms.php), the UTC date, and the short hash of the checked-out source commit.
#   canary.sh alias               Prints the branch alias for craftcms/cms and craftcms/yii2-adapter, such as
#                                 6.0.999.x-dev, which satisfies ^6.0 without colliding with a real 6.0 branch. Once
#                                 the base release is stable, it's the next minor's, such as 6.1.999.x-dev after
#                                 6.0.0, so plugins that require the release Canary leads up to install.
#   canary.sh build <version>     Turns the checkout into a build: sets Cms::CANARY_VERSION, bundles the built assets
#                                 in place of craftcms/cms-assets, sets the branch aliases, and updates composer.lock
#                                 to match.
set -euo pipefail

cd "$(dirname "$0")/../.."

base_release() {
  sed -n "s/.*const string VERSION = '\([^']*\)'.*/\1/p" src/Cms.php
}

# The release Canary builds lead up to: the base while it's a pre-release, otherwise the next minor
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
    echo "$(base_release)+$(date -u +%Y%m%d).$(git rev-parse HEAD | cut -c1-7)"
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

    # Keep the lock in step, so a checkout of the build can still run `composer install`. Updating only
    # craftcms/cms-assets drops it from the lock and leaves every other package where it was.
    composer update craftcms/cms-assets --no-install --no-scripts --no-plugins --no-interaction --quiet
    ;;
  *)
    echo "Usage: $0 version|alias|build <version>" >&2
    exit 1
    ;;
esac
