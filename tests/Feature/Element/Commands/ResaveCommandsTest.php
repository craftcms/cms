<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Models\Address;
use CraftCms\Cms\Asset\Elements\Asset as AssetElement;
use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Asset\Volumes as VolumesService;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Jobs\ResaveElements;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Dropdown;
use CraftCms\Cms\Field\Lightswitch;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\User\Users;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

it('runs the built-in resave commands from resave all', function (): void {
    $entry = Entry::factory()->title('Article')->createElement();
    $asset = Asset::factory()->createElement();
    User::factory()->createElement(['fullName' => 'CLI User']);
    Address::factory()->createElement(['countryCode' => 'CA']);

    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->update(['title' => null]);
    DB::table(Table::ASSETS)->where('id', $asset->id)->update(['filename' => '']);
    $this->artisan('craft:resave:all --set=title --to="=Retitled" --if-empty')
        ->expectsOutputToContain('Running craft:resave:entries')
        ->expectsOutputToContain('Running craft:resave:assets')
        ->expectsOutputToContain('Running craft:resave:addresses')
        ->expectsOutputToContain('Running craft:resave:users')
        ->assertExitCode(1);

    expect(EntryElement::find()->id($entry->id)->one()?->title)->toBe('Retitled');
});

it('forwards options to all resave commands even when some do not declare them', function (): void {
    Asset::factory()->createElement();

    $this->artisan('craft:resave:all --offset=1 --no-interaction')
        ->expectsOutputToContain('Running craft:resave:entries')
        ->expectsOutputToContain('Running craft:resave:assets')
        ->expectsOutputToContain('Running craft:resave:addresses')
        ->expectsOutputToContain('Running craft:resave:users')
        ->assertSuccessful();
});

it('passes comma-separated with-fields through resave all', function (): void {
    $first = Entry::factory()
        ->withField('alphaField', PlainText::class, value: 'alpha')
        ->createElementWithFields();
    $second = Entry::factory()
        ->withField('betaField', PlainText::class, value: 'beta')
        ->createElementWithFields();

    DB::table(Table::ELEMENTS_SITES)->where('elementId', $first->element->id)->update(['title' => null]);
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $second->element->id)->update(['title' => null]);

    $this->artisan('craft:resave:all --with-fields=alphaField,betaField --set=title --to="=Field Matched" --if-empty')
        ->assertExitCode(1);

    expect(EntryElement::find()->id($first->element->id)->one()?->title)->toBe('Field Matched')
        ->and(EntryElement::find()->id($second->element->id)->one()?->title)->toBe('Field Matched');
});

it('accepts comma-separated with-fields on entries command directly', function (): void {
    $first = Entry::factory()
        ->withField('fieldOne', PlainText::class, value: 'one')
        ->createElementWithFields();
    $second = Entry::factory()
        ->withField('fieldTwo', PlainText::class, value: 'two')
        ->createElementWithFields();

    DB::table(Table::ELEMENTS_SITES)->where('elementId', $first->element->id)->update(['title' => null]);
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $second->element->id)->update(['title' => null]);

    $this->artisan('craft:resave:entries --with-fields=fieldOne,fieldTwo --set=title --to="=Updated by Fields" --if-empty')
        ->assertSuccessful();

    expect(EntryElement::find()->id($first->element->id)->one()?->title)->toBe('Updated by Fields')
        ->and(EntryElement::find()->id($second->element->id)->one()?->title)->toBe('Updated by Fields');
});

it('sets matching fields to their default values', function (bool $queued): void {
    $result = Entry::factory()
        ->withField('featured', Lightswitch::class, ['default' => true], value: false)
        ->withField('promoted', Lightswitch::class, ['default' => true], value: false)
        ->withField('category', Dropdown::class, ['options' => [['label' => 'Old', 'value' => 'old']]], value: 'old')
        ->createElementWithFields();

    Queue::fake();
    $this->artisan('craft:resave:entries --with-fields=featured,promoted,category --to-default'.($queued ? ' --queue' : ''))
        ->assertSuccessful();
    Queue::pushed(ResaveElements::class)->each(fn ($job) => unserialize(serialize($job))->handle());

    $entry = EntryElement::find()->id($result->element->id)->one();

    expect($entry->getFieldValue('featured'))->toBeTrue()
        ->and($entry->getFieldValue('promoted'))->toBeTrue()
        ->and($entry->getFieldValue('category')->value)->toBeNull();
})->with(['inline' => false, 'queued' => true]);

