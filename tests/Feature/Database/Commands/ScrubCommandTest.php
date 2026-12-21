<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Models\Address as AddressModel;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Scrub\Contracts\ScrubberInterface;
use CraftCms\Cms\Database\Scrub\Scrub;
use CraftCms\Cms\Database\Scrub\Scrubbers;
use CraftCms\Cms\Database\Scrub\ScrubContext;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Conditions\RelationalFieldConditionRule;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

use function Pest\Laravel\artisan;

beforeEach(function () {
    $phone = Field::factory()->create(['handle' => 'phone', 'type' => PlainText::class, 'sensitive' => true]);
    $bio = Field::factory()->create(['handle' => 'bio', 'type' => PlainText::class]);

    $profileLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $phone->uid]),
        new CustomField(config: ['fieldUid' => $bio->uid]),
    ])->create();
    $contactLayout = FieldLayout::factory()->forField($phone)->create();

    $this->profile = EntryModel::factory()
        ->forEntryType(EntryType::factory()->withFieldLayout($profileLayout)->create())
        ->withFieldLayout($profileLayout)
        ->createElement();
    $this->profile->setFieldValues(['phone' => '555-0100', 'bio' => 'Writes about birds']);
    Elements::saveElement($this->profile);

    $this->contact = EntryModel::factory()
        ->forEntryType(EntryType::factory()->withFieldLayout($contactLayout)->create())
        ->withFieldLayout($contactLayout)
        ->indexed()
        ->createElement();
    $this->contact->setFieldValue('phone', '555-0199');
    Elements::saveElement($this->contact);

    $this->draft = app(Drafts::class)->createDraft($this->profile);
    $this->revisionId = app(Revisions::class)->createRevision($this->profile, force: true);

    $this->user = UserModel::factory()->createElement(['email' => 'ada@example.com', 'username' => 'ada']);
    $this->passwordlessUserId = UserModel::factory()->create(['password' => null])->id;

    DB::table(Table::SESSIONS)->insert([
        'id' => 'session-a',
        'user_id' => $this->user->id,
        'payload' => '',
        'last_activity' => time(),
    ]);

    Fields::refreshFields();
});

function scrubbedEntry(int $id, string $status = 'canonical'): Entry
{
    $query = Entry::find()->id($id)->status(null);

    return match ($status) {
        'draft' => $query->drafts()->one(),
        'revision' => $query->revisions()->one(),
        default => $query->one(),
    };
}

it('scrubs users, flagged field values, sessions, and the search index', function () {
    expect(DB::table(Table::SEARCHINDEX)->count())->toBeGreaterThan(0);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    $user = DB::table(Table::USERS)->where('id', $this->user->id)->first();

    expect($user->email)->toBe("user{$this->user->id}@example.test")
        ->and($user->username)->toBe("user{$this->user->id}")
        ->and($user->password)->not->toBeNull()
        ->and(Hash::check('password', $user->password))->toBeFalse()
        ->and(DB::table(Table::USERS)->where('id', $this->passwordlessUserId)->value('password'))->toBeNull()
        ->and(DB::table(Table::USERS)->where('email', 'ada@example.com')->exists())->toBeFalse();

    expect(scrubbedEntry($this->profile->id)->getFieldValue('phone'))->toBeNull()
        ->and(scrubbedEntry($this->profile->id)->getFieldValue('bio'))->toBe('Writes about birds')
        ->and(scrubbedEntry($this->draft->id, 'draft')->getFieldValue('phone'))->toBeNull()
        ->and(scrubbedEntry($this->draft->id, 'draft')->getFieldValue('bio'))->toBe('Writes about birds')
        ->and(scrubbedEntry($this->revisionId, 'revision')->getFieldValue('phone'))->toBeNull()
        ->and(scrubbedEntry($this->contact->id)->getFieldValue('phone'))->toBeNull();

    expect(DB::table(Table::SESSIONS)->count())->toBe(0)
        ->and(DB::table(Table::SEARCHINDEX)->count())->toBe(0);
});

it('gives every user with a password the same unknown hash', function () {
    $before = DB::table(Table::USERS)->whereNotNull('password')->pluck('password', 'id')->all();
    expect(count($before))->toBeGreaterThan(1);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    $after = DB::table(Table::USERS)->whereIn('id', array_keys($before))->pluck('password')->unique()->all();

    expect($after)->toHaveCount(1)
        ->and(in_array($after[0], $before, true))->toBeFalse();
});

