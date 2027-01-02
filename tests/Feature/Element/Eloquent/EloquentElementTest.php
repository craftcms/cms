<?php

declare(strict_types=1);

use CraftCms\Cms\Activity\EventTypes\ElementCreated;
use CraftCms\Cms\Activity\Models\ActivityEvent;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Navigation;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\Eloquent\EloquentElement;
use CraftCms\Cms\Element\Eloquent\EloquentElements;
use CraftCms\Cms\Element\Eloquent\ModelLinks;
use CraftCms\Cms\Element\Eloquent\ModelTrashBehavior;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\TextField;
use CraftCms\Cms\GarbageCollection\Actions\HardDeleteElements;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Http\Controllers\Elements\ActivityTimelineController;
use CraftCms\Cms\Http\Controllers\Elements\ElementIndex\ElementIndexController;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\UserPermissions as UserPermissionsFacade;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Tests\TestClasses\Element\Eloquent\Customer;
use CraftCms\Cms\Tests\TestClasses\Element\Eloquent\CustomerElement;
use CraftCms\Cms\Tests\TestClasses\Element\Eloquent\CustomersField;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Once;
use Inertia\Testing\AssertableInertia;
use Twig\Sandbox\SecurityNotAllowedPropertyError;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\renderSandboxedString;
use function CraftCms\Cms\renderString;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    createEloquentElementsTable('customers', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('company')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    createEloquentElementsTable('articles', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->boolean('enabled');
        $table->text('body');
    });
    createEloquentElementsTable('customer_notes', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('customer_id');
        $table->string('body');
        $table->timestamps();
    });

    // Registered types add their routes to the router, rather than finding them in the route cache
    app()->forgetInstance('routes.cached');

    app(EloquentElements::class)->register(CustomerElement::class);

    actingAs(User::findOne());
});

afterEach(function (): void {
    Route::getRoutes()->refreshNameLookups();
    app()->forgetInstance('routes.cached');
});

/** @param list<string> $permissions */
function actingAsEloquentElementsCpUser(array $permissions = []): void
{
    $user = UserModel::factory()->create();
    UserPermissionsFacade::saveUserPermissions($user->id, ['accessCp', ...$permissions]);
    actingAs($user);
}

/**
 * MySQL commits the test's transaction on DDL, which would leave the test's writes behind. There,
 * each table is created once per process, between transactions, before the test writes anything.
 */
function createEloquentElementsTable(string $name, Closure $blueprint): void
{
    if (! DB::isMysql()) {
        Schema::create($name, $blueprint);

        return;
    }

    if (Schema::hasTable($name)) {
        return;
    }

    DB::commit();
    Schema::create($name, $blueprint);
    DB::beginTransaction();
}

it('gives a model saved outside Craft an element that hydrates the model', function (): void {
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

    $element = CustomerElement::find()->one();

    expect($element->getModel()->is($customer))->toBeTrue()
        ->and($element->email)->toBe('ada@example.com')
        ->and($element->getUiLabel())->toBe('Ada Lovelace')
        ->and(CustomerElement::findForModel($customer)?->id)->toBe($element->id);
});

it('doesn’t hydrate a model through another model type’s link with the same key', function (): void {
    $ada = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    $graceElementId = CustomerElement::findForModel(Customer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com']))->id;

    DB::table(Table::ELEMENTS_MODELS)
        ->where('elementId', $graceElementId)
        ->update(['modelType' => 'another-model', 'modelKey' => (string) $ada->id]);

    $models = CustomerElement::find()->status(null)->collect()->mapWithKeys(fn (CustomerElement $element) => [
        $element->id => $element->getModel()->getKey(),
    ]);

    expect($models)->toHaveCount(2)
        ->and($models[$graceElementId])->toBeNull()
        ->and($models->filter()->values()->all())->toBe([$ada->id]);
});

it('finds elements by their model attributes through search', function (): void {
    Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    Customer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com']);

    expect(CustomerElement::find()->search('grace')->collect()->map->email->all())
        ->toBe(['grace@example.com']);
});

it('keeps hidden model attributes out of the index and search', function (): void {
    app(EloquentElements::class)->register(TestKeptCustomerElement::class);

    TestKeptCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'company' => 'Analytical Engines']);

    expect(TestKeptCustomerElement::find()->search('Analytical')->count())->toBe(0)
        ->and(TestKeptCustomerElement::find()->search('Lovelace')->count())->toBe(1)
        ->and(TestKeptCustomerElement::tableAttributes())->not->toHaveKey('company')
        ->and(TestKeptCustomerElement::defaultTableAttributes('*'))->not->toContain('company')
        ->and(array_column(TestKeptCustomerElement::sortOptions(), 'attribute'))->not->toContain('company');
});

it('edits an element beneath its index, with a crumb back to it', function (): void {
    $element = CustomerElement::findForModel(Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));

    expect($element->getCpEditUrl())->toBe(cp_url("customers/$element->id"));

    get($element->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('elements/Edit')
            ->where('crumbs.0.label', 'Customers')
            ->where('crumbs.0.href', cp_url('customers')));
});

it('returns to the element type’s index after saving or deleting, or to the dashboard without one', function (string $elementType, string $expectedPath): void {
    app(EloquentElements::class)->register($elementType);
    $expectedUrl = cp_url($expectedPath);

    $model = $elementType::modelClass()::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

    get($elementType::findForModel($model)->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('redirectUrl', fn (string $url) => Url::cpUrl(Crypt::decrypt($url)) === $expectedUrl)
            ->where('actionMenu', fn (Collection $items) => $items->firstWhere('label', 'Delete customer')['behavior']['redirect'] === $expectedUrl)
            ->etc());
})->with([
    'with an index' => [CustomerElement::class, 'customers'],
    'without an index' => [TestIndexlessCustomerElement::class, 'dashboard'],
]);

it('refuses another element type’s ID at its edit URL', function (): void {
    get(cp_url('customers/'.User::findOne()->id))->assertBadRequest();
});

it('sets model attributes passed to the element', function (): void {
    expect(new CustomerElement(['name' => 'Ada Lovelace'])->name)->toBe('Ada Lovelace');
});

it('duplicates an element with new model attributes', function (): void {
    $element = CustomerElement::findForModel(Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));

    Elements::duplicateElement($element, ['email' => 'countess@example.com']);

    expect(Customer::where('email', 'countess@example.com')->exists())->toBeTrue();
});

it('leaves out model attributes named like the element’s own properties', function (): void {
    expect(TestArticleElement::modelAttributes())->toBe(['body']);
});

