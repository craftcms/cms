<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Controllers\Updates\UpdatesController;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Update\Data\Update;
use CraftCms\Cms\Update\Data\UpdateRelease;
use CraftCms\Cms\Update\Enums\UpdateStatus;
use CraftCms\Cms\User\Elements\User;
use Symfony\Component\DomCrawler\Crawler;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::find()->one());
});

it('requires authentication', function (): void {
    auth()->logout();

    postJson(action([UpdatesController::class, 'check']))
        ->assertUnauthorized();
});

it('can check for updates only if cached', function (): void {
    postJson(action([UpdatesController::class, 'check'], ['onlyIfCached' => true]))
        ->assertJson([
            'cached' => false,
        ]);
});

it('can check for updates without cache', function (): void {
    postJson(action([UpdatesController::class, 'check'], ['onlyIfCached' => false]))
        ->assertJson([
            'total' => 0,
            'critical' => false,
            'allowUpdates' => true,
        ]);
});

it('still reports releases but omits update actions without Composer', function (): void {
    $this->partialMock(Composer::class)->shouldReceive('getIsAvailable')->andReturnFalse();

    postJson(action([UpdatesController::class, 'cache']), [
        'includeDetails' => true,
        'updates' => [
            'cms' => new Update(packageName: 'craftcms/cms', releases: [new UpdateRelease('100.0.0')])->toArray(),
            'plugins' => [],
        ],
    ])->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('allowUpdates', false)
        ->assertJsonPath('allowPurchases', true)
        ->assertJsonPath('updates.cms.latestVersion', '100.0.0')
        ->assertJsonMissingPath('updates.cms.ctaText');
});

it('sanitizes formatted update notices before returning them', function (): void {
    loadTestPlugin();

    $response = postJson(action([UpdatesController::class, 'cache']), [
        'includeDetails' => true,
        'updates' => [
            'cms' => new Update(
                status: UpdateStatus::EXPIRED,
                packageName: 'craftcms/cms',
                renewalPrice: 99,
                renewalCurrency: 'USD',
                renewalUrl: 'https://console.craftcms.com/licenses/renew',
            )->toArray(),
            'plugins' => [
                'test-plugin' => new Update(
                    packageName: 'craftcms/test-plugin',
                    abandoned: true,
                    replacementName: 'Replacement<script>alert(1)</script>',
                    replacementHandle: 'replacement" onclick="alert(1)',
                )->toArray(),
            ],
        ],
    ])->assertOk();

    expect($response->json('updates.cms.statusText'))->toContain('<strong>Your license has expired!</strong>');
    $notice = new Crawler($response->json('updates.plugins.0.statusText'));
    expect($notice->filter('strong')->text())->toBe('This plugin is no longer maintained.')
        ->and($notice->filter('script, [onclick]')->count())->toBe(0)
        ->and($notice->filter('a')->text())->toBe('Replacement<script>alert(1)</script>');
});

it('can include details', function (): void {
    postJson(action([UpdatesController::class, 'check'], ['includeDetails' => true]))
        ->assertJson([
            'total' => 0,
            'critical' => false,
            'allowUpdates' => true,
            'updates' => [
                'cms' => [
                    'status' => UpdateStatus::ELIGIBLE->value,
                ],
                'plugins' => [],
            ],
        ]);
});

it('can cache new update info', function (): void {
    loadTestPlugin();

    postJson(action([UpdatesController::class, 'cache'], [
        'updates' => [
            'cms' => new Update(packageName: 'craftcms/cms')->toArray(),
            'plugins' => [
                'test-plugin' => new Update(
                    packageName: 'craftcms/test-plugin',
                    releases: [
                        new UpdateRelease('1.0.1'),
                    ]
                )->toArray(),
            ],
        ],
    ]))->assertOk();

    postJson(action([UpdatesController::class, 'check'], ['includeDetails' => true]))
        ->assertJson([
            'total' => 1,
            'critical' => false,
            'allowUpdates' => true,
            'updates' => [
                'cms' => [
                    'status' => UpdateStatus::ELIGIBLE->value,
                ],
                'plugins' => [
                    ['packageName' => 'craftcms/test-plugin'],
                ],
            ],
        ]);
});

it('returns whether releases are critical and the advisories they patch', function (): void {
    $advisory = [
        'ghsaId' => 'GHSA-abcd-efgh-ijkl',
        'cveId' => 'CVE-2026-12345',
        'severity' => 'high',
        'summary' => 'Stored XSS in entry titles',
        'url' => 'https://github.com/craftcms/cms/security/advisories/GHSA-abcd-efgh-ijkl',
        'affectedVersions' => '>= 6.0.0, < 6.0.3 || >= 5.0.0, < 5.8.4',
    ];

    postJson(action([UpdatesController::class, 'cache']), [
        'includeDetails' => true,
        'updates' => [
            'cms' => [
                'packageName' => 'craftcms/cms',
                'releases' => [
                    ['version' => '6.0.3', 'critical' => true, 'securityAdvisories' => [$advisory]],
                    ['version' => '6.0.2', 'critical' => false],
                ],
            ],
            'plugins' => [],
        ],
    ])->assertOk()
        ->assertJsonPath('updates.cms.releases.0.critical', true)
        ->assertJsonPath('updates.cms.releases.0.securityAdvisories', [$advisory])
        ->assertJsonPath('updates.cms.releases.1.critical', false)
        ->assertJsonPath('updates.cms.releases.1.securityAdvisories', []);
});
