<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\models;

use Codeception\Attribute\DataProvider;
use craft\helpers\Json;
use craft\models\Update;
use craft\models\UpdateRelease;
use craft\models\Updates;
use craft\test\TestCase;
use yii\base\Behavior;

/**
 * Unit tests for the Update model.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class UpdateTest extends TestCase
{
    public function testReleasesAreInstantiated(): void
    {
        $update = new Update([
            'packageName' => 'craftcms/cms',
            // @phpstan-ignore mspirkovYii2.baseObjectInstantiationValidation (raw release data, as sent by the API and request)
            'releases' => [
                ['version' => '5.99.0', 'critical' => true, 'notes' => 'Notes'],
            ],
        ]);

        self::assertCount(1, $update->releases);
        self::assertInstanceOf(UpdateRelease::class, $update->releases[0]);
        self::assertSame('5.99.0', $update->releases[0]->version);
        self::assertTrue($update->releases[0]->critical);
        self::assertSame('Notes', $update->releases[0]->notes);
    }

    public function testJsonEncodedReleasesAreInstantiated(): void
    {
        $update = new Update([
            'packageName' => 'craftcms/cms',
            // @phpstan-ignore mspirkovYii2.baseObjectInstantiationValidation (raw release data, as sent by the API and request)
            'releases' => Json::encode([
                ['version' => '5.99.0'],
            ]),
        ]);

        self::assertCount(1, $update->releases);
        self::assertSame('5.99.0', $update->releases[0]->version);
    }

    #[DataProvider('releaseConfigProvider')]
    public function testReleaseBehaviorsAndEventHandlersAreRemoved(mixed $releases): void
    {
        $updates = new Updates([
            // @phpstan-ignore mspirkovYii2.baseObjectInstantiationValidation (raw release data, as sent by the API and request)
            'cms' => [
                'packageName' => 'craftcms/cms',
                'releases' => $releases,
            ],
        ]);

        $release = $updates->cms->releases[0];
        self::assertSame('5.99.0', $release->version);
        self::assertNull($release->getBehavior('foo'));
        self::assertFalse($release->hasEventHandlers('foo'));
    }

    public static function releaseConfigProvider(): array
    {
        $releases = [
            [
                'version' => '5.99.0',
                'as foo' => ['class' => Behavior::class],
                'on foo' => 'trim',
            ],
        ];

        return [
            'array' => [$releases],
            'json' => [Json::encode($releases)],
        ];
    }
}