it('labels and searches elements by a title column', function (): void {
    app(EloquentElements::class)->register(TestArticleElement::class);

    $article = TestArticle::create(['title' => 'Notes on the Analytical Engine', 'enabled' => true, 'body' => '…']);

    expect(TestArticleElement::findForModel($article)->getUiLabel())->toBe('Notes on the Analytical Engine')
        ->and(TestArticleElement::find()->search('Analytical')->count())->toBe(1);
});

it('neither labels nor searches elements by a hidden title column', function (): void {
    app(EloquentElements::class)->register(TestHiddenTitleArticleElement::class);

    $article = TestHiddenTitleArticle::create(['title' => 'Notes on the Analytical Engine', 'enabled' => true, 'body' => 'Bernoulli numbers']);
    $element = TestHiddenTitleArticleElement::findForModel($article);

    expect($element->getUiLabel())->not->toContain('Analytical')
        ->and(TestHiddenTitleArticleElement::find()->search('Analytical')->count())->toBe(0)
        ->and(TestHiddenTitleArticleElement::find()->search('Bernoulli')->count())->toBe(1);
});

it('syncs a model touched by a related model', function (): void {
    // Clear of a daylight saving change, where an hour later can read the same.
    Date::setTestNow('2026-06-15 12:00:00');
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    $dateUpdated = CustomerElement::findForModel($customer)->dateUpdated;

    $this->travel(1)->hours();
    $customer->company = 'Analytical Engines';
    $note = new TestCustomerNote(['body' => 'Prefers email']);
    $note->customer()->associate($customer);
    $note->save();

    expect(CustomerElement::findForModel($customer)->dateUpdated)->toBeGreaterThan($dateUpdated);
});

it('keeps a model’s element when its key changes', function (): void {
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    $elementId = CustomerElement::findForModel($customer)->id;

    $customer->id = 1000;
    $customer->save();

    expect(CustomerElement::findForModel($customer)?->id)->toBe($elementId)
        ->and(DB::table(Table::ELEMENTS_MODELS)->count())->toBe(1);
});

it('applies the model’s global scopes to element queries', function (): void {
    app(EloquentElements::class)->register(TestScopedCustomerElement::class);

    TestScopedCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'company' => 'Analytical Engines']);
    $hidden = TestScopedCustomer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com', 'company' => 'Navy']);

    expect(TestScopedCustomerElement::find()->collect()->map->email->all())->toBe(['ada@example.com'])
        ->and(TestScopedCustomerElement::findForModel($hidden))->not->toBeNull();
});

it('keeps the model’s global scopes from being lifted through index criteria', function (): void {
    app(EloquentElements::class)->register(TestScopedCustomerElement::class);

    TestScopedCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'company' => 'Analytical Engines']);
    TestScopedCustomer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com', 'company' => 'Navy']);

    $response = postJson(action([ElementIndexController::class, 'getElements']), [
        'context' => 'index',
        'elementType' => TestScopedCustomerElement::class,
        'source' => '*',
        'criteria' => ['withoutModelScopes' => true, 'modelScopes' => false],
        'viewState' => ['mode' => 'table', 'static' => false],
    ]);

    expect($response->assertOk()->getContent())->not->toContain('grace@example.com');
});

it('syncs other models an observer writes while an element saves its own', function (): void {
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

    Customer::saved(function (Customer $saved): void {
        if ($saved->email === 'ada@example.com' && Customer::where('email', 'charles@example.com')->doesntExist()) {
            Customer::create(['name' => 'Charles Babbage', 'email' => 'charles@example.com']);
        }
    });

    $element = CustomerElement::findForModel($customer);
    $element->company = 'Analytical Engines';
    Elements::saveElement($element);

    expect(CustomerElement::findForModel(Customer::where('email', 'charles@example.com')->sole()))->not->toBeNull();
});

it('fails an element save the model refuses', function (): void {
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    Customer::saving(fn () => false);

    $element = CustomerElement::findForModel($customer);
    $element->email = 'countess@example.com';

    expect(fn () => Elements::saveElement($element))->toThrow(RuntimeException::class)
        ->and($customer->fresh()->email)->toBe('ada@example.com');
});

it('fails the sync when an element can’t be created', function (): void {
    Customer::withoutEvents(fn () => Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));
    Event::listen(ElementSaving::class, fn (ElementSaving $event) => $event->isValid = false);

    artisan('craft:eloquent-elements:sync')->assertFailed();
});

it('creates elements for model rows that don’t have one', function (): void {
    $customer = Customer::withoutEvents(fn () => Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));

    artisan('craft:eloquent-elements:sync')->assertSuccessful();

    expect(CustomerElement::findForModel($customer))->not->toBeNull();
});

it('deletes elements whose model rows were deleted without model events', function (): void {
    $kept = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    $trashed = Customer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com']);
    $trashed->delete();
    $gone = Customer::create(['name' => 'Alan Turing', 'email' => 'alan@example.com']);
    $goneElementId = CustomerElement::findForModel($gone)->id;

    DB::table('customers')->where('id', $gone->id)->delete();

    artisan('craft:eloquent-elements:sync')->assertSuccessful();

    expect(DB::table(Table::ELEMENTS)->where('id', $goneElementId)->exists())->toBeFalse()
        ->and(DB::table(Table::ELEMENTS_MODELS)->where('elementId', $goneElementId)->exists())->toBeFalse()
        ->and(CustomerElement::findForModel($kept))->not->toBeNull()
        ->and(CustomerElement::findForModel($trashed)?->trashed)->toBeTrue();
});

it('keeps a model’s element when the model joins the morph map', function (): void {
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    $elementId = CustomerElement::findForModel($customer)->id;

    Relation::morphMap(['customer' => Customer::class]);

    try {
        artisan('craft:eloquent-elements:sync')->assertSuccessful();

        expect(CustomerElement::findForModel($customer)?->id)->toBe($elementId)
            ->and(CustomerElement::find()->status(null)->one()->getModel()->is($customer))->toBeTrue()
            ->and(CustomerElement::find()->status(null)->count())->toBe(1);
    } finally {
        Relation::morphMap([], false);
    }
});

it('gives a new row that reuses a deleted row’s key an element of its own', function (): void {
    $gone = Customer::create(['name' => 'Alan Turing', 'email' => 'alan@example.com']);
    $goneElementId = CustomerElement::findForModel($gone)->id;
    DB::table('customers')->where('id', $gone->id)->delete();

    $new = new Customer(['name' => 'Katherine Johnson', 'email' => 'katherine@example.com']);
    $new->id = $gone->id;
    $new->save();
    $newElementId = CustomerElement::findForModel($new)->id;

    $new->update(['company' => 'NASA']);

    expect($newElementId)->not->toBe($goneElementId)
        ->and(DB::table(Table::ELEMENTS)->where('id', $goneElementId)->exists())->toBeFalse()
        ->and(CustomerElement::findForModel($new)->id)->toBe($newElementId);
});