it('sets a single field to its default value when passed as set', function (bool $queued): void {
    Entry::factory()->create();
    $result = Entry::factory()
        ->withField('featured', Lightswitch::class, ['default' => true], value: false)
        ->withField('promoted', Lightswitch::class, ['default' => true], value: false)
        ->createElementWithFields();

    Queue::fake();
    $this->artisan('craft:resave:entries --set=featured --to-default'.($queued ? ' --queue' : ''))
        ->assertSuccessful();
    Queue::pushed(ResaveElements::class)->each(fn ($job) => unserialize(serialize($job))->handle());

    $entry = EntryElement::find()->id($result->element->id)->one();

    expect($entry->getFieldValue('featured'))->toBeTrue()
        ->and($entry->getFieldValue('promoted'))->toBeFalse();
})->with(['inline' => false, 'queued' => true]);

it('applies resave conditions consistently', function (?int $value, string $condition, int $expected, string $assignment, bool $queued): void {
    $result = Entry::factory()->withField('amount', Number::class, ['min' => 0, 'defaultValue' => 1], value: $value)
        ->createElementWithFields(save: false);
    $result->element->setFieldValue('amount', $value);
    Elements::saveElement($result->element, runValidation: false);

    Queue::fake();
    $this->artisan("craft:resave:entries --set=amount $assignment $condition".($queued ? ' --queue' : ''))
        ->assertExitCode(! $queued && $expected === -1 ? 1 : 0);
    Queue::pushed(ResaveElements::class)->each(fn ($job) => unserialize(serialize($job))->handle());

    expect(EntryElement::findOne($result->element->id)->getFieldValue('amount'))->toEqual($expected);
})->with([
    'empty' => [null, '--if-empty', 1],
    'not empty' => [2, '--if-empty', 2],
    'invalid' => [-1, '--if-invalid', 1],
    'valid' => [2, '--if-invalid', 2],
    'empty takes precedence' => [-1, '--if-empty --if-invalid', -1],
])->with(['template' => '--to="=1"', 'default' => '--to-default'])
    ->with(['inline' => false, 'queued' => true]);

it('requires a target field when setting fields to default values', function (): void {
    $this->artisan('craft:resave:entries --to-default')
        ->expectsOutputToContain('--with-fields or --set is required when using --to-default.')
        ->assertExitCode(1);
});

it('rejects invalid fields before resaving', function (): void {
    $this->artisan('craft:resave:entries --with-fields=missingField --to-default')
        ->expectsOutputToContain('Invalid field: `missingField`')
        ->assertExitCode(1);
});

it('rejects fields without default values when setting all matching fields to defaults', function (): void {
    Entry::factory()
        ->withField('bodyText', PlainText::class, value: 'Body')
        ->createElementWithFields();

    $this->artisan('craft:resave:entries --with-fields=bodyText --to-default')
        ->expectsOutputToContain('bodyText doesn’t support --to-default.')
        ->assertExitCode(1);
});

it('passes fields and default value options to queued resave jobs', function (): void {
    Entry::factory()
        ->withField('featured', Lightswitch::class, ['default' => true], value: false)
        ->createElementWithFields();

    Queue::fake();

    $this->artisan('craft:resave:entries --with-fields=featured --set=featured --to-default --queue')
        ->assertSuccessful();

    Queue::assertPushed(ResaveElements::class, fn (ResaveElements $job) => $job->withFields === ['featured']
        && $job->set === 'featured'
        && $job->toDefault);
});

it('rejects non-positive queue batch sizes', function (int $batchSize): void {
    Queue::fake();

    $this->artisan("craft:resave:entries --queue --batch-size=$batchSize")
        ->expectsOutputToContain('--batch-size must be at least 1.')
        ->assertExitCode(1);

    Queue::assertNothingPushed();
})->with([
    'zero' => 0,
    'negative' => -1,
]);

