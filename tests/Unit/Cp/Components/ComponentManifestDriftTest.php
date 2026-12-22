<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Components\ComponentRegistry;
use CraftCms\Cms\Cp\Components\ViewComponent;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| CP component / web-component API drift detector
|--------------------------------------------------------------------------
|
| Keeps the PHP CP component builders (src/Cp/Components/*, mapped in
| ComponentRegistry) in sync with the web components' public attribute API, as
| extracted into the Custom Elements Manifest. Two independent guards:
|
| 1. CONVENTION (manifest-only): every web-component `@property` must declare an
|    explicit kebab-case `attribute:`. A multi-word `@property()` with no
|    explicit attribute silently observes a *lowercased* attribute
|    (`accessibleName` -> `accessiblename`), so a kebab server attribute
|    (`accessible-name`) is ignored — a real, invisible bug. This guard flags
|    that class for ALL manifest elements, needs no PHP counterpart, and is what
|    makes the manifest authoritative (attribute names == the real DOM names).
|
| 2. COVERAGE (PHP <-> manifest): for each registered builder, assert every WC
|    attribute is emitted by the PHP builder, matched by EXACT name (safe now
|    that guard #1 keeps the manifest authoritative). A tripwire tracks the known
|    unresolved gaps so closing one forces the list to be updated.
|
| SCOPING LIMITATION: coverage only covers builders registered in
| ComponentRegistry. Elements rendered by other means (e.g. `craft-action-menu`
| / `craft-chip` via MenuHtml / ElementHtml, which are not ViewComponents) are
| NOT coverage-checked — but the convention guard (#1) still covers them, since
| it walks the whole manifest.
|
| The manifest (packages/craftcms-ui/dist/custom-elements.json) is auto-generated
| by beforeAll() below. In CI an existing file is trusted, because laravel-ci.yml
| restores it from a content-keyed actions/cache (never stale by construction);
| everywhere else it is regenerated on every run so local edits to the web
| components can't be drift-checked against a stale manifest. Manual regen:
| cd packages/craftcms-ui && npm run build:manifest
| The checked-in ROOT packages/craftcms-ui/custom-elements.json is stale; do not use it.
| Fork PRs can't generate it in CI (no Font Awesome token), so on a cache miss
| laravel-ci.yml excludes this file's group.
*/

pest()->group('custom-elements-manifest');

/**
 * Path to the generated Custom Elements Manifest. Resolved relative to this
 * file (repo root is five levels up) rather than base_path(), because tests run
 * against the Testbench skeleton, not the repo root.
 */
function cpDriftManifestPath(): string
{
    return dirname(__FILE__, 5).'/packages/craftcms-ui/dist/custom-elements.json';
}

/** Decodes the manifest, failing loudly (with the regen command) if it is missing. */
function cpDriftManifest(): array
{
    $path = cpDriftManifestPath();

    if (! is_file($path)) {
        throw new RuntimeException(sprintf(
            "Custom Elements Manifest not found at %s.\n".
            'Generate it with:  cd packages/craftcms-ui && npm run build:manifest',
            $path,
        ));
    }

    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

/** camelCase -> kebab-case (`accessibleName` -> `accessible-name`). */
function cpDriftKebab(string $name): string
{
    return strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $name));
}

/**
 * tagName => [attribute names], straight from the manifest. Post-convention, an
 * attribute name is the real observed DOM attribute (explicit kebab or a
 * genuinely lowercase single word), so these compare exactly against the PHP
 * builders' emitted attribute names.
 *
 * @return array<string, list<string>>
 */
function cpDriftManifestAttributes(): array
{
    $byTag = [];

    foreach (cpDriftManifest()['modules'] ?? [] as $module) {
        foreach ($module['declarations'] ?? [] as $declaration) {
            $tag = $declaration['tagName'] ?? null;

            if ($tag === null) {
                continue;
            }

            $byTag[$tag] = array_values(array_map(
                static fn (array $attr): string => $attr['name'],
                $declaration['attributes'] ?? [],
            ));
        }
    }

    return $byTag;
}

/**
 * The convention violations: manifest attributes whose name is camelCase AND
 * equals the property (`fieldName`) — meaning the `@property` set no explicit
 * `attribute:`, so Lit will lowercase the observed attribute. Walks EVERY tagged
 * element in the manifest, not just the registered builders.
 *
 * @return list<array{tag: string, attr: string, kebab: string}>
 */
function cpDriftCamelCaseImplicitAttributes(): array
{
    $risky = [];

    foreach (cpDriftManifest()['modules'] ?? [] as $module) {
        foreach ($module['declarations'] ?? [] as $declaration) {
            $tag = $declaration['tagName'] ?? null;

            if ($tag === null) {
                continue;
            }

            foreach ($declaration['attributes'] ?? [] as $attr) {
                $name = $attr['name'] ?? '';

                if ($name === ($attr['fieldName'] ?? null) && preg_match('/[A-Z]/', $name)) {
                    $risky[] = ['tag' => $tag, 'attr' => $name, 'kebab' => cpDriftKebab($name)];
                }
            }
        }
    }

    return $risky;
}

