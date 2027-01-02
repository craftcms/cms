<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    $this->tempDir = sys_get_temp_dir().'/craft-template-request-test-'.uniqid();

    File::ensureDirectoryExists($this->tempDir);
    $this->tempDir = realpath($this->tempDir) ?: $this->tempDir;
    File::put($this->tempDir.'/index.twig', 'homepage-template');

    Aliases::set('@templates', $this->tempDir);
    TemplateMode::set(TemplateMode::Site);
});

afterEach(function (): void {
    File::deleteDirectory($this->tempDir);
});

it('renders the homepage template through the frontend fallback route', function (): void {
    $this->get('/')
        ->assertOk()
        ->assertSeeText('homepage-template');
});

it('requires a login before rendering protected Blade templates', function (string $directive): void {
    view()->addLocation($this->tempDir);
    File::put($this->tempDir.'/_access.blade.php', $directive);
    File::put($this->tempDir.'/members.blade.php', "@include('_access') Members only");

    $this->get('/members')->assertUnauthorized();

    Cms::config()->routing->loginPath = 'member/login';
    $this->get('/members')->assertRedirect(Url::siteUrl('member/login'));

    $this->actingAs(User::find()->admin()->one())->get('/members')
        ->assertOk()
        ->assertSeeText('Members only');
})->with(['@craftRequireLogin', '@craftRequireAdmin']);

it('requires a login before rendering templates that combine Blade and Twig', function (string $partial, string $partialContents, string $page, string $pageContents): void {
    view()->addLocation($this->tempDir);
    File::put("{$this->tempDir}/{$partial}", $partialContents);
    File::put("{$this->tempDir}/{$page}", $pageContents);

    $this->get('/members')->assertUnauthorized();
})->with([
    'Blade including Twig' => ['_access.twig', '{% requireLogin %}', 'members.blade.php', "@include('_access') Members only"],
    'Twig rendering Blade' => ['_access.blade.php', '@craftRequireLogin', 'members.twig', "{{ blade('_access') }} Members only"],
]);

it('returns the response a Twig partial chooses when a Blade template includes it', function (): void {
    view()->addLocation($this->tempDir);
    File::put($this->tempDir.'/_admin.twig', '{% requireAdmin %}');
    File::put($this->tempDir.'/_redirect.twig', "{% redirect 'elsewhere' %}");
    File::put($this->tempDir.'/admins.blade.php', "@include('_admin') Admins only");
    File::put($this->tempDir.'/moved.blade.php', "@include('_redirect') Moved");
    $user = UserModel::factory()->create(['admin' => false])->asElement();

    $this->actingAs($user)->get('/admins')->assertForbidden();
    $this->get('/moved')->assertRedirect(Url::url('elsewhere'));
});

it('returns 500 when a Blade template throws an error caused by an access denial', function (): void {
    File::put($this->tempDir.'/broken.blade.php', '@php throw new RuntimeException("Broken", previous: new Illuminate\Auth\Access\AuthorizationException()); @endphp');

    $this->get('/broken')->assertInternalServerError();
});

it('requires a login before rendering protected Blade views from Laravel routes', function (): void {
    view()->addLocation($this->tempDir);
    File::put($this->tempDir.'/_members.blade.php', '@craftRequireLogin Members only');
    Route::view('members-view', '_members')->middleware('web');
    $loggedLevels = [];
    Log::listen(function (MessageLogged $message) use (&$loggedLevels): void {
        $loggedLevels[] = $message->level;
    });

    $this->get('/members-view')->assertUnauthorized();

    expect($loggedLevels)->not->toContain('error');
});

it('returns 403 when a user lacks the permission required by a Blade template', function (): void {
    File::put($this->tempDir.'/members.blade.php', '@craftRequirePermission("editUsers") Members only');
    $user = UserModel::factory()->create(['admin' => false])->asElement();

    $this->actingAs($user)->get('/members')->assertForbidden();
});

it('does not render CP views through the frontend fallback route', function (): void {
    $this->get('/'.Cms::config()->routing->cpTrigger.'/mail/system-message-text?textBody=<script>alert(1)</script>')
        ->assertNotFound()
        ->assertDontSee('<script>alert(1)</script>', false);
});

it('does not replace fixed route 404 responses with public templates', function (): void {
    File::put($this->tempDir.'/fixed-404.twig', 'public-template');

    Route::middleware(['web', 'craft', 'craft.web'])
        ->get('fixed-404', fn () => abort(404));

    $this->get('/fixed-404')
        ->assertNotFound();
});
