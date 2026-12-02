<?php

use craft\test\TestSetup;
use CraftCms\Yii2Adapter\Tests\TestCase;
use DG\BypassFinals;
use Illuminate\Support\Facades\Config;

BypassFinals::enable();

ini_set('date.timezone', 'UTC');
date_default_timezone_set('UTC');

define('CRAFT_ROOT_PATH', dirname(__DIR__));

// Site pages read the generated schema.org vocabulary for their JSON-LD. The shared CI workflow that runs this suite
// doesn't run `composer generate-assets`, so generate it here when it's missing. Its output stays captured, since any
// output before the tests counts as sent headers.
if (!file_exists(dirname(__DIR__, 2) . '/cms-assets/resources/schema-org/vocabulary.php')) {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/generate-schema-org.php') . ' 2>&1', $output, $exitCode);

    if ($exitCode !== 0) {
        throw new RuntimeException("Couldn’t generate the schema.org vocabulary:\n" . implode("\n", $output));
    }
}

// Use the current installation of Craft
const CRAFT_TESTS_PATH = __DIR__;
!defined('CRAFT_STORAGE_PATH') && define('CRAFT_STORAGE_PATH', __DIR__ . DIRECTORY_SEPARATOR . '_craft' . DIRECTORY_SEPARATOR . 'storage');
!defined('CRAFT_TEMPLATES_PATH') && define('CRAFT_TEMPLATES_PATH', __DIR__ . DIRECTORY_SEPARATOR . '_craft' . DIRECTORY_SEPARATOR . 'templates');
!defined('CRAFT_CONFIG_PATH') && define('CRAFT_CONFIG_PATH', __DIR__ . DIRECTORY_SEPARATOR . '_craft' . DIRECTORY_SEPARATOR . 'config');
!defined('CRAFT_SECRETS_PATH') && define('CRAFT_SECRETS_PATH', CRAFT_CONFIG_PATH . '/secrets.php');
!defined('CRAFT_MIGRATIONS_PATH') && define('CRAFT_MIGRATIONS_PATH', __DIR__ . DIRECTORY_SEPARATOR . '_craft' . DIRECTORY_SEPARATOR . 'migrations');
!defined('CRAFT_TRANSLATIONS_PATH') && define('CRAFT_TRANSLATIONS_PATH', __DIR__ . DIRECTORY_SEPARATOR . '_craft' . DIRECTORY_SEPARATOR . 'translations');
!defined('CRAFT_VENDOR_PATH') && define('CRAFT_VENDOR_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor');
!defined('CRAFT_DOTENV_PATH') && define('CRAFT_DOTENV_PATH', __DIR__);
!defined('CRAFT_LICENSE_KEY_PATH') && define('CRAFT_LICENSE_KEY_PATH', __DIR__ . DIRECTORY_SEPARATOR . '_craft' . DIRECTORY_SEPARATOR . 'config/license.key');

/**
 * Initialize the Laravel Craft Application
 */
new TestCase('laravel')->createApplication();

Config::set('auth.defaults.guard', 'web');
Config::set('craft.app.components.errorHandler.silentExitOnException', false);

$devMode = true;

$compiledTemplates = CRAFT_STORAGE_PATH . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'compiled_classes';
if (is_dir($compiledTemplates)) {
    foreach (new DirectoryIterator($compiledTemplates) as $file) {
        if (!$file->isDot() && $file->getExtension() === 'php') {
            include $compiledTemplates . DIRECTORY_SEPARATOR . $file;
        }
    }
}

TestSetup::configureCraft();
