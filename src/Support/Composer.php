<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Support\Facades\Path;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

use function CraftCms\Cms\t;
use function Illuminate\Filesystem\join_paths;

/**
 * @internal
 *
 * @since 6.0.0
 */
#[Scoped]
class Composer
{
    public const string MIN_VERSION = '2.2.0';

    private ?bool $isAvailable = null;

    private ?string $executable = null;

    public function __construct(
        public string $composerRepoUrl = 'https://composer.craftcms.com',
        /** @var int The maximum number of composer.json and composer.lock backups to store in storage/composer-backups/ */
        public int $maxBackups = 50,
    ) {}

    /**
     * Returns a short-lived display capability. Package operations must use getIsAvailable() instead.
     */
    public function getIsAvailableForUi(): bool
    {
        $key = self::class.':availability:'.hash('sha256', implode('|', [
            self::MIN_VERSION,
            gethostname() ?: '',
            PHP_BINARY,
            getenv('PATH') ?: '',
        ]));

        return Cache::remember($key, 60, fn (): bool => $this->getIsAvailable());
    }

    public function getIsAvailable(): bool
    {
        if ($this->isAvailable !== null) {
            return $this->isAvailable;
        }

        $this->isAvailable = false;

        try {
            $this->executable = new ExecutableFinder()->find('composer');

            if ($this->executable === null) {
                return false;
            }

            $process = new Process([$this->executable, '--version', '--no-ansi', '--no-interaction', '--no-plugins', '--no-scripts']);
            $process->setTimeout(10)->run();

            return $this->isAvailable = $process->isSuccessful() &&
                preg_match('/^Composer(?: version)? (\d+\.\d+\.\d+(?:-[\w.-]+)?)/m', $process->getOutput(), $matches) &&
                version_compare($matches[1], self::MIN_VERSION, '>=');
        } catch (Throwable) {
            return false;
        }
    }

    public function getUnavailableReason(bool $forUi = false): ?string
    {
        $available = $forUi ? $this->getIsAvailableForUi() : $this->getIsAvailable();

        return $available ? null : t('Composer {version} or later must be installed and available in the PATH environment variable.', [
            'version' => self::MIN_VERSION,
        ]);
    }

    /**
     * Returns the path to composer.json.
     *
     * @throws FileNotFoundException if composer.json can't be located
     */
    public function getJsonPath(): string
    {
        if (defined('CRAFT_COMPOSER_PATH')) {
            if (! File::exists(CRAFT_COMPOSER_PATH)) {
                throw new FileNotFoundException(sprintf('No Composer config found at CRAFT_COMPOSER_PATH (%s).', CRAFT_COMPOSER_PATH));
            }

            return CRAFT_COMPOSER_PATH;
        }

        $jsonPath = File::normalizePath(Aliases::get('@root/composer.json'));

        if (! File::exists($jsonPath)) {
            throw new FileNotFoundException("No Composer config found at $jsonPath.");
        }

        return $jsonPath;
    }

    /**
     * Returns the path to composer.lock, if it exists.
     *
     * @throws FileNotFoundException if composer.json can't be located
     */
    public function getLockPath(): ?string
    {
        $jsonPath = $this->getJsonPath();

        // Logic based on \Composer\Factory::createComposer()
        $lockPath = File::extension($jsonPath) === 'json'
            ? Str::beforeLast($jsonPath, '.json').'.lock'
            : $jsonPath.'.lock';

        return File::exists($lockPath) ? $lockPath : null;
    }

    /**
     * Returns the Composer config defined by composer.json.
     *
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        try {
            return Json::decodeFromFile($this->getJsonPath());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Installs a given set of packages with Composer.
     *
     * @param  array<string, string|false>|null  $requirements  Package name/version pairs, or set to null to run the equivalent of `composer install`
     * @param  callable|null  $callback  The callback that should be passed to `Process::run()`.
     *
     * @throws Throwable if something goes wrong
     */
    public function install(?array $requirements = null, ?callable $callback = null): void
    {
        if ($reason = $this->getUnavailableReason()) {
            throw new RuntimeException($reason);
        }

        if ($requirements !== null) {
            $this->backupComposerFiles();
        }

        // Get composer.json
        $jsonPath = $this->getJsonPath();

        // Create a backup of composer.json in case something goes wrong
        $backup = File::get($jsonPath);
        $config = Json::decode($backup);

        // Ensure composer.craftcms.com is listed as a repository
        $this->ensurePluginStoreRepo($config);

        // Ensure craftcms/plugin-installer is allowed
        $this->ensurePluginInstallerIsAllowed($config);

        if ($requirements !== null) {
            $this->updateRequirements($config, $requirements);
            $command = array_merge(['update'], array_keys($requirements), ['--with-dependencies']);
        } else {
            $command = ['install'];
        }

        try {
            Json::encodeToFile($jsonPath, $config);
            $this->runComposerCommand($jsonPath, $command, $callback);
        } catch (Throwable $e) {
            File::put($jsonPath, $backup);

            throw $e;
        }
    }

    /**
     * Uninstalls a given set of packages with Composer.
     *
     * @param  string[]  $packages  Package names
     * @param  callable|null  $callback  The callback that should be passed to `Process::run()`.
     *
     * @throws Throwable if something goes wrong
     */
    public function uninstall(array $packages, ?callable $callback = null): void
    {
        if ($reason = $this->getUnavailableReason()) {
            throw new RuntimeException($reason);
        }

        $this->backupComposerFiles();

        $packages = array_map(strtolower(...), $packages);

        // Get composer.json
        $jsonPath = $this->getJsonPath();

        // Create a backup of composer.json in case something goes wrong
        $backup = File::get($jsonPath);
        $config = Json::decode($backup);

        // Ensure craftcms/plugin-installer is allowed
        $this->ensurePluginInstallerIsAllowed($config);

        $command = array_merge(['remove'], $packages);

        try {
            Json::encodeToFile($jsonPath, $config);
            $this->runComposerCommand($jsonPath, $command, $callback);
        } catch (Throwable $e) {
            File::put($jsonPath, $backup);
            throw $e;
        }
    }

