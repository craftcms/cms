<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\LooseEnds;

use Composer\InstalledVersions;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Singleton;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;
use Twig\Template as TwigTemplate;

/**
 * Decides whether code belongs to the project, as opposed to Craft, the adapter, a framework, or an installed package.
 *
 * The Yii2 Loose Ends utility reports project code, along with the runtime usage of plugins installed from a local path,
 * such as a Composer `path` repository, since those are developed alongside the project. Anything that belongs to
 * another plugin or Composer package is left out, because the fix is a package update rather than work in the project.
 *
 * @internal
 */
#[Singleton]
class CodeOwnership
{
    /**
     * Composer packages whose frames are skipped when looking for the code that triggered a compatibility path,
     * because they only pass calls through.
     */
    private const array PASS_THROUGH_PACKAGES = [
        'craftcms/cms',
        'craftcms/yii2-adapter',
        'laravel/framework',
        'twig/twig',
        'yiisoft/',
        'symfony/',
        'composer/',
    ];

    /** @var array<string, string>|null Package install paths, keyed by path, with package names as values. */
    private ?array $packagePaths = null;

    private ?string $basePath = null;

    /** @var list<string>|null */
    private ?array $passThroughPaths = null;

    /** @var array<string, string>|null Handles of plugins installed from a local path, keyed by package name. */
    private ?array $localPlugins = null;

    /**
     * Finds the project or local plugin file and line that triggered a compatibility path, and the plugin’s handle if
     * it was a plugin installed from a local path.
     *
     * Returns `null` when the call came from any other plugin or package, or from nowhere in the project.
     *
     * @param list<array<string, mixed>> $frames `debug_backtrace()` frames, with objects
     * @return array{0: string, 1: int|null, 2: string|null}|null
     */
    public function origin(array $frames): ?array
    {
        foreach ($frames as $i => $frame) {
            $file = $frame['file'] ?? null;

            if (!is_string($file) || $file === '') {
                continue;
            }

            $line = isset($frame['line']) ? (int)$frame['line'] : null;
            $template = $this->templateForFrame($frames, $i, $file);

            if ($template !== null) {
                $path = $template->getSourceContext()->getPath();

                if ($path === '') {
                    continue;
                }

                // A template is where the call was written, so it decides ownership, even when it’s Craft’s or the
                // adapter’s own. Scanning past it would reach whatever rendered it, such as the front controller.
                return $this->fileOrigin($path, $this->templateLine($template, $line));
            }

            if ($this->isPassThrough($file)) {
                continue;
            }

            return $this->fileOrigin($file, $line);
        }

        return null;
    }

    /**
     * Returns a file and line, with the handle of the plugin it belongs to, if the file belongs to the project or to a
     * plugin installed from a local path.
     *
     * @return array{0: string, 1: int|null, 2: string|null}|null
     */
    public function fileOrigin(string $file, ?int $line): ?array
    {
        if ($this->isProjectFile($file)) {
            return [$file, $line, null];
        }

        $plugin = $this->localPluginForFile($file);

        return $plugin !== null ? [$file, $line, $plugin] : null;
    }

    /**
     * Returns whether a file belongs to the project rather than to Craft, the adapter, or an installed package.
     */
    public function isProjectFile(string $file): bool
    {
        $file = $this->normalize($file);
        $basePath = $this->basePath();

        if (!str_starts_with($file, $basePath . '/')) {
            return false;
        }

        if ($this->isPassThrough($file)) {
            return false;
        }

        return $this->packageForFile($file) === null;
    }

