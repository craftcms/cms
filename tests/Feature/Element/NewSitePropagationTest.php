<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;

/**
 * @see https://github.com/craftcms/cms/issues/6455
 */
it('gives a new site translatable content from a site with the same translation key', function (): void {
    $primarySite = Sites::getPrimarySite();
    $primarySite->language = 'en-US';
    Sites::saveSite($primarySite);
    $dutchSite = Site::factory()->create(['language' => 'nl']);
    $otherDutchSite = Site::factory()->create(['language' => 'nl']);
    Sites::refreshSites();

    $textField = Field::factory()->create([
        'handle' => 'newSiteText',
        'type' => PlainText::class,
        'translationMethod' => TranslationMethod::Language->value,
    ]);
    Fields::refreshFields();

    $blockEntryType = EntryTypeModel::factory()->withField($textField)->create(['handle' => 'block', 'hasTitleField' => true]);
    $matrixField = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockEntryType->id], 'propagationMethod' => PropagationMethod::All->value],
    ]);
    Fields::refreshFields();

    $layout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $textField->uid]),
        new CustomField(config: ['fieldUid' => $matrixField->uid]),
    ])->create();
    $pageEntryType = EntryTypeModel::factory()->create([
        'hasTitleField' => true,
        'titleTranslationMethod' => TranslationMethod::Language->value,
        'slugTranslationMethod' => TranslationMethod::Language->value,
        'fieldLayoutId' => $layout->id,
    ]);
    EntryTypes::refreshEntryTypes();

    $section = Section::factory()
        ->withEntryTypes($pageEntryType)
        ->withSites($dutchSite, $otherDutchSite)
        ->create(['type' => SectionType::Channel, 'propagationMethod' => PropagationMethod::Custom]);
    SectionSiteSettings::query()
        ->where('sectionId', $section->id)
        ->update(['hasUrls' => true, 'uriFormat' => '{newSiteText}/{slug}']);
    Sections::refreshSections();

    // Save the entry in the primary site (en-US) and the first Dutch site
    $entry = new EntryElement([
        'sectionId' => $section->id,
        'typeId' => $pageEntryType->id,
        'siteId' => $primarySite->id,
        'title' => 'English',
        'slug' => 'english',
    ]);
    $entry->setEnabledForSite([$primarySite->id => true, $dutchSite->id => true]);
    $entry->setFieldValue('newSiteText', 'English');
    $entry->setFieldValue('blocks', [
        'new1' => ['type' => 'block', 'title' => 'Block', 'fields' => ['newSiteText' => 'English block']],
    ]);
    expect(Elements::saveElement($entry))->toBeTrue();

    // Translate it into Dutch
    $dutchEntry = EntryElement::find()->id($entry->id)->siteId($dutchSite->id)->status(null)->one();
    $dutchEntry->title = 'Dutch';
    $dutchEntry->slug = 'dutch';
    $dutchEntry->setFieldValue('newSiteText', 'Dutch');
    expect(Elements::saveElement($dutchEntry))->toBeTrue();
    $dutchBlock = EntryElement::find()->ownerId($entry->id)->siteId($dutchSite->id)->status(null)->one();
    $dutchBlock->setFieldValue('newSiteText', 'Dutch block');
    expect(Elements::saveElement($dutchBlock))->toBeTrue();

    // Add the other Dutch site while editing the primary site
    $entry = EntryElement::find()->id($entry->id)->siteId($primarySite->id)->status(null)->one();
    $entry->setEnabledForSite([$primarySite->id => true, $dutchSite->id => true, $otherDutchSite->id => true]);
    expect(Elements::saveElement($entry))->toBeTrue();

    $newEntry = EntryElement::find()->id($entry->id)->siteId($otherDutchSite->id)->status(null)->one();
    expect($newEntry)->not->toBeNull()
        ->and($newEntry->title)->toBe('Dutch')
        ->and($newEntry->slug)->toBe('dutch')
        ->and($newEntry->uri)->toBe('Dutch/dutch')
        ->and($newEntry->getFieldValue('newSiteText'))->toBe('Dutch')
        ->and($newEntry->getFieldValue('blocks')->status(null)->one()->getFieldValue('newSiteText'))->toBe('Dutch block');

    // The primary site keeps its own content
    $entry = EntryElement::find()->id($entry->id)->siteId($primarySite->id)->status(null)->one();
    expect($entry->title)->toBe('English')
        ->and($entry->slug)->toBe('english')
        ->and($entry->uri)->toBe('English/english')
        ->and($entry->getFieldValue('newSiteText'))->toBe('English')
        ->and($entry->getFieldValue('blocks')->status(null)->one()->getFieldValue('newSiteText'))->toBe('English block');
});