it('filters users by group', function (): void {
    $group = UserGroup::factory()->create(['handle' => 'staff']);
    $groupedUser = User::factory()->createElement(['fullName' => 'Grouped User']);
    $otherUser = User::factory()->createElement(['fullName' => 'Other User']);

    app(Users::class)->assignUserToGroups($groupedUser->id, [$group->id]);

    User::query()->whereKey($groupedUser->id)->update(['fullName' => null]);
    User::query()->whereKey($otherUser->id)->update(['fullName' => null]);

    $this->artisan('craft:resave:users --group=staff --set=fullName --to="=Grouped" --if-empty')
        ->assertSuccessful();

    expect(UserElement::find()->id($groupedUser->id)->one()?->fullName)->toBe('Grouped')
        ->and(UserElement::find()->id($otherUser->id)->one()?->fullName)->toBeNull();
});

it('filters assets by volume', function (): void {
    $targetVolume = Volume::factory()->create(['handle' => 'images']);
    $otherVolume = Volume::factory()->create(['handle' => 'docs']);
    $targetFolder = VolumeFolder::factory()->create(['volumeId' => $targetVolume->id]);
    $otherFolder = VolumeFolder::factory()->create(['volumeId' => $otherVolume->id]);
    $targetAsset = Asset::factory()->createElement([
        'folderId' => $targetFolder->id,
        'volumeId' => $targetVolume->id,
    ]);
    $otherAsset = Asset::factory()->createElement([
        'folderId' => $otherFolder->id,
        'volumeId' => $otherVolume->id,
    ]);

    DB::table(Table::ASSETS)->where('id', $targetAsset->id)->update(['filename' => '']);
    DB::table(Table::ASSETS)->where('id', $otherAsset->id)->update(['filename' => '']);
    app()->forgetInstance(VolumesService::class);

    $this->artisan('craft:resave:assets --volume=images --set=filename --to="=renamed.jpg" --if-empty')
        ->assertSuccessful();

    expect(AssetElement::find()->id($targetAsset->id)->one()?->filename)->toBe('renamed.jpg')
        ->and(AssetElement::find()->id($otherAsset->id)->one()?->filename)->toBe('');
});

it('rejects invalid propagate-to and set combinations for entries', function (): void {
    $this->artisan('craft:resave:entries --propagate-to=defaultSite --set=title --to="=Nope"')
        ->expectsOutputToContain('--propagate-to can’t be coupled with --set.')
        ->assertExitCode(1);
});

it('requires to when set is passed to entries', function (): void {
    $this->artisan('craft:resave:entries --set=title')
        ->expectsOutputToContain('--to or --to-default is required when using --set.')
        ->assertExitCode(1);
});

it('filters entries by section and can propagate to another site', function (): void {
    $site = Site::factory()->create([
        'handle' => 'secondary',
        'primary' => false,
        'baseUrl' => 'https://secondary.test/',
        'language' => 'en-US',
        'groupId' => Site::first()->groupId,
    ]);
    app(CraftCms\Cms\Site\Sites::class)->refreshSites();
    Sites::getSiteByHandle('secondary');

    $targetSection = Section::factory()->create(['handle' => 'articles']);
    $otherSection = Section::factory()->create(['handle' => 'news']);
    $entryType = EntryType::factory()->create();
    $targetSection->entryTypes()->attach($entryType, ['sortOrder' => 1]);
    $otherSection->entryTypes()->attach($entryType, ['sortOrder' => 1]);
    SectionSiteSettings::factory()->create([
        'sectionId' => $targetSection->id,
        'siteId' => $site->id,
        'hasUrls' => true,
    ]);
    SectionSiteSettings::factory()->create([
        'sectionId' => $otherSection->id,
        'siteId' => $site->id,
        'hasUrls' => true,
    ]);

    $entry = Entry::factory()->forSection($targetSection)->forEntryType($entryType)->createElement();
    $otherEntry = Entry::factory()->forSection($otherSection)->forEntryType($entryType)->createElement();

    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->update(['title' => null]);
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $otherEntry->id)->update(['title' => null]);

    $this->artisan('craft:resave:entries --section=articles --set=title --to="=Section Match" --if-empty')
        ->assertSuccessful();

    $this->artisan('craft:resave:entries --element-id='.$entry->id.' --propagate-to=secondary --set-enabled-for-site=true')
        ->assertSuccessful();

    expect(EntryElement::find()->id($entry->id)->site('defaultSite')->one()?->title)->toBe('Section Match')
        ->and(EntryElement::find()->id($otherEntry->id)->site('defaultSite')->one()?->title)->toBeNull()
        ->and(DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->where('siteId', $site->id)->exists())->toBeTrue();
});

