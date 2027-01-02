<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\Benchmark;

use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Support\Once;
use Tally\Attribute\Before;
use Tally\Attribute\Warmup;

use function CraftCms\Cms\t;

/**
 * Code that runs on most control panel requests, measured without the noise of booting the application.
 *
 * These are memoized for the rest of a request, so each benchmark clears its memo and measures what the first call
 * in a request costs. The warmup call loads their classes first, so that isn't counted.
 *
 * PHP's cycle collector is off, so the memory of a call only depends on what the call allocates. The collector runs
 * whenever its buffer of possible garbage cycles fills up, and booting and the warmup call fill much of that buffer.
 * Whether a collection freed memory during the counted call depended on what booting allocated, so changes outside the
 * measured code moved its memory by several percent.
 */
#[Warmup(1)]
class HotPathBench extends BenchCase
{
    private User $editor;

    /** @var string[] */
    private array $permissions;

    #[Before]
    public function boot(): void
    {
        gc_disable();

        $app = $this->createApplication();
        $this->editor = User::query()->where('username', 'editor')->firstOrFail();
        $this->actingAs($app, $this->editor);

        // What an entries index or a dashboard checks for each section: some held, some not
        $this->permissions = Section::query()->pluck('uid')
            ->flatMap(fn (string $uid): array => ["viewEntries:$uid", "saveEntries:$uid", "viewPeerEntryDrafts:$uid", "deleteEntries:$uid"])
            ->all();
    }

    /**
     * The control panel's config, which every Inertia response shares.
     */
    public function benchCpConfig(): void
    {
        Once::flush();
        Cp::config();
    }

    /**
     * A non-admin's permission checks across every section.
     */
    public function benchPermissionChecks(): void
    {
        $userPermissions = app()->build(UserPermissions::class);

        foreach ($this->permissions as $permission) {
            $userPermissions->doesUserHavePermission($this->editor->id, $permission);
        }
    }

    /**
     * Building every field layout, as the entries index and field settings do.
     */
    public function benchFieldLayouts(): void
    {
        $fields = app(Fields::class);
        $fields->invalidateCaches();
        $fields->getAllLayouts();
    }

    /**
     * Translating messages with parameters, which skip the memo of translated strings.
     */
    public function benchTranslate(): void
    {
        for ($i = 0; $i < 100; $i++) {
            t('{count} entries', ['count' => $i]);
        }
    }
}