    /**
     * Returns the name of the installed package a file belongs to, other than the root package.
     */
    public function packageForFile(string $file): ?string
    {
        $file = $this->normalize($file);

        foreach ($this->packagePaths() as $path => $name) {
            if (str_starts_with($file, $path . '/')) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Returns the handle of the plugin a file belongs to, if the plugin is installed from a local path, such as a
     * Composer `path` repository, rather than downloaded into `vendor/`.
     */
    public function localPluginForFile(string $file): ?string
    {
        $package = $this->packageForFile($file);

        return $package !== null ? ($this->localPlugins()[$package] ?? null) : null;
    }

    /**
     * Returns the packages Composer installed, as listed in `vendor/composer/installed.json`.
     *
     * @return list<array<string, mixed>>
     */
    public function installedPackages(): array
    {
        $installedJson = dirname(new ReflectionClass(InstalledVersions::class)->getFileName()) . '/installed.json';

        if (!is_file($installedJson)) {
            return [];
        }

        try {
            $installed = Json::decodeFromFile($installedJson);
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter($installed['packages'] ?? $installed, is_array(...)));
    }

    /**
     * Returns where a callable is defined.
     *
     * @return array{0: string, 1: int|null}|null
     */
    public function callableLocation(mixed $callable): ?array
    {
        try {
            if (is_string($callable) && str_contains($callable, '::')) {
                $callable = explode('::', $callable, 2);
            }

            $reflection = match (true) {
                is_array($callable) && count($callable) === 2 => new ReflectionMethod($callable[0], $callable[1]),
                is_string($callable) || $callable instanceof \Closure => new ReflectionFunction($callable),
                is_object($callable) && method_exists($callable, '__invoke') => new ReflectionMethod($callable, '__invoke'),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }

        $file = $reflection?->getFileName();

        return is_string($file) ? [$file, $reflection->getStartLine() ?: null] : null;
    }

    /**
     * Returns a file path relative to the installed package it belongs to, or else to the project root, for display.
     */
    public function relativePath(string $file): string
    {
        $file = $this->normalize($file);

        foreach ([...array_keys($this->packagePaths()), $this->basePath()] as $root) {
            if (str_starts_with($file, $root . '/')) {
                return substr($file, strlen($root) + 1);
            }
        }

        return $file;
    }

    /**
     * Returns the Twig template whose compiled code is running at a frame’s call site.
     *
     * @param list<array<string, mixed>> $frames
     */
    private function templateForFrame(array $frames, int $i, string $file): ?TwigTemplate
    {
        $object = $frames[$i + 1]['object'] ?? null;

        if (!$object instanceof TwigTemplate) {
            return null;
        }

        return new ReflectionClass($object)->getFileName() === $file ? $object : null;
    }

    private function templateLine(TwigTemplate $template, ?int $compiledLine): ?int
    {
        if ($compiledLine === null) {
            return null;
        }

        // Debug info maps compiled lines to template lines, from the bottom of the compiled class up.
        foreach ($template->getDebugInfo() as $codeLine => $templateLine) {
            if ($codeLine <= $compiledLine) {
                return $templateLine;
            }
        }

        return null;
    }

    private function isPassThrough(string $file): bool
    {
        $file = $this->normalize($file);

        foreach ($this->passThroughPaths() as $path) {
            if (str_starts_with($file, $path . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function passThroughPaths(): array
    {
        if ($this->passThroughPaths !== null) {
            return $this->passThroughPaths;
        }

        $adapterPath = dirname(__DIR__, 2);
        $paths = [$this->normalize(dirname(new ReflectionClass(Cms::class)->getFileName(), 2) . '/src')];

        foreach (['src', 'legacy', 'lib', 'bootstrap', 'routes', 'resources'] as $dir) {
            $paths[] = $this->normalize("$adapterPath/$dir");
        }

        foreach ($this->packagePaths() as $path => $name) {
            foreach (self::PASS_THROUGH_PACKAGES as $prefix) {
                if ($name === $prefix || (str_ends_with($prefix, '/') && str_starts_with($name, $prefix))) {
                    $paths[] = $path;
                }
            }
        }

        return $this->passThroughPaths = array_values(array_unique($paths));
    }

    /**
     * @return array<string, string>
     */
    private function packagePaths(): array
    {
        if ($this->packagePaths !== null) {
            return $this->packagePaths;
        }

        $root = InstalledVersions::getRootPackage()['name'];
        $basePath = $this->basePath();
        $paths = [];

        foreach (InstalledVersions::getInstalledPackages() as $name) {
            if ($name === $root) {
                continue;
            }

            $path = InstalledVersions::getInstallPath($name);

            if ($path === null || !is_dir($path)) {
                continue;
            }

            $path = $this->normalize($path);

            // A package that contains the project root, such as a test harness, doesn’t own the project’s files.
            if ($path === $basePath || str_starts_with($basePath, $path . '/')) {
                continue;
            }

            $paths[$path] = $name;
        }

        // Check deeper paths first, so a package nested inside another package’s directory wins.
        uksort($paths, fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return $this->packagePaths = $paths;
    }

    /**
     * @return array<string, string>
     */
    private function localPlugins(): array
    {
        if ($this->localPlugins !== null) {
            return $this->localPlugins;
        }

        $localPackages = [];

        foreach ($this->installedPackages() as $package) {
            if (isset($package['name']) && ($package['dist']['type'] ?? null) === 'path') {
                $localPackages[$package['name']] = true;
            }
        }

        $plugins = [];

        foreach (app(Plugins::class)->getComposerPluginInfo() as $handle => $info) {
            if (isset($localPackages[$info['packageName']])) {
                $plugins[$info['packageName']] = $handle;
            }
        }

        return $this->localPlugins = $plugins;
    }

    private function basePath(): string
    {
        return $this->basePath ??= $this->normalize(base_path());
    }

    private function normalize(string $path): string
    {
        $real = realpath($path);

        return Str::replace('\\', '/', rtrim($real !== false ? $real : $path, '/\\'));
    }
}
