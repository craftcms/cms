<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Gql\Contracts\GqlInlineFragmentInterface;

it('resolves inline fragments on entry types whose handle the field overrides', function () {
    $paragraph = EntryType::factory()->create(['handle' => 'paragraph']);
    $field = new Matrix([
        'handle' => 'myMatrix',
        'entryTypes' => [['uid' => $paragraph->uid, 'handle' => 'textBlock']],
    ]);

    // The GraphQL schema names the type after the entry type's own handle
    $fragmentEntity = $field->getGqlFragmentEntityByName('paragraph_Entry');

    expect($fragmentEntity->getEagerLoadingPrefix())->toBe('paragraph')
        ->and(fn (): GqlInlineFragmentInterface => $field->getGqlFragmentEntityByName('textBlock_Entry'))->toThrow(InvalidArgumentException::class);
});