it('replaces tokens and secrets but keeps the public GraphQL token', function () {
    DB::table(Table::GQLTOKENS)->insert([
        ['name' => 'Public Token', 'accessToken' => '__PUBLIC__', 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => (string) Str::uuid()],
        ['name' => 'Partner', 'accessToken' => 'partner-secret', 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => (string) Str::uuid()],
    ]);
    DB::table(Table::OAUTH_CLIENTS)->insert([
        'id' => $clientId = (string) Str::uuid(),
        'name' => 'Partner app',
        'secret' => 'client-secret',
        'redirect_uris' => '[]',
        'grant_types' => '[]',
        'revoked' => false,
    ]);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    expect(DB::table(Table::GQLTOKENS)->where('name', 'Public Token')->value('accessToken'))->toBe('__PUBLIC__')
        ->and(DB::table(Table::GQLTOKENS)->where('name', 'Partner')->value('accessToken'))->not->toBe('partner-secret')
        ->and(DB::table(Table::OAUTH_CLIENTS)->where('id', $clientId)->value('secret'))->not->toBe('client-secret');
});

it('keeps workflow runs and can run again', function () {
    $eventId = DB::table(Table::ACTIVITYEVENTS)->insertGetId([
        'eventType' => 'workflow.started',
        'source' => 'cp',
        'actorType' => 'user',
        'payload' => '{}',
        'occurredAt' => now(),
    ]);
    DB::table(Table::WORKFLOWRUNS)->insert([
        'draftId' => $this->draft->draftId,
        'activityRootEventId' => $eventId,
        'status' => 'inReview',
        'dateCreated' => now(),
        'dateUpdated' => now(),
    ]);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();
    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    expect(DB::table(Table::WORKFLOWRUNS)->where('activityRootEventId', $eventId)->exists())->toBeTrue()
        ->and(DB::table(Table::USERS)->where('id', $this->user->id)->value('email'))->toBe("user{$this->user->id}@example.test");
});

it('replaces names and street addresses but keeps the region', function () {
    $address = AddressModel::factory()->create([
        'countryCode' => 'GB',
        'postalCode' => 'SW1A 1AA',
        'locality' => 'London',
        'fullName' => 'Ada Lovelace',
        'firstName' => 'Ada',
        'lastName' => 'Lovelace',
        'organization' => 'Analytical Engines',
        'addressLine1' => '12 Byron Road',
        'addressLine2' => 'Flat 3',
        'latitude' => '51.5',
    ]);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    $row = DB::table(Table::ADDRESSES)->where('id', $address->id)->first();

    expect($row->fullName)->toBe("Address {$address->id}")
        ->and($row->organization)->toBe("Organization {$address->id}")
        ->and($row->addressLine1)->toBe("{$address->id} Example Street")
        ->and($row->firstName)->toBeNull()
        ->and($row->lastName)->toBeNull()
        ->and($row->addressLine2)->toBeNull()
        ->and($row->latitude)->toBeNull()
        ->and($row->countryCode)->toBe('GB')
        ->and($row->postalCode)->toBe('SW1A 1AA')
        ->and($row->locality)->toBe('London');
});

it('scrubs values stored under layout elements recorded in changedfields', function (string $handle, bool $markedInLayout) {
    if ($markedInLayout) {
        FieldLayout::factory()->withContentTab([
            new CustomField(config: ['fieldUid' => Fields::getFieldByHandle($handle)->uid, 'sensitive' => true]),
        ])->create();
    }

    $removedUid = (string) Str::uuid();
    $fieldId = DB::table(Table::FIELDS)->where('handle', $handle)->value('id');
    $siteId = DB::table(Table::ELEMENTS_SITES)->where('elementId', $this->profile->id)->value('siteId');
    $content = Json::decode(DB::table(Table::ELEMENTS_SITES)->where('elementId', $this->profile->id)->value('content'));
    DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $this->profile->id)
        ->update(['content' => Json::encode([...$content, $removedUid => '555-0142'])]);
    DB::table(Table::CHANGEDFIELDS)->insert([
        'elementId' => $this->profile->id,
        'siteId' => $siteId,
        'fieldId' => $fieldId,
        'layoutElementUid' => $removedUid,
        'dateUpdated' => now(),
        'propagated' => false,
    ]);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    $content = Json::decode(DB::table(Table::ELEMENTS_SITES)->where('elementId', $this->profile->id)->value('content'));

    expect($content)->not->toHaveKey($removedUid)
        ->and($content)->toContain('Writes about birds');
})->with([
    'a sensitive field' => ['phone', false],
    'a field marked sensitive in another layout' => ['bio', true],
]);

