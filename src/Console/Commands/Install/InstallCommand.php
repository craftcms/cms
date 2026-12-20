<?php

declare(strict_types=1);

namespace CraftCms\Cms\Console\Commands\Install;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Console\PromptTask;
use CraftCms\Cms\Cp\SelectOptions;
use CraftCms\Cms\Database\Migrations\Install;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Site\Concerns\SiteDefaults;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Translation\I18N;
use CraftCms\Cms\Validation\Rules\EnvValueRule;
use Illuminate\Console\Command;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Laravel\Prompts\Support\Logger;
use Override;
use PDOException;
use Throwable;

use function Laravel\Prompts\form;
use function Laravel\Prompts\info;
use function Laravel\Prompts\outro;
use function Laravel\Prompts\password;
use function Laravel\Prompts\suggest;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

/**
 * @since 6.0.0
 */
class InstallCommand extends Command
{
    use CraftCommand;
    use SiteDefaults;

    #[Override]
    protected $signature = 'craft:install
        {--email= : The default email address for the first user to create during install.}
        {--username= : The default username for the first user to create during install.}
        {--password= : The default password for the first user to create during install.}
        {--siteName= : The default site name for the first site to create during install.}
        {--siteUrl= : The default site URL for the first site to create during install.}
        {--language= : The default language for the first site to create during install.}
        {--timezone= : The app’s default timezone, typically configured in Settings → General.}
    ';

    #[Override]
    protected $description = 'Craft CMS CLI installer.';

    #[Override]
    protected $aliases = ['install:craft', 'install/craft'];

