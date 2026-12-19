<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use Composer\InstalledVersions;
use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\SchedulerHeartbeat;
use CraftCms\Cms\Cp\Enums\TableAppearance;
use CraftCms\Cms\Cp\Enums\TableSpacing;
use CraftCms\Cms\Database\ConnectionConfig;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Image\Enums\ImageDriver;
use CraftCms\Cms\Image\Images;
use CraftCms\Cms\Plugin\Contracts\PluginInterface;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\PHP;
use CraftCms\Cms\Translation\Locale;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Enums\Spacing;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use Illuminate\Support\Facades\DB;
use OutOfBoundsException;
use Override;

use function CraftCms\Cms\normalizeVersion;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class SystemReport extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('System Report');
    }

    #[Override]
    public static function id(): string
    {
        return 'system-report';
    }

    #[Override]
    public static function icon(): string
    {
        return 'list-check';
    }

    #[Override]
    public static function ui(): Ui
    {
        $aliases = Aliases::getAll();
        ksort($aliases);

        $plugins = array_map(
            fn (PluginInterface $plugin): array => ['name' => $plugin->name, 'value' => $plugin->version],
            array_values(app(Plugins::class)->getAllPlugins()),
        );

        return Ui::make([
            self::section('application-info', t('Application Info'), [
                self::valueTable('application-info', self::rows(self::appInfo())),
            ]),
            self::section('scheduler', t('Scheduler'), self::schedulerNodes()),
            self::section('plugins', t('Plugins'), [
                $plugins === []
                    ? MarkdownContent::make('plugins-none', t('No plugins are enabled.'))->displayInPane(false)
                    : self::valueTable('plugins', $plugins),
            ]),
            self::section('aliases', t('Aliases'), [
                MarkdownContent::make('aliases-intro', t('The following <a href="{url}">aliases</a> are defined:', [
                    'url' => 'https://craftcms.com/docs/5.x/configure.html#aliases',
                ]))->displayInPane(false),
                self::valueTable('aliases', self::rows($aliases)),
            ]),
            self::section('requirements', t('Requirements'), [
                Table::make('requirements-table')
                    ->columns([
                        ['key' => 'status', 'label' => t('Status'), 'headerSrOnly' => true, 'thin' => true],
                        ['key' => 'name', 'label' => t('Name'), 'headerSrOnly' => true, 'wrap' => true, 'rowHeader' => true],
                        ['key' => 'memo', 'label' => t('Details'), 'headerSrOnly' => true, 'wrap' => true],
                    ])
                    ->rows(array_map(self::requirementRow(...), self::requirementResults()))
                    ->appearance(TableAppearance::Aligned)
                    ->spacing(TableSpacing::Compact),
            ]),
        ]);
    }

    /** @return list<Node> */
    private static function schedulerNodes(): array
    {
        $scheduler = self::schedulerInfo();
        $running = $scheduler['isRunning'];
        $lastRan = Html::tag('craft-callout', Html::tag('craft-icon', '', [
            'name' => $running ? 'circle-check' : 'circle-exclamation',
            'slot' => 'icon',
            'label' => $running ? t('Running') : t('Not running'),
        ]).Html::encode($scheduler['lastRan'] ?? t('None recorded')), [
            'class' => 'p-0',
            'appearance' => 'plain',
            'variant' => $running ? 'success' : 'warning',
        ]);

        $nodes = [self::valueTable('scheduler', [['name' => t('Last run'), 'value' => ['html' => $lastRan]]])];

        if (! $running) {
            $nodes[] = Callout::make('scheduler-warning', t('Craft hasn’t detected a <a href="{url}">scheduler</a> run in the last three minutes.', [
                'url' => 'https://laravel.com/docs/13.x/scheduling#running-the-scheduler',
            ]))->variant('warning')->allowHtml();
        }

        return $nodes;
    }

    /** @param list<Node> $nodes */
    private static function section(string $uid, string $heading, array $nodes): Group
    {
        return Group::make($uid, [Heading::make("$uid-heading", $heading), ...$nodes])->gap(Spacing::None);
    }

    /**
     * @param  array<string, string>  $values
     * @return list<array{name: string, value: string}>
     */
    private static function rows(array $values): array
    {
        return array_map(
            fn (string $name, string $value): array => ['name' => $name, 'value' => $value],
            array_keys($values),
            array_values($values),
        );
    }

    /** @param list<array{name: ?string, value: string|array{html: string}}> $rows */
    private static function valueTable(string $uid, array $rows): Table
    {
        return Table::make("$uid-table")
            ->columns([
                ['key' => 'name', 'label' => t('Name'), 'headerSrOnly' => true, 'wrap' => true, 'rowHeader' => true],
                ['key' => 'value', 'label' => t('Value'), 'headerSrOnly' => true, 'wrap' => true],
            ])
            ->rows($rows)
            ->appearance(TableAppearance::Aligned)
            ->spacing(TableSpacing::Compact)
            ->fixedLayout();
    }

    /**
     * @param  array<string, bool|string>  $requirement
     * @return array<string, mixed>
     */
    private static function requirementRow(array $requirement): array
    {
        [$icon, $label, $color] = match (true) {
            (bool) ($requirement['error'] ?? false) => ['triangle-exclamation', t('Failed'), 'danger'],
            (bool) ($requirement['warning'] ?? false) => ['circle-exclamation', t('Passed with warning'), 'warning'],
            default => ['circle-check', t('Passed'), 'success'],
        };

        return [
            'status' => ['icon' => $icon, 'label' => $label, 'color' => $color],
            'name' => (string) $requirement['name'],
            'memo' => ['html' => (string) ($requirement['memo'] ?? '')],
        ];
    }

    /**
     * Returns application info.
     */
    /** @return array<string, string> */
    private static function appInfo(): array
    {
        $info = [
            'PHP version' => PHP::version(),
            'OS version' => PHP_OS.' '.php_uname('r'),
            'Database driver & version' => self::dbDriver(),
            'Image driver & version' => self::imageDriver(),
            'Craft edition & version' => sprintf('Craft %s %s', Edition::get()->name, Cms::VERSION),
            'Craft CMS Canary version' => Cms::CANARY_VERSION,
        ];

        if (! class_exists(InstalledVersions::class, false)) {
            $path = Path::vendor('composer/InstalledVersions.php');
            if (file_exists($path)) {
                require $path;
            }
        }

        if (class_exists(InstalledVersions::class, false)) {
            $info = self::addVersion($info, 'Laravel version', 'laravel/framework');
            $info = self::addVersion($info, 'Yii version', 'yiisoft/yii2');
            $info = self::addVersion($info, 'Twig version', 'twig/twig');
            $info = self::addVersion($info, 'Guzzle version', 'guzzlehttp/guzzle');
        }

        return $info;
    }

    /**
     * Returns whether Laravel’s scheduler is running, and when it last ran.
     *
     * @return array{isRunning: bool, lastRan: ?string}
     */
    private static function schedulerInfo(): array
    {
        $heartbeat = app(SchedulerHeartbeat::class);
        $lastRanAt = $heartbeat->lastRanAt();
        $formatter = I18N::getFormatter();

        return [
            'isRunning' => $heartbeat->isRunning(),
            'lastRan' => $lastRanAt === null ? null : sprintf(
                '%s (%s)',
                $formatter->asDateTime($lastRanAt, Locale::LENGTH_SHORT, withTimeZone: true),
                $formatter->asRelativeTime($lastRanAt),
            ),
        ];
    }

    /**
     * @param  array<string, string>  $info
     * @return array<string, string>
     */
    private static function addVersion(array $info, string $label, string $packageName): array
    {
        try {
            $version = InstalledVersions::getPrettyVersion($packageName) ?? InstalledVersions::getVersion($packageName);
        } catch (OutOfBoundsException) {
            return $info;
        }

        if ($version !== null) {
            $info[$label] = $version;
        }

        return $info;
    }

    /**
     * Returns the DB driver name and version
     */
    private static function dbDriver(): string
    {
        $label = DB::driverLabel();
        $version = normalizeVersion(DB::getServerVersion());

        return "$label $version";
    }

    /**
     * Returns the image driver name and version
     */
    private static function imageDriver(): string
    {
        $imagesService = app(Images::class);

        $driverName = match ($imagesService->getDriver()) {
            ImageDriver::Gd => 'GD',
            ImageDriver::Imagick => 'Imagick',
            ImageDriver::Vips => 'Vips',
        };

        return $driverName.' '.$imagesService->getVersion();
    }

    /**
     * Runs the requirements checker and returns its results.
     */
    /** @return list<array<string, bool|string>> */
    private static function requirementResults(): array
    {
        $checker = ConnectionConfig::requirementsChecker();
        $checker->checkCraft();

        return $checker->getResult()['requirements'];
    }
}