it('deletes archived elements whose model rows are gone', function (): void {
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    $elementId = CustomerElement::findForModel($customer)->id;
    DB::table(Table::ELEMENTS)->where('id', $elementId)->update(['archived' => true]);
    DB::table('customers')->where('id', $customer->id)->delete();

    artisan('craft:eloquent-elements:sync')->assertSuccessful();

    expect(DB::table(Table::ELEMENTS)->where('id', $elementId)->exists())->toBeFalse();
});

it('leaves an element whose model row comes back while the sync runs', function (): void {
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    $elementId = CustomerElement::findForModel($customer)->id;
    $row = (array) DB::table('customers')->where('id', $customer->id)->first();
    DB::table('customers')->where('id', $customer->id)->delete();

    // The row is inserted again after the sync finds it missing, before its element is loaded
    app()->instance(ModelLinks::class, new class($row) extends ModelLinks
    {
        public function __construct(private readonly array $row) {}

        public function orphanedElementIds(Model $model): array
        {
            $elementIds = parent::orphanedElementIds($model);
            DB::table('customers')->insert($this->row);

            return $elementIds;
        }
    });

    artisan('craft:eloquent-elements:sync')->assertSuccessful();

    expect(DB::table('customers')->where('id', $customer->id)->exists())->toBeTrue()
        ->and(DB::table(Table::ELEMENTS)->where('id', $elementId)->exists())->toBeTrue();
});

it('fails a new row’s save when the element its key was linked to can’t be deleted', function (): void {
    $gone = Customer::create(['name' => 'Alan Turing', 'email' => 'alan@example.com']);
    $goneElementId = CustomerElement::findForModel($gone)->id;
    DB::table('customers')->where('id', $gone->id)->delete();
    Event::listen(ElementDeleting::class, fn (ElementDeleting $event) => $event->isValid = false);

    $new = new Customer(['name' => 'Katherine Johnson', 'email' => 'katherine@example.com']);
    $new->id = $gone->id;

    expect(fn () => $new->save())->toThrow(RuntimeException::class)
        ->and(app(ModelLinks::class)->elementId($new))->toBe($goneElementId)
        ->and(DB::table(Table::ELEMENTS)->where('id', $goneElementId)->exists())->toBeTrue();
});

it('gives a new row saved through its element an element of its own when its key was reused', function (): void {
    $gone = Customer::create(['name' => 'Alan Turing', 'email' => 'alan@example.com']);
    $goneElementId = CustomerElement::findForModel($gone)->id;
    DB::table('customers')->where('id', $gone->id)->delete();

    $new = new Customer(['name' => 'Katherine Johnson', 'email' => 'katherine@example.com']);
    $new->id = $gone->id;
    $element = CustomerElement::fromModel($new);

    expect(Elements::saveElement($element))->toBeTrue()
        ->and($element->id)->not->toBe($goneElementId)
        ->and($new->exists)->toBeTrue()
        ->and(CustomerElement::findForModel($new)?->id)->toBe($element->id)
        ->and(DB::table(Table::ELEMENTS)->where('id', $goneElementId)->exists())->toBeFalse();
});

it('replaces an archived element linked to a reused key', function (): void {
    $gone = Customer::create(['name' => 'Alan Turing', 'email' => 'alan@example.com']);
    $goneElementId = CustomerElement::findForModel($gone)->id;
    DB::table(Table::ELEMENTS)->where('id', $goneElementId)->update(['archived' => true]);
    DB::table('customers')->where('id', $gone->id)->delete();

    $new = new Customer(['name' => 'Katherine Johnson', 'email' => 'katherine@example.com']);
    $new->id = $gone->id;
    $new->save();

    expect(CustomerElement::findForModel($new)?->id)->not->toBeNull()->not->toBe($goneElementId)
        ->and(DB::table(Table::ELEMENTS)->where('id', $goneElementId)->exists())->toBeFalse();
});

it('keeps an element created by an earlier creation callback', function (): void {
    $nestedElementId = null;
    TestKeptSoftDeletingCustomer::created(function (TestKeptSoftDeletingCustomer $customer) use (&$nestedElementId): void {
        $customer->update(['company' => 'Acme']);
        $nestedElementId = TestKeptSoftDeletingCustomerElement::findForModel($customer)?->id;
    });
    app(EloquentElements::class)->register(TestKeptSoftDeletingCustomerElement::class);

    $customer = TestKeptSoftDeletingCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

    expect($nestedElementId)->not->toBeNull()
        ->and(TestKeptSoftDeletingCustomerElement::findForModel($customer)?->id)->toBe($nestedElementId);
});

it('gives a new model with default attributes an element of its own when its key was reused', function (): void {
    app(EloquentElements::class)->register(TestDefaultedCustomerElement::class);
    $gone = TestDefaultedCustomer::create(['name' => 'Alan Turing', 'email' => 'alan@example.com']);
    $goneElementId = TestDefaultedCustomerElement::findForModel($gone)->id;
    DB::table('customers')->where('id', $gone->id)->delete();

    $new = new TestDefaultedCustomer(['name' => 'Katherine Johnson', 'email' => 'katherine@example.com']);
    $new->id = $gone->id;
    $element = TestDefaultedCustomerElement::fromModel($new);

    expect(Elements::saveElement($element))->toBeTrue()
        ->and($element->id)->not->toBe($goneElementId)
        ->and(TestDefaultedCustomerElement::findForModel($new)?->id)->toBe($element->id);
});

it('writes control panel edits back to the model', function (): void {
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

    postJson(cp_url('actions/elements/save'), [
        'elementType' => CustomerElement::class,
        'elementId' => CustomerElement::findForModel($customer)->id,
        'email' => 'countess@example.com',
    ])->assertOk();

    expect($customer->fresh()->email)->toBe('countess@example.com');
});

it('shows model writes on the element’s activity timeline', function (): void {
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    $element = CustomerElement::findForModel($customer);

    get($element->getCpEditUrl())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('activityTimelineUrl', Url::actionUrl('elements/activity')));

    app()->forgetScopedInstances();

    postJson(cp_url('actions/elements/save'), [
        'elementType' => CustomerElement::class,
        'elementId' => $element->id,
        'email' => 'countess@example.com',
    ])->assertOk();

    postJson(action(ActivityTimelineController::class), [
        'elementType' => CustomerElement::class,
        'elementId' => $element->id,
        'siteId' => $element->siteId,
    ])
        ->assertOk()
        ->assertJsonCount(2, 'events')
        ->assertJsonPath('events.0.description.text', 'Created')
        ->assertJsonPath('events.1.description.text', 'Updated')
        ->assertJsonPath('events.1.changes', [['label' => 'Email', 'old' => 'ada@example.com', 'new' => 'countess@example.com']]);
});