    public function handle(
        GeneralConfig $generalConfig,
        I18N $i18n,
        Migrator $migrator,
    ): int {
        if (Cms::isInstalled(true)) {
            warning('Craft is already installed!');

            return self::SUCCESS;
        }

        try {
            $connection = DB::connection();

            if ($connection->transactionLevel() === 0) {
                DB::clearResolvedInstances();
                DB::reconnect($connection->getName())->getPdo();
            } else {
                $connection->getPdo();
            }
        } catch (PDOException) {
            return $this->call('craft:setup:welcome');
        }

        $defaultSiteName = $this->defaultSiteName();
        $defaultSiteUrl = $this->defaultSiteUrl();
        $defaultSiteLanguage = $this->defaultSiteLanguage();

        $responses = form()
            ->addIf(! $generalConfig->users->useEmailAsUsername && ! $this->option('username'), fn ($form): string => text(
                label: 'What is the username?',
                required: true,
                validate: ['alpha_dash']
            ), 'username')
            ->addIf(! $this->option('email'), fn (): string => text(
                label: 'What is the email address?',
                required: true,
                validate: [
                    'email:strict',
                ]
            ), 'email')
            ->addIf(! $this->option('password'), fn (): string => password(
                label: 'What is the password?',
                required: true,
                validate: [
                    Password::required(),
                ]
            ), 'password')
            ->addIf(! $this->option('siteName'), fn (): string => text(
                label: 'What is the site name?',
                default: $defaultSiteName ?? '',
                required: true,
                validate: [
                    'max:255',
                ]
            ), 'siteName')
            ->addIf(! $this->option('siteUrl'), fn (): string => text(
                label: 'What is the site url?',
                default: $defaultSiteUrl ?? '',
                required: true,
                validate: [
                    'max:255',
                ]
            ), 'siteUrl')
            ->addIf(! $this->option('language'), fn (): string => suggest(
                label: 'What is the site language?',
                options: fn (string $value) => $i18n->getAllLocaleIds()
                    ->filter(fn (string $locale): bool => str_contains($locale, $value))
                    ->all(),
                default: $defaultSiteLanguage,
                validate: function (string $value) use ($i18n): ?string {
                    try {
                        $value = $i18n->normalizeLanguage($value);
                    } catch (Throwable) {
                        return "$value is not a valid language.";
                    }

                    if (! $value) {
                        return 'The site language is required.';
                    }

                    if ($i18n->getAllLocaleIds()->doesntContain($value)) {
                        return "$value is not a valid language.";
                    }

                    return null;
                }
            ), 'language')
            ->addIf(! $this->option('timezone'), function (): string {
                $timezoneBaseOptions = array_column(SelectOptions::getTimeZoneOptions(), 'value');
                $timezoneEnvOptions = array_column(SelectOptions::getEnvOptions($timezoneBaseOptions)[0]['options'] ?? [], 'value');

                return suggest(
                    label: 'What timezone should the application use?',
                    options: [
                        ...$timezoneBaseOptions,
                        ...$timezoneEnvOptions,
                    ],
                    default: $this->defaultTimezone() ?? now()->getTimezone()->getName(),
                    required: true,
                    validate: [new EnvValueRule([Rule::in($timezoneBaseOptions)])],
                    hint: 'Type $ for environment variables containing valid timezones.',
                    info: Env::parse(...),
                );
            }, 'timezone')
            ->submit();

        $username = $this->option('username') ?? $responses['username'];
        $email = $this->option('email') ?? $responses['email'];
        $password = $this->option('password') ?? $responses['password'];
        $siteName = $this->option('siteName') ?? $responses['siteName'];
        $siteUrl = $this->option('siteUrl') ?? $responses['siteUrl'];
        $language = $this->option('language') ?? $responses['language'];
        $timezone = $this->option('timezone') ?? $responses['timezone'];

        if ($generalConfig->users->useEmailAsUsername) {
            $username = $email;
        }

        $site = new Site([
            'name' => $siteName,
            'handle' => 'default',
            'language' => $language,
            'baseUrl' => $siteUrl,
            'hasUrls' => true,
        ]);

        // Try to save the site URL to a APP_URL environment variable
        // if it’s not already set to an alias or environment variable

        if (! in_array($site->getBaseUrl(false)[0], ['@', '$'])) {
            try {
                Env::writeVariable('APP_URL', $site->getBaseUrl(), app()->environmentFilePath(), overwrite: true);
                $site->setBaseUrl('$APP_URL');
            } catch (Throwable) {
                // that's fine, we'll just store the entered URL
            }
        }

        info('Installing Craft CMS...');

        $skeletonMigrations = $migrator->getSkeletonMigrationFiles();

        if ($skeletonMigrations !== []) {
            PromptTask::run('Running initial migrations', function (Logger $logger) use ($skeletonMigrations): void {
                $this->callSilent(MigrateCommand::class, [
                    '--force' => true,
                    '--path' => $skeletonMigrations,
                    '--realpath' => true,
                ]);
                $logger->success('Initial migrations completed.');
            }, keepSummary: true, output: $this->output);
        }

        $migrator->track('craft')->runMigration(new Install(
            username: $username,
            password: $password,
            email: $email,
            site: $site,
            timezone: $timezone,
        ), 'up');

        $migrator->getRepository()->log('Install', 1);

        PromptTask::run('Finishing up', function (Logger $logger) use ($migrator): void {
            $this->markPendingMigrationsAsApplied($migrator);
            $this->ensureProjectConfigFileExists();
            $logger->success('Done.');
        }, keepSummary: true, output: $this->output);

        PromptTask::run('Running app migrations', function (Logger $logger): void {
            $this->callSilent(MigrateCommand::class, [
                '--force' => true,
            ]);
            $logger->success('App migrations completed.');
        }, keepSummary: true, output: $this->output);

        outro('Craft CMS installed successfully!');

        return self::SUCCESS;
    }

    private function markPendingMigrationsAsApplied(Migrator $migrator): void
    {
        $pendingMigrations = $migrator->getPendingMigrations();

        if ($pendingMigrations === []) {
            return;
        }

        foreach ($pendingMigrations as $file) {
            $migrator->getRepository()->log($migrator->getMigrationName($file), 1);
        }
    }
}