it('removes values under a layout element UID that any field layout marks', function () {
    $phone = $this->profile->getFieldLayout()->getFieldByHandle('phone');

    // Merging entry types copies layout elements, UIDs included, into the surviving layout
    FieldLayout::factory()->withContentTab([
        new CustomField(config: ['uid' => $phone->layoutElement->uid, 'fieldUid' => $phone->uid, 'sensitive' => false]),
    ])->create();

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    expect(scrubbedEntry($this->profile->id)->getFieldValue('phone'))->toBeNull();
});

it('keeps a field layout’s sensitive mark that matches the field’s setting', function () {
    $phone = Fields::getFieldByHandle('phone');

    expect(new CustomField(config: ['fieldUid' => $phone->uid, 'sensitive' => true])->toArray()['sensitive'] ?? null)->toBeTrue()
        ->and(new CustomField(config: ['fieldUid' => $phone->uid])->toArray())->not->toHaveKey('sensitive');
});

it('removes the links of sensitive relation fields', function () {
    $customer = Field::factory()->create(['handle' => 'customer', 'type' => Entries::class, 'sensitive' => true]);
    $related = Field::factory()->create(['handle' => 'related', 'type' => Entries::class]);
    $layout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $customer->uid]),
        new CustomField(config: ['fieldUid' => $related->uid]),
    ])->create();
    Fields::refreshFields();

    $order = EntryModel::factory()
        ->forEntryType(EntryType::factory()->withFieldLayout($layout)->create())
        ->withFieldLayout($layout)
        ->createElement();
    $order->setFieldValues(['customer' => [$this->contact->id], 'related' => [$this->profile->id]]);
    Elements::saveElement($order);

    $links = fn (Field $field) => DB::table(Table::RELATIONS)->where('fieldId', $field->id)->where('sourceId', $order->id)->pluck('targetId')->all();
    expect($links($customer))->toBe([$this->contact->id])
        ->and($links($related))->toBe([$this->profile->id]);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    expect(DB::table(Table::RELATIONS)->where('fieldId', $customer->id)->exists())->toBeFalse()
        ->and($links($related))->toBe([$this->profile->id]);
});

it('follows a field layout’s sensitive-data mark over the field’s setting', function () {
    $phone = Fields::getFieldByHandle('phone');
    $bio = Fields::getFieldByHandle('bio');
    $staffLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $phone->uid, 'sensitive' => false]),
        new CustomField(config: ['fieldUid' => $bio->uid, 'sensitive' => true]),
    ])->create();
    $staff = EntryModel::factory()
        ->forEntryType(EntryType::factory()->withFieldLayout($staffLayout)->create())
        ->withFieldLayout($staffLayout)
        ->createElement();
    $staff->setFieldValues(['phone' => '555-0111', 'bio' => 'Lives on Elm Street']);
    Elements::saveElement($staff);

    $staffPhone = $staff->getFieldLayout()->getFieldByHandle('phone');

    expect($staffPhone->sensitive)->toBeFalse()
        ->and($staff->getFieldLayout()->getFieldByHandle('bio')->sensitive)->toBeTrue()
        ->and($staffPhone->layoutElement->sensitiveByDefault())->toBeTrue();

    artisan('craft:db:scrub', ['--force' => true])
        ->expectsOutputToContain('Remove the values of the bio field')
        ->assertSuccessful();

    expect(scrubbedEntry($staff->id)->getFieldValue('phone'))->toBe('555-0111')
        ->and(scrubbedEntry($staff->id)->getFieldValue('bio'))->toBeNull()
        ->and(scrubbedEntry($this->profile->id)->getFieldValue('phone'))->toBeNull()
        ->and(scrubbedEntry($this->profile->id)->getFieldValue('bio'))->toBe('Writes about birds');
});