it('records a new element’s draft being applied as its creation', function (): void {
    $draft = new CustomerElement;
    $draft->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
    app(Drafts::class)->saveElementAsDraft($draft, User::findOne()->id, markAsSaved: false);

    postJson(cp_url('actions/elements/apply-draft'), [
        'elementType' => CustomerElement::class,
        'elementId' => $draft->id,
        'draftId' => $draft->draftId,
        'siteId' => $draft->siteId,
        'name' => 'Grace Hopper',
        'email' => 'grace@example.com',
    ])->assertOk();

    expect(ActivityEvent::query()->pluck('eventType')->all())->toBe([ElementCreated::class]);
});

it('validates model attributes with the element’s model rules', function (): void {
    $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

    postJson(cp_url('actions/elements/save'), [
        'elementType' => CustomerElement::class,
        'elementId' => CustomerElement::findForModel($customer)->id,
        'email' => 'not-an-email',
    ])->assertBadRequest()->assertJsonValidationErrors('email');

    expect($customer->fresh()->email)->toBe('ada@example.com');
});

it('opens a new element’s editor from a draft, without creating its model', function (): void {
    $response = get(cp_url('customers/new'));

    $draft = CustomerElement::find()->drafts()->status(null)->sole();

    $response->assertRedirect(Url::urlWithParams($draft->getCpEditUrl(), ['fresh' => 1]));

    expect(Customer::count())->toBe(0);

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('editorActions.primary.label', 'Create customer')
            ->where('editorActions.buttons', fn (Collection $buttons) => $buttons->pluck('label')->doesntContain('Apply draft')));
});

it('passes the index a new element was created from on to its editor', function (): void {
    $returnUrl = cp_url('customers').':QS:source=*';

    $response = get(cp_url('customers/new').'?'.http_build_query(['returnUrl' => $returnUrl]));

    $draft = CustomerElement::find()->drafts()->status(null)->sole();

    $response->assertRedirect(Url::urlWithParams($draft->getCpEditUrl(), ['fresh' => 1, 'returnUrl' => $returnUrl]));
});

it('creates the model row when a new element’s draft is applied', function (): void {
    $draft = new CustomerElement;
    $draft->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
    app(Drafts::class)->saveElementAsDraft($draft, User::findOne()->id, markAsSaved: false);

    postJson(cp_url('actions/elements/apply-draft'), [
        'elementType' => CustomerElement::class,
        'elementId' => $draft->id,
        'draftId' => $draft->draftId,
        'siteId' => $draft->siteId,
        'name' => 'Grace Hopper',
        'email' => 'grace@example.com',
    ])->assertOk();

    expect(Customer::sole()->name)->toBe('Grace Hopper')
        ->and(CustomerElement::findForModel(Customer::sole())?->id)->toBe($draft->id);
});

describe('field layouts defined in code', function (): void {
    it('shows the element type’s field layout in the editor', function (): void {
        $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        get(CustomerElement::findForModel($customer)->getCpEditUrl())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('ui.nodes.0.props.label', 'Contact')
                ->where('ui.nodes.1.props.label', 'Company')
                ->where('ui.nodes.1.children', [])
                ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                    ->where('deferredTabs.nodes.0.props.label', 'Company')
                    ->where('deferredTabs.nodes.0.children.1.component', 'craft:callout')));
    });

    describe('with a custom field', function (): void {
        beforeEach(function (): void {
            Field::factory()->create(['name' => 'Notes', 'handle' => 'notes', 'type' => PlainText::class]);
            app(Fields::class)->refreshFields();
            app(EloquentElements::class)->register(TestNotedCustomerElement::class);
        });

        it('queries custom fields by handle', function (): void {
            foreach (['ada' => 'Prefers email', 'grace' => 'Prefers phone'] as $name => $notes) {
                $element = TestNotedCustomerElement::findForModel(TestKeptCustomer::create(['name' => $name, 'email' => "$name@example.com"]));
                $element->setFieldValue('notes', $notes);
                Elements::saveElement($element);
            }

            expect(TestNotedCustomerElement::find()->notes('Prefers email')->collect()->map->email->all())->toBe(['ada@example.com']);
        });

        it('offers custom fields as index columns', function (): void {
            expect(app(ElementSources::class)->getSourceTableAttributes(TestNotedCustomerElement::class, '*')->pluck('label')->all())
                ->toContain('Notes');
        });

        it('keeps custom field values across requests', function (): void {
            $element = TestNotedCustomerElement::findForModel(TestKeptCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));
            $element->setFieldValue('notes', 'Prefers email');
            Elements::saveElement($element);

            Once::flush();

            expect(TestNotedCustomerElement::find()->id($element->id)->one()->notes)->toBe('Prefers email');
        });
    });
});

describe('templates', function (): void {
    it('queries the element type through the craft variable', function (): void {
        Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        Customer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com']);

        expect(renderString('{{ craft.customers().count() }}'))->toBe('2')
            ->and(renderString("{{ craft.customers({search: 'grace'}).one().email }}"))->toBe('grace@example.com');
    });

    it('lets sandboxed templates read model attributes, except hidden ones', function (): void {
        app(EloquentElements::class)->register(TestKeptCustomerElement::class);

        $customer = TestKeptCustomerElement::findForModel(TestKeptCustomer::create([
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.com',
            'company' => 'Analytical Engines',
        ]));

        expect(renderSandboxedString('{{ customer.email }}', ['customer' => $customer]))->toBe('ada@example.com')
            ->and(fn () => renderSandboxedString('{{ customer.company }}', ['customer' => $customer]))
            ->toThrow(SecurityNotAllowedPropertyError::class)
            ->and(renderSandboxedString("{% for value in customer %}{% if value is same as('Analytical Engines') %}hidden{% endif %}{% endfor %}", ['customer' => $customer]))
            ->toBe('');
    });
});

