<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Factories\UserFactory;
use CraftCms\Cms\Edition;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\User\Users;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function () {
    Edition::set(Edition::Pro);

    actingAs(User::findOne());

    $this->cpTrigger = Cms::config()->routing->cpTrigger;
});

it('requires login', function () {
    auth()->logout();

    get("/{$this->cpTrigger}/users")
        ->assertRedirect(Cms::config()->routing->cpTrigger.'/login');
});

it('requires the viewUsers permission', function () {
    get("/{$this->cpTrigger}/users/all")->assertOk();

    Gate::before(fn ($user, $ability): ?false => $ability === 'viewUsers' ? false : null);

    get("/{$this->cpTrigger}/users")->assertForbidden();
});

it('returns an Inertia response with elements and pagination', function () {
    get("/{$this->cpTrigger}/users/all?viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('users/Index')
            ->has('data')
            ->has('pagination')
            ->has('sort')
            ->has('sources')
        );
});

it('sends the bare index to the “all users” source it shows', function () {
    // The nav links “All users” by its slug, so landing there highlights it
    // rather than the Users item.
    get("/{$this->cpTrigger}/users?".http_build_query(['per_page' => 2]))
        ->assertRedirectContains("/{$this->cpTrigger}/users/all?per_page=2");

    get("/{$this->cpTrigger}/users/all")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('slug', 'all')
            ->where('source.key', '*')
        );
});

it('selects the source matching the slug in the path', function () {
    get("/{$this->cpTrigger}/users/admins")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            // The raw slug echoes back so client reloads stay on this source;
            // the resolved key drives which source is active.
            ->where('slug', 'admins')
            ->where('source.key', 'admins')
        );
});

it('selects a user group source by its handle', function () {
    $group = UserGroup::factory()->create(['handle' => 'authors']);

    get("/{$this->cpTrigger}/users/authors")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('source.key', "group:{$group->uid}")
        );
});

it('scopes the list to the selected group', function () {
    $group = UserGroup::factory()->create();

    $user = UserFactory::new()->createElement();
    app(Users::class)->assignUserToGroups($user->id, [$group->id]);

    UserFactory::new()->createElement();

    get("/{$this->cpTrigger}/users?".http_build_query([
        'source' => "group:{$group->uid}",
        'viewMode' => 'table',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.total', 1)
        );
});

it('falls back to the default source for an unknown slug', function () {
    get("/{$this->cpTrigger}/users/not-a-real-group")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('source.key', '*')
        );
});

it('paginates users via query params', function () {
    foreach (range(1, 4) as $ignored) {
        UserFactory::new()->createElement();
    }

    get("/{$this->cpTrigger}/users/all?".http_build_query(['per_page' => 2, 'viewMode' => 'table']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.per_page', 2)
            ->count('data', 2)
        );
});

it('exposes whether the current user can register users', function () {
    get("/{$this->cpTrigger}/users/all")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('canRegisterUsers', true)
            ->has('newUserLabel')
        );
});

it('404s on Solo', function () {
    // WrongEditionException only renders its 404 outside debug mode.
    config()->set('app.debug', false);

    Edition::set(Edition::Solo);

    get("/{$this->cpTrigger}/users")->assertNotFound();
});

it('crumbs the “all users” source by name', function () {
    get("/{$this->cpTrigger}/users/all")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->count('crumbs', 2)
            ->where('crumbs.0.label', 'Users')
            ->where('crumbs.0.href', fn ($href): bool => str_ends_with((string) $href, "/{$this->cpTrigger}/users"))
            ->where('crumbs.1.label', 'All users')
        );
});

it('adds an unlinked source crumb whose switcher links the source’s own slug URL', function () {
    // Every user source publishes the slug that selects it, so the switcher
    // links `users/admins` rather than a `?source=` query.
    get("/{$this->cpTrigger}/users/admins")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->count('crumbs', 2)
            ->where('crumbs.0.label', 'Users')
            ->where('crumbs.1.label', 'Admins')
            ->where('crumbs.1.href', null)
            ->where('crumbs.1.items', function ($actions) {
                $selected = collect($actions)->where('selected', true);

                return $selected->pluck('label')->all() === ['Admins']
                    && str_ends_with((string) $selected->first()['href'], "/{$this->cpTrigger}/users/admins");
            })
        );
});