it('keeps the links of relation fields only where a field layout unmarks them', function () {
    $customer = Field::factory()->create(['handle' => 'customer', 'type' => Entries::class, 'sensitive' => true]);
    $orderLayout = FieldLayout::factory()->withContentTab([new CustomField(config: ['fieldUid' => $customer->uid])])->create();
    $invoiceLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $customer->uid, 'sensitive' => false]),
    ])->create();
    Fields::refreshFields();

    $entries = array_map(function (FieldLayout $layout): Entry {
        $entry = EntryModel::factory()
            ->forEntryType(EntryType::factory()->withFieldLayout($layout)->create())
            ->withFieldLayout($layout)
            ->createElement();
        $entry->setFieldValue('customer', [$this->contact->id]);
        Elements::saveElement($entry);

        return $entry;
    }, [$orderLayout, $invoiceLayout]);

    $links = fn (Entry $entry) => DB::table(Table::RELATIONS)->where('sourceId', $entry->id)->pluck('targetId')->all();
    expect($links($entries[0]))->toBe([$this->contact->id])
        ->and($links($entries[1]))->toBe([$this->contact->id]);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    expect($links($entries[0]))->toBe([])
        ->and($links($entries[1]))->toBe([$this->contact->id]);
});

it('ignores field condition rules when deciding where a field is unmarked', function () {
    $customer = Field::factory()->create(['handle' => 'customer', 'type' => Entries::class, 'sensitive' => true]);
    $invoiceLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $customer->uid, 'sensitive' => false]),
    ])->create();
    $config = Json::decode(DB::table(Table::FIELDLAYOUTS)->where('id', $invoiceLayout->id)->value('config'));
    $config['cardCondition'] = [
        'class' => ElementCondition::class,
        'conditionRules' => [['class' => RelationalFieldConditionRule::class, 'uid' => (string) Str::uuid(), 'fieldUid' => $customer->uid]],
    ];
    DB::table(Table::FIELDLAYOUTS)->where('id', $invoiceLayout->id)->update(['config' => Json::encode($config)]);
    Fields::refreshFields();

    $invoice = EntryModel::factory()
        ->forEntryType(EntryType::factory()->withFieldLayout($invoiceLayout)->create())
        ->withFieldLayout($invoiceLayout)
        ->createElement();
    $invoice->setFieldValue('customer', [$this->contact->id]);
    Elements::saveElement($invoice);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    expect(DB::table(Table::RELATIONS)->where('sourceId', $invoice->id)->pluck('targetId')->all())->toBe([$this->contact->id]);
});

it('removes the field references of sensitive field instances', function () {
    $layout = $this->profile->getFieldLayout();
    $phone = $layout->getFieldByHandle('phone');
    $bio = $layout->getFieldByHandle('bio');
    $reference = fn (string $instanceUid, int $fieldId) => DB::table(Table::FIELDREFERENCES)->insert([
        'fieldId' => $fieldId,
        'fieldInstanceUid' => $instanceUid,
        'sourceId' => $this->profile->id,
        'sourceSiteId' => null,
        'targetId' => $this->contact->id,
    ]);
    $reference($phone->layoutElement->uid, $phone->id);
    $reference($bio->layoutElement->uid, $bio->id);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    expect(DB::table(Table::FIELDREFERENCES)->pluck('fieldInstanceUid')->all())->toBe([$bio->layoutElement->uid]);
});

it('removes generated fields’ values, which can copy sensitive ones', function () {
    $generatedUid = (string) Str::uuid();
    $layoutId = $this->profile->getFieldLayout()->id;
    $config = Json::decode(DB::table(Table::FIELDLAYOUTS)->where('id', $layoutId)->value('config'));
    $config['generatedFields'] = [['uid' => $generatedUid, 'name' => 'Card', 'handle' => 'card', 'template' => '{phone}']];
    DB::table(Table::FIELDLAYOUTS)->where('id', $layoutId)->update(['config' => Json::encode($config)]);

    $row = DB::table(Table::ELEMENTS_SITES)->where('elementId', $this->profile->id);
    $content = Json::decode($row->value('content'));
    $row->update(['content' => Json::encode([...$content, $generatedUid => 'Call 555-0100'])]);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    expect(Json::decode(DB::table(Table::ELEMENTS_SITES)->where('elementId', $this->profile->id)->value('content')))
        ->not->toHaveKey($generatedUid);
});

