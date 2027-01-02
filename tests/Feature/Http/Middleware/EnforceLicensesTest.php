<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\EnforceLicenses;
use CraftCms\Cms\License\License;
use CraftCms\Cms\Shared\Enums\LicenseKeyStatus;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function () {
    $this->middleware = app(EnforceLicenses::class);

    TemplateMode::set(TemplateMode::Cp);
});

it('passes through if no user is authenticated', function () {
    $request = Request::create('foo');
    $request->setUserResolver(fn (): null => null);

    $result = $this->middleware->handle($request, fn (): string => 'bar');

    expect($result)->toBe('bar');
});

it('passes through if edition can test', function () {
    $request = Request::create('foo');
    $request->setUserResolver(fn () => Mockery::mock(CraftUser::class));

    $result = $this->middleware->handle($request, fn (): string => 'bar');

    expect($result)->toBe('bar');
});

it('passes through if no license issues', function () {
    putenv('CRAFT_NO_TRIALS=true');

    $mockLicense = Mockery::mock(License::class)->makePartial();
    $mockLicense->shouldReceive('issues')
        ->once()
        ->with([LicenseKeyStatus::Trial->value, LicenseKeyStatus::Astray->value, 'wrong_edition'])
        ->andReturn([]);
    $middleware = new EnforceLicenses($mockLicense);

    $request = Request::create('foo');
    $request->setUserResolver(fn () => Mockery::mock(CraftUser::class));

    $result = $middleware->handle($request, fn (): string => 'bar');

    expect($result)->toBe('bar');

    putenv('CRAFT_NO_TRIALS');
});

it('shows licensing screen when license issues exist', function () {
    putenv('CRAFT_NO_TRIALS=true');

    $licenseIssues = [['Issue 1', 'Description 1', 'sku1']];
    $hash = 'abc123';

    $mockLicense = Mockery::mock(License::class)->makePartial();
    $mockLicense->shouldReceive('issues')->andReturn($licenseIssues);
    $mockLicense->shouldReceive('issuesHash')->with($licenseIssues)->andReturn($hash);
    $mockLicense->shouldReceive('shunCookieName')->andReturn('craft_license_shun');
    $middleware = new EnforceLicenses($mockLicense);

    $request = Request::create('foo');
    $request->headers->set('X-Inertia', 'true');
    $request->setUserResolver(fn () => Mockery::mock(CraftUser::class));

    $result = $middleware->handle($request, fn (): Response => new Response);

    expect($result->getStatusCode())->toBe(402);
    expect($result->headers->get('Cache-Control'))->toBe('no-store, private');
    expect($result->getData(true))
        ->component->toBe('licensing/Issues')
        ->props->issues->toBe(['Description 1'])
        ->props->hash->toBe($hash);

    putenv('CRAFT_NO_TRIALS');
});

it('lets action requests through, so the licensing screen’s own requests work', function () {
    putenv('CRAFT_NO_TRIALS=true');

    $mockLicense = Mockery::mock(License::class)->makePartial();
    $mockLicense->shouldReceive('issues')->andReturn([['Issue 1', 'Description 1', ['type' => 'cms-edition', 'edition' => 'pro', 'licenseId' => 1]]]);
    app()->instance(License::class, $mockLicense);
    actingAs(User::findOne());
    $cpTrigger = Cms::config()->routing->cpTrigger;
    $actionTrigger = Cms::config()->routing->actionTrigger;

    get("/{$cpTrigger}/dashboard")->assertPaymentRequired();
    get("/{$cpTrigger}/{$actionTrigger}/app/api-headers")->assertOk();

    putenv('CRAFT_NO_TRIALS');
});

it('shows the licensing screen when the shun cookie is malformed', function (string $cookie) {
    putenv('CRAFT_NO_TRIALS=true');

    $licenseIssues = [['Issue 1', 'Description 1', ['type' => 'cms-edition', 'edition' => 'pro', 'licenseId' => 1]]];
    $mockLicense = Mockery::mock(License::class)->makePartial();
    $mockLicense->shouldReceive('issues')->andReturn($licenseIssues);
    app()->instance(License::class, $mockLicense);
    actingAs(User::findOne());
    $cpTrigger = Cms::config()->routing->cpTrigger;
    $cookie = str_replace('{hash}', $mockLicense->issuesHash($licenseIssues), $cookie);

    $this->withCookie($mockLicense->shunCookieName(), $cookie)
        ->get("/{$cpTrigger}/dashboard")
        ->assertPaymentRequired()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('licensing/Issues', false)
            ->where('duration', 21));

    putenv('CRAFT_NO_TRIALS');
})->with([
    'not JSON' => 'not-json',
    'JSON string' => '"a string"',
    'JSON list' => '[1,2]',
    'no hash' => '{"timestamp":"2026-01-01T00:00:00+00:00","count":3}',
    'invalid timestamp' => '{"hash":"{hash}","timestamp":"not a date","count":3}',
]);
