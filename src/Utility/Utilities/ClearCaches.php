<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use Closure;
use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Gql\Settings as GqlSettings;
use CraftCms\Cms\Http\Controllers\Utilities\ClearCachesController;
use CraftCms\Cms\Image\ImageTransformer;
use CraftCms\Cms\Image\PreloadedTransformIndexes;
use CraftCms\Cms\MarkdownResponses\MarkdownResponses;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Enums\Direction;
use CraftCms\Cms\Ui\Enums\Spacing;
use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Form;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\Separator;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use CraftCms\Cms\View\CompiledViews;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Override;
use Symfony\Component\Filesystem\Path;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Provides cache-clearing actions and registers additional cache options.
 *
 * ```php
 * public function boot(): void
 * {
 *     ClearCaches::add('my-plugin', [
 *         'label' => 'My Plugin caches',
 *         'action' => MyCache::clear(...),
 *     ]);
 * }
 * ```
 */
/**
 * @phpstan-type CacheOption array{key: string, label: string, action: callable|string, info?: string, params?: array<array-key, mixed>}
 * @phpstan-type CacheOptionInput array{label: string, action: callable|string, info?: string, params?: array<array-key, mixed>}
 * @phpstan-type TagOption array{tag: string, label: string}
 *
 * @since 6.0.0
 */
class ClearCaches extends Utility
{
    /** @var array<string, CacheOptionInput|Closure(): CacheOptionInput> */
    private static array $additionalCacheOptions = [];

    /** @var array<string, string|Closure> */
    private static array $additionalTagOptions = [];

    /** @var (Closure(list<CacheOption>): list<CacheOption>)|null */
    private static ?Closure $optionTransformer = null;

    /** @var (Closure(list<TagOption>): list<TagOption>)|null */
    private static ?Closure $tagTransformer = null;

    #[Override]
    public static function displayName(): string
    {
        return t('Caches');
    }

    #[Override]
    public static function id(): string
    {
        return 'clear-caches';
    }

    #[Override]
    public static function icon(): string
    {
        return 'trash';
    }

    #[Override]
    public static function ui(): Ui
    {
        return Ui::make([
            self::section('clear-caches', t('Clear Caches'), action([ClearCachesController::class, 'clearCaches']), [
                Field::make(t('Caches'), Choice::make('caches')
                    ->multiple()
                    ->options(array_map(fn (array $option): array => [
                        'label' => $option['label'],
                        'value' => $option['key'],
                        ...(isset($option['info']) ? ['info' => Str::markdown($option['info'])] : []),
                    ], self::cacheOptions()))
                    ->allOption()
                    ->value([Choice::ALL_VALUE])),
            ], t('Clear caches')),
            Separator::make('separator'),
            self::section('invalidate-tags', t('Invalidate Data Caches'), action([ClearCachesController::class, 'invalidateTags']), [
                Field::make(t('Data Caches'), Choice::make('tags')
                    ->multiple()
                    ->options(array_map(fn (array $option): array => [
                        'label' => $option['label'],
                        'value' => $option['tag'],
                    ], self::tagOptions()))
                    ->allOption()
                    ->value([Choice::ALL_VALUE])),
            ], t('Invalidate caches')),
        ]);
    }

    /** @param list<Node> $nodes */
    private static function section(string $uid, string $heading, string $action, array $nodes, string $submitLabel): Form
    {
        return Form::make($uid, [
            Heading::make("$uid-heading", $heading),
            ...$nodes,
            Group::make("$uid-buttons", [
                Button::make("$uid-submit", $submitLabel)->variant('accent')->submit(),
            ])->direction(Direction::Horizontal),
        ])->action($action)->gap(Spacing::Medium);
    }

    /**
     * Returns all cache options
     */
    /** @return list<CacheOption> */
    public static function cacheOptions(): array
    {
        $options = app()->runningUnitTests() ? [] : array_column(self::defaultCacheOptions(), null, 'key');

        foreach (self::$additionalCacheOptions as $key => $option) {
            $option = $option instanceof Closure ? app()->call($option) : $option;
            $action = $option['action'] ?? null;

            if (! isset($option['label']) ||
                ! is_string($option['label']) ||
                (! is_string($action) && ! is_callable($action))
            ) {
                throw new InvalidArgumentException("Invalid cache option [$key].");
            }

            $options[$key] = [...$option, 'key' => $key];
        }

        $options = array_values($options);

        if (isset(self::$optionTransformer)) {
            $options = app()->call(self::$optionTransformer, ['options' => $options]);
        }

        usort($options, fn (array $a, array $b): int => $a['label'] <=> $b['label']);

        return $options;
    }

    /**
     * Clears the caches with the given keys, or all of them when `$keys` is `'*'`.
     *
     * @param  list<string>|'*'  $keys
     * @return list<string> The keys of the caches that were cleared.
     */
    public static function clear(array|string $keys): array
    {
        $cleared = [];

        foreach (self::cacheOptions() as $cacheOption) {
            if (is_array($keys) && ! in_array($cacheOption['key'], $keys, true)) {
                continue;
            }

            $action = $cacheOption['action'];

            if (is_string($action)) {
                try {
                    File::cleanDirectory($action);
                } catch (InvalidArgumentException) {
                    // the directory doesn't exist
                } catch (Throwable $e) {
                    Log::warning("Could not clear the directory $action: ".$e->getMessage(), [__METHOD__]);
                }
            } elseif (isset($cacheOption['params'])) {
                app()->call($action, $cacheOption['params']);
            } else {
                $action();
            }

            $cleared[] = $cacheOption['key'];
        }

        return $cleared;
    }