/**
 * The registry's name => class map. Read via reflection so the test is driven
 * by the actual registered set (and any additions to it), not a hardcoded list.
 *
 * @return array<string, class-string<ViewComponent>>
 */
function cpDriftRegistryMap(): array
{
    $registry = app(ComponentRegistry::class);
    $property = new ReflectionProperty(ComponentRegistry::class, 'components');

    return $property->getValue($registry);
}

/** Reflects a protected method's return value off a fresh builder instance. */
function cpDriftInvokeProtected(ViewComponent $component, string $method): mixed
{
    $reflection = new ReflectionMethod($component, $method);

    return $reflection->invoke($component);
}

/*
|--------------------------------------------------------------------------
| Allowlists — the spec of intentional differences
|--------------------------------------------------------------------------
*/

/**
 * WC attributes intentionally NOT emitted by the PHP builder because they are
 * internal / reflected-state rather than a public server-set input.
 *
 * Keyed by tagName; values are manifest attribute names (exact).
 *
 * Currently EMPTY: none of the covered elements expose a WC attribute that is
 * purely internal reflected state and absent from PHP. The one set of WC-only
 * attributes that exists (craft-button `rel`/`download`) is a genuine gap, not
 * internal state, so it is tracked separately in cpDriftKnownGaps().
 *
 * @return array<string, list<string>>
 */
function cpDriftWcOnlyAllowlist(): array
{
    return [
        // Inherited from <craft-popover>. `without-invoker-aria` is for a
        // consumer whose invoker is a positioning anchor rather than the
        // control, which only client-side composition can know. `opened` is
        // runtime state, and `manual` would stop a menu opening on click.
        'craft-action-menu' => ['without-invoker-aria', 'open', 'manual'],
        // <craft-radio-group> sets these on its radios to draw them as buttons
        // or cards, from its own `appearance`.
        'craft-radio' => ['data-button', 'data-card'],
        // The reveal toggle owns `type`, switching it between password and
        // text, so the server leaves it to the component.
        'craft-input-password' => ['type'],
        // How far a textarea grows before it scrolls is a client-side limit;
        // server-rendered textareas use the default.
        'craft-textarea' => ['max-rows'],
        // `opened` and `focused` are runtime state. `invalid` follows a
        // validation response, which the client renders.
        'craft-combobox' => ['invalid', 'open'],
        // The server checks the selected option rather than setting `value`.
        // `opened` is runtime state, and the builder has no required or
        // invalid state to pass on.
        'craft-select-rich' => ['required', 'invalid', 'open', 'value'],
    ];
}

/**
 * Genuine, currently-UNRESOLVED coverage drift: WC attributes that are real
 * public inputs the PHP builder does not yet emit. Deliberately NOT waved
 * through the allowlist — surfacing them is the point. A tripwire test guards
 * that they still exist, so closing a gap forces this list to be updated.
 *
 * Keyed by tagName; values are manifest attribute names (exact).
 *
 * @return array<string, list<string>>
 */
function cpDriftKnownGaps(): array
{
    return [
        // <craft-button> accepts `rel` and `download` (link-mode companions to
        // href/target), but Button::hostAttributes() emits neither. Either add
        // them to Button, or (if intentionally unsupported server-side) move them
        // to cpDriftWcOnlyAllowlist() with a rationale.
        'craft-button' => ['rel', 'download'],
    ];
}

/**
 * Builds the full coverage analysis, one row per registry entry. All comparisons
 * are EXACT — the convention guard keeps manifest attribute names authoritative.
 *
 * @return array<string, array{
 *     name: string, class: class-string<ViewComponent>, tag: string,
 *     tagInManifest: bool, error: ?string,
 *     wcAttrs: list<string>, phpKeys: list<string>,
 *     uncovered: list<string>, knownGaps: list<string>,
 * }>
 */
function cpDriftAnalyze(): array
{
    $manifest = cpDriftManifestAttributes();
    $wcAllow = cpDriftWcOnlyAllowlist();
    $knownGaps = cpDriftKnownGaps();

    $rows = [];

    foreach (cpDriftRegistryMap() as $name => $class) {
        $row = [
            'name' => $name,
            'class' => $class,
            'tag' => '',
            'tagInManifest' => false,
            'error' => null,
            'wcAttrs' => [],
            'phpKeys' => [],
            'uncovered' => [],
            'knownGaps' => [],
        ];

        try {
            $component = $class::make();
            $tag = (string) cpDriftInvokeProtected($component, 'tagName');
            $phpKeys = array_keys((array) cpDriftInvokeProtected($component, 'hostAttributes'));

            $row['tag'] = $tag;
            $row['phpKeys'] = $phpKeys;
            $row['tagInManifest'] = array_key_exists($tag, $manifest);
            $row['wcAttrs'] = $manifest[$tag] ?? [];

            $allow = $wcAllow[$tag] ?? [];
            $gaps = $knownGaps[$tag] ?? [];

            // WC attrs the PHP builder does not cover (exact), minus the
            // intentional internal-state allowlist. Split into known (tracked)
            // gaps and any NEW, undocumented drift.
            foreach ($row['wcAttrs'] as $attr) {
                if (in_array($attr, $phpKeys, true)) {
                    continue;
                }
                if (in_array($attr, $allow, true)) {
                    continue;
                }
                if (in_array($attr, $gaps, true)) {
                    $row['knownGaps'][] = $attr;
                } else {
                    $row['uncovered'][] = $attr;
                }
            }
        } catch (Throwable $e) {
            $row['error'] = $e::class.': '.$e->getMessage();
        }

        $rows[$name] = $row;
    }

    return $rows;
}