it('applies site options when resaving entries', function (string $options, array $expected, bool $queued): void {
    $secondary = Site::factory()->create(['handle' => 'secondary']);
    $third = Site::factory()->create(['handle' => 'third']);
    $section = Section::factory()->withSites($secondary, $third)->create();
    $entry = Entry::factory()->forSection($section)->title('Article')->createElement();

    $sites = fn () => EntryElement::find()->id($entry->id)->site('*')->status(null)->get()
        ->mapWithKeys(fn (EntryElement $entry) => [$entry->getSite()->handle => [$entry->title, $entry->getEnabledForSite()]])
        ->all();

    expect($sites())->toBe(['defaultSite' => ['Article', true]]);

    config(['queue.default' => 'database']);
    $this->artisan("craft:resave:entries --no-interaction --element-id=$entry->id $options".($queued ? ' --queue' : ''))
        ->assertSuccessful();

    if ($queued) {
        expect($sites())->toBe(['defaultSite' => ['Article', true]]);
        $this->artisan('queue:work database --once --no-interaction --queue='.Cms::config()->queue->name)->assertSuccessful();
    }

    expect($sites())->toEqual($expected);
})->with([
    'target only' => ['--propagate-to=secondary --set-enabled-for-site=false', [
        'defaultSite' => ['Article', true],
        'secondary' => ['Article', false],
    ]],
    'source' => ['--set-enabled-for-site=false', [
        'defaultSite' => ['Article', false],
        'secondary' => ['Article', true],
        'third' => ['Article', true],
    ]],
])->with(['inline' => false, 'queued' => true]);

it('disables an existing site copy without changing the source', function (bool $queued): void {
    $site = Site::factory()->create(['handle' => 'secondary']);
    $section = Section::factory()->withSites($site)->create();
    $entry = Entry::factory()->forSection($section)->enabledForSites($site)->createElement();
    $target = fn () => EntryElement::find()->id($entry->id)->site('secondary')->status(null)->one();
    expect($target()->getEnabledForSite())->toBeTrue();

    config(['queue.default' => 'database']);
    $this->artisan("craft:resave:entries --no-interaction --element-id=$entry->id --propagate-to=secondary --set-enabled-for-site=false".($queued ? ' --queue' : ''))
        ->assertSuccessful();
    if ($queued) {
        $this->artisan('queue:work database --once --no-interaction --queue='.Cms::config()->queue->name)->assertSuccessful();
    }

    expect($target()->getEnabledForSite())->toBeFalse()
        ->and(EntryElement::findOne($entry->id)->getEnabledForSite())->toBeTrue();
})->with(['inline' => false, 'queued' => true]);

it('keeps the selected range when disabling live entries across batches', function (): void {
    $site = Site::factory()->create(['handle' => 'secondary']);
    $section = Section::factory()->withSites($site)->create();
    Entry::factory()->forSection($section)->count(4)->create();
    expect(EntryElement::find()->status('live')->count())->toBe(4);

    config(['queue.default' => 'database']);
    $this->artisan('craft:resave:entries --no-interaction --queue --batch-size=1 --offset=1 --limit=2 --status=live --set-enabled-for-site=false')->assertSuccessful();
    for ($batch = 0; $batch < 2; $batch++) {
        $this->artisan('queue:work database --once --no-interaction --queue='.Cms::config()->queue->name)->assertSuccessful();
    }

    expect(EntryElement::find()->status(null)->orderBy('elements.id')->get()->map(fn (EntryElement $entry) => $entry->getEnabledForSite())->all())
        ->toBe([true, false, false, true]);
});

it('excludes newly created site copies from later resave batches', function (string $options): void {
    $site = Site::factory()->create(['handle' => 'secondary']);
    $section = Section::factory()->withSites($site)->create();
    $entries = Entry::factory()->forSection($section)->count(2)->create();
    expect(EntryElement::find()->site('*')->status(null)->count())->toBe(2);

    config(['queue.default' => 'database']);
    $this->artisan("craft:resave:entries --no-interaction --queue --site=* --batch-size=1 --limit=2 $options")->assertSuccessful();
    while (Queue::size(Cms::config()->queue->name)) {
        $this->artisan('queue:work database --once --no-interaction --queue='.Cms::config()->queue->name)->assertSuccessful();
    }

    expect(EntryElement::find()->site('secondary')->status(null)->ids())->toEqualCanonicalizing($entries->modelKeys());
})->with([
    'propagation' => '--propagate-to=secondary --set-enabled-for-site=false',
    'ordinary resave' => '',
]);