it('empties a custom password broker’s reset token table', function () {
    Schema::create('custom_password_resets', function (Blueprint $table) {
        $table->string('email')->primary();
        $table->string('token');
    });
    DB::table('custom_password_resets')->insert(['email' => 'ada@example.com', 'token' => 'reset-token']);
    config(['auth.passwords.custom' => ['provider' => 'users', 'table' => 'custom_password_resets']]);
    Cms::config()->security->authPasswordBroker('custom');

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    expect(DB::table('custom_password_resets')->count())->toBe(0);
});

it('removes recorded activity but keeps the events workflow runs started from', function () {
    $event = fn (?int $rootId = null) => DB::table(Table::ACTIVITYEVENTS)->insertGetId([
        'eventType' => 'element.updated',
        'source' => 'cp',
        'actorType' => 'user',
        'rootEventId' => $rootId,
        'payload' => Json::encode([
            'snapshots' => ['actor' => ['id' => 1, 'label' => 'Ada Lovelace']],
            'changes' => [['field' => 'phone', 'old' => '555-0100', 'new' => '555-0101']],
            'data' => ['markdown' => 'Call Ada', 'author' => ['id' => 1, 'label' => 'Ada Lovelace']],
        ]),
        'occurredAt' => now(),
    ]);
    $workflowRootId = $event();
    $childId = $event($workflowRootId);
    $otherId = $event();
    $stage = ['uid' => 'stage-uid', 'name' => 'Legal review', 'type' => 'userReview', 'settings' => ['groups' => [['name' => 'Legal']]]];
    DB::table(Table::ACTIVITYEVENTS)->where('id', $workflowRootId)->update(['payload' => Json::encode([
        'snapshots' => [],
        'changes' => [],
        'data' => ['type' => 'submit', 'note' => 'Ada’s number changed', 'workflow' => ['id' => 1, 'name' => 'Legal', 'stages' => [$stage]]],
    ])]);
    DB::table(Table::WORKFLOWRUNS)->insert([
        'draftId' => $this->draft->draftId,
        'activityRootEventId' => $workflowRootId,
        'payload' => Json::encode(['stage-uid' => ['decisions' => [
            ['reviewerId' => 1, 'decision' => 'rejected', 'message' => 'Remove Ada’s number', 'decidedAt' => '2026-12-01T00:00:00+00:00'],
            ['reviewerId' => 2, 'decision' => 'approved', 'message' => null, 'decidedAt' => '2026-12-01T00:00:00+00:00'],
        ]]]),
        'status' => 'inReview',
        'dateCreated' => now(),
        'dateUpdated' => now(),
    ]);

    artisan('craft:db:scrub', ['--force' => true])->assertSuccessful();

    $payload = Json::decode(DB::table(Table::ACTIVITYEVENTS)->where('id', $childId)->value('payload'));
    $rootData = Json::decode(DB::table(Table::ACTIVITYEVENTS)->where('id', $workflowRootId)->value('payload'))['data'];
    $decisions = Json::decode(DB::table(Table::WORKFLOWRUNS)->where('activityRootEventId', $workflowRootId)->value('payload'))['stage-uid']['decisions'];

    expect(DB::table(Table::ACTIVITYEVENTS)->pluck('id')->sort()->values()->all())->toBe([$workflowRootId, $childId])
        ->and($otherId)->not->toBeIn(DB::table(Table::ACTIVITYEVENTS)->pluck('id')->all())
        ->and(DB::table(Table::WORKFLOWRUNS)->where('activityRootEventId', $workflowRootId)->exists())->toBeTrue()
        ->and($payload['changes'])->toBe([])
        ->and($payload['snapshots']['actor'])->toBe(['id' => 1, 'label' => '[REDACTED]'])
        ->and($payload['data'])->toEqual(['markdown' => '[REDACTED]', 'author' => ['id' => 1, 'label' => '[REDACTED]']])
        ->and($rootData['note'])->toBe('[REDACTED]')
        ->and($rootData['workflow']['stages'])->toEqual([$stage])
        ->and(array_column($decisions, 'message'))->toBe(['[REDACTED]', null]);
});

