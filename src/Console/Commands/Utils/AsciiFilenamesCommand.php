<?php

declare(strict_types=1);

namespace CraftCms\Cms\Console\Commands\Utils;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Support\File;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Override;
use Throwable;

use function Laravel\Prompts\confirm;

/**
 * @since 6.0.0
 */
class AsciiFilenamesCommand extends Command
{
    use CraftCommand;

    #[Override]
    protected $signature = 'craft:utils:ascii-filenames';

    #[Override]
    protected $description = 'Converts all non-ASCII asset filenames to ASCII.';

    #[Override]
    protected $aliases = ['utils/ascii-filenames'];

    public function handle(GeneralConfig $generalConfig, Elements $elements): int
    {
        if (! $generalConfig->assets->convertFilenamesToAscii) {
            $this->components->warn(<<<'EOD'
            The convertFilenamesToAscii config setting is set to false.
            To avoid saving assets with non-ASCII filenames in the future,
            change it to true in config/general.php.
            EOD);
        }

        // Find assets with non-ASCII characters
        $query = Asset::find()->site('*')->unique();

        match (DB::connection()->getDriverName()) {
            // h/t https://stackoverflow.com/a/11741314/1688568
            'mysql', 'mariadb' => $query->whereRaw('filename <> CONVERT(filename USING ASCII)'),
            // h/t https://dba.stackexchange.com/a/167571/205387
            'pgsql' => $query->whereRaw("filename ~ '[^[:ascii:]]'"),
            // UTF-8 encodes non-ASCII characters in more than one byte
            'sqlite' => $query->whereRaw('length(filename) <> length(CAST(filename AS BLOB))'),
            default => throw new Exception('Invalid driver name: '.DB::connection()->getDriverName().'.')
        };

        $assets = $query->get();
        $total = $assets->count();

        if ($total === 0) {
            $this->components->success('No assets found with non-ASCII filenames.');

            return self::SUCCESS;
        }

        $this->components->info("$total assets found with non-ASCII filenames:");

        $this->components->bulletList($assets->map(
            fn (Asset $asset): string => $asset->getFilename(),
        )->all());

        if (! confirm('Ready to rename these filenames as ASCII?')) {
            return self::SUCCESS;
        }

        $successCount = 0;
        $failCount = 0;

        foreach ($assets as $asset) {
            $asset->newFilename = File::sanitizeFilename($asset->getFilename(), [
                'asciiOnly' => true,
            ]);

            $this->components->task(
                "Renaming {$asset->getFilename()} to $asset->newFilename",
                function () use ($elements, &$failCount, &$successCount, $asset): void {
                    try {
                        if (! $elements->saveElement($asset)) {
                            throw new InvalidElementException($asset, implode(', ', $asset->getFirstErrors()));
                        }

                        $successCount++;
                    } catch (Throwable $e) {
                        $this->error('error: '.$e->getMessage());

                        if (! $e instanceof InvalidElementException) {
                            report($e);
                        }

                        $failCount++;
                    }
                }
            );
        }

        if ($successCount && $failCount) {
            $this->components->info("Successfully renamed $successCount assets, but $failCount assets failed.");
        } elseif ($successCount) {
            $this->components->success("Successfully renamed $successCount assets.");
        } else {
            $this->components->error("Failed to rename $failCount assets.");
        }

        return self::SUCCESS;
    }
}