it('keeps the original live selection when propagation changes site status', function (bool $enable, string $limit, array $liveIndexes): void {
    $site = Site::factory()->create(['handle' => 'secondary']);
    $section = Section::factory()->withSites($site)->create();
    $entries = Entry::factory()->forSection($section)->count(3)->create();
    foreach (EntryElement::find()->get() as $entry) {
        $entry->setEnabledForSite([$entry->siteId => true, $site->id => ! $enable]);
        expect(Elements::saveElement($entry))->toBeTrue();
    }
    expect(EntryElement::find()->site('secondary')->status(null)->count())->toBe(3)
        ->and(EntryElement::find()->site('secondary')->status('live')->count())->toBe($enable ? 0 : 3);

    config(['queue.default' => 'database']);
    $this->artisan("craft:resave:entries --no-interaction --queue --site=* --batch-size=1 $limit --status=live --propagate-to=secondary --set-enabled-for-site=".($enable ? 'true' : 'false'))->assertSuccessful();
    while (Queue::size(Cms::config()->queue->name)) {
        $this->artisan('queue:work database --once --no-interaction --queue='.Cms::config()->queue->name)->assertSuccessful();
    }

    expect(EntryElement::find()->site('secondary')->orderBy('elements.id')->ids())
        ->toBe(array_map(fn (int $index) => $entries[$index]->id, $liveIndexes));
})->with([
    'copies enter the filter' => [true, '--limit=2', [0, 1]],
    'copies leave the filter' => [false, '--limit=2', [1, 2]],
    'all batches without a limit' => [false, '', []],
]);

it('continues past a nested entry shared by two selected owners', function (): void {
    $field = Field::factory()->create(['type' => ContentBlock::class]);
    Fields::refreshFields();
    $primary = Entry::factory()->create();
    $other = Entry::factory()->create();
    $shared = Entry::factory()->create(['primaryOwnerId' => $primary->id, 'fieldId' => $field->id]);
    $next = Entry::factory()->create(['primaryOwnerId' => $primary->id, 'fieldId' => $field->id]);
    DB::table(Table::ELEMENTS_OWNERS)->insert([
        ['elementId' => $shared->id, 'ownerId' => $primary->id, 'sortOrder' => 1],
        ['elementId' => $shared->id, 'ownerId' => $other->id, 'sortOrder' => 1],
        ['elementId' => $next->id, 'ownerId' => $primary->id, 'sortOrder' => 2],
    ]);
    expect(EntryElement::find()->ownerId([$primary->id, $other->id])->orderBy('elements.id')->ids())
        ->toBe([$shared->id, $shared->id, $next->id]);

    $processed = [];
    Event::listen(ElementSaving::class, function (ElementSaving $event) use (&$processed): void {
        $processed[] = $event->element->id.':'.$event->element->ownerId;
        $event->isValid = false;
    });
    config(['queue.default' => 'database']);
    $this->artisan("craft:resave:entries --no-interaction --queue --owner-id=$primary->id,$other->id --batch-size=1 --set-enabled-for-site=false")->assertSuccessful();
    while (Queue::size(Cms::config()->queue->name)) {
        $this->artisan('queue:work database --once --no-interaction --queue='.Cms::config()->queue->name)->assertSuccessful();
    }

    expect($processed)->toEqualCanonicalizing(["$shared->id:$primary->id", "$shared->id:$other->id", "$next->id:$primary->id"]);
});

it('disables every originally live site copy when also disabling the entry globally', function (): void {
    $site = Site::factory()->create();
    $section = Section::factory()->withSites($site)->create();
    $entry = Entry::factory()->forSection($section)->enabledForSites($site)->createElement();
    expect(EntryElement::find()->site('*')->status('live')->count())->toBe(2);

    config(['queue.default' => 'database']);
    $this->artisan('craft:resave:entries --no-interaction --queue --site=* --status=live --batch-size=1 --set=enabled --to="fn() => false" --set-enabled-for-site=false')->assertSuccessful();
    while (Queue::size(Cms::config()->queue->name)) {
        $this->artisan('queue:work database --once --no-interaction --queue='.Cms::config()->queue->name)->assertSuccessful();
    }

    expect(EntryElement::find()->id($entry->id)->site('*')->status(null)->get()
        ->map(fn (EntryElement $copy) => $copy->getEnabledForSite())->all())->toBe([false, false]);
});