describe('soft-deleting models', function (): void {
    it('soft-deletes the model when the element is trashed, and restores it with the element', function (): void {
        $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        Elements::deleteElement(CustomerElement::findForModel($customer));

        expect(Customer::count())->toBe(0)
            ->and(Customer::withTrashed()->count())->toBe(1);

        Elements::restoreElement(CustomerElement::findForModel($customer));

        expect(Customer::count())->toBe(1);
    });

    it('trashes and restores the element with the model', function (): void {
        $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        $customer->delete();

        expect(CustomerElement::findForModel($customer)?->trashed)->toBeTrue();

        $customer->restore();

        expect(CustomerElement::findForModel($customer)?->trashed)->toBeFalse();
    });

    it('trashes and restores elements whose models were soft-deleted or restored without model events', function (): void {
        $deleted = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        $restored = Customer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com']);
        $restored->delete();

        Customer::whereKey($deleted->id)->delete();
        Customer::withTrashed()->whereKey($restored->id)->restore();

        expect(CustomerElement::findForModel($deleted)->trashed)->toBeFalse()
            ->and(CustomerElement::findForModel($restored)->trashed)->toBeTrue();

        artisan('craft:eloquent-elements:sync')->assertSuccessful();

        expect(CustomerElement::findForModel($deleted)->trashed)->toBeTrue()
            ->and(Customer::withTrashed()->find($deleted->id)?->trashed())->toBeTrue()
            ->and(CustomerElement::findForModel($restored)->trashed)->toBeFalse()
            ->and(Customer::find($restored->id))->not->toBeNull();
    });

    it('leaves a trashed element whose model is kept in the trash', function (): void {
        app(EloquentElements::class)->register(TestKeptSoftDeletingCustomerElement::class);
        $customer = TestKeptSoftDeletingCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        Elements::deleteElement(TestKeptSoftDeletingCustomerElement::findForModel($customer));

        artisan('craft:eloquent-elements:sync', ['type' => 'test-kept-soft-deleting-customer'])->assertSuccessful();

        expect(TestKeptSoftDeletingCustomerElement::findForModel($customer)->trashed)->toBeTrue()
            ->and($customer->fresh()->trashed())->toBeFalse();
    });

    it('hard-deletes the element when the model is force-deleted', function (): void {
        $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        $elementId = CustomerElement::findForModel($customer)->id;

        $customer->forceDelete();

        expect(DB::table(Table::ELEMENTS)->where('id', $elementId)->exists())->toBeFalse();
    });
});

describe('models that are kept while their element is trashed', function (): void {
    beforeEach(function (): void {
        app(EloquentElements::class)->register(TestKeptCustomerElement::class);
    });

    it('keeps the model when the element is trashed', function (): void {
        $customer = TestKeptCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        Elements::deleteElement(TestKeptCustomerElement::findForModel($customer));

        expect(TestKeptCustomer::count())->toBe(1);
    });

    it('deletes the model when the element is hard-deleted', function (): void {
        $customer = TestKeptCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        Elements::deleteElement(TestKeptCustomerElement::findForModel($customer), hardDelete: true);

        expect(TestKeptCustomer::count())->toBe(0);
    });

    it('keeps an element whose model refuses to be deleted', function (): void {
        $element = TestKeptCustomerElement::findForModel(TestKeptCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));
        TestKeptCustomer::deleting(fn () => false);

        expect(fn () => Elements::deleteElement($element, hardDelete: true))->toThrow(RuntimeException::class)
            ->and(DB::table(Table::ELEMENTS)->where('id', $element->id)->exists())->toBeTrue();
    });

    it('leaves an element in the trash when garbage collection can’t delete its model', function (): void {
        $element = TestKeptCustomerElement::findForModel(TestKeptCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));

        Elements::deleteElement($element);
        DB::table(Table::ELEMENTS)->where('id', $element->id)->update([
            'dateDeleted' => now()->subSeconds(Cms::config()->garbageCollection->softDeleteDuration + 1),
        ]);
        TestKeptCustomer::deleting(fn () => false);

        app(HardDeleteElements::class)();

        expect(DB::table(Table::ELEMENTS)->where('id', $element->id)->exists())->toBeTrue()
            ->and(TestKeptCustomer::count())->toBe(1);
    });

    it('deletes the model when garbage collection purges the trashed element', function (): void {
        $customer = TestKeptCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        $element = TestKeptCustomerElement::findForModel($customer);

        Elements::deleteElement($element);
        DB::table(Table::ELEMENTS)->where('id', $element->id)->update([
            'dateDeleted' => now()->subSeconds(Cms::config()->garbageCollection->softDeleteDuration + 1),
        ]);

        app(HardDeleteElements::class)();

        expect(TestKeptCustomer::count())->toBe(0);
    });

    it('restores a soft-deleted model with its element, and the element with the model', function (): void {
        app(EloquentElements::class)->register(TestKeptSoftDeletingCustomerElement::class);

        $ada = TestKeptSoftDeletingCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        $ada->delete();
        Elements::restoreElement(TestKeptSoftDeletingCustomerElement::findForModel($ada));

        $grace = TestKeptSoftDeletingCustomer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com']);
        $grace->delete();
        $grace->restore();

        expect(TestKeptSoftDeletingCustomer::withTrashed()->find($ada->id)->trashed())->toBeFalse()
            ->and(TestKeptSoftDeletingCustomerElement::findForModel($ada)->trashed)->toBeFalse()
            ->and(TestKeptSoftDeletingCustomerElement::findForModel($grace)->trashed)->toBeFalse();
    });
});

it('refuses to register a second element type for the same model', function (): void {
    app(EloquentElements::class)->register(TestKeptCustomerElement::class, TestNotedCustomerElement::class);
})->throws(InvalidArgumentException::class, 'is already represented by');

it('refuses a control panel URI another route already answers', function (): void {
    app(EloquentElements::class)->register(TestUsersElement::class);
})->throws(InvalidArgumentException::class, 'is taken by');

it('refuses to register an element that soft-deletes a model without SoftDeletes', function (): void {
    app(EloquentElements::class)->register(TestMisconfiguredCustomerElement::class);
})->throws(InvalidArgumentException::class, 'doesn’t use SoftDeletes');

