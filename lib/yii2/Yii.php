<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

use craft\helpers\FileHelper;
use yii\BaseYii;
use yii\di\Container;

/**
 * @inheritdoc
 */
class Yii extends BaseYii
{
    /**
     * @var string[] Record of all registered aliases and the paths they map to.
     */
    private static array $_aliasPaths = [];

    /**
     * @var bool Whether [[$aliasPaths]] has changed since it was last sorted.
     */
    private static bool $_aliasesChanged = false;

    /**
     * @inheritdoc
     */
    public static function getAlias($alias, $throwException = true)
    {
        $match = self::closestAlias((string)$alias);

        if ($match === null) {
            return parent::getAlias($alias, $throwException);
        }

        [$name, $path] = $match;
        return $path . substr($alias, strlen($name));
    }

    /**
     * @inheritdoc
     */
    public static function getRootAlias($alias)
    {
        return self::closestAlias((string)$alias)[0] ?? parent::getRootAlias($alias);
    }

    /**
     * @inheritdoc
     */
    public static function setAlias($alias, $path)
    {
        if (strncmp($alias, '@', 1)) {
            $alias = '@' . $alias;
        }

        $root = strstr($alias, '/', true) ?: $alias;

        if ($path !== null && is_array(static::$aliases[$root] ?? null)) {
            // BaseYii::setAlias() would re-sort all of the root alias’ children each time, which adds up with hundreds
            // of icon aliases. closestAlias() doesn’t depend on their order, so just add this one.
            static::$aliases[$root][$alias] = strncmp($path, '@', 1) ? rtrim($path, '\\/') : static::getAlias($path);
        } else {
            parent::setAlias($alias, $path);
        }

        self::$_aliasPaths[$alias] = FileHelper::normalizePath($path);
        self::$_aliasesChanged = true;
    }

    /**
     * Swaps the beginning of a path with the most specific alias we can find, if any.
     *
     * @since 3.0.3
     */
    public static function alias(string $path): string
    {
        // Do the alias paths need to be sorted?
        if (self::$_aliasesChanged) {
            $lengths = [];
            foreach (self::$_aliasPaths as $aliasPath) {
                $lengths[] = strlen($aliasPath);
            }
            array_multisort($lengths, SORT_DESC, SORT_NUMERIC, self::$_aliasPaths);
            self::$_aliasesChanged = false;
        }

        $path = FileHelper::normalizePath($path);
        foreach (self::$_aliasPaths as $alias => $aliasPath) {
            if (str_starts_with($path . DIRECTORY_SEPARATOR, $aliasPath . DIRECTORY_SEPARATOR)) {
                return $alias . str_replace('\\', '/', substr($path, strlen($aliasPath)));
            }
        }
        return $path;
    }

    /**
     * Returns the most specific registered alias that the given alias begins with, if its root alias has any children.
     *
     * @return array{string,string}|null The alias’ name and path
     */
    private static function closestAlias(string $alias): ?array
    {
        $aliases = static::$aliases[strstr($alias, '/', true) ?: $alias] ?? null;

        if (!is_array($aliases)) {
            return null;
        }

        // Check the alias itself, followed by each of its parents
        while (!isset($aliases[$alias])) {
            $pos = strrpos($alias, '/');
            if ($pos === false) {
                return null;
            }
            $alias = substr($alias, 0, $pos);
        }

        return [$alias, $aliases[$alias]];
    }
}

Yii::$container = new Container();
