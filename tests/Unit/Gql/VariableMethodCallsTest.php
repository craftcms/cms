<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('only calls methods by a variable name in the places that are known to be safe', function (): void {
    $root = dirname(__DIR__, 3);
    $calls = [];

    foreach (['src/Gql', 'yii2-adapter/legacy/gql'] as $directory) {
        foreach (File::allFiles("$root/$directory") as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            // Method calls whose name is a variable or an expression: `->$name(…)` and `->{…}(…)`
            $count = preg_match_all('/->\s*(?:\$\w+|\{[^}]+\})\s*\(/', $file->getContents());

            if ($count > 0) {
                $calls[$directory.'/'.str_replace('\\', '/', $file->getRelativePathname())] = $count;
            }
        }
    }

    ksort($calls);

    expect($calls)->toBe([
        // The param that one of the schema's conditions is for, such as `section` for `sectionId`
        'src/Gql/ElementQueryConditionBuilder.php' => 1,
        // The condition builder's own `with` and `withTransforms` conditions, and the call in `applyArguments()`
        'src/Gql/Resolvers/ElementResolver.php' => 2,
        // The getter of a field the type defines
        'src/Gql/Types/ColorData.php' => 1,
        // `getPrev()` and `getNext()`
        'src/Gql/Types/Elements/Element.php' => 2,
    ], 'The GraphQL code calls a method by a variable name somewhere new, or no longer does where it did. Argument names come from the request, so a method named by one must be called through ElementResolver::applyArguments(), which only calls query params. If the name can’t come from a request, update this list.');
});