describe('registration', function (): void {
    it('gives the element type an index and a nav item', function (): void {
        Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        get(cp_url('customers'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('elements/Index')
                ->where('elementType', CustomerElement::class)
                ->where('newElement.label', 'New customer')
                ->where('newElement.href', cp_url('customers/new')));

        $content = collect(app(Navigation::class)->getTree())->firstWhere('label', 'Content');

        expect(collect($content->subnav)->firstWhere('label', 'Customers')?->href)->toBe(cp_url('customers'));
    });

    it('leaves a lone source out of the nav', function (): void {
        [$item] = app(EloquentElements::class)->navItems();

        expect($item->subnav)->toBeFalse();
    });

    it('lists the sources under the nav item once there are several', function (): void {
        app(EloquentElements::class)->register(TestSegmentedCustomerElement::class);

        $item = collect(app(EloquentElements::class)->navItems())->firstWhere('label', 'Test Kept Customers');

        expect(collect($item->subnav)->pluck('label')->all())->toBe(['All customers', 'Companies']);
    });

    it('keeps the index and nav item from non-admins when the model has no policy', function (): void {
        actingAsEloquentElementsCpUser();

        get(cp_url('customers'))->assertForbidden();
        get(cp_url('customers/new'))->assertForbidden();

        expect(app(EloquentElements::class)->navItems())->toBe([]);
    });

    describe('permissions', function (): void {
        it('registers Craft permissions for the element type', function (): void {
            $group = app(UserPermissions::class)->getAllPermissions()->firstWhere('handle', 'elements:customer');

            expect($group->heading)->toBe('Customers')
                ->and($group->keys)->toBe(['elements:customer:view', 'elements:customer:create', 'elements:customer:edit', 'elements:customer:delete']);
        });

        it('grants access through those permissions when the model has no policy', function (): void {
            actingAsEloquentElementsCpUser(['elements:customer:view', 'elements:customer:edit']);

            $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

            get(cp_url('customers'))->assertOk();
            get(CustomerElement::findForModel($customer)->getCpEditUrl())->assertOk();
            get(cp_url('customers/new'))->assertForbidden();

            expect(collect(app(EloquentElements::class)->navItems())->pluck('label')->all())->toBe(['Customers']);
        });

        it('keeps the index endpoints from users who can’t view the index, even when the type defines its own sources', function (): void {
            app(EloquentElements::class)->register(TestSegmentedCustomerElement::class);
            TestKeptCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

            actingAsEloquentElementsCpUser();

            $response = postJson(action([ElementIndexController::class, 'getElements']), [
                'context' => 'index',
                'elementType' => TestSegmentedCustomerElement::class,
                'source' => '*',
                'viewState' => ['mode' => 'table', 'static' => false],
            ]);

            expect($response->assertOk()->getContent())->not->toContain('ada@example.com');
        });

        it('hands a model policy the user the auth guard returns', function (): void {
            Gate::policy(Customer::class, TestCustomerPolicy::class);

            actingAsEloquentElementsCpUser();

            $customer = Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

            get(cp_url('customers'))->assertOk();

            postJson(cp_url('actions/elements/save'), [
                'elementType' => CustomerElement::class,
                'elementId' => CustomerElement::findForModel($customer)->id,
                'email' => 'countess@example.com',
            ])->assertOk();

            expect($customer->fresh()->email)->toBe('countess@example.com');
        });

        it('hands a model policy the user being checked when they aren’t signed in', function (): void {
            Gate::policy(Customer::class, TestCustomerPolicy::class);

            $element = CustomerElement::findForModel(Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));

            expect($element->canView(UserModel::factory()->createElement(['admin' => false, 'email' => 'ada@example.com'])))->toBeTrue()
                ->and($element->canView(UserModel::factory()->createElement(['admin' => false, 'email' => 'grace@example.com'])))->toBeFalse();
        });
    });
});

describe('relation fields', function (): void {
    it('registers the type’s relation field type, named after the type', function (): void {
        expect(app(Fields::class)->getAllFieldTypes())->toContain(CustomersField::class)
            ->and(CustomersField::displayName())->toBe('Customers');
    });

    it('relates elements to the type’s elements', function (): void {
        $customer = CustomerElement::findForModel(Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));
        $entry = EntryModel::factory()
            ->withField('customers', CustomersField::class, value: [$customer->id])
            ->createElementWithFields()
            ->element;

        $lazy = Entry::find()->id($entry->id)->one()->customers->all();
        $eager = Entry::find()->id($entry->id)->with(['customers'])->one()->customers->all();

        expect(array_map(fn (CustomerElement $customer) => $customer->email, $lazy))->toBe(['ada@example.com'])
            ->and(array_map(fn (CustomerElement $customer) => $customer->email, $eager))->toBe(['ada@example.com'])
            ->and(Entry::find()->relatedTo($customer)->ids())->toBe([$entry->id]);
    });
});

