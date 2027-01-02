<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;

/**
 * @see https://github.com/craftcms/cms/issues/22441
 */
it('replaces temporary slugs in other sites when a new entry is published from another site', function (?string $primaryTitle, string $expectedPrimaryTitle, string $expectedPrimarySlug): void {
    $primarySite = Sites::getPrimarySite();
    $otherSite = Site::factory()->create(['language' => 'nl']);
    Sites::refreshSites();

    $entryType = EntryTypeModel::factory()->create([
        'hasTitleField' => true,
        'titleTranslationMethod' => TranslationMethod::Site->value,
        'slugTranslationMethod' => TranslationMethod::Site->value,
    ]);
    EntryTypes::refreshEntryTypes();

    $section = Section::factory()
        ->withEntryTypes($entryType)
        ->withSites($otherSite)
        ->create(['type' => SectionType::Channel]);
    SectionSiteSettings::query()
        ->where('sectionId', $section->id)
        ->update(['enabledByDefault' => true, 'hasUrls' => true, 'uriFormat' => 'blog/{slug}']);
    Sections::refreshSections();

    // As creating an entry does, in the primary site
    $entry = new EntryElement([
        'sectionId' => $section->id,
        'typeId' => $entryType->id,
        'siteId' => $primarySite->id,
        'slug' => ElementHelper::tempSlug(),
    ]);
    $entry->setAuthorIds([User::findOne()->id]);
    $entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
    expect(app(Drafts::class)->saveElementAsDraft($entry, markAsSaved: false))->toBeTrue();

    if ($primaryTitle !== null) {
        $primaryDraft = EntryElement::find()->draftId($entry->draftId)->siteId($primarySite->id)->status(null)->one();
        $primaryDraft->title = $primaryTitle;
        $primaryDraft->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        expect(Elements::saveElement($primaryDraft))->toBeTrue();
    }

    // The author switches to the other site, enters a title there, and publishes it from there
    $draft = EntryElement::find()->draftId($entry->draftId)->siteId($otherSite->id)->status(null)->one();
    $draft->title = 'Nieuwe brug';
    $draft->slug = 'nieuwe-brug';
    expect(app(Drafts::class)->saveDraftForApplying($draft, crossSiteValidate: true))->toBeTrue();
    app(Drafts::class)->applyDraft($draft);

    $primaryEntry = EntryElement::find()->id($entry->id)->siteId($primarySite->id)->status(null)->one();
    $otherEntry = EntryElement::find()->id($entry->id)->siteId($otherSite->id)->status(null)->one();

    expect($otherEntry->slug)->toBe('nieuwe-brug')
        ->and($otherEntry->uri)->toBe('blog/nieuwe-brug')
        ->and($primaryEntry->title)->toBe($expectedPrimaryTitle)
        ->and($primaryEntry->slug)->toBe($expectedPrimarySlug)
        ->and($primaryEntry->uri)->toBe("blog/$expectedPrimarySlug");
})->with([
    'no title in the primary site' => [null, 'Nieuwe brug', 'nieuwe-brug'],
    'own title in the primary site' => ['New bridge', 'New bridge', 'new-bridge'],
]);