it('continues propagation when an entry with a pending site copy is deleted between batches', function (): void {
    $site = Site::factory()->create(['handle' => 'secondary']);
    $section = Section::factory()->withSites($site)->create();
    $first = Entry::factory()->forSection($section)->enabledForSites($site)->createElement();
    $second = Entry::factory()->forSection($section)->createElement();
    expect(EntryElement::find()->site('secondary')->ids())->toBe([$first->id]);

    config(['queue.default' => 'database']);
    $this->artisan('craft:resave:entries --no-interaction --queue --site=* --batch-size=1 --status=live --propagate-to=secondary --set-enabled-for-site=false')->assertSuccessful();
    $this->artisan('queue:work database --once --no-interaction --queue='.Cms::config()->queue->name)->assertSuccessful();
    expect(EntryElement::find()->site('secondary')->ids())->toBeEmpty();
    expect(Elements::deleteElement($first))->toBeTrue();

    while (Queue::size(Cms::config()->queue->name)) {
        $this->artisan('queue:work database --once --no-interaction --queue='.Cms::config()->queue->name)->assertSuccessful();
    }

    expect(EntryElement::find()->site('secondary')->status(null)->ids())->toBe([$second->id]);
});

it('preserves a disabled site copy when propagating an archived entry', function (): void {
    $site = Site::factory()->create(['handle' => 'secondary']);
    $section = Section::factory()->withSites($site)->create();
    $entry = Entry::factory()->forSection($section)->title('Archived')->createElement();
    $entry->setEnabledForSite([$entry->siteId => true, $site->id => false]);
    expect(Elements::saveElement($entry))->toBeTrue();
    $entry->archived = true;
    expect(Elements::saveElement($entry, propagate: false))->toBeTrue();
    $target = fn () => EntryElement::find()->id($entry->id)->site('secondary')->archived()->one();
    expect($target()->getEnabledForSite())->toBeFalse();

    $this->artisan('craft:resave:entries --no-interaction --status=archived --propagate-to=secondary')->assertSuccessful();

    expect($target()->getEnabledForSite())->toBeFalse();
});

it('indexes only live nested entries in the owner’s keywords when updating search indexes', function (bool $addSite): void {
    $textField = Field::factory()->create(['handle' => 'blockText', 'type' => PlainText::class, 'searchable' => true]);
    $blockType = EntryType::factory()->withField($textField)->create(['handle' => 'block', 'hasTitleField' => false, 'titleFormat' => '{id}']);
    $matrixField = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'searchable' => true,
        'settings' => ['entryTypes' => [$blockType->id], 'propagationMethod' => 'none'],
    ]);
    Fields::refreshFields();
    $section = Section::factory()->create();
    $owner = Entry::factory()->forSection($section)->forEntryType(EntryType::factory()->withField($matrixField)->create())->createElement();
    $owner->setFieldValue('blocks', [
        'new1' => ['type' => 'block', 'fields' => ['blockText' => 'liveword']],
        'new2' => ['type' => 'block', 'enabled' => false, 'fields' => ['blockText' => 'disabledword']],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();
    $liveBlock = EntryElement::find()->ownerId($owner->id)->fieldId($matrixField->id)->one();
    if ($addSite) {
        SectionSiteSettings::factory()->create(['sectionId' => $section->id, 'siteId' => Site::factory()->create()->id, 'hasUrls' => true]);
        Sections::refreshSections();
    }

    $this->artisan("craft:resave:entries --no-interaction --element-id=$owner->id --update-search-index")->assertSuccessful();

    $keywords = DB::table(Table::SEARCHINDEX)
        ->where('elementId', $owner->id)
        ->where('siteId', $owner->siteId)
        ->where('fieldId', (string) $matrixField->id)
        ->value('keywords');
    expect(trim($keywords))->toBe("$liveBlock->id liveword");
})->with([
    'single site' => [false],
    'site added to the owner’s section' => [true],
]);

it('runs registered resave commands', function (): void {
    $handled = false;
    Artisan::setArtisan(null);
    Artisan::command('craft:resave:custom', function () use (&$handled): void {
        $handled = true;
    })->purpose('Custom resave command');

    $this->artisan('craft:resave:all --no-interaction')->assertSuccessful();

    expect($handled)->toBeTrue();
});
