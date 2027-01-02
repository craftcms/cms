<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Auth\LoginController;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\action_url;
use function Pest\Laravel\get;

describe('renderViewWithFallback', function (): void {
    test('username prop is empty when rememberUsernameDuration is disabled', function (): void {
        Cms::config()->security->rememberUsernameDuration = 0;

        get(action([LoginController::class, 'showLogin']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('username', '')
            );
    });

    describe('front-end requests', function (): void {
        beforeEach(function (): void {
            Cms::config()->routing->loginPath = 'member/login';

            Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

            $this->templatesDir = sys_get_temp_dir().'/craft-auth-fallback-test-'.uniqid();
            File::ensureDirectoryExists($this->templatesDir);
            Aliases::set('@templates', $this->templatesDir);
            TemplateMode::set(TemplateMode::Site);
        });

        afterEach(function (): void {
            File::deleteDirectory($this->templatesDir);
        });

        test('renders the site template for the requested path when one exists', function (): void {
            File::ensureDirectoryExists($this->templatesDir.'/member');
            File::put($this->templatesDir.'/member/login.twig', 'site-login-template {{ action }}');

            get('/member/login')
                ->assertOk()
                ->assertSeeText('site-login-template '.action_url('users/login'));
        });

        test('renders the site template within each site’s base path, posting to that site', function (): void {
            Site::factory()->create(['baseUrl' => 'https://localhost/fr']);
            Sites::refreshSites();
            Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');
            File::ensureDirectoryExists($this->templatesDir.'/member');
            File::put($this->templatesDir.'/member/login.twig', 'site-login-template {{ action }}');
            (fn () => $this->isRunningInConsole = false)->call(app());

            get('https://localhost/member/login')
                ->assertOk()
                ->assertSeeText('site-login-template https://localhost/actions/users/login');

            get('https://localhost/fr/member/login')
                ->assertOk()
                ->assertSeeText('site-login-template https://localhost/fr/actions/users/login');

            url()->forceScheme('https');
            get('http://localhost/fr/member/login')
                ->assertOk()
                ->assertSeeText('site-login-template https://localhost/fr/actions/users/login');
        });

        test('falls back to the Inertia page with shared props when no site template exists', function (): void {
            get('/member/login')
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('auth/Login')
                    ->where('action', action_url('users/login'))
                    ->where('craft.actionUrl', action_url())
                );
        });
    });
});