describe('GraphQL', function (): void {
    /**
     * @param  list<string>  $scope
     * @return array<string, mixed>
     */
    function executeEloquentElementsGql(array $scope, string $query): array
    {
        $gql = app(Gql::class);
        $gql->flushCaches();

        return $gql->executeQuery(new GqlSchema(['name' => 'Test', 'scope' => $scope]), $query, debugMode: true);
    }

    it('queries the type’s elements and their model attributes', function (): void {
        Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'company' => 'Analytical Engines']);
        Customer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com']);

        expect(executeEloquentElementsGql(['eloquent.customer:read'], '{
            customers(orderBy: "id") { __typename name email company }
            customerCount
            customer(search: "grace") { email }
        }'))->toBe(['data' => [
            'customers' => [
                ['__typename' => 'Customer', 'name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'company' => 'Analytical Engines'],
                ['__typename' => 'Customer', 'name' => 'Grace Hopper', 'email' => 'grace@example.com', 'company' => null],
            ],
            'customerCount' => 2,
            'customer' => ['email' => 'grace@example.com'],
        ]]);
    });

    it('names a type’s list query apart from its single-element query when its plural is the same', function (): void {
        app(EloquentElements::class)->register(TestSpeciesElement::class);
        TestKeptCustomer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        TestKeptCustomer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com']);

        expect(executeEloquentElementsGql(['eloquent.species:read'], '{
            speciesList(orderBy: "id") { email }
            species(search: "grace") { email }
            speciesCount
        }'))->toBe(['data' => [
            'speciesList' => [['email' => 'ada@example.com'], ['email' => 'grace@example.com']],
            'species' => ['email' => 'grace@example.com'],
            'speciesCount' => 2,
        ]]);
    });

    it('types model attributes by their casts, or their columns without one', function (): void {
        createEloquentElementsTable('typed_customers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->integer('visits');
            $table->bigInteger('views');
            $table->bigInteger('reach');
            $table->float('score');
            $table->decimal('balance', 8, 2);
            $table->boolean('vip');
            $table->string('tier');
            $table->json('tags');
            $table->dateTime('signed_up_at');
            $table->dateTime('renews_at');
            $table->string('external-id')->nullable();
        });
        app(EloquentElements::class)->register(TestTypedCustomerElement::class);

        TestTypedCustomer::create([
            'name' => 'Ada Lovelace',
            'visits' => 3,
            'views' => 2147483648,
            'reach' => 9007199254740993,
            'score' => 1.5,
            'balance' => 12.3,
            'vip' => true,
            'tier' => TestCustomerTier::Gold,
            'tags' => ['math', 'engines'],
            'signed_up_at' => '2026-01-02 03:04:05',
            'renews_at' => '2040-01-01 00:00:00',
        ]);

        $customer = executeEloquentElementsGql(['eloquent.test-typed-customer:read'], '{
            testTypedCustomers { visits views reach score balance vip tier tags signedUpAt: signed_up_at renewsAt: renews_at }
        }')['data']['testTypedCustomers'][0];

        // The offset depends on the system time zone
        expect(Arr::pull($customer, 'signedUpAt'))->toStartWith('2026-01-02T03:04:05')
            ->and($customer)->toBe([
                'visits' => 3,
                'views' => 2147483648,
                'reach' => 9007199254740993,
                'score' => 1.5,
                'balance' => '12.30',
                'vip' => true,
                'tier' => 'gold',
                'tags' => '["math","engines"]',
                // Past 2038, so too wide for an `Int`
                'renewsAt' => Date::parse('2040-01-01 00:00:00')->getTimestamp(),
            ]);

        // GraphQL doesn’t allow the `external-id` column’s name, so it doesn’t get a field
        app(Gql::class)->getSchemaDef(new GqlSchema(['name' => 'Test', 'scope' => ['eloquent.test-typed-customer:read']]), true)->assertValid();
    });

    it('queries custom fields', function (): void {
        Field::factory()->create(['name' => 'Notes', 'handle' => 'notes', 'type' => PlainText::class]);
        app(Fields::class)->refreshFields();
        app(EloquentElements::class)->register(TestNotedCustomerElement::class);

        foreach (['ada' => 'Prefers email', 'grace' => 'Prefers phone'] as $name => $notes) {
            $element = TestNotedCustomerElement::findForModel(TestKeptCustomer::create(['name' => $name, 'email' => "$name@example.com"]));
            $element->setFieldValue('notes', $notes);
            Elements::saveElement($element);
        }

        expect(executeEloquentElementsGql(['eloquent.test-noted-customer:read'], '{ testNotedCustomers(notes: "Prefers email") { email notes } }'))
            ->toBe(['data' => ['testNotedCustomers' => [['email' => 'ada@example.com', 'notes' => 'Prefers email']]]]);
    });

    it('leaves out custom fields named like model attributes', function (): void {
        Field::factory()->create(['name' => 'Company', 'handle' => 'company', 'type' => PlainText::class]);
        app(Fields::class)->refreshFields();
        app(EloquentElements::class)->register(TestCompanyFieldCustomerElement::class);

        $element = TestCompanyFieldCustomerElement::findForModel(TestKeptCustomer::create(['name' => 'Ada', 'email' => 'ada@example.com', 'company' => 'Hidden Engines']));
        $element->setFieldValue('company', 'Analytical Engines');
        Elements::saveElement($element);

        // The model hides its `company` attribute, so neither gets a field
        expect(executeEloquentElementsGql(['eloquent.test-company-field-customer:read'], '{ testCompanyFieldCustomers { email company } }'))
            ->toBe(['data' => ['testCompanyFieldCustomers' => [['email' => 'ada@example.com']]]]);
    });

    it('keeps out types the schema can’t query, and model attributes the model hides', function (): void {
        app(EloquentElements::class)->register(TestKeptCustomerElement::class);
        TestKeptCustomerElement::findForModel(TestKeptCustomer::create(['name' => 'Ada', 'email' => 'ada@example.com', 'company' => 'Analytical Engines']));

        expect(executeEloquentElementsGql(['eloquent.test-kept-customer:read'], '{ ping customers { email } }'))
            ->toBe(['data' => ['ping' => 'pong']])
            ->and(executeEloquentElementsGql(['eloquent.test-kept-customer:read'], '{ testKeptCustomers { email company } }'))
            ->toBe(['data' => ['testKeptCustomers' => [['email' => 'ada@example.com']]]]);
    });

    it('resolves relation fields to the type’s elements in schemas that can query it', function (): void {
        $ada = CustomerElement::findForModel(Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']));
        $grace = CustomerElement::findForModel(Customer::create(['name' => 'Grace Hopper', 'email' => 'grace@example.com']));
        EntryModel::factory()
            ->forEntryType(EntryType::factory()->create(['handle' => 'article']))
            ->withField('customers', CustomersField::class, value: [$ada->id, $grace->id])
            ->createElementWithFields();

        $scope = GqlHelper::createFullAccessSchema()->scope;
        $query = '{ entries { ... on article_Entry { customers(search: "grace") { __typename email } } } }';

        expect(executeEloquentElementsGql($scope, $query))
            ->toBe(['data' => ['entries' => [['customers' => [['__typename' => 'Customer', 'email' => 'grace@example.com']]]]]])
            ->and(executeEloquentElementsGql(array_values(array_diff($scope, ['eloquent.customer:read'])), $query))
            ->toEqual(['data' => ['entries' => [new stdClass]]]);
    });

    it('lets authenticated requests query the type when the user can view its index', function (): void {
        Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        $viewer = UserModel::factory()->createElement(['admin' => false]);
        UserPermissionsFacade::saveUserPermissions($viewer->id, ['accessCp', 'elements:customer:view']);
        $other = UserModel::factory()->createElement(['admin' => false]);
        UserPermissionsFacade::saveUserPermissions($other->id, ['accessCp']);

        $gql = app(Gql::class);
        $gql->flushCaches();

        expect($gql->executeQuery($gql->getSchemaForUser($viewer), '{ customers { email } }'))
            ->toBe(['data' => ['customers' => [['email' => 'ada@example.com']]]])
            ->and($gql->getSchemaForUser($other)->scope)->not->toContain('eloquent.customer:read');
    });

    it('checks the model policy anew for each authenticated request', function (): void {
        Customer::create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        $user = UserModel::factory()->createElement(['admin' => false]);
        UserPermissionsFacade::saveUserPermissions($user->id, ['accessCp', 'elements:customer:view']);

        $gql = app(Gql::class);
        $gql->flushCaches();

        // Each request builds its schema anew, but shares the cache
        $request = function () use ($gql, $user): array {
            $gql->setActiveSchema();

            return $gql->executeQuery($gql->getSchemaForUser($user), '{ customers { email } }', debugMode: true);
        };

        $granted = ['data' => ['customers' => [['email' => 'ada@example.com']]]];
        expect($request())->toBe($granted);

        // A policy takes over from the View permission
        Gate::policy(Customer::class, TestRevocableCustomerPolicy::class);
        TestRevocableCustomerPolicy::$allowed = false;
        expect($request())->toBe(['data' => []]);

        TestRevocableCustomerPolicy::$allowed = true;
        expect($request())->toBe($granted);

        TestRevocableCustomerPolicy::$allowed = false;
        expect($request())->toBe(['data' => []]);
    });

    it('adds the type’s component to a group with the same label', function (): void {
        app(EloquentElements::class)->register(TestMemberElement::class);

        expect(app(Gql::class)->getAllSchemaComponents()['queries']['Users'])
            ->toHaveKeys(['usergroups.everyone:read', 'eloquent.test-member:read']);
    });
});

class TestKeptCustomer extends Model
{
    #[Override]
    protected $table = 'customers';

