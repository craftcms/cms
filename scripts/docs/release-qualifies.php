<?php

declare(strict_types=1);

/**
 * Decides whether a release's docs should replace its major's docset in craftcms/docs.
 *
 * Usage: git ls-remote --tags --refs origin 'refs/tags/6.*' | php scripts/docs/release-qualifies.php 6.0.0-beta.5
 *
 * Reads the major's tags from stdin, as `git ls-remote` output or one tag per line, and exits with 0 when the tag's
 * stability is the best its major has released (alpha < beta < RC < stable) and no tag at that stability is a higher
 * version. Exits with 1 when it doesn't qualify, and 2 when the tag isn't a version.
 */
const STABILITIES = ['alpha' => 0, 'beta' => 1, 'rc' => 2, 'stable' => 3];
const VERSION_PATTERN = '/^(\d+)\.\d+\.\d+(?:\.\d+)?(?:-(alpha|beta|RC)\.?\d+)?$/i';

/**
 * @return array{major: string, stability: string}|null
 */
function parseVersion(string $version): ?array
{
    if (preg_match(VERSION_PATTERN, $version, $match) !== 1) {
        return null;
    }

    return ['major' => $match[1], 'stability' => strtolower($match[2] ?? '') ?: 'stable'];
}

$tag = $argv[1] ?? '';
$release = parseVersion($tag);
if ($release === null) {
    fwrite(STDERR, "$tag isn't a release version.\n");
    exit(2);
}

$tags = [$tag];
foreach (preg_split('/\R/', stream_get_contents(STDIN)) as $line) {
    $other = preg_replace('#^.*refs/tags/#', '', trim($line));
    if ((parseVersion($other)['major'] ?? null) === $release['major']) {
        $tags[] = $other;
    }
}

$best = max(array_map(fn (string $other) => STABILITIES[parseVersion($other)['stability']], $tags));
if (STABILITIES[$release['stability']] < $best) {
    echo "$tag doesn't sync: {$release['major']}.x has a release with a higher stability than {$release['stability']}.\n";
    exit(1);
}

foreach ($tags as $other) {
    if (parseVersion($other)['stability'] === $release['stability'] && version_compare($other, $tag, '>')) {
        echo "$tag doesn't sync: $other is newer.\n";
        exit(1);
    }
}

echo "$tag syncs.\n";
