<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\Concerns;

use CraftCms\Cms\Auth\SessionAuth;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Support\Facades\Gate;

use function CraftCms\Cms\currentUser;

trait EnforcesPermissions
{
    protected function enforeSitePermission(Site $site): void
    {
        if (! Sites::isMultiSite()) {
            return;
        }

        $this->requirePermission('editSite:'.$site->uid);
    }

    protected function enforceEditEntryPermissions(Entry $entry, bool $duplicate = false): void
    {
        if (! $duplicate) {
            Gate::authorize('save', $entry);

            return;
        }

        // A duplicate is a new entry, so check whether the user can create one
        $id = $entry->id;
        $entry->id = null;

        try {
            Gate::authorize('save', $entry);
        } finally {
            $entry->id = $id;
        }
    }

    protected function requireSessionAuthorization(string $permission): void
    {
        if (! SessionAuth::checkAuthorization($permission)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    protected function requirePermission(string $permission): void
    {
        if (! $user = currentUser()) {
            abort(403, 'User is not authenticated.');
        }

        if (! $user->can($permission)) {
            abort(403, 'User is not permitted to perform this action.');
        }
    }

    protected function requireAdmin(): void
    {
        abort_unless(currentUser()->isAdmin(), 403, 'User is not permitted to perform this action.');
    }
}
