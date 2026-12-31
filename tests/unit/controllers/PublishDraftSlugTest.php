<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\Element;
use craft\base\Field;
use craft\base\FieldInterface;
use craft\controllers\ElementsController;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\ElementHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;

/**
 * New entries have a temporary slug in all sites, which should be replaced in each of them when they’re published.
 *
 * @see https://github.com/craftcms/cms/issues/22441
 */
class PublishDraftSlugTest extends TestCase
{
    /** The site that entries are created in */
    private const SITE_A = 1000;
    /** The site that’s switched to */
    private const SITE_B = 1001;
    private const SITE_C = 1002;

    /** @var FieldInterface[] */
    private array $fields = [];
    /** @var EntryType[] */
    private array $entryTypes = [];
    private ?Section $section = null;
    private ?string $originalRequestMethod = null;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    #[DataProvider('translationMethodProvider')]
    public function testSlugIsCopiedAlongWithTitle(string $titleTranslationMethod, string $slugTranslationMethod): void
    {
        $this->createSection([
            'titleTranslationMethod' => $titleTranslationMethod,
            'slugTranslationMethod' => $slugTranslationMethod,
        ]);
        $entry = $this->createDraft();
        $attributes = ['title' => 'New bridge', 'slug' => 'custom'];
        $this->post('save-draft', $entry, self::SITE_B, $attributes);
        $this->post('apply-draft', $entry, self::SITE_B, $attributes);

        self::assertSame([
            self::SITE_A => ['New bridge', 'custom', 'a/custom'],
            self::SITE_B => ['New bridge', 'custom', 'b/custom'],
            self::SITE_C => ['New bridge', 'custom', null],
        ], $this->siteValues($entry->id));
    }

    public static function translationMethodProvider(): array
    {
        return [
            'per site' => [Field::TRANSLATION_METHOD_SITE, Field::TRANSLATION_METHOD_SITE],
            'per language' => [Field::TRANSLATION_METHOD_LANGUAGE, Field::TRANSLATION_METHOD_LANGUAGE],
            'title not translatable' => [Field::TRANSLATION_METHOD_NONE, Field::TRANSLATION_METHOD_SITE],
            'slug not translatable' => [Field::TRANSLATION_METHOD_SITE, Field::TRANSLATION_METHOD_NONE],
        ];
    }

    /**
     * @see https://github.com/craftcms/cms/issues/17955
     */
    public function testTitleEnteredAfterReopeningDraft(): void
    {
        $this->createSection();
        $entry = $this->createDraft();
        $this->post('apply-draft', $entry, self::SITE_A, ['title' => 'New bridge', 'slug' => 'new-bridge']);

        self::assertSame(['new-bridge', 'new-bridge', 'new-bridge'], $this->slugs($entry->id));
    }

    public function testSitesWithTheirOwnTitle(): void
    {
        // Without a Slug field, the slug stays temporary until the entry is published
        $this->createSection(['showSlugField' => false]);
        $entry = $this->createDraft();
        $this->post('save-draft', $entry, self::SITE_A, ['title' => 'Bridge']);
        $this->post('save-draft', $entry, self::SITE_B, ['title' => 'Brug']);
        self::assertCount(3, array_filter($this->slugs($entry->id), ElementHelper::isTempSlug(...)));

        $this->post('apply-draft', $entry, self::SITE_B, ['title' => 'Brug']);

        self::assertSame([
            self::SITE_A => ['Bridge', 'Bridge', 'a/Bridge'],
            self::SITE_B => ['Brug', 'Brug', 'b/Brug'],
            self::SITE_C => ['Brug', 'Brug', null],
        ], $this->siteValues($entry->id));
    }

    public function testTitleFormat(): void
    {
        $this->createSection(['hasTitleField' => false, 'titleFormat' => '{text}']);
        $entry = $this->createDraft();
        $this->post('save-draft', $entry, self::SITE_A, ['fields' => ['text' => 'Bridge']]);
        $this->post('apply-draft', $entry, self::SITE_B, ['fields' => ['text' => 'Brug']]);

        self::assertSame(['Bridge', 'Brug', 'Brug'], $this->slugs($entry->id));
    }

