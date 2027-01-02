<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Factories\UserFactory;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Events\ElementEditorPayloadResolving;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Http\Controllers\Users\UsersController;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function () {
    Edition::set(Edition::Pro);

    actingAs(User::findOne());
});

it('requires login', function () {
    auth()->logout();

    get(action([UsersController::class, 'create']))->assertRedirect(Cms::config()->routing->cpTrigger.'/login');
    get(action([UsersController::class, 'edit']))->assertRedirect(Cms::config()->routing->cpTrigger.'/login');
});

describe('create', function () {
    test('create redirects to edit screen for new user', function () {
        get(action([UsersController::class, 'create']))
            ->assertRedirectContains('users/');
    });

    // The draft has no email or username yet, which the editor's metadata has
    // to survive.
    test('the new draft’s edit screen renders', function () {
        $redirect = get(action([UsersController::class, 'create']))->headers->get('Location');

        get($redirect)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('users/Edit')
                ->has('metadataHtml'));
    });

    test('create requires proper authorization', function () {
        Gate::before(function ($user, $ability) {
            if ($ability === 'registerUsers') {
                return false;
            }

            return null;
        });

        get(action([UsersController::class, 'create']))
            ->assertForbidden();
    });
});

describe('edit', function () {
    // `action()` resolves this controller action to `myaccount`, which is
    // registered first, so another user's screen has to be addressed by URL.
    test('edit can show specific user by ID', function () {
        get(cp_url('users/'.User::findOne()->id))->assertOk();
    });

    test('edit renders the Inertia profile page for the current user', function () {
        $user = currentUser();

        get(action([UsersController::class, 'edit']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('users/Edit')
                ->where('userId', $user->getCraftUserId())
                ->where('elementType', User::class)
                ->where('title', t('My Account'))
                ->where('docTitle', t('Profile'))
                ->has('crumbs', 2)
                ->where('crumbs.0.label', t('Users'))
                ->where('crumbs.1.html', fn (string $html): bool => str_contains($html, '<a class="label-link"'))
                ->has('ui.nodes')
                ->has('subnav'));
    });

    test('edit renders the same Inertia page for other users', function () {
        $other = UserFactory::new()->createElement();

        get(cp_url("users/$other->id"))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('users/Edit')
                ->where('userId', $other->id)
                ->where('title', $other->getUiLabel()));
    });

    test('edit lets listeners modify the payload', function () {
        $other = UserFactory::new()->createElement();

        Event::listen(function (ElementEditorPayloadResolving $event) {
            $event->data['title'] = "Changed for {$event->element->id} in {$event->containerId}";
        });

        get(cp_url("users/$other->id"))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('users/Edit')
                ->where('title', "Changed for $other->id in main-form"));
    });

    test('edit posts to the user save action', function () {
        get(action([UsersController::class, 'edit']))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('saveUrl', fn (string $url): bool => str_contains($url, 'users/save-user'))
                // A user has no drafts to autosave into.
                ->where('canAutosave', false)
                // Their status follows from the account actions, not a switch.
                ->where('sidebarUi', null));
    });
});

it('shows a prevalidated user’s errors on their fields', function () {
    $bio = Field::factory()->create(['name' => 'Bio', 'handle' => 'bio', 'type' => PlainText::class]);
    FieldLayout::factory()->forField($bio, required: true)->create(['type' => User::class]);
    Fields::refreshFields();
    $user = UserFactory::new()->create();

    // As a relation field that validates related elements opens them.
    get(cp_url('users/'.$user->id, ['prevalidate' => 1]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('userId', $user->id)
            ->where('ui.errors', fn (Collection $errors) => $errors->contains(
                fn (array $error): bool => $error['path'] === ['fields', 'bio'],
            ))
        );
});
