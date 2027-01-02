<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Validation\Events\ValidationRulesResolving;
use Illuminate\Support\Facades\Event;

it('keeps the values of fields shared by the old and new entry types', function (): void {
    $field = Field::factory()->create(['handle' => 'summary', 'type' => PlainText::class]);
    $oldType = EntryType::factory()->withField($field)->create();
    $newType = EntryType::factory()->withField($field)->create();
    $section = Section::factory()->withEntryTypes($oldType, $newType)->create();
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();

    $entry = EntryModel::factory()->forSection($section)->forEntryType($oldType)->createElement();
    $entry->setFieldValue('summary', 'Hello');
    expect(Elements::saveElement($entry))->toBeTrue();

    $entry = EntryElement::find()->id($entry->id)->one();
    $entry->setAttributesFromRequest(['typeId' => $newType->id]);
    expect(Elements::saveElement($entry))->toBeTrue();

    $saved = EntryElement::find()->id($entry->id)->one();

    expect($saved->typeId)->toBe($newType->id)
        ->and($saved->getFieldValue('summary'))->toBe('Hello');
});

// https://github.com/craftcms/cms/issues/21985
it('keeps the translated values of shared fields in other sites', function (): void {
    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    $field = Field::factory()->create([
        'handle' => 'summary',
        'type' => PlainText::class,
        'translationMethod' => 'site',
    ]);
    $oldType = EntryType::factory()->withField($field)->create();
    $newType = EntryType::factory()->withField($field)->create();
    $section = Section::factory()->withEntryTypes($oldType, $newType)->withSites($secondSite)->create();
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();

    $entry = EntryModel::factory()->forSection($section)->forEntryType($oldType)->createElement();
    $entry->setFieldValue('summary', 'Hello');
    expect(Elements::saveElement($entry))->toBeTrue();

    $secondSiteEntry = EntryElement::find()->id($entry->id)->siteId($secondSite->id)->status(null)->one();
    $secondSiteEntry->setFieldValue('summary', 'Bonjour');
    expect(Elements::saveElement($secondSiteEntry))->toBeTrue();

    $entry = EntryElement::find()->id($entry->id)->status(null)->one();
    $entry->setAttributesFromRequest(['typeId' => $newType->id]);
    expect(Elements::saveElement($entry))->toBeTrue();

    $secondSiteEntry = EntryElement::find()->id($entry->id)->siteId($secondSite->id)->status(null)->one();

    expect(EntryElement::find()->id($entry->id)->status(null)->one()->getFieldValue('summary'))->toBe('Hello')
        ->and($secondSiteEntry->typeId)->toBe($newType->id)
        ->and($secondSiteEntry->getFieldValue('summary'))->toBe('Bonjour');
});

// Like elements/apply-draft, which saves the same entry again without validation when the first save fails
it('keeps the translated values of shared fields in other sites when a failed save is retried', function (): void {
    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    $field = Field::factory()->create([
        'handle' => 'summary',
        'type' => PlainText::class,
        'translationMethod' => 'site',
    ]);
    $oldType = EntryType::factory()->withField($field)->create();
    $newType = EntryType::factory()->withField($field)->create();
    $section = Section::factory()->withEntryTypes($oldType, $newType)->withSites($secondSite)->create();
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();

    $entry = EntryModel::factory()->forSection($section)->forEntryType($oldType)->createElement();
    $entry->setFieldValue('summary', 'Hello');
    expect(Elements::saveElement($entry))->toBeTrue();

    $secondSiteEntry = EntryElement::find()->id($entry->id)->siteId($secondSite->id)->status(null)->one();
    $secondSiteEntry->setFieldValue('summary', 'Bonjour');
    expect(Elements::saveElement($secondSiteEntry))->toBeTrue();

    // Fail cross-site validation for the second site’s title, so the first save is rolled back
    $failSecondSite = true;
    Event::listen(function (ValidationRulesResolving $event) use (&$failSecondSite, $secondSite): void {
        if ($failSecondSite && $event->subject instanceof EntryElement && $event->subject->propagating && $event->subject->siteId === $secondSite->id) {
            $event->addRule('title', fn (string $attribute, mixed $value, Closure $fail) => $fail('Invalid'));
        }
    });

    $entry = EntryElement::find()->id($entry->id)->status(null)->one();
    $entry->setAttributesFromRequest(['typeId' => $newType->id]);
    $entry->applyingDraft = true;
    expect(Elements::saveElement($entry, crossSiteValidate: true))->toBeFalse();

    $failSecondSite = false;
    expect(Elements::saveElement($entry, runValidation: false))->toBeTrue();

    $secondSiteEntry = EntryElement::find()->id($entry->id)->siteId($secondSite->id)->status(null)->one();

    expect($secondSiteEntry->typeId)->toBe($newType->id)
        ->and($secondSiteEntry->getFieldValue('summary'))->toBe('Bonjour');
});

it('keeps the translated values of shared fields in other sites through successive type changes', function (): void {
    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    $field = Field::factory()->create([
        'handle' => 'summary',
        'type' => PlainText::class,
        'translationMethod' => 'site',
    ]);
    $typeA = EntryType::factory()->withField($field)->create();
    $typeB = EntryType::factory()->withField($field)->create();
    $typeC = EntryType::factory()->withField($field)->create();
    $section = Section::factory()->withEntryTypes($typeA, $typeB, $typeC)->withSites($secondSite)->create();
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();

    $entry = EntryModel::factory()->forSection($section)->forEntryType($typeA)->createElement();
    $entry->setFieldValue('summary', 'Hello');
    expect(Elements::saveElement($entry))->toBeTrue();

    $secondSiteEntry = EntryElement::find()->id($entry->id)->siteId($secondSite->id)->status(null)->one();
    $secondSiteEntry->setFieldValue('summary', 'Bonjour');
    expect(Elements::saveElement($secondSiteEntry))->toBeTrue();

    // Change the type twice without reloading the entry
    $entry = EntryElement::find()->id($entry->id)->status(null)->one();
    foreach ([$typeB, $typeC] as $entryType) {
        $entry->setAttributesFromRequest(['typeId' => $entryType->id]);
        expect(Elements::saveElement($entry))->toBeTrue();
    }

    $secondSiteEntry = EntryElement::find()->id($entry->id)->siteId($secondSite->id)->status(null)->one();

    expect($secondSiteEntry->typeId)->toBe($typeC->id)
        ->and($secondSiteEntry->getFieldValue('summary'))->toBe('Bonjour');
});
