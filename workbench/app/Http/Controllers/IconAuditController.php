<?php

declare(strict_types=1);

namespace Workbench\App\Http\Controllers;

use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use ReflectionClassConstant;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Workbench\App\IconAudit\Concepts;

use function Orchestra\Testbench\package_path;

/**
 * Every place a concept shows an icon, with the icon read from source so the
 * page reflects edits on reload.
 */
class IconAuditController
{
    /** Quoted words on an icon line that are never the icon itself. */
    private const array NOT_ICONS = ['success', 'error', 'notice', 'icon', 'name', 'prefix', 'suffix', 'slot', 'small', 'plain', 'primary', 'danger', 'warning', 'label', 'select', 'true', 'false', 'draft', 'type'];

    public function __invoke(string $concept): CpScreenResponse
    {
        $data = Concepts::all()[$concept];

        $groups = array_map(fn (array $group) => [
            ...$group,
            'expectIcon' => $this->drawable($group['expect']),
            'rows' => array_map(function (array $row) use ($concept) {
                $row = $this->flagUnprefixed([...$row, ...$this->locate($row), ...$this->inherited($row)]);
                $shot = Str::slug($row['label']);

                return [
                    ...$row,
                    'drawIcon' => $row['resolved'] ? $this->drawable($row['resolved']) : null,
                    'shot' => is_file($this->shotPath($concept, $shot)) ? Url::cpUrl("workbench/icon-audit/shot/{$concept}/{$shot}") : null,
                ];
            }, $group['rows']),
        ], $data['groups']);

        return new CpScreenResponse()
            ->title("Icon Audit: {$data['title']}")
            ->addCrumb('Workbench', 'workbench/icon-audit')
            ->subnav(collect(Concepts::all())
                ->map(fn (array $c, string $slug) => new NavItem()
                    ->label($c['title'])
                    ->href(Url::cpUrl("workbench/icon-audit/{$slug}"))
                    ->selected($slug === $concept))
                ->values()
                ->all())
            ->inertiaPage('workbench/IconAudit', [
                'concept' => $concept,
                'summary' => $data['summary'],
                'demos' => $data['demos'],
                'groups' => $groups,
            ]);
    }

    public function shot(string $concept, string $shot): BinaryFileResponse
    {
        $path = $this->shotPath($concept, $shot);
        abort_unless(is_file($path), 404);

        return response()->file($path);
    }

    /** Screenshots are named for their row's label. */
    private function shotPath(string $concept, string $shot): string
    {
        return package_path("workbench/resources/icon-shots/{$concept}/{$shot}.png");
    }

    public function flash(string $type): RedirectResponse
    {
        match ($type) {
            'success' => Flash::success('Saved. (Server flash)'),
            'error' => Flash::error('Couldn’t save. (Server flash)'),
            default => Flash::notice('Heads up. (Server flash)'),
        };

        return back();
    }

    /**
     * Where the row takes the icon its component supplies, show that one.
     *
     * @return array{icon?: ?string, resolved?: ?string, via?: string}
     */
    private function inherited(array $row): array
    {
        if (! isset($row['iconFrom'])) {
            return [];
        }

        $icon = $this->locate($row['iconFrom']);

        return ['icon' => $icon['icon'], 'resolved' => $icon['resolved'], 'via' => $row['iconFrom']['via']];
    }

    /**
     * The browser resolves icon names without Craft's custom icon list, so it
     * only finds a custom icon by its `custom-icons/` name. PHP adds the prefix
     * itself, as do notifications, which fetch their icon from the server.
     */
    private function flagUnprefixed(array $row): array
    {
        $icon = $row['icon'] ?? null;
        $clientSide = preg_match('#^(resources/js|packages/craftcms-ui/src)/#', $row['file']) && ! ($row['server'] ?? false);

        if (! $clientSide || ! $icon || str_contains($icon, '/') || ($row['via'] ?? null)) {
            return $row;
        }

        $dir = package_path('cms-assets/resources/icons');
        $resolved = $this->resolve($icon);

        if (! is_file("{$dir}/solid/{$resolved}.svg") && is_file("{$dir}/custom-icons/{$resolved}.svg")) {
            $row['problem'] = "Renders blank: write custom-icons/{$resolved}";
        }

        return $row;
    }

    /** @return array{icon: ?string, resolved: ?string, line: ?int} */
    private function locate(array $row): array
    {
        $lines = @file(package_path($row['file']), FILE_IGNORE_NEW_LINES) ?: [];
        $matches = array_keys(array_filter($lines, fn (string $line) => str_contains($line, $row['anchor'])));
        $anchor = $matches[($row['occurrence'] ?? 1) - 1] ?? null;

        if ($anchor === null) {
            return ['icon' => null, 'resolved' => null, 'line' => null];
        }

        if (isset($row['offset'])) {
            $i = $anchor + $row['offset'];
            $icon = $this->iconsOn($lines[$i] ?? '')[0] ?? null;

            return ['icon' => $icon, 'resolved' => $icon ? $this->resolve($icon) : null, 'line' => $i + 1];
        }

        $step = ($row['before'] ?? false) ? -1 : 1;

        for ($i = $anchor, $n = 0; $n <= 14 && isset($lines[$i]); $i += $step, $n++) {
            // Only consider lines that set an icon, unless the row says the anchor line names it.
            $onAnchor = $n === 0 && ($row['onAnchor'] ?? false);

            if (! $onAnchor && ! preg_match('/icon|name|return/i', $lines[$i])) {
                continue;
            }

            $icon = $this->iconsOn($lines[$i])[($row['pick'] ?? 1) - 1] ?? null;

            if ($icon !== null) {
                return ['icon' => $icon, 'resolved' => $this->resolve($icon), 'line' => $i + 1];
            }
        }

        return ['icon' => null, 'resolved' => null, 'line' => $anchor + 1];
    }

    /** @return list<string> */
    private function iconsOn(string $line): array
    {
        preg_match_all('/[\'"]([a-z][a-z0-9-]*(?:\/[a-z0-9-]+)?)[\'"]|Icons::(earth)\(\)/', $line, $matches);

        return array_values(array_filter(
            array_map(fn (string $quoted, string $earth) => $earth !== '' ? 'world' : $quoted, $matches[1], $matches[2]),
            fn (string $name) => ! in_array($name, self::NOT_ICONS, true) && $this->exists($this->resolve($name)),
        ));
    }

    /** The name the browser can draw: custom icons need their folder. */
    private function drawable(string $resolved): string
    {
        $dir = package_path('cms-assets/resources/icons');

        return ! str_contains($resolved, '/') && ! is_file("{$dir}/solid/{$resolved}.svg") && is_file("{$dir}/custom-icons/{$resolved}.svg")
            ? "custom-icons/{$resolved}"
            : $resolved;
    }

    private function resolve(string $name): string
    {
        static $legacy;
        $legacy ??= new ReflectionClassConstant(Icons::class, 'LEGACY_ICON_MAP')->getValue();

        return $legacy[$name] ?? preg_replace('#^(custom-icons|light|regular|solid)/#', '', $name);
    }

    private function exists(string $name): bool
    {
        $dir = package_path('cms-assets/resources/icons');

        if (str_contains($name, '/')) {
            return is_file("{$dir}/{$name}.svg");
        }

        return in_array($name, ['world', 'earth'], true)
            || is_file("{$dir}/light/{$name}.svg")
            || is_file("{$dir}/custom-icons/{$name}.svg");
    }
}
