<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Cp\Enums\TableAppearance;
use CraftCms\Cms\Cp\Enums\TableSpacing;
use CraftCms\Cms\Support\Facades\Security;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Enums\Spacing;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use Override;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class PhpInfo extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('PHP Info');
    }

    #[Override]
    public static function id(): string
    {
        return 'php-info';
    }

    #[Override]
    public static function isSelectable(): bool
    {
        return function_exists('phpinfo');
    }

    #[Override]
    public static function icon(): string
    {
        return 'circle-info';
    }

    #[Override]
    public static function ui(): Ui
    {
        $sections = [];

        foreach (self::phpInfo() as $section => $values) {
            $uid = Str::slug($section);
            $rows = [];

            foreach ($values as $name => $value) {
                $rows[] = ['name' => $name, 'value' => $value];
            }

            $sections[] = Group::make($uid, [
                Heading::make("$uid-heading", $section),
                Table::make("$uid-table")
                    ->columns([
                        ['key' => 'name', 'label' => t('Name'), 'headerSrOnly' => true, 'wrap' => true, 'rowHeader' => true],
                        ['key' => 'value', 'label' => t('Value'), 'headerSrOnly' => true, 'wrap' => true],
                    ])
                    ->rows($rows)
                    ->appearance(TableAppearance::Aligned)
                    ->spacing(TableSpacing::Compact)
                    ->fixedLayout(),
            ])->gap(Spacing::None);
        }

        return Ui::make($sections);
    }

    /**
     * Parses and returns the PHP info.
     */
    /** @return array<string, array<string, string>> */
    private static function phpInfo(): array
    {
        // Remove any arrays from $_ENV and $_SERVER to get around an "Array to string conversion" error
        $envVals = [];
        $serverVals = [];

        foreach ($_ENV as $key => $value) {
            if (is_array($value)) {
                $envVals[$key] = $value;
                $_ENV[$key] = 'Array';
            }
        }

        foreach ($_SERVER as $key => $value) {
            if (is_array($value)) {
                $serverVals[$key] = $value;
                $_SERVER[$key] = 'Array';
            }
        }

        ob_start();
        phpinfo(INFO_ALL);
        $phpInfoStr = ob_get_clean();

        // Put the original $_ENV and $_SERVER values back
        foreach ($envVals as $key => $value) {
            $_ENV[$key] = $value;
        }
        foreach ($serverVals as $key => $value) {
            $_SERVER[$key] = $value;
        }

        $replacePairs = [
            '#^.*<body>(.*)</body>.*$#ms' => '$1',
            '#<h2>PHP License</h2>.*$#ms' => '',
            '#<h1>Configuration</h1>#' => '',
            "#\r?\n#" => '',
            '#</(h1|h2|h3|tr)>#' => '</$1>'."\n",
            '# +<#' => '<',
            "#[ \t]+#" => ' ',
            '#&nbsp;#' => ' ',
            '#  +#' => ' ',
            '# class=".*?"#' => '',
            '%&#039;%' => ' ',
            '#<tr>(?:.*?)"src="(?:.*?)=(.*?)" alt="PHP Logo" /></a><h1>PHP Version (.*?)</h1>(?:\n+?)</td></tr>#' => '<h2>PHP Configuration</h2>'."\n".'<tr><td>PHP Version</td><td>$2</td></tr>'."\n".'<tr><td>PHP Egg</td><td>$1</td></tr>',
            '#<h1><a href="(?:.*?)\?=(.*?)">PHP Credits</a></h1>#' => '<tr><td>PHP Credits Egg</td><td>$1</td></tr>',
            '#<tr>(?:.*?)" src="(?:.*?)=(.*?)"(?:.*?)Zend Engine (.*?),(?:.*?)</tr>#' => '<tr><td>Zend Engine</td><td>$2</td></tr>'."\n".'<tr><td>Zend Egg</td><td>$1</td></tr>',
            '# +#' => ' ',
            '#<tr>#' => '%S%',
            '#</tr>#' => '%E%',
        ];

        $phpInfoStr = preg_replace(array_keys($replacePairs), array_values($replacePairs), $phpInfoStr);

        $sections = explode('<h2>', strip_tags((string) $phpInfoStr, '<h2><th><td>'));
        unset($sections[0]);

        $phpInfo = [];

        foreach ($sections as $section) {
            $heading = substr($section, 0, strpos($section, '</h2>'));

            if (preg_match_all('#%S%(?:<td>(.*?)</td>)?(?:<td>(.*?)</td>)?(?:<td>(.*?)</td>)?%E%#', $section, $matches, PREG_SET_ORDER) === 0) {
                continue;
            }

            foreach ($matches as $row) {
                if (! isset($row[2])) {
                    continue;
                }

                // phpinfo() escapes its HTML output, and the table encodes cells itself.
                $name = html_entity_decode($row[1], ENT_QUOTES | ENT_HTML5);
                $value = html_entity_decode($row[2], ENT_QUOTES | ENT_HTML5);

                $phpInfo[$heading][$name] = Security::redactIfSensitive($name, $value);
            }
        }

        return $phpInfo;
    }
}
