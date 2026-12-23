<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Codeception\Attribute\DataProvider;
use Codeception\Stub\Expected;
use Craft;
use craft\elements\Category;
use craft\events\ConfigEvent;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\models\ProjectConfigData;
use craft\models\ReadOnlyProjectConfigData;
use craft\mutex\Mutex;
use craft\mutex\NullMutex;
use craft\services\ProjectConfig;
use craft\test\TestCase;
use Exception;
use UnitTester;
use yii\base\Exception as YiiException;
use yii\base\NotSupportedException;
use yii\mutex\FileMutex;
use yii\mutex\Mutex as YiiMutex;

/**
 * Unit tests for ProjectConfig service.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class ProjectConfigTest extends TestCase
{
    protected UnitTester $tester;

    protected array $internal = [
        'a' => 'b',
        'b' => [
            'c' => 'd',
        ],
        'e' => [1, 2, 3],
        'f' => 'g',
        'randomString' => 'Entirely random',
        'dateModified' => 1609452000,
    ];

    protected static array $external = [
        'aa' => 'bb',
        'bb' => [
            'vc' => 'dd',
        ],
        'ee' => [11, 22, 33],
        'f' => 'g',
    ];

    /**
     * Whether `scandir()` calls in `craft\services` should omit `.` and `..`, as some file systems do
     */
    public static bool $hideDotEntries = false;

    private YiiMutex $_originalMutex;

    protected function _before(): void
    {
        parent::_before();
        $this->_originalMutex = Craft::$app->getMutex();
        Craft::$app->set('mutex', new Mutex([
            'mutex' => new NullMutex(),
        ]));
    }

    protected function _after(): void
    {
        parent::_after();
        Craft::$app->set('mutex', $this->_originalMutex);
    }

    /**
     * @throws Exception
     */
    protected function getProjectConfig(?array $internal = null, ?array $external = null, array $additionalConfig = []): ProjectConfig
    {
        $internal ??= $this->internal;
        $external ??= static::$external;

        $mockConfig = [
            'getExternalConfig' => fn (): ReadOnlyProjectConfigData => new ReadOnlyProjectConfigData($external),
            'getInternalConfig' => new ReadOnlyProjectConfigData($internal),
            'persistInternalConfigValues' => null,
            'removeInternalConfigValuesByPaths' => null,
            'writeYamlFiles' => true,
            'updateConfigVersion' => true,
        ];
        $mockConfig = array_merge($mockConfig, $additionalConfig);

        return $this->make(ProjectConfig::class, $mockConfig);
    }

    /**
     * Test if rebuilding project config ignores the `readOnly` flag.
     */
    public function testRebuildIgnoresReadOnly(): void
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $readOnly = $projectConfig->readOnly;
        $projectConfig->readOnly = true;

        $failToSet = function () use ($projectConfig): void {
            $projectConfig->set('oops', true);
        };

        // Must trigger exception
        $this->tester->expectThrowable(NotSupportedException::class, $failToSet);

        // Must not trigger exception
        $projectConfig->rebuild();

        $projectConfig->readOnly = $readOnly;
    }

    /**
     * @throws Exception
     */
    #[DataProvider('getValueDataProvider')]
    public function testGettingValue(?string $path, bool $useExternal, mixed $expectedValue): void
    {
        $actualValue = $this->getProjectConfig()->get($path, $useExternal);
        self::assertSame($expectedValue, $actualValue);
    }

    #[DataProvider('setValueDataProvider')]
    public function testSettingValue(string $path, mixed $value): void
    {
        $projectConfig = $this->getProjectConfig();
        $projectConfig->set($path, $value);

        $actual = $projectConfig->get($path);
        self::assertSame($value, $actual);
    }

    public function testSettingNewValueModifiesTimestamp(): void
    {
        $projectConfig = $this->getProjectConfig();
        $path = 'randomString';
        $initialValue = $projectConfig->get($path);
        $initialTimestamp = $projectConfig->get('dateModified');

        $projectConfig->set($path, $initialValue);
        self::assertSame($initialTimestamp, $projectConfig->get('dateModified'));

        $projectConfig->set($path, StringHelper::randomString());
        self::assertNotSame($initialTimestamp, $projectConfig->get('dateModified'));
    }

    public function testSettingValueIgnoresExternalValue(): void
    {
        $internal = [
            'common' => [
                'foo' => 'bar',
                'bar' => 'baz',
            ],
        ];

        $external = [
            'common' => [
                'box' => 'bax',
            ],
        ];
        $pc = $this->getProjectConfig($internal, $external);

        $pc->set('common.fizz', 'buzz');

        // Expect project config to have the merged value
        self::assertSame('buzz', $pc->get('common.fizz'));
        self::assertSame('bar', $pc->get('common.foo'));

        // Expect the external storage to be unaware of anything
        self::assertSame('bax', $pc->get('common.box', true));
        self::assertNull($pc->get('common.fizz', true));
    }

    public function testPreventChangesIfReadOnly(): void
    {
        $pc = $this->getProjectConfig();
        $pc->readOnly = true;
        $this->expectExceptionMessage('while in read-only');
        $pc->set('path', 'value');
    }

    public function testSettingValueChangesTimestamp(): void
    {
        $pc = $this->getProjectConfig();
        $timestamp = $pc->get('dateModified');
        $pc->set('path', 'value');
        self::assertNotSame($timestamp, $pc->get('dateModified'));
    }

    public function testEventsFiredAndDeltaStored(): void
    {
        $pc = $this->getProjectConfig(null, null, [
            'trigger' => Expected::atLeastOnce(),
            'storeYamlHistory' => Expected::atLeastOnce(),
        ]);
        Craft::$app->set('projectConfig', $pc);

        $pc->set('some.path', 'value');
        $pc->saveModifiedConfigData();

        $pc->remove('some.path');
        $pc->saveModifiedConfigData();
    }

    public function testSavingModifiedConfigDataOnlySavesNewChanges(): void
    {
        $persisted = [];
        $pc = $this->getProjectConfig(null, null, [
            'persistInternalConfigValues' => function (array $values) use (&$persisted): void {
                $persisted[] = array_keys($values);
            },
            'storeYamlHistory' => null,
        ]);

        $pc->set('some.path', 'value');
        $pc->saveModifiedConfigData();
        $pc->saveModifiedConfigData();
        $pc->set('other.path', 'value');
        $pc->saveModifiedConfigData();

        $paths = array_values(array_intersect(array_merge(...$persisted), ['some.path', 'other.path']));
        self::assertSame(['some.path', 'other.path'], $paths);
    }

    public function testSavingModifiedConfigDataReleasesLockWithoutChanges(): void
    {
        $mutexPath = Craft::$app->getPath()->getTempPath() . '/mutex-' . StringHelper::randomString(8);
        Craft::$app->set('mutex', new FileMutex(['mutexPath' => $mutexPath]));
        $otherProcess = new FileMutex(['mutexPath' => $mutexPath, 'autoRelease' => false]);
        $pc = $this->getProjectConfig();

        $pc->acquireLock();
        self::assertFalse($otherProcess->acquire(ProjectConfig::MUTEX_NAME));

        $pc->saveModifiedConfigData();
        self::assertTrue($otherProcess->acquire(ProjectConfig::MUTEX_NAME));
        $otherProcess->release(ProjectConfig::MUTEX_NAME);
    }

    public function testWritingYamlFilesReplacesFilesWithoutClearingFolderFirst(): void
    {
        $globalProjectConfig = Craft::$app->getProjectConfig();
        $originalFolderName = $globalProjectConfig->folderName;
        $globalProjectConfig->folderName = 'project-' . StringHelper::randomString(8);
        $basePath = Craft::$app->getPath()->getProjectConfigPath();

        $entryTypeUid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $fieldUid = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $config = [
            'dateModified' => 1,
            'entryTypes' => [$entryTypeUid => ['handle' => 'foo']],
            'fields' => [$fieldUid => ['handle' => 'body']],
        ];
        $pc = $this->make(ProjectConfig::class, [
            'getCurrentWorkingConfig' => function () use (&$config): ProjectConfigData {
                return new ProjectConfigData($config);
            },
        ]);
        $listFiles = fn (): array => array_map(
            fn ($file): string => substr($file, strlen($basePath) + 1),
            FileHelper::findFiles($basePath, ['except' => ['.gitignore']]),
        );

        try {
            file_put_contents("$basePath/.gitignore", '');
            FileHelper::writeToFile("$basePath/entryTypes/Foo--$entryTypeUid.yaml", "handle: Foo\n");
            FileHelper::writeToFile("$basePath/sections/old--cccccccc-cccc-4ccc-8ccc-cccccccccccc.yaml", "handle: old\n");
            FileHelper::writeToFile("$basePath/project.yaml", "dateModified: 0\n");
            FileHelper::writeToFile("$basePath/globalSets/old--eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee.yaml", "handle: old\n");
            FileHelper::createDirectory("$basePath/globalSets/.hidden");

            $pc->writeYamlFiles(true);

            $files = $listFiles();
            sort($files);
            self::assertSame([
                "entryTypes/foo--$entryTypeUid.yaml",
                "fields/body--$fieldUid.yaml",
                'project.yaml',
            ], $files);
            self::assertFileExists("$basePath/.gitignore");
            self::assertDirectoryDoesNotExist("$basePath/sections");
            self::assertDirectoryExists("$basePath/globalSets/.hidden");

            // A failed write leaves the existing files in place
            $config['fields']['dddddddd-dddd-4ddd-8ddd-dddddddddddd'] = ['handle' => 'summary'];
            chmod("$basePath/fields", 0555);
            try {
                $pc->writeYamlFiles(true);
                self::fail('writeYamlFiles() should have failed');
            } catch (YiiException $e) {
                self::assertStringContainsString('is not writable', $e->getMessage());
            }
            self::assertFileExists("$basePath/entryTypes/foo--$entryTypeUid.yaml");
            self::assertFileExists("$basePath/project.yaml");
            self::assertTrue($pc->getHadFileWriteIssues());
        } finally {
            if (is_dir("$basePath/fields")) {
                chmod("$basePath/fields", 0775);
            }
            FileHelper::removeDirectory($basePath);
            Craft::$app->getCache()->delete(ProjectConfig::FILE_ISSUES_CACHE_KEY);
            $globalProjectConfig->folderName = $originalFolderName;
        }
    }

    /**
     * @see https://github.com/craftcms/cms/issues/21934
     */
    public function testWritingYamlFilesKeepsFoldersWhenDirectoryListingsOmitDotEntries(): void
    {
        $globalProjectConfig = Craft::$app->getProjectConfig();
        $originalFolderName = $globalProjectConfig->folderName;
        $globalProjectConfig->folderName = 'project-' . StringHelper::randomString(8);
        $basePath = Craft::$app->getPath()->getProjectConfigPath();

        $siteUid1 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $siteUid2 = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $pc = $this->make(ProjectConfig::class, [
            'getCurrentWorkingConfig' => new ProjectConfigData([
                'dateModified' => 1,
                'sites' => [
                    $siteUid1 => ['handle' => 'en'],
                    $siteUid2 => ['handle' => 'de'],
                ],
            ]),
        ]);

        try {
            FileHelper::writeToFile("$basePath/sections/old--cccccccc-cccc-4ccc-8ccc-cccccccccccc.yaml", "handle: old\n");
            self::$hideDotEntries = true;
            $pc->writeYamlFiles(true);
            self::$hideDotEntries = false;

            self::assertFileExists("$basePath/sites/en--$siteUid1.yaml");
            self::assertFileExists("$basePath/sites/de--$siteUid2.yaml");
            self::assertDirectoryDoesNotExist("$basePath/sections");
        } finally {
            self::$hideDotEntries = false;
            FileHelper::removeDirectory($basePath);
            $globalProjectConfig->folderName = $originalFolderName;
        }
    }

    public function testApplyingConfigChangesDoesNotExposePartialElementSourcesToSectionHandlers(): void
    {
        $projectConfig = new ProjectConfig();
        $internalConfig = new ReadOnlyProjectConfigData([], $projectConfig);
        $currentWorkingConfig = new ProjectConfigData([], $projectConfig);

        $internalConfigProperty = new \ReflectionProperty(ProjectConfig::class, '_internalConfig');
        $internalConfigProperty->setValue($projectConfig, $internalConfig);

        $currentWorkingConfigProperty = new \ReflectionProperty(ProjectConfig::class, '_currentWorkingConfig');
        $currentWorkingConfigProperty->setValue($projectConfig, $currentWorkingConfig);

        $incomingConfig = [
            'elementSources' => [
                Category::class => [[
                    'defaultSort' => ['structure', 'asc'],
                    'tableAttributes' => ['link'],
                    'type' => 'native',
                    'key' => 'group:bedad454-861f-4d7f-b0f6-40ce023cffc5',
                    'disabled' => false,
                ]],
            ],
            'sections' => [
                'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' => [
                    'siteSettings' => [
                        'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb' => [
                            'hasUrls' => true,
                            'uriFormat' => 'test/{slug}',
                            'template' => 'test/_entry',
                            'enabledByDefault' => true,
                        ],
                    ],
                    'entryTypes' => ['cccccccc-cccc-cccc-cccc-cccccccccccc'],
                ],
            ],
        ];

        $externalConfig = new ReadOnlyProjectConfigData($incomingConfig, $projectConfig);
        $externalConfigProperty = new \ReflectionProperty(ProjectConfig::class, '_externalConfig');
        $externalConfigProperty->setValue($projectConfig, $externalConfig);

        $originalProjectConfig = Craft::$app->getProjectConfig();
        $originalElementSources = Craft::$app->getElementSources();
        $handlerWasCalled = false;

        Craft::$app->set('projectConfig', $projectConfig);
        Craft::$app->set('elementSources', new \craft\services\ElementSources());

        $projectConfig->onAdd(ProjectConfig::PATH_SECTIONS . '.{uid}', function () use (&$handlerWasCalled): void {
            $handlerWasCalled = true;
            Craft::$app->getElementSources()->getSources(Category::class);
        });

        try {
            $projectConfig->applyConfigChanges($incomingConfig);
        } finally {
            Craft::$app->set('projectConfig', $originalProjectConfig);
            Craft::$app->set('elementSources', $originalElementSources);
        }

        self::assertTrue($handlerWasCalled);
    }

    public function testApplyingConfigChangesRemovesDependentPluginConfigBeforeFields(): void
    {
        $fieldUid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $blockTypeUid = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $currentConfig = [
            'fields' => [
                $fieldUid => [
                    'name' => 'Blocks',
                    'handle' => 'blocks',
                    'type' => 'myplugin\\Field',
                    'settings' => ['minBlocks' => 0],
                ],
            ],
            'myPlugin' => [
                'blockTypes' => [
                    $blockTypeUid => [
                        'field' => $fieldUid,
                        'name' => 'Text',
                        'fieldLayouts' => [
                            'cccccccc-cccc-4ccc-8ccc-cccccccccccc' => [
                                'tabs' => [[
                                    'name' => 'Content',
                                    'elements' => [['type' => CustomField::class]],
                                ]],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $projectConfig = new ProjectConfig();
        (new \ReflectionProperty(ProjectConfig::class, '_internalConfig'))
            ->setValue($projectConfig, new ReadOnlyProjectConfigData($currentConfig, $projectConfig));
        (new \ReflectionProperty(ProjectConfig::class, '_currentWorkingConfig'))
            ->setValue($projectConfig, new ProjectConfigData($currentConfig, $projectConfig));
        (new \ReflectionProperty(ProjectConfig::class, '_externalConfig'))
            ->setValue($projectConfig, new ReadOnlyProjectConfigData([], $projectConfig));

        $removed = [];
        $projectConfig->onRemove(ProjectConfig::PATH_FIELDS . '.{uid}', function (ConfigEvent $event) use (&$removed): void {
            $removed[] = $event->path;
        });
        $projectConfig->onRemove('myPlugin.blockTypes.{uid}', function (ConfigEvent $event) use (&$removed): void {
            $removed[] = $event->path;
        });

        $originalProjectConfig = Craft::$app->getProjectConfig();
        Craft::$app->set('projectConfig', $projectConfig);

        try {
            $projectConfig->applyConfigChanges([]);
        } finally {
            Craft::$app->set('projectConfig', $originalProjectConfig);
        }

        self::assertSame(["myPlugin.blockTypes.$blockTypeUid", "fields.$fieldUid"], $removed);
    }

    public function testParentHandlersFireWhenNestedValueCreatesParent(): void
    {
        $projectConfig = new ProjectConfig();
        $internalConfigProperty = new \ReflectionProperty(ProjectConfig::class, '_internalConfig');
        $internalConfigProperty->setValue($projectConfig, new ReadOnlyProjectConfigData($this->internal, $projectConfig));

        $handled = [];
        $projectConfig->onAdd('demo', function (ConfigEvent $event) use (&$handled): void {
            $handled[] = [$event->oldValue, $event->newValue];
        });

        $projectConfig->set('demo.child.key', 1);

        self::assertSame([[null, ['child' => ['key' => 1]]]], $handled);
        self::assertSame(['child' => ['key' => 1]], $projectConfig->get('demo'));
    }

    public function getConfigProvider(): array
    {
        return [
            [
                ['a' => 'b'],
                ['b' => 'c'],
                ['c' => 'a'],
                true,
                [
                    'a' => null,
                    'b' => 'c',
                    'c' => null,
                ],
            ],
            [
                ['a' => 'b'],
                null,
                ['c' => 'a'],
                true,
                [
                    'a' => 'b',
                    'b' => null,
                    'c' => null,
                ],
            ],
            [
                ['a' => 'b'],
                ['b' => 'c'],
                ['c' => 'a'],
                false,
                [
                    'a' => null,
                    'b' => null,
                    'c' => 'a',
                ],
            ],
        ];
    }

    public function setConfigProvider(): array
    {
        return [
            [
                'a.b.c',
                ['foo' => 'bar'],
            ],
            [
                'a.b',
                ['foo' => 'bar', 'bar' => ['baz']],
            ],
        ];
    }

    public static function getValueDataProvider(): array
    {
        return [
            ['a', false, 'b'],
            ['aa', false, null],
            ['aa', true, 'bb'],
            ['b', false, ['c' => 'd']],
            ['b.c', false, 'd'],
            ['ee.1', true, 22],
            ['ee', true, [11, 22, 33]],
            [null, true, static::$external],
        ];
    }

    public static function setValueDataProvider(): array
    {
        return [
            ['a', 'bar'],
            ['x', ['a' => 'b']],
            ['f', null],
        ];
    }
}

namespace craft\services;

use crafttests\unit\services\ProjectConfigTest;

/**
 * Overrides `scandir()` for `craft\services` so tests can simulate file systems that don't list `.` and `..`.
 */
function scandir(string $directory): array|false
{
    $entries = \scandir($directory);
    if ($entries !== false && ProjectConfigTest::$hideDotEntries) {
        return array_values(array_diff($entries, ['.', '..']));
    }
    return $entries;
}
