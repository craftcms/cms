<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Utilities\DeprecationErrorsController;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Utility\Utilities\DeprecationErrors;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

test('unauthorized users cannot access deprecation errors utility', function (): void {
    Cms::config()->cp->disabledUtilities = [DeprecationErrors::id()];

    $logId = DB::table('deprecationerrors')->insertGetId([
        'key' => 'test-deprecation',
        'message' => 'Test deprecation message',
        'fingerprint' => md5('test-deprecation-auth'),
        'lastOccurrence' => now(),
        'file' => __FILE__,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid(),
    ]);

    getJson(action([DeprecationErrorsController::class, 'show'], ['logId' => $logId]))
        ->assertForbidden();
});

test('get deprecation error traces modal requires valid log id', function (): void {
    getJson(action([DeprecationErrorsController::class, 'show'], ['logId' => 10]))
        ->assertNotFound();
});

test('shows a deprecation error’s stack trace, latest step first', function (): void {
    $logId = DB::table('deprecationerrors')->insertGetId([
        'key' => 'test-deprecation',
        'message' => 'Use `newThing()` <instead>',
        'fingerprint' => md5('test-deprecation'),
        'lastOccurrence' => now(),
        'file' => __FILE__,
        'traces' => json_encode([
            ['file' => '/app/templates/index.twig', 'line' => 4, 'class' => null, 'method' => null, 'args' => null],
            ['file' => '/app/src/Foo.php', 'line' => 12, 'class' => 'App\\Foo', 'method' => 'bar', 'args' => '"<b>"'],
        ]),
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid(),
    ]);

    get(action([DeprecationErrorsController::class, 'show'], ['logId' => $logId]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('title', 'Stack Trace')
            ->where('ui.nodes.1.props.rows', function (Collection $rows): bool {
                [$first, $second] = $rows->all();

                return $first['step'] === 2
                    && str_contains($first['call']['html'], '<code>newThing()</code> &lt;instead&gt;')
                    && $second['step'] === 1
                    && str_contains($second['call']['html'], 'App\\<wbr>Foo::<wbr>bar("&lt;b&gt;")')
                    && str_contains($second['call']['html'], '/<wbr>app/<wbr>src/<wbr>Foo.php:12');
            })
            ->etc()
        );
});

test('delete single deprecation error', function (): void {
    $logId = DB::table('deprecationerrors')->insertGetId([
        'key' => 'test-deprecation',
        'message' => 'Test deprecation message',
        'fingerprint' => md5('test-deprecation-delete'),
        'lastOccurrence' => now(),
        'file' => __FILE__,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid(),
    ]);

    deleteJson(action([DeprecationErrorsController::class, 'destroy'], ['logId' => $logId]))
        ->assertOk();
});

test('delete all deprecation errors', function (): void {
    DB::table('deprecationerrors')->insert([
        'key' => 'test-deprecation',
        'message' => 'Test deprecation message',
        'fingerprint' => md5('test-deprecation-delete'),
        'lastOccurrence' => now(),
        'file' => __FILE__,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid(),
    ]);

    DB::table('deprecationerrors')->insert([
        'key' => 'test-deprecation-2',
        'message' => 'Test deprecation message (2)',
        'fingerprint' => md5('test-deprecation-delete-2'),
        'lastOccurrence' => now(),
        'file' => __FILE__,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid(),
    ]);

    $this->assertDatabaseCount('deprecationerrors', 2);

    deleteJson(action([DeprecationErrorsController::class, 'destroyAll']))
        ->assertOk();

    $this->assertDatabaseCount('deprecationerrors', 0);
});
