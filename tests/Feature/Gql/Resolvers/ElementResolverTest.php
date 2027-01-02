<?php

declare(strict_types=1);

use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Resolvers\ElementResolver;
use CraftCms\Cms\Gql\Resolvers\Elements\EloquentElement;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\UserGroup;

use function Pest\Laravel\actingAs;

// Every element resolver, so a new one is covered as soon as it's added. The Eloquent element resolver is left out, as
// it gets its element type from the name of the query it resolves, which `prepareRootQuery()` doesn't pass on.
$resolverClasses = [];

foreach (glob(dirname(__DIR__, 4).'/src/Gql/Resolvers/Elements/*.php') as $path) {
    $name = basename($path, '.php');
    $resolverClass = "CraftCms\\Cms\\Gql\\Resolvers\\Elements\\$name";

    if (is_subclass_of($resolverClass, ElementResolver::class) && $resolverClass !== EloquentElement::class) {
        $resolverClasses[$name] = [$resolverClass];
    }
}

beforeEach(function (): void {
    actingAs(User::findOne());
    app(Gql::class)->flushCaches();
});

it('only lets arguments set query params, whichever resolver applies them', function (string $resolverClass): void {
    $section = Section::factory()->create();
    $group = UserGroup::factory()->create();

    // Entries need a section and addresses need a user group, or their resolvers return before applying arguments
    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["sections.{$section->uid}:read", "usergroups.{$group->uid}:read"],
    ]));

    expect(fn () => $resolverClass::prepareRootQuery(['whereRaw' => '1=1']))->toThrow(GqlException::class);
})->with($resolverClasses);
