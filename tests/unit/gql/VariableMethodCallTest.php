<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use craft\gql\base\ElementResolver;
use craft\helpers\FileHelper;
use craft\test\TestCase;
use ReflectionClass;

/**
 * Tests that the GraphQL code only calls methods by a variable name where the name is known to be safe.
 */
class VariableMethodCallTest extends TestCase
{
    public function testVariableMethodCallsAreKnown(): void
    {
        $dir = dirname((new ReflectionClass(ElementResolver::class))->getFileName(), 2);
        $counts = [];

        foreach (FileHelper::findFiles($dir, ['only' => ['*.php']]) as $file) {
            // `->$name(` and `->{…}(`
            $count = preg_match_all('/->\s*(?:\$\w+|\{[^}]+\})\s*\(/', file_get_contents($file));

            if ($count !== 0) {
                $counts[str_replace('\\', '/', substr($file, strlen($dir) + 1))] = $count;
            }
        }

        ksort($counts);

        self::assertSame([
            // The method is named after an ID param in the conditions the schema enforces, such as `section`
            'ElementQueryConditionBuilder.php' => 1,
            // The conditions the condition builder extracts (`with` and `withTransforms`), and `applyArguments()`
            'base/ElementResolver.php' => 2,
            // `getPrev()` and `getNext()`, for the `prev` and `next` fields
            'types/elements/Element.php' => 2,
        ], $counts, 'Argument names that come from a request must go through `ElementResolver::applyArguments()`, which only calls query params. If a new call’s method name can’t come from a request, add it to this list.');
    }
}
