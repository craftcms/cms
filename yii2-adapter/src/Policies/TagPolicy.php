<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Policies;

use craft\elements\Tag;
use CraftCms\Cms\Element\Policies\ElementPolicy;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Container\Attributes\Scoped;

#[Scoped]
class TagPolicy extends ElementPolicy
{
    public function view(CraftUser $user, Tag $tag): bool
    {
        return true;
    }

    public function save(CraftUser $user, Tag $tag): bool
    {
        // Tags aren't available to authenticated GraphQL requests, so they can't authorize changes
        // to their nested elements there
        return GqlHelper::getSchemaUser() === null;
    }

    public function duplicate(CraftUser $user, Tag $tag): bool
    {
        return true;
    }

    public function delete(CraftUser $user, Tag $tag): bool
    {
        return true;
    }
}