    #[Override]
    protected $fillable = ['name', 'email', 'company'];

    #[Override]
    protected $hidden = ['company'];
}

/** @extends EloquentElement<TestKeptCustomer> */
class TestKeptCustomerElement extends EloquentElement
{
    public static function refHandle(): string
    {
        return 'test-kept-customer';
    }

    public static function modelClass(): string
    {
        return TestKeptCustomer::class;
    }
}

class TestKeptSoftDeletingCustomer extends Model
{
    use SoftDeletes;

    #[Override]
    protected $table = 'customers';

    #[Override]
    protected $fillable = ['name', 'email', 'company'];
}

/** @extends EloquentElement<TestKeptSoftDeletingCustomer> */
class TestKeptSoftDeletingCustomerElement extends EloquentElement
{
    public static function refHandle(): string
    {
        return 'test-kept-soft-deleting-customer';
    }

    public static function modelClass(): string
    {
        return TestKeptSoftDeletingCustomer::class;
    }

    public static function trashBehavior(): ModelTrashBehavior
    {
        return ModelTrashBehavior::Keep;
    }
}

class TestDefaultedCustomer extends Customer
{
    #[Override]
    protected $table = 'customers';

    #[Override]
    protected $attributes = ['company' => 'Acme'];
}

/** @extends EloquentElement<TestDefaultedCustomer> */
class TestDefaultedCustomerElement extends EloquentElement
{
    public static function refHandle(): string
    {
        return 'test-defaulted-customer';
    }

    public static function modelClass(): string
    {
        return TestDefaultedCustomer::class;
    }
}

enum TestCustomerTier: string
{
    case Gold = 'gold';
}

class TestTypedCustomer extends Model
{
    #[Override]
    public $timestamps = false;

    #[Override]
    protected $table = 'typed_customers';

    #[Override]
    protected $guarded = [];

    #[Override]
    protected $casts = [
        'reach' => 'integer',
        'balance' => 'decimal:2',
        'vip' => 'boolean',
        'tier' => TestCustomerTier::class,
        'tags' => 'array',
        'signed_up_at' => 'datetime',
        'renews_at' => 'timestamp',
    ];
}

/** @extends EloquentElement<TestTypedCustomer> */
class TestTypedCustomerElement extends EloquentElement
{
    public static function refHandle(): string
    {
        return 'test-typed-customer';
    }

    public static function modelClass(): string
    {
        return TestTypedCustomer::class;
    }
}

class TestMisconfiguredCustomerElement extends TestKeptCustomerElement
{
    public static function refHandle(): string
    {
        return 'test-misconfigured-customer';
    }

    public static function trashBehavior(): ModelTrashBehavior
    {
        return ModelTrashBehavior::SoftDelete;
    }
}

/** @extends EloquentElement<TestKeptCustomer> */
class TestNotedCustomerElement extends TestKeptCustomerElement
{
    public static function refHandle(): string
    {
        return 'test-noted-customer';
    }

    public static function defineFieldLayout(FieldLayout $layout): FieldLayout
    {
        return $layout->tab('Content', fn (FieldLayoutTab $tab) => $tab
            ->add(new TextField(['attribute' => 'name', 'label' => 'Name']))
            ->field('notes'));
    }
}

class TestSegmentedCustomerElement extends TestKeptCustomerElement
{
    public static function refHandle(): string
    {
        return 'test-segmented-customer';
    }

    protected static function defineSources(string $context): array
    {
        return [
            ['key' => '*', 'label' => 'All customers', 'criteria' => []],
            ['key' => 'companies', 'label' => 'Companies', 'criteria' => []],
        ];
    }
}

class TestCustomerPolicy
{
    public function viewAny(UserModel $user): bool
    {
        return true;
    }

    public function view(UserModel $user, Customer $customer): bool
    {
        return $user->is(currentUser()) || $user->email === $customer->email;
    }

    public function update(UserModel $user, Customer $customer): bool
    {
        return true;
    }
}

class TestRevocableCustomerPolicy
{
    public static bool $allowed = true;

    public function viewAny(UserModel $user): bool
    {
        return self::$allowed;
    }
}

class TestCompanyFieldCustomerElement extends TestKeptCustomerElement
{
    public static function refHandle(): string
    {
        return 'test-company-field-customer';
    }

    public static function defineFieldLayout(FieldLayout $layout): FieldLayout
    {
        return $layout->tab('Content', fn (FieldLayoutTab $tab) => $tab->field('company'));
    }
}

class TestSpeciesElement extends TestKeptCustomerElement
{
    public static function refHandle(): string
    {
        return 'species';
    }
}

class TestMemberElement extends TestKeptCustomerElement
{
    public static function refHandle(): string
    {
        return 'test-member';
    }

    public static function displayName(): string
    {
        return 'User';
    }
}

class TestIndexlessCustomerElement extends TestKeptCustomerElement
{
    public static function displayName(): string
    {
        return 'Customer';
    }

    public static function cpIndexUri(): ?string
    {
        return null;
    }
}

class TestUsersElement extends TestKeptCustomerElement
{
    public static function refHandle(): string
    {
        return 'test-user';
    }

    public static function cpIndexUri(): string
    {
        return 'users';
    }
}

class TestScopedCustomer extends Model
{
    #[Override]
    protected $table = 'customers';

    #[Override]
    protected $fillable = ['name', 'email', 'company'];

    protected static function booted(): void
    {
        static::addGlobalScope('company', fn (Builder $query) => $query->where('company', 'Analytical Engines'));
    }
}

/** @extends EloquentElement<TestScopedCustomer> */
class TestScopedCustomerElement extends EloquentElement
{
    public static function modelClass(): string
    {
        return TestScopedCustomer::class;
    }
}

class TestArticle extends Model
{
    #[Override]
    protected $table = 'articles';

    #[Override]
    protected $guarded = [];

    #[Override]
    public $timestamps = false;
}

/** @extends EloquentElement<TestArticle> */
class TestArticleElement extends EloquentElement
{
    public static function modelClass(): string
    {
        return TestArticle::class;
    }
}

class TestHiddenTitleArticle extends TestArticle
{
    #[Override]
    protected $hidden = ['title'];
}

/** @extends EloquentElement<TestHiddenTitleArticle> */
class TestHiddenTitleArticleElement extends EloquentElement
{
    public static function refHandle(): string
    {
        return 'test-hidden-title-article';
    }

    public static function modelClass(): string
    {
        return TestHiddenTitleArticle::class;
    }
}

class TestCustomerNote extends Model
{
    #[Override]
    protected $table = 'customer_notes';

    #[Override]
    protected $guarded = [];

    #[Override]
    protected $touches = ['customer'];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