    /**
     * @param  CacheOptionInput|Closure(): CacheOptionInput  $option
     */
    public static function add(string $key, array|Closure $option): void
    {
        if ($key === '') {
            throw new InvalidArgumentException('Cache option keys cannot be empty.');
        }

        self::$additionalCacheOptions[$key] = $option;
    }

    public static function addTag(string $tag, string|Closure $label): void
    {
        if ($tag === '') {
            throw new InvalidArgumentException('Cache tags cannot be empty.');
        }

        self::$additionalTagOptions[$tag] = $label;
    }

    /** @internal */
    public static function transformOptions(Closure $transformer): void
    {
        self::$optionTransformer = $transformer;
    }

    /** @internal */
    public static function transformTagOptions(Closure $transformer): void
    {
        self::$tagTransformer = $transformer;
    }

    public static function flushState(): void
    {
        self::$additionalCacheOptions = [];
        self::$additionalTagOptions = [];
        self::$optionTransformer = null;
        self::$tagTransformer = null;
    }

    /** @return list<CacheOption> */
    private static function defaultCacheOptions(): array
    {
        $pathService = app(\CraftCms\Cms\Support\Path::class);
        $compiledViewsPath = CompiledViews::path();

        return [
            [
                'key' => 'data',
                'label' => t('Data caches'),
                'info' => t('Anything cached with {method}', [
                    'method' => '`Cache::put`',
                ]),
                'action' => [Cache::getFacadeRoot(), 'clear'],
            ],
            [
                'key' => 'asset',
                'label' => t('Asset caches'),
                'info' => t('Local copies of remote images, generated thumbnails'),
                'action' => function () use ($pathService): void {
                    $dirs = [
                        $pathService->assetSources(create: false),
                        $pathService->assetsIcons(create: false),
                        $pathService->imageTransforms(create: false),
                    ];
                    foreach ($dirs as $dir) {
                        File::cleanDirectory($dir);
                    }
                },
            ],
            [
                'key' => 'compiled-templates',
                'label' => t('Compiled templates'),
                'info' => t('Contents of {path}', [
                    'path' => sprintf('`%s/`', File::relativePath($pathService->compiledTemplates(create: false), Aliases::get('@root'))),
                ]),
                'action' => $pathService->compiledTemplates(create: false),
            ],
            ...($compiledViewsPath === null ? [] : [[
                'key' => 'compiled-views',
                'label' => t('Compiled views'),
                'info' => t('Contents of {path}', [
                    'path' => sprintf('`%s/`', File::relativePath($compiledViewsPath, Aliases::get('@root'))),
                ]),
                'action' => CompiledViews::clear(...),
            ]]),
            [
                'key' => 'compiled-classes',
                'label' => t('Compiled classes'),
                'info' => t('Contents of {path}', [
                    'path' => sprintf('`%s/`', File::relativePath($pathService->compiledClasses(create: false), Aliases::get('@root'))),
                ]),
                'action' => $pathService->compiledClasses(create: false),
            ],
            [
                'key' => 'temp-files',
                'label' => t('Temp files'),
                'info' => t('Contents of {path}', [
                    'path' => sprintf('`%s/`', File::relativePath($pathService->temp(), Aliases::get('@root'))),
                ]),
                'action' => $pathService->temp(),
            ],
            [
                'key' => 'transform-indexes',
                'label' => t('Asset transform index'),
                'info' => t('Record of generated image transforms'),
                'action' => function (): void {
                    // Truncating resets the sequence and can make an old private URL point to another asset.
                    DB::table(Table::IMAGETRANSFORMINDEX)->delete();
                    app(PreloadedTransformIndexes::class)->clear();
                    app(CacheInvalidator::class)->invalidateTagsOrFail(ImageTransformer::INDEX_CACHE_TAG);
                },
            ],
            [
                'key' => 'asset-indexing-data',
                'label' => t('Asset indexing data'),
                'action' => function (): void {
                    DB::table(Table::ASSETINDEXDATA)->truncate();
                },
            ],
            [
                'key' => 'ide-helper',
                'label' => t('IDE helper'),
                'info' => t('Contents of {path}', [
                    'path' => sprintf('`%s/`', Cms::config()->ideHelperPath),
                ]),
                'action' => function (): void {
                    $configPath = Cms::config()->ideHelperPath;
                    $path = Path::isAbsolute($configPath) ? $configPath : base_path($configPath);
                    if (File::isDirectory($path)) {
                        File::cleanDirectory($path);
                    }
                },
            ],
        ];
    }

    /**
     * Returns all cache tag invalidation options.
     */
    /** @return list<TagOption> */
    public static function tagOptions(): array
    {
        $options = [
            'template' => t('Template caches'),
        ];

        if (app(GqlSettings::class)->enabled) {
            $options['graphql'] = t('GraphQL queries');
        }

        if (Cms::config()->markdownResponses->enabled && app(Experiments::class)->isInstalled('markdownResponses')) {
            $options[MarkdownResponses::CACHE_TAG] = t('Markdown responses');
        }

        foreach (self::$additionalTagOptions as $tag => $label) {
            $label = $label instanceof Closure ? app()->call($label) : $label;

            if (! is_string($label)) {
                throw new InvalidArgumentException("Invalid cache tag label [$tag].");
            }

            $options[$tag] = $label;
        }

        $options = collect($options)
            ->map(fn (string $label, string $tag): array => ['tag' => $tag, 'label' => $label])
            ->values()
            ->all();

        if (isset(self::$tagTransformer)) {
            $options = app()->call(self::$tagTransformer, ['options' => $options]);
        }

        usort($options, fn (array $a, array $b): int => $a['label'] <=> $b['label']);

        return $options;
    }
}