it('escapes quotes in the values withId() builds', function () {
    $context = new ScrubContext(DB::connection(), 'hash', 'token');
    DB::table(Table::USERS)->where('id', $this->user->id)->update(['fullName' => $context->withId("O'Brien ", " 'jr'")]);

    expect(DB::table(Table::USERS)->where('id', $this->user->id)->value('fullName'))->toBe("O'Brien {$this->user->id} 'jr'");
});

it('names the handles a field layout gives a sensitive field', function () {
    $phone = Fields::getFieldByHandle('phone');
    $layout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $phone->uid, 'handle' => 'homePhone']),
        new CustomField(config: ['fieldUid' => $phone->uid, 'handle' => 'workPhone', 'sensitive' => false]),
    ])->create();
    $household = EntryModel::factory()
        ->forEntryType(EntryType::factory()->withFieldLayout($layout)->create())
        ->withFieldLayout($layout)
        ->createElement();
    $household->setFieldValues(['homePhone' => '555-0001', 'workPhone' => '555-0002']);
    Elements::saveElement($household);

    artisan('craft:db:scrub', ['--force' => true])
        ->expectsOutputToContain('Remove the values of the phone field (as homePhone)')
        ->doesntExpectOutputToContain('workPhone')
        ->assertSuccessful();

    expect(scrubbedEntry($household->id)->getFieldValue('homePhone'))->toBeNull()
        ->and(scrubbedEntry($household->id)->getFieldValue('workPhone'))->toBe('555-0002');
});

it('scrubs only the connection it’s given', function () {
    config(['database.connections.scrubcopy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
    $copy = DB::connection('scrubcopy');
    $copy->getSchemaBuilder()->create(Table::USERS, function ($table) {
        $table->integer('id');
        $table->string('email')->nullable();
        $table->string('username')->nullable();
        $table->string('password')->nullable();
    });
    $copy->table(Table::USERS)->insert(['id' => 7, 'email' => 'grace@example.com', 'username' => 'grace', 'password' => 'hash']);

    app(Scrub::class)->run($copy);

    expect($copy->table(Table::USERS)->value('email'))->toBe('user7@example.test')
        ->and(DB::table(Table::USERS)->where('id', $this->user->id)->value('email'))->toBe('ada@example.com');

    DB::purge('scrubcopy');
});

it('requires --force when it can’t ask for confirmation', function () {
    artisan('craft:db:scrub', ['--no-interaction' => true])->assertFailed();

    expect(DB::table(Table::USERS)->where('id', $this->user->id)->value('email'))->toBe('ada@example.com')
        ->and(scrubbedEntry($this->profile->id)->getFieldValue('phone'))->toBe('555-0100');
});

it('changes nothing when the confirmation is declined', function () {
    $connection = DB::connection();
    $config = config('database.connections.'.$connection->getName());
    $target = $connection->getDriverName() === 'sqlite'
        ? $connection->getDatabaseName()
        : "{$config['database']} on {$config['host']}";

    artisan('craft:db:scrub')
        ->expectsConfirmation("Scrub $target? This can’t be undone.", 'no')
        ->assertSuccessful();

    expect(DB::table(Table::USERS)->where('id', $this->user->id)->value('email'))->toBe('ada@example.com');
});

it('lists and runs registered scrubbers', function () {
    app(Scrubbers::class)->register(TestNotesScrubber::class);
    app(Scrubbers::class)->register(TestMoreNotesScrubber::class);

    artisan('craft:db:scrub', ['--force' => true])
        ->expectsOutputToContain('Test notes')
        ->expectsOutputToContain('Forget the test notes')
        ->expectsOutputToContain('Forget the other test notes')
        ->assertSuccessful();

    expect(TestNotesScrubber::$scrubbed)->toBeTrue();
});

class TestNotesScrubber implements ScrubberInterface
{
    public static bool $scrubbed = false;

    public static function displayName(): string
    {
        return 'Test notes';
    }

    public function operations(ScrubContext $context): array
    {
        return ['Forget the test notes'];
    }

    public function scrub(ScrubContext $context): void
    {
        self::$scrubbed = true;
    }
}

class TestMoreNotesScrubber extends TestNotesScrubber
{
    public function operations(ScrubContext $context): array
    {
        return ['Forget the other test notes'];
    }
}