    public function testDisabledEntry(): void
    {
        // The slug isn’t generated until the draft data is removed, if the entry is disabled
        $this->createSection(['showSlugField' => false]);
        $entry = $this->createDraft();
        $this->post('apply-draft', $entry, self::SITE_B, [
            'title' => 'Brug',
            'enabledForSite' => [self::SITE_A => '', self::SITE_B => '', self::SITE_C => ''],
        ]);

        self::assertSame(['Brug', 'Brug', 'Brug'], $this->slugs($entry->id));
    }

    public function testSlugIsUniquePerSite(): void
    {
        $this->createSection();
        $otherEntry = $this->createDraft();
        $this->post('apply-draft', $otherEntry, self::SITE_B, ['title' => 'Bridge', 'slug' => 'bridge']);
        $otherEntry = Entry::find()->id($otherEntry->id)->siteId(self::SITE_B)->one();
        $otherEntry->slug = 'other';
        self::assertTrue(Craft::$app->getElements()->saveElement($otherEntry));

        $entry = $this->createDraft();
        $this->post('apply-draft', $entry, self::SITE_B, ['title' => 'Bridge', 'slug' => 'bridge']);

        $separator = Craft::$app->getConfig()->getGeneral()->slugWordSeparator;
        self::assertSame([
            self::SITE_A => ['Bridge', "bridge{$separator}2", "a/bridge{$separator}2"],
            self::SITE_B => ['Bridge', 'bridge', 'b/bridge'],
            self::SITE_C => ['Bridge', 'bridge', null],
        ], $this->siteValues($entry->id));
    }

    public function testNestedEntry(): void
    {
        $this->createSection();
        $entry = $this->createDraft();
        [, $matrixField] = $this->fields;
        [$nestedEntryType] = $this->entryTypes;
        $nestedEntry = new Entry([
            'siteId' => self::SITE_B,
            'typeId' => $nestedEntryType->id,
            'fieldId' => $matrixField->id,
            'slug' => ElementHelper::tempSlug(),
        ]);
        $nestedEntry->setOwner(Entry::find()->id($entry->id)->siteId(self::SITE_B)->drafts(null)->status(null)->one());
        $nestedEntry->setScenario(Element::SCENARIO_ESSENTIALS);
        self::assertTrue(Craft::$app->getDrafts()->saveElementAsDraft($nestedEntry, Craft::$app->getUser()->getId()));

        $this->post('apply-draft', $entry, self::SITE_B, [
            'title' => 'Bridge',
            'slug' => 'bridge',
            'fields' => [
                'blocks' => [
                    'sortOrder' => [$nestedEntry->uid],
                    'entries' => ["uid:$nestedEntry->uid" => ['type' => $nestedEntryType->handle, 'title' => 'Block']],
                ],
            ],
        ]);

        self::assertSame([
            self::SITE_A => ['Block', 'Block', 'bridge/Block'],
            self::SITE_B => ['Block', 'Block', 'bridge/Block'],
            self::SITE_C => ['Block', 'Block', 'bridge/Block'],
        ], $this->siteValues($nestedEntry->id));
    }

    public function testUnpublishedDraftKeepsTempSlug(): void
    {
        $this->createSection();
        $entry = $this->createDraft();
        $slug = $entry->slug;
        $this->post('save-draft', $entry, self::SITE_B, ['title' => 'Bridge', 'slug' => 'bridge']);

        self::assertSame([$slug, 'bridge', $slug], $this->slugs($entry->id));
    }

    protected function _before(): void
    {
        parent::_before();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
    }

    protected function _after(): void
    {
        if ($this->section) {
            Craft::$app->getEntries()->deleteSection($this->section);
        }
        foreach (array_reverse($this->entryTypes) as $entryType) {
            Craft::$app->getEntries()->deleteEntryType($entryType);
        }
        foreach ($this->fields as $field) {
            Craft::$app->getFields()->deleteField($field);
        }
        Craft::$app->getUser()->logout(false);

        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }

