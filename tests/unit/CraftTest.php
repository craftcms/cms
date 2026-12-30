<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\test\TestCase;
use ReflectionProperty;
use stdClass;
use Twig\Markup;
use Yii;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;

/**
 * Unit tests for the Craft class
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.11.4
 */
class CraftTest extends TestCase
{
    #[DataProvider('createObjectDualClassProvider')]
    public function testCreateObjectDualClass(array $config): void
    {
        $this->expectException(InvalidConfigException::class);
        Craft::createObject($config);
    }

    public static function createObjectDualClassProvider(): array
    {
        return [
            'both set' => [['class' => stdClass::class, '__class' => stdClass::class]],
            'null class' => [['class' => null, '__class' => stdClass::class]],
            'null __class' => [['class' => stdClass::class, '__class' => null]],
        ];
    }

    public function testCreateObjectSingleClass(): void
    {
        self::assertInstanceOf(stdClass::class, Craft::createObject(['class' => stdClass::class]));
        self::assertInstanceOf(stdClass::class, Craft::createObject(['__class' => stdClass::class]));
    }

    #[DataProvider('nestedAliasProvider')]
    public function testNestedAliases(string $alias, string $path, string $rootAlias): void
    {
        $this->_withNestedAliases(function () use ($alias, $path, $rootAlias): void {
            self::assertSame($path, Craft::getAlias($alias));
            self::assertSame($path, Craft::getAlias(new Markup($alias, 'UTF-8')));
            self::assertSame($rootAlias, Craft::getRootAlias($alias));
        });
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function nestedAliasProvider(): array
    {
        return [
            'root' => ['@nested', '/nested', '@nested'],
            'path in root' => ['@nested/baz.svg', '/nested/baz.svg', '@nested'],
            'child' => ['@nested/foo', '/foo', '@nested/foo'],
            'path in child' => ['@nested/foo/baz.svg', '/foo/baz.svg', '@nested/foo'],
            'trailing slash' => ['@nested/foo/', '/foo/', '@nested/foo'],
            'longest alias wins' => ['@nested/foo/bar/baz.svg', '/bar/baz.svg', '@nested/foo/bar'],
            'only whole segments match' => ['@nested/foobar', '/nested/foobar', '@nested'],
            'replaced alias' => ['@nested/replaced', '/new', '@nested/replaced'],
            'alias of another alias' => ['@nested/alias/baz.svg', '/bar/qux/baz.svg', '@nested/alias'],
        ];
    }

    public function testUnknownNestedAlias(): void
    {
        $this->_withNestedAliases(function (): void {
            self::assertFalse(Craft::getAlias('@nestedOnly/bar', false));
            self::assertFalse(Craft::getRootAlias('@nestedOnly/bar'));

            $this->expectException(InvalidArgumentException::class);
            Craft::getAlias('@nestedOnly/bar');
        });
    }

    /**
     * Registers aliases that share a root alias, from the least to the most specific, for the duration of a callback.
     */
    private function _withNestedAliases(callable $callback): void
    {
        $aliases = Craft::$aliases;
        // Craft::alias() reads these
        $aliasPaths = new ReflectionProperty(Yii::class, '_aliasPaths');
        $aliasesChanged = new ReflectionProperty(Yii::class, '_aliasesChanged');
        $oldAliasPaths = $aliasPaths->getValue();
        $oldAliasesChanged = $aliasesChanged->getValue();

        try {
            Craft::setAlias('@nested', '/nested');
            Craft::setAlias('@nested/foo', '/foo/');
            Craft::setAlias('@nested/foo/bar', '/bar');
            Craft::setAlias('@nested/replaced', '/old');
            Craft::setAlias('@nested/replaced', '/new');
            Craft::setAlias('@nested/alias', '@nested/foo/bar/qux');
            Craft::setAlias('@nestedOnly/foo', '/only');
            $callback();
        } finally {
            Craft::$aliases = $aliases;
            $aliasPaths->setValue(null, $oldAliasPaths);
            $aliasesChanged->setValue(null, $oldAliasesChanged);
        }
    }
}