    /**
     * @param  string[]  $command
     *
     * @throws ProcessFailedException
     */
    private function runComposerCommand(string $jsonPath, array $command, ?callable $callback): void
    {
        $command = array_merge([$this->executable], $command, [
            '--working-dir',
            dirname($jsonPath),
            '--no-ansi',
            '--no-interaction',
        ]);

        new Process($command)
            ->setTimeout(null)
            ->mustRun($callback);

        // Invalidate opcache
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    /**
     * Ensures composer.craftcms.com is listed as a repository in composer.json
     *
     * @param  array<string, mixed>  $config
     */
    private function ensurePluginStoreRepo(array &$config): void
    {
        $craftRepoKey = $this->findCraftRepo($config);

        // If it already exists and is marked as non-canonical, we're done
        if (
            $craftRepoKey !== false &&
            // Make sure it's not canonical
            ($config['repositories'][$craftRepoKey]['canonical'] ?? null) === false
        ) {
            return;
        }

        $repoConfig = [
            'type' => 'composer',
            'url' => $this->composerRepoUrl,
            'canonical' => false,
        ];

        if ($craftRepoKey !== false) {
            $config['repositories'][$craftRepoKey] = $repoConfig;
        } else {
            $config['repositories'][] = $repoConfig;
        }
    }

    /**
     * Ensures composer.json has the craftcms/plugin-installer plugin marked as allowed.
     *
     * @param  array<string, mixed>  $config
     */
    private function ensurePluginInstallerIsAllowed(array &$config): void
    {
        $allowPlugins = $config['config']['allow-plugins'] ?? [];

        if ($allowPlugins === true) {
            return;
        }

        $plugins = [
            'craftcms/plugin-installer',
            'yiisoft/yii2-composer',
        ];

        // See if everything is already in place
        $hasAllPlugins = true;
        foreach ($plugins as $plugin) {
            if (($allowPlugins[$plugin] ?? false) !== true) {
                $hasAllPlugins = false;
                break;
            }
        }

        if ($hasAllPlugins) {
            return;
        }

        foreach ($plugins as $plugin) {
            $config['config']['allow-plugins'][$plugin] = true;
        }
    }

    /**
     * Updates the Composer config with new requirements
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, string|false>  $requirements
     */
    private function updateRequirements(array &$config, array $requirements): void
    {
        foreach ($requirements as $package => $constraint) {
            if ($constraint === false) {
                unset($config['require'][$package]);
            } else {
                $config['require'][$package] = $constraint;
            }

            // Also remove the package from require-dev
            unset($config['require-dev'][$package]);
        }

        if ($config['config']['sort-packages'] ?? false) {
            $this->sortPackages($config['require']);
        }
    }

    /**
     * @param  array<string, string>  $packages
     */
    public function sortPackages(array &$packages): void
    {
        // Adapted from JsonManipulator::sortPackages()
        uksort($packages, fn ($a, $b): int => strnatcmp($this->prefixPackage($a), $this->prefixPackage($b)));
    }

    private function prefixPackage(string $package): string
    {
        if (preg_match('/^(?:php(?:-64bit|-ipv6|-zts|-debug)?|hhvm|(?:ext|lib)-[a-z0-9](?:[_.-]?[a-z0-9]+)*|composer(?:-(?:plugin|runtime)-api)?)$/iD', $package)) {
            $lower = strtolower($package);
            if (str_starts_with($lower, 'php')) {
                $group = '0';
            } elseif (str_starts_with($lower, 'hhvm')) {
                $group = '1';
            } elseif (str_starts_with($lower, 'ext')) {
                $group = '2';
            } elseif (str_starts_with($lower, 'lib')) {
                $group = '3';
            } elseif (preg_match('/^\D/', $lower)) {
                $group = '4';
            }
        }

        return sprintf('%s-%s', $group ?? '5', $package);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return int|string|false The key in `$config['repositories']` referencing composer.craftcms.com
     */
    private function findCraftRepo(array $config): int|string|false
    {
        if (! isset($config['repositories'])) {
            return false;
        }

        foreach ($config['repositories'] as $key => $repository) {
            if (isset($repository['url']) && rtrim($repository['url'], '/') === $this->composerRepoUrl) {
                return $key;
            }
        }

        return false;
    }

    /**
     * Backs up the composer.json and composer.lock files to `storage/composer-backups/`
     */
    private function backupComposerFiles(): void
    {
        $backupsDir = Path::composerBackups();
        $jsonBackupPath = join_paths($backupsDir, 'composer.json');
        $lockBackupPath = join_paths($backupsDir, 'composer.lock');
        File::cycle($jsonBackupPath, $this->maxBackups);
        File::cycle($lockBackupPath, $this->maxBackups);
        File::copy($this->getJsonPath(), $jsonBackupPath);

        $lockPath = $this->getLockPath();
        if (File::exists($lockPath)) {
            File::copy($lockPath, $lockBackupPath);
        } else {
            File::writeToFile($lockBackupPath, Json::encode([
                '_readme' => [
                    'No composer.lock file existed at the time of backup.',
                ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
    }
}