        parent::_after();
    }

    /**
     * @param array<string, mixed> $entryTypeConfig
     */
    private function createSection(array $entryTypeConfig = []): void
    {
        $textField = $this->createField(new PlainText([
            'name' => 'Text',
            'handle' => 'text',
            'translationMethod' => Field::TRANSLATION_METHOD_SITE,
        ]));
        $nestedEntryType = $this->createEntryType(['name' => 'Block', 'handle' => 'block'], [new EntryTitleField()]);

        $matrixField = new Matrix(['name' => 'Blocks', 'handle' => 'blocks']);
        $matrixField->setEntryTypes([$nestedEntryType]);
        foreach ([self::SITE_A, self::SITE_B, self::SITE_C] as $siteId) {
            $matrixField->siteSettings[Craft::$app->getSites()->getSiteById($siteId)->uid] = ['uriFormat' => '{owner.slug}/{slug}'];
        }
        $this->createField($matrixField);

        $elements = [new CustomField($textField), new CustomField($matrixField)];
        if ($entryTypeConfig['hasTitleField'] ?? true) {
            array_unshift($elements, new EntryTitleField());
        }
        $entryType = $this->createEntryType(['name' => 'Article', 'handle' => 'article', ...$entryTypeConfig], $elements);

        $section = new Section(['name' => 'Articles', 'handle' => 'articles', 'type' => Section::TYPE_CHANNEL]);
        $section->setEntryTypes([$entryType]);
        $section->setSiteSettings([
            new Section_SiteSettings(['siteId' => self::SITE_A, 'enabledByDefault' => true, 'hasUrls' => true, 'uriFormat' => 'a/{slug}']),
            new Section_SiteSettings(['siteId' => self::SITE_B, 'enabledByDefault' => true, 'hasUrls' => true, 'uriFormat' => 'b/{slug}']),
            new Section_SiteSettings(['siteId' => self::SITE_C, 'enabledByDefault' => true, 'hasUrls' => false]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section), implode(', ', $section->getFirstErrors()));
        $this->section = $section;
    }

    private function createField(FieldInterface $field): FieldInterface
    {
        self::assertTrue(Craft::$app->getFields()->saveField($field), implode(', ', $field->getFirstErrors()));
        $this->fields[] = $field;
        return $field;
    }

    private function createEntryType(array $config, array $layoutElements): EntryType
    {
        $entryType = new EntryType($config);
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $fieldLayout]);
        $tab->setElements($layoutElements);
        $fieldLayout->setTabs([$tab]);
        $entryType->setFieldLayout($fieldLayout);
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), implode(', ', $entryType->getFirstErrors()));
        $this->entryTypes[] = $entryType;
        return $entryType;
    }

    /**
     * Creates a draft in site A, like the “New entry” button does.
     */
    private function createDraft(): Entry
    {
        $userId = Craft::$app->getUser()->getId();
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->section->getEntryTypes()[0]->id,
            'siteId' => self::SITE_A,
            'slug' => ElementHelper::tempSlug(),
        ]);
        $entry->setAuthorId($userId);
        $entry->setScenario(Element::SCENARIO_ESSENTIALS);
        self::assertTrue(Craft::$app->getDrafts()->saveElementAsDraft($entry, $userId, markAsSaved: false));
        return $entry;
    }

    /**
     * Posts the edit form of an entry, without the `fresh` param, which is only there until the page is left.
     */
    private function post(string $action, Entry $entry, int $siteId, array $params): void
    {
        $request = Craft::$app->getRequest();
        $request->setBodyParams([
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'draftId' => $entry->draftId,
            'siteId' => $siteId,
            ...$params,
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new ElementsController('elements', Craft::$app);
        $controller->enableCsrfValidation = false;
        self::assertTrue($controller->beforeAction($controller->createAction($action)));
        $response = $action === 'save-draft' ? $controller->actionSaveDraft() : $controller->actionApplyDraft();
        self::assertSame(200, $response?->getStatusCode(), (string)json_encode($response?->data));
    }

    /**
     * @return array<int,array{string|null,string|null,string|null}> Titles, slugs and URIs, indexed by site ID
     */
    private function siteValues(int $entryId): array
    {
        return Entry::find()
            ->id($entryId)
            ->site('*')
            ->drafts(null)
            ->status(null)
            ->orderBy(['elements_sites.siteId' => SORT_ASC])
            ->collect()
            ->mapWithKeys(fn (Entry $entry): array => [$entry->siteId => [$entry->title, $entry->slug, $entry->uri]])
            ->all();
    }

    /**
     * @return array<string|null>
     */
    private function slugs(int $entryId): array
    {
        return array_column($this->siteValues($entryId), 1);
    }
}
