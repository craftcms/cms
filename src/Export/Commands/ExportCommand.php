<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Commands;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Export\ExportWarnings;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Export;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

use function Laravel\Prompts\select;

/**
 * Exports the items of one export source to a file, or to standard output.
 *
 * If you create a new export command that extends this class, register it from your plugin's `boot()` method with
 * `$this->commands()`.
 *
 * @since 6.0.0
 */
abstract class ExportCommand extends Command
{
    use CraftCommand;

    /**
     * Returns the export source class the command exports.
     *
     * @return class-string<ExportSource>
     */
    abstract public static function sourceClass(): string;

    #[Override]
    protected function configure(): void
    {
        $isElementSource = is_subclass_of(static::sourceClass(), ElementExportSource::class);

        if ($isElementSource) {
            $this->addOption('site', null, InputOption::VALUE_REQUIRED, 'The handle of the site to export from.')
                ->addOption('status', null, InputOption::VALUE_REQUIRED, 'The status the exported elements must have, or `any`.')
                ->addOption('order-by', null, InputOption::VALUE_REQUIRED, 'The attribute to order the elements by, optionally followed by `asc` or `desc`.')
                ->addOption('include-drafts', null, InputOption::VALUE_NONE, 'Whether to export unpublished drafts too.');
        }

        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'The format to export as: '.implode(', ', app(ExportFormats::class)->extensions()).'.', 'csv')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'The aliased or @root-relative path of the file to write. Standard output if omitted.')
            ->addOption('columns', null, InputOption::VALUE_REQUIRED, 'A comma-separated list of the columns to export, in order. All columns if omitted.')
            ->addOption('column-settings', null, InputOption::VALUE_REQUIRED, 'A JSON object of column settings keyed by column, such as {"authors":{"exportAs":"email"}}.')
            ->addOption('masks', null, InputOption::VALUE_REQUIRED, 'A JSON object of masks keyed by column: remove, redact, hash, none, or a mask the column’s field type offers, such as keepRegion for Addresses fields. Columns that contain sensitive data get their fields’ “On export” choice, or are removed, unless this says otherwise.')
            ->addOption('format-settings', null, InputOption::VALUE_REQUIRED, 'A JSON object of settings for the format, such as {"delimiter":"tab"} for CSV.')
            ->addOption('transformer', null, InputOption::VALUE_REQUIRED, 'The fully qualified class name of a transformer to reshape each row with.')
            ->addOption('offset', null, InputOption::VALUE_REQUIRED, 'The number of items to skip.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'The most items to export.');
    }

    public function handle(): int
    {
        $sourceClass = static::sourceClass();

        // options are kebab-case, while settings are named after the source setters they're applied through
        $settings = collect($this->options())
            ->mapWithKeys(fn (mixed $value, string $name): array => [Str::camel($name) => $value])
            ->reject(fn (mixed $value): bool => $value === null || $value === false || $value === '')
            ->all();

        if (
            $this->hasOption('site') &&
            ! isset($settings['site']) &&
            $this->input->isInteractive() &&
            Sites::isMultiSite()
        ) {
            $settings['site'] = select(
                label: 'Which site do you want to export from?',
                options: Sites::getAllSites()->mapWithKeys(fn (Site $site): array => [$site->handle => $site->name])->all(),
                default: Sites::getPrimarySite()->handle,
            );
        }

        try {
            $sourceClass::validateSettings($settings);
            $source = new $sourceClass($settings);
            $format = Export::format((string) $this->option('format'));
            $columnSettings = $this->jsonOption('column-settings');
            $formatSettings = $this->jsonOption('format-settings');
            $masks = $this->jsonOption('masks');
            $transformer = $this->transformer();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $attribute => $messages) {
                $this->components->error("$attribute: ".implode(' ', $messages));
            }

            return self::FAILURE;
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $columns = $this->option('columns')
            ? array_values(array_filter(array_map(trim(...), explode(',', (string) $this->option('columns')))))
            : null;
        $path = $this->outputPath();
        $stream = $path === null ? fopen('php://stdout', 'wb') : @fopen($path, 'wb');

        if ($stream === false) {
            $this->components->error("Couldn’t open “{$path}” for writing.");

            return self::FAILURE;
        }

        try {
            Export::write($source, (string) $this->option('format'), $stream, $columns, [], $columnSettings, $formatSettings, $transformer, $masks);
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } finally {
            fclose($stream);
        }

        // to stderr, as the export can be written to stdout
        foreach (app(ExportWarnings::class)->pull() as $warning) {
            $this->output->getErrorStyle()->warning($warning);
        }

        if ($path !== null) {
            $this->components->info("Exported {$sourceClass::displayName()} to $path.");
        }

        return self::SUCCESS;
    }

    private function outputPath(): ?string
    {
        $output = $this->option('output');

        if (! is_string($output) || $output === '') {
            return null;
        }

        if (str_starts_with($output, '@')) {
            return Aliases::get($output);
        }

        return new Filesystem()->isAbsolutePath($output) ? $output : Aliases::get('@root/'.$output);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonOption(string $name): array
    {
        $value = $this->option($name);

        if (! is_string($value) || $value === '') {
            return [];
        }

        try {
            $decoded = Json::decode($value);
        } catch (InvalidArgumentException) {
            $decoded = null;
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException("--$name must be a JSON object.");
        }

        return $decoded;
    }

    private function transformer(): ?BaseExportTransformer
    {
        $class = $this->option('transformer');

        if (! is_string($class) || $class === '') {
            return null;
        }

        if (! is_subclass_of($class, BaseExportTransformer::class)) {
            throw new InvalidArgumentException("“{$class}” isn’t an export transformer class.");
        }

        return app($class);
    }
}