beforeAll(function () {
    // In CI an existing manifest was restored by a content-keyed actions/cache
    // step (see laravel-ci.yml), so it can't be stale — trust it. Locally,
    // regenerate unconditionally: a stale manifest silently drift-checks
    // against an outdated attribute API.
    if (getenv('CI') !== false && is_file(cpDriftManifestPath())) {
        return;
    }

    // The pinned npx invocation matches the package's @custom-elements-manifest/analyzer
    // devDependency and needs neither node_modules nor an npm install, so it
    // also works in fresh worktrees (and as a CI cache-miss fallback).
    $process = Process::fromShellCommandline(
        'npx --yes @custom-elements-manifest/analyzer@0.11.0 analyze',
        dirname(__FILE__, 5).'/packages/craftcms-ui',
        timeout: 300,
    );
    $process->run();

    expect($process->isSuccessful() && is_file(cpDriftManifestPath()))->toBeTrue(
        "Failed to generate the Custom Elements Manifest:\n"
        .trim($process->getErrorOutput()."\n".$process->getOutput())
        ."\nGenerate it manually with:  cd packages/craftcms-ui && npm run build:manifest",
    );
});

it('has a manifest with the expected tagged-element count', function () {
    // Sanity check we loaded the real (dist) manifest, not the stale root stub.
    expect(count(cpDriftManifestAttributes()))->toBeGreaterThan(40);
});

describe('convention: every @property declares an explicit attribute', function () {
    it('has no camelCase property silently observed as a lowercased attribute', function () {
        $risky = cpDriftCamelCaseImplicitAttributes();

        $detail = implode("\n  ", array_map(
            static fn (array $r): string => "<{$r['tag']}> {$r['attr']}  →  add  attribute: '{$r['kebab']}'",
            $risky,
        ));

        expect($risky)->toBe([], sprintf(
            '%d web-component propert%s a camelCase name and no explicit `attribute:` option, so Lit '.
            'observes a *lowercased* attribute (e.g. accessibleName → accessiblename) — a kebab-case '.
            'server-emitted attribute (accessible-name) is then silently ignored. Declare an explicit '.
            "kebab attribute on each:\n  %s",
            count($risky),
            count($risky) === 1 ? 'y has' : 'ies have',
            $detail,
        ));
    });
});

describe('coverage: every WC attribute is emitted by the PHP builder', function () {
    it('covers all public WC attributes for each registered component', function (string $name) {
        $row = cpDriftAnalyze()[$name];

        expect($row['error'])->toBeNull("Builder for \"$name\" threw while reflecting: {$row['error']}");

        if (! $row['tagInManifest']) {
            // The builder's tag is not a manifest custom element (e.g.
            // checkbox-select => <fieldset>). Nothing to compare against; this is
            // reported as structural friction, not a coverage failure.
            expect($row['wcAttrs'])->toBe([]);

            return;
        }

        expect($row['uncovered'])->toBe(
            [],
            sprintf(
                'UNDOCUMENTED DRIFT: <%s> declares attribute(s) [%s] that %s does not emit and that '.
                'are not in the internal-state allowlist or the known-gaps list. Add them to the '.
                'builder, or (if intentional) to cpDriftWcOnlyAllowlist()/cpDriftKnownGaps().',
                $row['tag'],
                implode(', ', $row['uncovered']),
                $row['class'],
            ),
        );
    })->with(array_keys(cpDriftRegistryMap()));
});

describe('known unresolved gaps (tripwire)', function () {
    it('confirms documented WC-only gaps still exist (fails when a gap is closed)', function () {
        $rows = cpDriftAnalyze();

        foreach (cpDriftKnownGaps() as $tag => $attrs) {
            $row = collect($rows)->firstWhere('tag', $tag);

            expect($row)->not->toBeNull("No registered builder renders <$tag>; stale known-gap entry?");

            foreach ($attrs as $attr) {
                // Still declared by the WC…
                expect(in_array($attr, $row['wcAttrs'], true))->toBeTrue(
                    "Known-gap attribute \"$attr\" is no longer declared by <$tag>; remove it from cpDriftKnownGaps().",
                );

                // …and still absent from the PHP builder. If this fails, the gap
                // was fixed — great! Remove the entry from cpDriftKnownGaps().
                expect(in_array($attr, $row['phpKeys'], true))->toBeFalse(
                    "Known-gap attribute \"$attr\" is now emitted by the <$tag> builder — the drift is resolved. ".
                    'Remove it from cpDriftKnownGaps() so this tripwire stays meaningful.',
                );
            }
        }
    });
});
