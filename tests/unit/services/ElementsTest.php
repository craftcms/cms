<?php

declare(strict_types=1);

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Closure;
use Codeception\Attribute\DataProvider;
use Codeception\Stub;
use Craft;
use craft\base\Element;
use craft\base\Field;
use craft\base\Model;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\enums\PropagationMethod;
use craft\events\AuthorizationCheckEvent;
use craft\events\DefineBehaviorsEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Link;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\Db;
use craft\models\CategoryGroup;
use craft\models\CategoryGroup_SiteSettings;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\queue\jobs\PropagateElements;
use craft\queue\Queue as CraftQueue;
use craft\queue\QueueInterface;
use craft\services\Elements;
use craft\test\TestCase;
use craft\test\TestSetup;
use crafttests\fixtures\AssetFixture;
use crafttests\fixtures\EntryFixture;
use crafttests\fixtures\GlobalSetFixture;
use crafttests\fixtures\settings\GeneralConfigSettingFixture;
use crafttests\fixtures\SitesFixture;
use crafttests\fixtures\UserFixture;
use ReflectionMethod;
use RuntimeException;
use yii\base\Behavior;
use yii\base\Event;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\log\Logger;

/**
 * Unit tests for the config service
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Oliver Stark <os@fortrabbit.com>
 * @since 5.8
 */
class ElementsTest extends TestCase
{
    /**
     * @var Elements
     */
    public $elements;

    private PlainText $blockTextField;
    private Matrix $matrixField;
    private EntryType $blockEntryType;
    private EntryType $ownerEntryType;
    private Section $section;

    public function testParseRefs(): void
    {
        // Generate a random slug that is unlikely to exist:
        $randomSlug = Craft::$app->getSecurity()->generateRandomString(10);

        $entryWithUrl = Entry::find()
            ->slug('With--URL--1')
            ->one();

        $assetWithoutAlt = Asset::find()
            ->filename('shinybrad.png')
            ->one();

        $defineBehaviors = function (DefineBehaviorsEvent $event): void {
            $event->behaviors['nullAttribute'] = new class() extends Behavior {
                public function getNullBehaviorAttribute(): null
                {
                    return null;
                }

                public function getSelfReferencingAttribute(): string
                {
                    return "Self: {$this->refTag('selfReferencingAttribute')}";
                }

                public function getLoopA(): string
                {
                    return "A {$this->refTag('loopB')}";
                }

                public function getLoopB(): string
                {
                    return "B {$this->refTag('loopA || loop')}";
                }

                private function refTag(string $attribute): string
                {
                    /** @var Entry $entry */
                    $entry = $this->owner;
                    return "{entry:$entry->id:$attribute}";
                }
            };
        };
        Event::on(Entry::class, Model::EVENT_DEFINE_BEHAVIORS, $defineBehaviors);

        $strings = [
            // Things that should stay the same:
            'no-tags' => ['No tags here!', 'No tags here!'],
            'incomplete-closing' => ['Incomplete {tag.', 'Incomplete {tag.'],
            'incomplete-opening' => ['Incomplete tag}.', 'Incomplete tag}.'],
            'invalid-type-ref' => ['Invalid {beeble:1234:property}', 'Invalid {beeble:1234:property}'],
            'invalid-type-class' => ['Invalid {craft\elements\Beeble:1234:property}', 'Invalid {craft\elements\Beeble:1234:property}'],

            // Entries + behaviors
            'entry-default-property-id' => [TestSetup::SITE_URL . 'some-uri/With--URL--1', "{entry:$entryWithUrl->id}"],
            'entry-url' => [TestSetup::SITE_URL . 'some-uri/With--URL--1', "{entry:$entryWithUrl->id:url}"],
            'entry-title' => ['With URL 1', "{entry:$entryWithUrl->id:title}"],
            'entry-custom-identifer-slug' => ['With URL 1', '{entry:With--URL--1:title}'],
            'entry-custom-identifer-section-and-slug' => ['With URL 1', '{entry:withUri1/With--URL--1:title}'],
            'entry-custom-field' => ['foo', '{entry:test1/Theories--of--life:plainTextField}'],
            'entry-other-site-id' => ['Theories of life', '{entry:test1/Theories--of--life@1001:title}'],
            'entry-other-site-handle' => ['Theories of life', '{entry:test1/Theories--of--life@testSite2:title}'],
            'entry-other-site-uuid' => ['Theories of life', '{entry:test1/Theories--of--life@e9c6ae73-c175-4a3c-afa4-1ee095aa4b55:title}'],
            'entry-null-property' => ['', "{entry:$entryWithUrl->id:expiryDate}"],
            'entry-null-behavior-property' => ['', "{entry:$entryWithUrl->id:nullBehaviorAttribute}"],
            'entry-nonexistent-property' => [TestSetup::SITE_URL . 'some-uri/With--URL--1', "{entry:$entryWithUrl->id:propertyThatIsNotDefined}"],

            // Assets
            'asset-default-property-id' => [$assetWithoutAlt->getUrl(), "{asset:$assetWithoutAlt->id}"],
            'asset-null-alt' => ['', "{asset:$assetWithoutAlt->id:alt}"],

            // Things that should use fallback text:
            'fallback-invalid-type' => ['Fallback text', '{beeble:bobbing:bubbles||Fallback text}'],
            'fallback-nonexistent-element-id' => ['Fallback text', '{entry:999999999||Fallback text}'],
            'fallback-nonexistent-element-custom' => ['Fallback text', "{entry:test1/$randomSlug||Fallback text}"],
            'fallback-nonexistent-property-id' => ['Fallback text', "{entry:999999999:propertyThatIsNotDefined||Fallback text}"],
            'fallback-nonexistent-property-custom' => ['Fallback text', "{entry:test1/$randomSlug:propertyThatIsNotDefined||Fallback text}"],

            // Recursive evaluation:
            'recursive-eval' => ['Substitution in A: [Substitution in B: [Value from C]]', '{entry:test1/recursive-reference-a:plainTextField}'],
            'recursive-self-reference' => ["Self: {entry:$entryWithUrl->id:selfReferencingAttribute}", "{entry:$entryWithUrl->id:selfReferencingAttribute}"],
            'recursive-mutual-reference' => ['A B loop / A B loop', "{entry:$entryWithUrl->id:loopA} / {entry:$entryWithUrl->id:loopA}"],
        ];

        foreach ($strings as $label => [$expected, $text]) {
            self::assertEquals($expected, $this->elements->parseRefs($text), $label);
        }

        Event::off(Entry::class, Model::EVENT_DEFINE_BEHAVIORS, $defineBehaviors);
    }

    public function testParseRefsWithoutSiteDoesNotUseNullArrayOffset(): void
    {
        $deprecations = [];
        set_error_handler(function (int $errno, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;
            return true;
        }, E_DEPRECATED);

        try {
            $result = $this->elements->parseRefs('{entry:With--URL--1:title}');
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations);
        self::assertSame('With URL 1', $result);
    }

    public function _fixtures(): array
    {
        return [
            'generalConfig:allowUppercaseInSlug' => [
                'class' => GeneralConfigSettingFixture::class,
                'setting' => 'allowUppercaseInSlug',
                'value' => true,
            ],
            // Address?
            'assets' => [
                'class' => AssetFixture::class,
            ],
            // Category?
            // ContentBlock?
            'entries' => [
                'class' => EntryFixture::class,
            ],
            'globalSet' => [
                'class' => GlobalSetFixture::class,
            ],
            // Tag?
            'users' => [
                'class' => UserFixture::class,
            ],
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    protected function _before(): void
    {
        parent::_before();
        $this->elements = Craft::$app->getElements();

        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

        // A single-site, non-versioned section with a Matrix field, built directly (rather than via
        // shared fixtures) so this test doesn't have to reason about revision-creation or multi-site
        // propagation - it only cares about reordering already-saved nested entries.
        $this->blockTextField = new PlainText();
        $this->blockTextField->name = 'Block Text';
        $this->blockTextField->handle = 'blockText';
        if (!Craft::$app->getFields()->saveField($this->blockTextField)) {
            throw new RuntimeException('Could not save block text field.');
        }

        $this->blockEntryType = new EntryType();
        $this->blockEntryType->name = 'Reorder Test Block';
        $this->blockEntryType->handle = 'reorderTestBlock';
        $this->blockEntryType->hasTitleField = false;
        $this->blockEntryType->titleFormat = '{id}';
        $this->blockEntryType->setFieldLayout($this->_makeFieldLayout(Entry::class, [$this->blockTextField]));
        if (!Craft::$app->getEntries()->saveEntryType($this->blockEntryType)) {
            throw new RuntimeException('Could not save block entry type.');
        }

        $this->matrixField = new Matrix();
        $this->matrixField->name = 'Reorder Test Matrix';
        $this->matrixField->handle = 'reorderTestMatrix';
        $this->matrixField->propagationMethod = PropagationMethod::None;
        $this->matrixField->setEntryTypes([$this->blockEntryType]);
        if (!Craft::$app->getFields()->saveField($this->matrixField)) {
            throw new RuntimeException('Could not save matrix field.');
        }

        $this->ownerEntryType = new EntryType();
        $this->ownerEntryType->name = 'Reorder Test Owner';
        $this->ownerEntryType->handle = 'reorderTestOwner';
        $this->ownerEntryType->hasTitleField = true;
        $this->ownerEntryType->setFieldLayout($this->_makeFieldLayout(Entry::class, [$this->matrixField], [new EntryTitleField()]));
        if (!Craft::$app->getEntries()->saveEntryType($this->ownerEntryType)) {
            throw new RuntimeException('Could not save owner entry type.');
        }

        $this->section = new Section();
        $this->section->name = 'Reorder Test Section';
        $this->section->handle = 'reorderTestSection';
        $this->section->type = Section::TYPE_CHANNEL;
        $this->section->enableVersioning = false;
        $this->section->propagationMethod = PropagationMethod::All;
        $this->section->setEntryTypes([$this->ownerEntryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $primarySiteId,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->ownerEntryType);
        Craft::$app->getEntries()->deleteEntryType($this->blockEntryType);
        Craft::$app->getFields()->deleteField($this->matrixField);
        Craft::$app->getFields()->deleteField($this->blockTextField);
        parent::_after();
    }

    /**
     * Builds a single-tab field layout containing the given layout elements.
     *
     * @param class-string $type
     * @param \craft\base\FieldInterface[] $fields
     * @param \craft\base\FieldLayoutElement[] $leadingElements
     */
    private function _makeFieldLayout(string $type, array $fields, array $leadingElements = []): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => $type]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([
            ...$leadingElements,
            ...array_map(fn (\craft\base\FieldInterface $field): CustomField => new CustomField($field), $fields),
        ]);
        $fieldLayout->setTabs([$tab]);
        return $fieldLayout;
    }

    // Covers #19321: reorderNestedElements() exposes the reordering logic that previously only lived
    // inline in NestedElementsController::actionReorder(), so it can be called without going through
    // a CP request.
    public function testReorderNestedElementsMovesElementToNewOffset(): void
    {
        $otherField = new Matrix();
        $otherField->name = 'Other Matrix';
        $otherField->handle = 'otherMatrix';
        $otherField->setEntryTypes([$this->blockEntryType]);
        self::assertTrue(Craft::$app->getFields()->saveField($otherField));
        $this->ownerEntryType->setFieldLayout($this->_makeFieldLayout(Entry::class, [$this->matrixField, $otherField], [new EntryTitleField()]));
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($this->ownerEntryType));

        $owner = new Entry();
        $owner->sectionId = $this->section->id;
        $owner->typeId = $this->ownerEntryType->id;
        $owner->title = 'Reorder Test Owner Entry';
        $owner->setFieldValue('reorderTestMatrix', [
            'new1' => ['type' => 'reorderTestBlock', 'fields' => ['blockText' => 'First']],
            'new2' => ['type' => 'reorderTestBlock', 'fields' => ['blockText' => 'Second']],
            'new3' => ['type' => 'reorderTestBlock', 'fields' => ['blockText' => 'Third']],
        ]);
        $owner->setFieldValue('otherMatrix', [
            'new1' => ['type' => 'reorderTestBlock', 'fields' => ['blockText' => 'Other']],
        ]);

        if (!$this->elements->saveElement($owner)) {
            throw new RuntimeException('Could not save owner entry: ' . implode(', ', $owner->getFirstErrors()));
        }

        $nested = Entry::find()
            ->ownerId($owner->id)
            ->fieldId($this->matrixField->id)
            ->siteId($owner->siteId)
            ->status(null)
            ->orderBy(['elements_owners.sortOrder' => SORT_ASC])
            ->all();
        self::assertSame(['First', 'Second', 'Third'], array_map(fn (Entry $e): mixed => $e->getFieldValue('blockText'), $nested));

        $other = Entry::find()->ownerId($owner->id)->fieldId($otherField->id)->one();
        self::assertSame(1, $other->getSortOrder());
        self::assertTrue($this->elements->deleteElement($nested[1], true));
        $ids = [$nested[1]->id, $nested[2]->id, $other->id, $nested[2]->id];
        $this->elements->reorderNestedElements($owner, $owner->getFieldValue('reorderTestMatrix'), $ids, 0);

        self::assertSame(1, Entry::find()->ownerId($owner->id)->id($other->id)->one()->getSortOrder());
        $reordered = Entry::find()
            ->ownerId($owner->id)
            ->fieldId($this->matrixField->id)
            ->siteId($owner->siteId)
            ->status(null)
            ->orderBy(['elements_owners.sortOrder' => SORT_ASC])
            ->all();
        self::assertSame(['Third', 'First'], array_map(fn (Entry $e): mixed => $e->getFieldValue('blockText'), $reordered));
        self::assertSame([1, 2], array_map(fn (Entry $e): ?int => $e->getSortOrder(), $reordered));
    }

    public function testDuplicatingRequiresAnEditableSite(): void
    {
        $edition = Craft::$app->edition;
        Craft::$app->edition = CmsEdition::Pro;
        $sitesService = Craft::$app->getSites();
        $primary = $sitesService->getPrimarySite();
        $section = Entry::find()->title('Theories of life')->status(null)->one()->getSection();

        try {
            // A user who can create entries in the section, but only edit the primary site
            $user = User::find()->admin(false)->status(null)->one();
            self::assertNotNull($user);
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
                'accessCp',
                "editSite:$primary->uid",
                "viewEntries:{$section->uid}",
                "createEntries:{$section->uid}",
                "saveEntries:{$section->uid}",
            ]);

            $entry = fn (int $siteId): Entry => new Entry([
                'sectionId' => $section->id,
                'siteId' => $siteId,
            ]);
            $otherSiteId = $sitesService->getSiteByHandle('testSite1')->id;

            self::assertTrue($this->elements->canDuplicate($entry($primary->id), $user));
            self::assertTrue($this->elements->canDuplicateAsDraft($entry($primary->id), $user));
            self::assertFalse($this->elements->canDuplicate($entry($otherSiteId), $user));
            self::assertFalse($this->elements->canDuplicateAsDraft($entry($otherSiteId), $user));
        } finally {
            Craft::$app->edition = $edition;
        }
    }

    /**
     * @param 'duplicate'|'unpublished draft'|'draft'|'revision'|'new draft from draft' $operation
     */
    #[DataProvider('duplicateRestrictedSiteDataProvider')]
    public function testCopiesOnlyIncludeSitesTheUserCanEdit(string $operation, bool $canEditOtherSite, PropagationMethod $propagationMethod, bool $copied): void
    {
        $edition = Craft::$app->edition;
        Craft::$app->edition = CmsEdition::Pro;
        $sitesService = Craft::$app->getSites();
        $primary = $sitesService->getPrimarySite();
        $other = $sitesService->getSiteById(1000);
        $third = $sitesService->getSiteById(1001);
        $section = $this->_createTwoSiteSection('duplicateSitesSection', PropagationMethod::All);
        $section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'enabledByDefault' => true,
            'hasUrls' => false,
        ]), [$primary->id, $other->id, $third->id]));
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));
        $userSession = Craft::$app->getUser();
        $identity = $userSession->getIdentity();

        try {
            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $this->ownerEntryType->id;
            $entry->title = 'Primary title';
            self::assertTrue($this->elements->saveElement($entry));
            foreach ([$other, $third] as $site) {
                $siteEntry = Entry::find()->id($entry->id)->siteId($site->id)->status(null)->one();
                $siteEntry->title = "$site->handle title";
                self::assertTrue($this->elements->saveElement($siteEntry, propagate: false));
            }

            $section->propagationMethod = $propagationMethod;
            self::assertTrue(Craft::$app->getEntries()->saveSection($section));

            // A user who can edit the primary and third sites, and the other site if the data set says so
            $user = User::find()->admin(false)->status(null)->one();
            self::assertNotNull($user);
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, array_filter([
                'accessCp',
                "editSite:$primary->uid",
                "editSite:$third->uid",
                $canEditOtherSite ? "editSite:$other->uid" : null,
            ]));
            $userSession->setIdentity($user);

            $entry = Entry::find()->id($entry->id)->siteId($primary->id)->status(null)->one();
            $copyId = match ($operation) {
                'duplicate' => $this->elements->duplicateElement($entry)->id,
                'unpublished draft' => $this->elements->duplicateElement($entry, asUnpublishedDraft: true)->id,
                'draft' => Craft::$app->getDrafts()->createDraft($entry, $user->id)->id,
                'revision' => Craft::$app->getRevisions()->createRevision($entry, $user->id, force: true),
                // Saving an explicit draft as a new draft, as ElementsController::actionDuplicate() does
                'new draft from draft' => $this->elements->duplicateElement($draft = Craft::$app->getDrafts()->createDraft($entry, $user->id), [
                    'isProvisionalDraft' => false,
                    'draftId' => $draft->draftId,
                ])->id,
            };
            $titles = (new Query())
                ->select(['siteId', 'title'])
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $copyId])
                ->pairs();

            // The third site is editable, so the copy always reaches it, which also exercises propagation to the other site
            self::assertSame("$third->handle title", $titles[$third->id] ?? null);
            self::assertSame($copied ? "$other->handle title" : null, $titles[$other->id] ?? null);
        } finally {
            $userSession->setIdentity($identity);
            Craft::$app->edition = $edition;
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testNestedCopiesOnlyIncludeSitesTheOwnerCopyIsIn(): void
    {
        $edition = Craft::$app->edition;
        Craft::$app->edition = CmsEdition::Pro;
        $sitesService = Craft::$app->getSites();
        $primary = $sitesService->getPrimarySite();
        $other = $sitesService->getSiteById(1000);
        $third = $sitesService->getSiteById(1001);
        $this->matrixField->propagationMethod = PropagationMethod::All;
        self::assertTrue(Craft::$app->getFields()->saveField($this->matrixField));
        $section = $this->_createTwoSiteSection('nestedDuplicateSitesSection', PropagationMethod::All);
        $section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'enabledByDefault' => true,
            'hasUrls' => false,
        ]), [$primary->id, $other->id, $third->id]));
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));
        $userSession = Craft::$app->getUser();
        $identity = $userSession->getIdentity();

        try {
            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $this->ownerEntryType->id;
            $entry->title = 'Owner';
            $entry->setFieldValue('reorderTestMatrix', [
                'new1' => ['type' => 'reorderTestBlock', 'fields' => ['blockText' => 'Nested']],
            ]);
            self::assertTrue($this->elements->saveElement($entry));

            $section->propagationMethod = PropagationMethod::Custom;
            self::assertTrue(Craft::$app->getEntries()->saveSection($section));

            // A user who can edit the primary and third sites, but not the other site
            $user = User::find()->admin(false)->status(null)->one();
            self::assertNotNull($user);
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
                'accessCp',
                "editSite:$primary->uid",
                "editSite:$third->uid",
            ]);
            $userSession->setIdentity($user);

            $entry = Entry::find()->id($entry->id)->siteId($primary->id)->status(null)->one();
            $copy = $this->elements->duplicateElement($entry);
            $siteIds = fn (array $elementIds): array => array_map(intval(...), (new Query())
                ->select('siteId')
                ->distinct()
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $elementIds])
                ->column());
            $nestedIds = (new Query())
                ->select('elementId')
                ->from(Table::ELEMENTS_OWNERS)
                ->where(['ownerId' => $copy->id])
                ->column();
            self::assertNotEmpty($nestedIds);

            self::assertEqualsCanonicalizing([$primary->id, $third->id], $siteIds([$copy->id]));
            self::assertEqualsCanonicalizing([$primary->id, $third->id], $siteIds($nestedIds));
        } finally {
            $userSession->setIdentity($identity);
            Craft::$app->edition = $edition;
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public static function duplicateRestrictedSiteDataProvider(): array
    {
        return [
            'custom propagation, other site not editable' => ['duplicate', false, PropagationMethod::Custom, false],
            'custom propagation, other site editable' => ['duplicate', true, PropagationMethod::Custom, true],
            // The duplicate is saved to the other site regardless, so its content there is copied too
            'all sites, other site not editable' => ['duplicate', false, PropagationMethod::All, true],
            // The index’s Duplicate action saves the copy as an unpublished draft, which is a new element too
            'unpublished draft, other site not editable' => ['unpublished draft', false, PropagationMethod::Custom, false],
            // Drafts and revisions of an existing entry keep all of its sites
            'draft, other site not editable' => ['draft', false, PropagationMethod::Custom, true],
            'revision, other site not editable' => ['revision', false, PropagationMethod::Custom, true],
            'new draft from a draft, other site not editable' => ['new draft from draft', false, PropagationMethod::Custom, true],
        ];
    }

    public function testDraftsDontAuthorizeChangesToSharedNestedEntries(): void
    {
        $owner = new Entry();
        $owner->sectionId = $this->section->id;
        $owner->typeId = $this->ownerEntryType->id;
        $owner->title = 'Shared Nested Entry Owner';
        $owner->setFieldValue('reorderTestMatrix', [
            'new1' => ['type' => 'reorderTestBlock', 'fields' => ['blockText' => 'Live']],
        ]);
        if (!$this->elements->saveElement($owner)) {
            throw new RuntimeException('Could not save owner entry: ' . implode(', ', $owner->getFirstErrors()));
        }

        // A user who can only view the section
        $viewer = new User([
            'username' => 'shared-nested-viewer',
            'email' => 'shared-nested-viewer@example.com',
            'active' => true,
        ]);
        $this->elements->saveElement($viewer, false);
        Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, [
            'accessCp',
            'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
            "viewEntries:{$this->section->uid}",
            "viewPeerEntries:{$this->section->uid}",
        ]);
        $viewer = Craft::$app->getUsers()->getUserById($viewer->id);

        try {
            // Any user who can view an entry can create a draft of it, which shares its nested entries
            $draft = Craft::$app->getDrafts()->createDraft($owner, $viewer->id);
            self::assertTrue($this->elements->canSave($draft, $viewer));

            $nested = Entry::find()->ownerId($owner->id)->siteId($owner->siteId)->status(null)->one();
            self::assertSame($owner->id, $nested->getPrimaryOwnerId());

            // The draft still lets the viewer edit the nested entry within it (e.g. via a provisional draft)
            self::assertTrue($this->elements->canSave($nested, $viewer));

            // ...but not change the live nested entry directly
            self::assertFalse($this->elements->canSaveCanonical($nested, $viewer));

            // ...including when it's loaded through the draft
            $nestedViaDraft = Entry::find()->id($nested->id)->ownerId($draft->id)->siteId($owner->siteId)->status(null)->one();
            self::assertSame($draft->id, $nestedViaDraft->getOwnerId());
            self::assertTrue($this->elements->canSave($nestedViaDraft, $viewer));
            self::assertFalse($this->elements->canSaveCanonical($nestedViaDraft, $viewer));

            // A new nested entry created under the draft can't be applied to the live entry...
            $newNestedForLive = new Entry([
                'fieldId' => $this->matrixField->id,
                'typeId' => $this->blockEntryType->id,
                'siteId' => $owner->siteId,
                'ownerId' => $draft->id,
                'primaryOwnerId' => $owner->id,
                'draftId' => PHP_INT_MAX,
            ]);
            self::assertTrue($newNestedForLive->getIsUnpublishedDraft());
            self::assertFalse($this->elements->canSaveCanonical($newNestedForLive, $viewer));

            // ...but can be added to the draft
            $newNestedForDraft = new Entry([
                'fieldId' => $this->matrixField->id,
                'typeId' => $this->blockEntryType->id,
                'siteId' => $owner->siteId,
                'ownerId' => $draft->id,
                'primaryOwnerId' => $draft->id,
                'draftId' => PHP_INT_MAX,
            ]);
            self::assertTrue($this->elements->canSaveCanonical($newNestedForDraft, $viewer));

            // Users who can save the owner are unaffected
            self::assertTrue($this->elements->canSaveCanonical($nested, User::findOne(1)));
            self::assertTrue($this->elements->canSaveCanonical($newNestedForLive, User::findOne(1)));

            // Nested entries that belong to the draft itself are still the draft creator's to change
            $draft->setFieldValue('reorderTestMatrix', [
                $nested->id => ['type' => 'reorderTestBlock', 'fields' => ['blockText' => 'Live']],
                'new1' => ['type' => 'reorderTestBlock', 'fields' => ['blockText' => 'Draft only']],
            ]);
            if (!$this->elements->saveElement($draft)) {
                throw new RuntimeException('Could not save draft: ' . implode(', ', $draft->getFirstErrors()));
            }
            // (the draft also gets its own copy of the shared entry, so find the new one by its text)
            $draftOnly = array_values(array_filter(
                Entry::find()
                    ->ownerId($draft->id)
                    ->primaryOwnerId($draft->id)
                    ->siteId($owner->siteId)
                    ->status(null)
                    ->all(),
                fn (Entry $e): bool => $e->getFieldValue('blockText') === 'Draft only',
            ))[0] ?? null;
            self::assertNotNull($draftOnly);
            self::assertTrue($this->elements->canSaveCanonical($draftOnly, $viewer));
            self::assertTrue($this->elements->canSaveWithOwners($draftOnly, $viewer));

            // ...but can't be added to the live entry, as its owner or its primary owner
            $draftOnly->setOwnerId($owner->id);
            self::assertFalse($this->elements->canSaveWithOwners($draftOnly, $viewer));
            self::assertTrue($this->elements->canSaveWithOwners($draftOnly, User::findOne(1)));
            $draftOnly->setOwnerId($draft->id);
            $draftOnly->setPrimaryOwnerId($owner->id);
            self::assertFalse($this->elements->canSaveWithOwners($draftOnly, $viewer));
            $draftOnly->setPrimaryOwnerId($draft->id);
            self::assertTrue($this->elements->canSaveWithOwners($draftOnly, $viewer));

            // A draft of it can't be applied to the live entry either
            $draftOnlyDraft = Craft::$app->getDrafts()->createDraft($draftOnly, $viewer->id);
            self::assertTrue($this->elements->canSaveCanonical($draftOnlyDraft, $viewer));
            $draftOnlyDraft->setPrimaryOwnerId($owner->id);
            self::assertFalse($this->elements->canSaveCanonical($draftOnlyDraft, $viewer));
            self::assertTrue($this->elements->canSaveCanonical($draftOnlyDraft, User::findOne(1)));

            // A draft's nested entry that also belongs to the live entry is part of the live entry's content too
            Db::insert(Table::ELEMENTS_OWNERS, [
                'elementId' => $draftOnly->id,
                'ownerId' => $owner->id,
                'sortOrder' => 99,
            ]);
            $draftOnlyShared = Entry::find()
                ->id($draftOnly->id)
                ->ownerId($draft->id)
                ->siteId($owner->siteId)
                ->status(null)
                ->one();
            self::assertSame($draft->id, $draftOnlyShared->getPrimaryOwnerId());
            self::assertFalse($this->elements->canSaveWithOwners($draftOnlyShared, $viewer));
            self::assertTrue($this->elements->canSaveWithOwners($draftOnlyShared, User::findOne(1)));

            // Shared live nested entries still can't be saved directly
            self::assertFalse($this->elements->canSaveWithOwners($nested, $viewer));
            self::assertFalse($this->elements->canSaveWithOwners($nestedViaDraft, $viewer));

            // Nested entries in the viewer's own unpublished draft don't need permission to save live entries
            $unpublished = new Entry();
            $unpublished->sectionId = $this->section->id;
            $unpublished->typeId = $this->ownerEntryType->id;
            $unpublished->title = 'Unpublished Owner';
            if (!Craft::$app->getDrafts()->saveElementAsDraft($unpublished, $viewer->id)) {
                throw new RuntimeException('Could not save unpublished draft: ' . implode(', ', $unpublished->getFirstErrors()));
            }
            self::assertTrue($unpublished->getIsUnpublishedDraft());
            $nestedInUnpublished = new Entry([
                'fieldId' => $this->matrixField->id,
                'typeId' => $this->blockEntryType->id,
                'siteId' => $owner->siteId,
                'ownerId' => $unpublished->id,
                'primaryOwnerId' => $unpublished->id,
                'draftId' => PHP_INT_MAX,
            ]);
            self::assertTrue($this->elements->canSaveCanonical($nestedInUnpublished, $viewer));
        } finally {
            $this->elements->deleteElement($viewer, true);
        }
    }

    public function testEntrySidebarSitesPane(): void
    {
        Craft::$app->getUser()->setIdentity(User::findOne(1));
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

        // A section that saves entries to two sites
        $section = $this->_createTwoSiteSection('sitesPaneTestSection', PropagationMethod::All);

        try {
            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $this->ownerEntryType->id;
            $entry->title = 'Sites Pane Test Entry';
            if (!$this->elements->saveElement($entry)) {
                throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
            }

            // Multi-site entries should get a Sites pane with status toggles, in place of the Status pane
            $html = $entry->getSidebarHtml(false);
            self::assertStringContainsString('element-sites-pane', $html);
            self::assertStringContainsString('data-statuses', $html);
            self::assertStringContainsString("enabledForSite[$primarySiteId]", $html);
            self::assertStringContainsString('enabledForSite[1000]', $html);
            self::assertStringNotContainsString('expand-status-btn', $html);

            // The Status pane should still be available
            $statusFieldHtml = new ReflectionMethod(Entry::class, 'statusFieldHtml');
            self::assertStringContainsString('expand-status-btn', (string) $statusFieldHtml->invoke($entry));

            // Element types that customize the Status pane should keep it
            $customEntry = new class() extends Entry {
                protected function statusFieldHtml(): string
                {
                    return 'custom status pane';
                }
            };
            $customEntry->id = $entry->id;
            $customEntry->siteId = $entry->siteId;
            $customEntry->sectionId = $entry->sectionId;
            $customEntry->typeId = $entry->typeId;
            self::assertFalse((new ReflectionMethod($customEntry, 'showSitesField'))->invoke($customEntry));
            self::assertTrue((new ReflectionMethod($entry, 'showSitesField'))->invoke($entry));

            // Only sites the user can edit should be listed
            $user = User::find()->admin(false)->status(null)->one();
            self::assertNotNull($user);
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
                sprintf('editsite:%s', Craft::$app->getSites()->getPrimarySite()->uid),
            ]);
            Craft::$app->getUser()->setIdentity($user);
            Craft::$app->getSites()->refreshSites();
            $html = $entry->getSidebarHtml(false);
            self::assertStringContainsString('element-sites-pane', $html);
            self::assertStringContainsString("enabledForSite[$primarySiteId]", $html);
            self::assertStringNotContainsString('enabledForSite[1000]', $html);
            self::assertStringNotContainsString('site-1000-field', $html);
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }

        // Single-site entries should still get the Status pane
        $html = $this->_createOwnerEntry()->getSidebarHtml(false);
        self::assertStringNotContainsString('element-sites-pane', $html);
        self::assertStringContainsString('name="enabled"', $html);
    }

    public function testSavingAnEntryWithAnUnavailableLinkType(): void
    {
        $field = new Link(['name' => 'Contact', 'handle' => 'contact', 'types' => ['url']]);
        self::assertTrue(Craft::$app->getFields()->saveField($field));
        $section = $this->_createTwoSiteSection('contactLinks', PropagationMethod::Custom);
        try {
            $this->ownerEntryType->setFieldLayout($this->_makeFieldLayout(Entry::class, [$field], [new EntryTitleField()]));
            self::assertTrue(Craft::$app->getEntries()->saveEntryType($this->ownerEntryType));
            $entry = new Entry(['sectionId' => $section->id, 'typeId' => $this->ownerEntryType->id, 'title' => 'Original']);
            $saved = ['type' => 'retired', 'value' => 'opaque', 'label' => 'Contact us'];
            $entry->setFieldValue('contact', $saved);
            self::assertTrue($this->elements->saveElement($entry, runValidation: false));

            $entry = Entry::find()->id($entry->id)->one();
            $draft = Craft::$app->getDrafts()->createDraft($entry, 1, provisional: true);
            $draft->title = 'Updated';
            $draft->setScenario(Element::SCENARIO_LIVE);
            self::assertTrue($this->elements->saveElement($draft), implode(', ', $draft->getFirstErrors()));
            Craft::$app->getDrafts()->applyDraft($draft);

            $entry = Entry::find()->id($entry->id)->one();
            self::assertSame('Updated', $entry->title);
            self::assertEquals($saved, $entry->getFieldValue('contact')->serialize());
            self::assertFalse(Entry::find()->id($entry->id)->siteId(1000)->status(null)->exists());
            $entry->setEnabledForSite([$entry->siteId => true, 1000 => true]);
            self::assertTrue($this->elements->saveElement($entry, crossSiteValidate: true));
            $other = Entry::find()->id($entry->id)->siteId(1000)->one();
            self::assertEquals($saved, $other->getFieldValue('contact')->serialize());

            $this->elements->resaveElements(Entry::find()->id($entry->id));
            $entry = Entry::find()->id($entry->id)->one();
            self::assertEquals($saved, $entry->getFieldValue('contact')->serialize());
            $entry->setFieldValue('contact', ['type' => 'retired', 'value' => 'changed']);
            self::assertFalse($this->elements->saveElement($entry));
            self::assertTrue($entry->hasErrors('contact'));
            $entry->setFieldValue('contact', ['type' => 'url', 'value' => 'https://example.com']);
            self::assertTrue($this->elements->saveElement($entry));
            self::assertSame('https://example.com', Entry::find()->id($entry->id)->one()->getFieldValue('contact')->getUrl());
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
            Craft::$app->getFields()->deleteField($field);
        }
    }

    public function testDeleteDraftForNewSite(): void
    {
        $admin = User::findOne(1);
        Craft::$app->getUser()->setIdentity($admin);
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

        // A section that lets each entry choose which sites it should be saved to
        $section = $this->_createTwoSiteSection('newSiteDraftTestSection', PropagationMethod::Custom);

        try {
            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $this->ownerEntryType->id;
            $entry->title = 'New Site Draft Test Entry';
            if (!$this->elements->saveElement($entry)) {
                throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
            }
            $siteIds = fn (int $id, bool $drafts) => Entry::find()
                ->id($id)
                ->drafts($drafts ? true : null)
                ->provisionalDrafts($drafts ? true : null)
                ->site('*')
                ->status(null)
                ->select('elements_sites.siteId')
                ->column();
            self::assertSame([$primarySiteId], $siteIds($entry->id, false));

            // Add the entry to another site via a provisional draft, like the element editor's autosave does
            $draft = Craft::$app->getDrafts()->createDraft($entry, $admin->id, provisional: true);
            $draft->setEnabledForSite([$primarySiteId => true, 1000 => true]);
            if (!$this->elements->saveElement($draft)) {
                throw new RuntimeException('Could not save draft: ' . implode(', ', $draft->getFirstErrors()));
            }
            self::assertEqualsCanonicalizing([$primarySiteId, 1000], $siteIds($draft->id, true));

            $offersDeleteForSite = function (int $siteId) use ($draft): bool {
                $siteDraft = Entry::find()->id($draft->id)->drafts()->provisionalDrafts()->siteId($siteId)->status(null)->one();
                $labels = array_column($siteDraft->getActionMenuItems(), 'label');
                return in_array('Delete entry for this site', $labels, true);
            };

            // Deleting the draft for the original site would delete the canonical entry for its only site
            self::assertFalse($offersDeleteForSite($primarySiteId));
            self::assertTrue($offersDeleteForSite(1000));

            // The draft's creator can remove it from the new site again, without affecting the canonical entry
            $newSiteDraft = Entry::find()->id($draft->id)->drafts()->provisionalDrafts()->siteId(1000)->status(null)->one();
            self::assertNotNull($newSiteDraft);
            self::assertTrue($this->elements->canDeleteForSite($newSiteDraft, $admin));
            self::assertSame($newSiteDraft->id, $newSiteDraft->getCanonical()->id, 'The canonical entry shouldn’t exist in the new site.');
            $this->elements->deleteElementForSite($newSiteDraft);
            self::assertSame([$primarySiteId], $siteIds($draft->id, true));
            self::assertSame([$primarySiteId], $siteIds($entry->id, false));

            // Once the canonical entry exists in both sites, it can be deleted for the original site too
            $entry->setEnabledForSite([$primarySiteId => true, 1000 => true]);
            self::assertTrue($this->elements->saveElement($entry));
            $draft = Entry::find()->id($draft->id)->drafts()->provisionalDrafts()->siteId($primarySiteId)->status(null)->one();
            $draft->setEnabledForSite([$primarySiteId => true, 1000 => true]);
            self::assertTrue($this->elements->saveElement($draft));
            self::assertEqualsCanonicalizing([$primarySiteId, 1000], $siteIds($draft->id, true));
            self::assertTrue($offersDeleteForSite($primarySiteId));
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testDeleteConfirmationForProvisionalDraft(): void
    {
        $admin = User::findOne(1);
        Craft::$app->getUser()->setIdentity($admin);
        $draft = Craft::$app->getDrafts()->createDraft($this->_createOwnerEntry(), $admin->id, provisional: true);

        // Deleting the entry from its edit page while it has unsaved changes deletes the entry, not a draft
        self::assertContains('Delete entry', array_column($draft->getActionMenuItems(), 'label'));
        $js = implode("\n", array_merge(...array_values(Craft::$app->getView()->js)));
        self::assertStringContainsString('"Are you sure you want to delete this entry?"', $js);
        self::assertStringNotContainsString('delete this draft', $js);
    }

    public function testQueuedSearchIndexUpdateForArchivedEntry(): void
    {
        $entry = Entry::find()->title('Theories of life')->one();
        $entry->archived = true;
        $entry->updateSearchIndexImmediately = true;
        self::assertTrue($this->elements->saveElement($entry, propagate: false));

        $keywords = (new Query())
            ->select('keywords')
            ->from(Table::SEARCHINDEX)
            ->where(['elementId' => $entry->id, 'siteId' => $entry->siteId, 'attribute' => 'title']);
        self::assertSame(' theories of life ', $keywords->scalar());

        $entry->updateSearchIndexImmediately = false;
        $entry->title = 'Bluebell';
        self::assertTrue($this->elements->saveElement($entry, propagate: false));

        Craft::$app->getSearch()->indexElementIfQueued($entry->id, $entry->siteId, Entry::class);

        self::assertSame(' bluebell ', $keywords->scalar());
    }

    #[DataProvider('archivedOrTrashedEntryUpdateDataProvider')]
    public function testUpdatesOtherSiteCopyOfArchivedOrTrashedEntry(Closure $leaveEntry, Closure $updateOtherSite): void
    {
        $section = $this->_createTwoSiteSection('archivedPropagationTestSection', PropagationMethod::All);

        try {
            $entry = $leaveEntry($this->_createEntryInTwoSites($section));
            $entry->title = 'Changed';
            $updateOtherSite($entry, 1000);

            self::assertSame(['Changed'], (new Query())
                ->select('title')
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $entry->id, 'siteId' => 1000])
                ->column());
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    #[DataProvider('archivedOrTrashedEntryDataProvider')]
    public function testPropagatesArchivedOrTrashedEntryInBulk(Closure $leaveEntry): void
    {
        $section = $this->_createTwoSiteSection('archivedPropagationTestSection', PropagationMethod::All);

        try {
            $entry = $this->_createEntryInTwoSites($section);
            $siteRowQuery = (new Query())
                ->select('id')
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $entry->id, 'siteId' => 1000]);
            $siteSettingsIds = $siteRowQuery->column();

            $entry = $leaveEntry($entry);
            $query = fn (): EntryQuery => Entry::find()->id($entry->id)->status(null)->archived($entry->archived)->trashed(null);
            $this->elements->propagateElements($query(), 1000);
            $job = new PropagateElements(['elementType' => Entry::class, 'siteId' => 1000]);
            (new ReflectionMethod($job, 'processItem'))->invoke($job, $query()->one());

            self::assertSame($siteSettingsIds, $siteRowQuery->column());

            Db::delete(Table::ELEMENTS_SITES, ['id' => $siteSettingsIds]);
            $this->elements->propagateElements($query(), 1000);

            self::assertCount(1, $siteRowQuery->column());
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    #[DataProvider('archivedOrTrashedEntryDataProvider')]
    public function testRevisionOfArchivedOrTrashedEntryKeepsOtherSiteContent(Closure $leaveEntry): void
    {
        $section = $this->_createTwoSiteSection('archivedRevisionTestSection', PropagationMethod::All, enableVersioning: true);

        try {
            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $this->ownerEntryType->id;
            $entry->title = 'Primary';
            self::assertTrue($this->elements->saveElement($entry));

            $otherSiteEntry = Entry::find()->id($entry->id)->siteId(1000)->one();
            $otherSiteEntry->title = 'Other site';
            self::assertTrue($this->elements->saveElement($otherSiteEntry));

            Db::update(Table::ELEMENTS, ['dateCreated' => '2000-01-01 00:00:00'], [
                'and',
                ['canonicalId' => $entry->id],
                ['not', ['revisionId' => null]],
            ], updateTimestamp: false);

            $entry = $leaveEntry(Entry::find()->id($entry->id)->one());
            $entry->title = 'Primary changed';
            self::assertTrue($this->elements->saveElement($entry));

            $revisionId = (new Query())
                ->select('id')
                ->from(Table::ELEMENTS)
                ->where(['canonicalId' => $entry->id])
                ->andWhere(['not', ['revisionId' => null]])
                ->orderBy(['id' => SORT_DESC])
                ->scalar();

            self::assertSame('Other site', (new Query())
                ->select('title')
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $revisionId, 'siteId' => 1000])
                ->scalar());
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testUpdatesOtherSiteCopyDisabledForItsSite(): void
    {
        $section = $this->_createTwoSiteSection('disabledSiteTestSection', PropagationMethod::All);

        try {
            $entry = $this->_createEntryInTwoSites($section);
            $entry->setEnabledForSite([Craft::$app->getSites()->getPrimarySite()->id => true, 1000 => false]);
            self::assertTrue($this->elements->saveElement($entry));

            $entry->title = 'Changed';
            self::assertTrue($this->elements->saveElement($entry));

            $siteRows = (new Query())
                ->select(['title', 'enabled'])
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $entry->id, 'siteId' => 1000])
                ->all();
            self::assertCount(1, $siteRows);
            self::assertSame('Changed', $siteRows[0]['title']);
            self::assertFalse((bool)$siteRows[0]['enabled']);
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public static function archivedOrTrashedEntryDataProvider(): array
    {
        return [
            'archived' => [
                function (Entry $entry): Entry {
                    $entry->archived = true;
                    self::assertTrue(Craft::$app->getElements()->saveElement($entry, propagate: false));
                    return $entry;
                },
            ],
            'trashed' => [
                function (Entry $entry): Entry {
                    self::assertTrue(Craft::$app->getElements()->deleteElement($entry));
                    return Entry::find()->id($entry->id)->status(null)->trashed()->one();
                },
            ],
        ];
    }

    public static function archivedOrTrashedEntryUpdateDataProvider(): array
    {
        $updates = [
            'saved' => function (Entry $entry): void {
                self::assertTrue(Craft::$app->getElements()->saveElement($entry));
            },
            'propagated' => function (Entry $entry, int $siteId): void {
                Craft::$app->getElements()->propagateElement($entry, $siteId);
            },
        ];

        $states = self::archivedOrTrashedEntryDataProvider();
        $states['archived without saving'] = [
            function (Entry $entry): Entry {
                $entry->archived = true;
                return $entry;
            },
        ];

        $data = [];
        foreach ($states as $state => [$leaveEntry]) {
            foreach ($updates as $update => $updateOtherSite) {
                $data["$state, $update"] = [$leaveEntry, $updateOtherSite];
            }
        }
        return $data;
    }

    public function testDeleteForSiteSoftDeletesSingleSiteElements(): void
    {
        $owner = $this->_createOwnerEntry();
        $this->elements->deleteElementForSite($owner);

        $row = (new Query())->from(Table::ELEMENTS)->where(['id' => $owner->id])->one();
        self::assertNotNull($row['dateDeleted'] ?? null, 'Top-level elements should be soft-deleted when deleted for their only site.');
        self::assertTrue((new Query())->from(Table::ELEMENTS_SITES)->where(['elementId' => $owner->id])->exists(), 'Soft-deleted elements should keep their site rows.');
        self::assertNotNull(Entry::find()->id($owner->id)->status(null)->trashed()->one());
    }

    public function testDeleteForSiteHardDeletesSingleSiteNestedElements(): void
    {
        $owner = $this->_createOwnerEntry();
        $nested = Entry::find()->ownerId($owner->id)->status(null)->one();
        self::assertNotNull($nested);

        $this->elements->deleteElementForSite($nested);

        self::assertFalse((new Query())->from(Table::ELEMENTS)->where(['id' => $nested->id])->exists(), 'Nested elements should be hard-deleted when deleted for their only site.');
    }

    public function testDeleteForSiteHardDeletesSingleSiteDrafts(): void
    {
        $owner = $this->_createOwnerEntry();
        $draft = Craft::$app->getDrafts()->createDraft($owner);

        $this->elements->deleteElementForSite($draft);

        self::assertFalse((new Query())->from(Table::ELEMENTS)->where(['id' => $draft->id])->exists(), 'Drafts should be hard-deleted when deleted for their only site.');
        self::assertNotNull(Entry::find()->id($owner->id)->status(null)->one(), 'The canonical entry should be unaffected.');
    }

    /**
     * PostgreSQL rechecks every foreign key of a row its own transaction inserted, so hard-deleting an element in the
     * transaction that created its draft and revision must not leave their element rows pointing at deleted
     * `drafts` or `revisions` rows while `canonicalId` is nulled.
     */
    public function testHardDeleteRemovesDraftsAndRevisionsCreatedInTheSameTransaction(): void
    {
        $owner = $this->_createOwnerEntry();
        $draft = Craft::$app->getDrafts()->createDraft($owner);
        $revisionId = Craft::$app->getRevisions()->createRevision($owner, force: true);

        self::assertTrue($this->elements->deleteElement($owner, true));

        self::assertFalse(
            (new Query())->from(Table::ELEMENTS)->where(['id' => [$owner->id, $draft->id, $revisionId]])->exists(),
            'The element, its draft, and its revision should all be deleted.',
        );
    }

    public function testDeleteUpdatesUrisOfStructureChildrenItMovesUp(): void
    {
        $section = new Section([
            'name' => 'Delete URIs Test Pages',
            'handle' => 'deleteUrisTestPages',
            'type' => Section::TYPE_STRUCTURE,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => "{parent.uri ?? 'pages'}/{slug}",
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        try {
            $entries = [];
            $parentId = null;
            foreach (['grandparent', 'parent', 'child', 'grandchild'] as $slug) {
                $entry = new Entry();
                $entry->sectionId = $section->id;
                $entry->typeId = $this->ownerEntryType->id;
                $entry->title = $slug;
                $entry->slug = $slug;
                $entry->setParentId($parentId);
                self::assertTrue($this->elements->saveElement($entry));
                $entries[$slug] = $entry;
                $parentId = $entry->id;
            }

            $uris = function () use ($entries): array {
                $queue = Craft::$app->getQueue();
                self::assertInstanceOf(CraftQueue::class, $queue);
                $queue->run();
                return (new Query())
                    ->select(['uri'])
                    ->from(Table::ELEMENTS_SITES)
                    ->where(['elementId' => [$entries['parent']->id, $entries['child']->id, $entries['grandchild']->id]])
                    ->orderBy(['elementId' => SORT_ASC])
                    ->column();
            };

            self::assertSame([
                'pages/grandparent/parent',
                'pages/grandparent/parent/child',
                'pages/grandparent/parent/child/grandchild',
            ], $uris());

            self::assertTrue($this->elements->deleteElement($entries['parent']));
            self::assertSame([
                'pages/grandparent/parent',
                'pages/grandparent/child',
                'pages/grandparent/child/grandchild',
            ], $uris());

            self::assertTrue($this->elements->deleteElement($entries['grandparent']));
            self::assertSame([
                'pages/grandparent/parent',
                'pages/child',
                'pages/child/grandchild',
            ], $uris());

            // The parent's own parent is still in the trash, so the parent comes back at the top level
            $trashedParent = Entry::find()->id($entries['parent']->id)->trashed()->status(null)->one();
            self::assertTrue($this->elements->restoreElement($trashedParent));
            self::assertSame([
                'pages/parent',
                'pages/child',
                'pages/child/grandchild',
            ], $uris());
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testDeleteRemembersParentAfterDescendantsAreDeleted(): void
    {
        $section = new Section([
            'name' => 'Delete Parent Test Pages',
            'handle' => 'deleteParentTestPages',
            'type' => Section::TYPE_STRUCTURE,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        try {
            $ids = [];
            $parentId = null;
            foreach (['parent', 'child', 'grandchild'] as $slug) {
                $entry = new Entry();
                $entry->sectionId = $section->id;
                $entry->typeId = $this->ownerEntryType->id;
                $entry->title = $slug;
                $entry->setParentId($parentId);
                self::assertTrue($this->elements->saveElement($entry));
                $ids[$slug] = $parentId = $entry->id;
            }

            // Archived entries can be deleted too, and must still remember their parent
            $child = Entry::find()->id($ids['child'])->status(null)->one();
            $child->archived = true;
            self::assertTrue($this->elements->saveElement($child));

            // Load the entries before deleting any of them, as the Delete action does
            $entries = Entry::find()->id($ids)->status(null)->indexBy('id')->all() +
                Entry::find()->id($ids['child'])->status(null)->archived()->indexBy('id')->all();

            self::assertTrue($this->elements->deleteElement($entries[$ids['grandchild']]));
            self::assertTrue($this->elements->deleteElement($entries[$ids['child']]));

            self::assertSame($ids['parent'], (int)(new Query())
                ->select(['parentId'])
                ->from(Table::ENTRIES)
                ->where(['id' => $ids['child']])
                ->scalar());
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testRestoreStoresTheUniqueUrisEachSiteGets(): void
    {
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteId = 1000;

        $section = new Section([
            'name' => 'Restore URI Test',
            'handle' => 'restoreUriTest',
            'type' => Section::TYPE_CHANNEL,
            'propagationMethod' => PropagationMethod::All,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings([
            new Section_SiteSettings(['siteId' => $primarySiteId, 'hasUrls' => true, 'uriFormat' => 'a/{slug}']),
            new Section_SiteSettings(['siteId' => $otherSiteId, 'hasUrls' => true, 'uriFormat' => 'b/{slug}']),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        try {
            $saveEntry = function () use ($section): Entry {
                $entry = new Entry();
                $entry->sectionId = $section->id;
                $entry->typeId = $this->ownerEntryType->id;
                $entry->title = 'Page';
                $entry->slug = 'page';
                self::assertTrue($this->elements->saveElement($entry));
                return $entry;
            };

            $trashed = $saveEntry();
            self::assertTrue($this->elements->deleteElement($trashed));
            $replacement = $saveEntry();

            self::assertTrue($this->elements->restoreElement(Entry::find()->id($trashed->id)->trashed()->one()));

            $uris = fn (int $elementId): array => (new Query())
                ->select(['uri', 'siteId'])
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $elementId])
                ->orderBy(['siteId' => SORT_ASC])
                ->indexBy('siteId')
                ->column();

            $slug = 'page' . Craft::$app->getConfig()->getGeneral()->slugWordSeparator . '2';
            self::assertSame([$primarySiteId => "a/$slug", $otherSiteId => "b/$slug"], $uris($trashed->id));
            self::assertSame([$primarySiteId => 'a/page', $otherSiteId => 'b/page'], $uris($replacement->id));
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testRestoreBuildsUrisFromTheParentAStructureEntryIsRestoredUnder(): void
    {
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteId = 1000;

        $section = new Section([
            'name' => 'Restore Parent URI Test',
            'handle' => 'restoreParentUriTest',
            'type' => Section::TYPE_STRUCTURE,
            'propagationMethod' => PropagationMethod::All,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => true,
            'uriFormat' => "{parent.uri ?? 'pages'}/{slug}",
        ]), [$primarySiteId, $otherSiteId]));
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        try {
            $saveEntry = function (string $slug, ?int $parentId = null) use ($section): Entry {
                $entry = new Entry();
                $entry->sectionId = $section->id;
                $entry->typeId = $this->ownerEntryType->id;
                $entry->title = $slug;
                $entry->slug = $slug;
                $entry->setParentId($parentId);
                self::assertTrue($this->elements->saveElement($entry));
                return $entry;
            };

            $parent = $saveEntry('parent');
            $child = $saveEntry('child', $parent->id);
            // A root entry takes the URI the child would have at the root
            $saveEntry('child');
            self::assertTrue($this->elements->deleteElement($child));

            self::assertTrue($this->elements->restoreElement(Entry::find()->id($child->id)->trashed()->one()));
            $queue = Craft::$app->getQueue();
            self::assertInstanceOf(CraftQueue::class, $queue);
            $queue->run();

            $uris = (new Query())
                ->select(['uri', 'siteId'])
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $child->id])
                ->orderBy(['siteId' => SORT_ASC])
                ->indexBy('siteId')
                ->column();
            self::assertSame([$primarySiteId => 'pages/parent/child', $otherSiteId => 'pages/parent/child'], $uris);
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testRestoreKeepsSlugsOfStructureEntriesRestoredWithTheirNodes(): void
    {
        $section = $this->_createStructureSection('restoreNodesUriTest');

        try {
            $about = $this->_saveStructureEntry($section, 'about');
            $nested = $this->_saveStructureEntry($section, 'contact', $about->id);
            $root = $this->_saveStructureEntry($section, 'contact');
            // Entries deleted along with their section keep their structure nodes
            Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(new \DateTime())], [
                'id' => [$about->id, $nested->id, $root->id],
            ]);

            self::assertTrue($this->elements->restoreElements(
                Entry::find()->id([$nested->id, $root->id, $about->id])->fixedOrder()->trashed()->all(),
            ));
            self::assertSame('pages/about/contact', $this->_primaryUri($nested->id));
            self::assertSame('pages/contact', $this->_primaryUri($root->id));
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testRestoreUpdatesDescendantsRestoredBeforeTheirParent(): void
    {
        $section = $this->_createStructureSection('restoreDescendantsUriTest');

        try {
            $parent = $this->_saveStructureEntry($section, 'parent');
            $child = $this->_saveStructureEntry($section, 'child', $parent->id);
            // Entries deleted along with their section keep their structure nodes
            Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(new \DateTime())], [
                'id' => [$parent->id, $child->id],
            ]);
            Db::update(Table::SECTIONS_SITES, ['uriFormat' => "{parent.uri ?? 'docs'}/{slug}"], ['sectionId' => $section->id]);
            Craft::$app->getEntries()->reset();

            self::assertTrue($this->elements->restoreElements(
                Entry::find()->id([$child->id, $parent->id])->fixedOrder()->trashed()->all(),
            ));
            self::assertSame('docs/parent', $this->_primaryUri($parent->id));
            self::assertSame('docs/parent/child', $this->_primaryUri($child->id));
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testRestoreKeepsElementTrashedWhenItCantGetUniqueUriWhereItsPlaced(): void
    {
        $section = $this->_createStructureSection('restoreUniqueUriTest');
        Db::update(Table::SECTIONS_SITES, ['uriFormat' => "{parent.uri ?? 'pages'}/{title|lower}"], ['sectionId' => $section->id]);
        Craft::$app->getEntries()->reset();

        try {
            $parent = $this->_saveStructureEntry($section, 'parent');
            $child = $this->_saveStructureEntry($section, 'child', $parent->id);
            self::assertTrue($this->elements->deleteElement($child));
            // A sibling takes the child’s URI under the parent, though the child’s URI would be free at the root
            $sibling = $this->_saveStructureEntry($section, 'child', $parent->id);

            self::assertFalse($this->elements->restoreElement(Entry::find()->id($child->id)->trashed()->one()));
            self::assertTrue(Entry::find()->id($child->id)->trashed()->exists());
            self::assertSame('pages/parent/child', $this->_primaryUri($sibling->id));
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testRestoreIndexesTheSlugAStructureEntryKeeps(): void
    {
        $section = $this->_createStructureSection('restoreSlugIndexTest');

        try {
            $parent = $this->_saveStructureEntry($section, 'parent');
            $child = $this->_saveStructureEntry($section, 'child', $parent->id);
            // A root entry takes the URI the child would have at the root
            $this->_saveStructureEntry($section, 'child');
            self::assertTrue($this->elements->deleteElement($child));

            self::assertTrue($this->elements->restoreElement(Entry::find()->id($child->id)->trashed()->one()));
            self::assertSame('pages/parent/child', $this->_primaryUri($child->id));
            self::assertSame(' child ', (new Query())
                ->select(['keywords'])
                ->from(Table::SEARCHINDEX)
                ->where(['elementId' => $child->id, 'attribute' => 'slug', 'siteId' => Craft::$app->getSites()->getPrimarySite()->id])
                ->scalar());
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testRestoreBuildsUriFromWhereEntryIsPlacedWhenItsParentIsDisabled(): void
    {
        $section = $this->_createStructureSection('restoreDisabledParentUriTest');

        try {
            $parent = $this->_saveStructureEntry($section, 'parent');
            $child = $this->_saveStructureEntry($section, 'child', $parent->id);
            self::assertTrue($this->elements->deleteElement($child));
            // A sibling takes the child’s URI under the parent, which is then disabled
            $this->_saveStructureEntry($section, 'child', $parent->id);
            Db::update(Table::ELEMENTS, ['enabled' => false], ['id' => $parent->id]);

            // The child is restored at the root, where its URI is free
            self::assertTrue($this->elements->restoreElement(Entry::find()->id($child->id)->trashed()->one()));
            self::assertSame('pages/child', $this->_primaryUri($child->id));
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testRestoreBuildsNestedCategoryUriFromItsParent(): void
    {
        $group = new CategoryGroup([
            'name' => 'Restore URI Categories',
            'handle' => 'restoreUriCategories',
        ]);
        $group->setSiteSettings(array_map(fn (int $siteId): CategoryGroup_SiteSettings => new CategoryGroup_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => true,
            'uriFormat' => "{parent.uri ?? 'pages'}/{slug}",
        ]), Craft::$app->getSites()->getAllSiteIds()));
        self::assertTrue(Craft::$app->getCategories()->saveGroup($group));

        try {
            $saveCategory = function (string $slug, ?int $parentId = null) use ($group): Category {
                $category = new Category();
                $category->groupId = $group->id;
                $category->title = $slug;
                $category->slug = $slug;
                $category->setParentId($parentId);
                self::assertTrue($this->elements->saveElement($category));
                return $category;
            };

            $parent = $saveCategory('parent');
            $child = $saveCategory('child', $parent->id);
            // A root category takes the URI the child would have at the root
            $saveCategory('child');
            self::assertTrue($this->elements->deleteElement($child));

            self::assertTrue($this->elements->restoreElement(Category::find()->id($child->id)->trashed()->one()));
            self::assertSame('pages/parent/child', $this->_primaryUri($child->id));
        } finally {
            Craft::$app->getCategories()->deleteGroup($group);
        }
    }

    public function testRestoreThrowsAndRollsBackWhenAnotherSiteFailsEssentialValidation(): void
    {
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteId = 1000;

        $section = new Section([
            'name' => 'Restore Validation Test',
            'handle' => 'restoreValidationTest',
            'type' => Section::TYPE_CHANNEL,
            'propagationMethod' => PropagationMethod::All,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $primarySiteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => 'valid/{slug}',
            ]),
            new Section_SiteSettings([
                'siteId' => $otherSiteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => 'valid/{slug}',
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        try {
            $validEntry = new Entry();
            $validEntry->sectionId = $this->section->id;
            $validEntry->typeId = $this->ownerEntryType->id;
            $validEntry->title = 'Valid';
            self::assertTrue($this->elements->saveElement($validEntry));

            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $this->ownerEntryType->id;
            $entry->title = 'Invalid';
            self::assertTrue($this->elements->saveElement($entry));

            self::assertTrue($this->elements->deleteElement($validEntry));
            self::assertTrue($this->elements->deleteElement($entry));

            Db::update(Table::SECTIONS_SITES, ['uriFormat' => 'invalid uri/{slug}'], [
                'sectionId' => $section->id,
                'siteId' => $otherSiteId,
            ]);
            Craft::$app->getEntries()->reset();

            $warnings = [];
            $logger = Craft::getLogger();
            Craft::setLogger(Stub::make(Logger::class, [
                'log' => function ($message) use (&$warnings): void {
                    if (is_string($message) && str_starts_with($message, 'Unable to restore element')) {
                        $warnings[] = $message;
                    }
                },
            ]));

            try {
                $this->elements->restoreElements([
                    Entry::find()->id($validEntry->id)->trashed()->status(null)->one(),
                    Entry::find()->id($entry->id)->siteId($primarySiteId)->trashed()->status(null)->one(),
                ]);
                self::fail('Restoring the entry should have thrown.');
            } catch (Exception $e) {
                self::assertSame("Element $entry->id doesn't pass essential validation for site $otherSiteId.", $e->getMessage());
            } finally {
                Craft::setLogger($logger);
            }

            self::assertCount(1, $warnings);
            self::assertStringStartsWith("Unable to restore element $entry->id: doesn't pass essential validation for site $otherSiteId:", $warnings[0]);
            self::assertStringContainsString('is not a valid URI', $warnings[0]);

            $dateDeleted = (new Query())
                ->select(['dateDeleted'])
                ->from(Table::ELEMENTS)
                ->where(['id' => [$validEntry->id, $entry->id]])
                ->column();
            self::assertCount(2, $dateDeleted);
            self::assertNotContains(null, $dateDeleted);
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testDeleteUpdatesUrisOfStructureChildrenInEverySite(): void
    {
        // Make sure the sites fixture is accounted for
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteId = 1000;

        // Child URIs only depend on their parent in the other site
        $section = new Section([
            'name' => 'Delete URIs Multisite Test Pages',
            'handle' => 'deleteUrisMultisiteTestPages',
            'type' => Section::TYPE_STRUCTURE,
            'propagationMethod' => PropagationMethod::Custom,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $primarySiteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => '{slug}',
            ]),
            new Section_SiteSettings([
                'siteId' => $otherSiteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => "{parent.uri ?? 'pages'}/{slug}",
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        try {
            $createEntry = function (string $slug, ?int $parentId, array $siteIds) use ($section): Entry {
                $entry = new Entry();
                $entry->siteId = $siteIds[0];
                $entry->sectionId = $section->id;
                $entry->typeId = $this->ownerEntryType->id;
                $entry->title = $slug;
                $entry->slug = $slug;
                $entry->setEnabledForSite(array_fill_keys($siteIds, true));
                $entry->setParentId($parentId);
                self::assertTrue($this->elements->saveElement($entry));
                return $entry;
            };

            $parent = $createEntry('parent', null, [$primarySiteId, $otherSiteId]);
            $child = $createEntry('child', $parent->id, [$primarySiteId, $otherSiteId]);
            $grandchild = $createEntry('grandchild', $child->id, [$primarySiteId, $otherSiteId]);
            $otherSiteChild = $createEntry('other-site-child', $parent->id, [$otherSiteId]);

            $uris = function (int $siteId) use ($child, $grandchild, $otherSiteChild): array {
                $queue = Craft::$app->getQueue();
                self::assertInstanceOf(CraftQueue::class, $queue);
                $queue->run();
                return (new Query())
                    ->select(['uri', 'elementId'])
                    ->from(Table::ELEMENTS_SITES)
                    ->where(['siteId' => $siteId, 'elementId' => [$child->id, $grandchild->id, $otherSiteChild->id]])
                    ->indexBy('elementId')
                    ->column();
            };

            self::assertEquals([
                $child->id => 'pages/parent/child',
                $grandchild->id => 'pages/parent/child/grandchild',
                $otherSiteChild->id => 'pages/parent/other-site-child',
            ], $uris($otherSiteId));

            self::assertTrue($this->elements->deleteElement($parent));

            self::assertEquals([
                $child->id => 'pages/child',
                $grandchild->id => 'pages/child/grandchild',
                $otherSiteChild->id => 'pages/other-site-child',
            ], $uris($otherSiteId));
            self::assertEquals([
                $child->id => 'child',
                $grandchild->id => 'grandchild',
            ], $uris($primarySiteId));
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testMovingDisabledStructureEntryUpdatesUrisInBothSites(): void
    {
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteId = 1000;
        $section = new Section([
            'name' => 'Moved Pages',
            'handle' => 'movedPages',
            'type' => Section::TYPE_STRUCTURE,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => true,
            'uriFormat' => '{parent.uri}/{slug}',
        ]), [$primarySiteId, $otherSiteId]));
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        try {
            $parent = $this->_saveStructureEntry($section, 'parent');
            $child = $this->_saveStructureEntry($section, 'child');
            $child->enabled = false;
            self::assertTrue($this->elements->saveElement($child));

            $queue = Craft::$app->getQueue();
            self::assertInstanceOf(CraftQueue::class, $queue);
            $queue->run();
            Craft::$app->getStructures()->append($child->getSection()->structureId, $child, $parent);
            $queue->run();

            self::assertSame('parent/child', $this->_primaryUri($child->id));
            self::assertSame('parent/child', Entry::find()->id($child->id)->siteId($otherSiteId)->status(null)->one()->uri);
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testPropagatedStructureEntryUrisUseEachSitesParent(): void
    {
        // Make sure the sites fixture is accounted for
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteId = 1000;

        // Only the other site’s URIs include the parent’s URI
        $section = new Section([
            'name' => 'Propagated URIs Test Pages',
            'handle' => 'propagatedUrisTestPages',
            'type' => Section::TYPE_STRUCTURE,
            'propagationMethod' => PropagationMethod::All,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $primarySiteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => '{slug}',
            ]),
            new Section_SiteSettings([
                'siteId' => $otherSiteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => "{parent.uri ?? 'pages'}/{slug}",
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        try {
            $entryIds = [];
            $parentId = null;
            foreach (['parent', 'child', 'grandchild'] as $slug) {
                $entry = new Entry();
                $entry->siteId = $primarySiteId;
                $entry->sectionId = $section->id;
                $entry->typeId = $this->ownerEntryType->id;
                $entry->title = $slug;
                $entry->slug = $slug;
                $entry->setParentId($parentId);
                self::assertTrue($this->elements->saveElement($entry));
                $entryIds[] = $parentId = $entry->id;
            }

            // Check the URIs before any queued job can resave them
            self::assertEquals([
                $entryIds[0] => 'pages/parent',
                $entryIds[1] => 'pages/parent/child',
                $entryIds[2] => 'pages/parent/child/grandchild',
            ], (new Query())
                ->select(['uri', 'elementId'])
                ->from(Table::ELEMENTS_SITES)
                ->where(['siteId' => $otherSiteId, 'elementId' => $entryIds])
                ->indexBy('elementId')
                ->column());
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testPropagatedStructureEntryUriIgnoresEagerLoadedAncestorsFromAnotherSite(): void
    {
        // Make sure the sites fixture is accounted for
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteId = 1000;

        // Only the other site’s URIs include the parent’s URI
        $section = new Section([
            'name' => 'Eager-Loaded Ancestors Test Pages',
            'handle' => 'eagerLoadedAncestorsTestPages',
            'type' => Section::TYPE_STRUCTURE,
            'propagationMethod' => PropagationMethod::Custom,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $primarySiteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => '{slug}',
            ]),
            new Section_SiteSettings([
                'siteId' => $otherSiteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => "{parent.uri ?? 'pages'}/{slug}",
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        try {
            $parentId = null;
            // The child starts out in the primary site only
            foreach (['parent' => [$primarySiteId, $otherSiteId], 'child' => [$primarySiteId]] as $slug => $siteIds) {
                $entry = new Entry();
                $entry->siteId = $primarySiteId;
                $entry->sectionId = $section->id;
                $entry->typeId = $this->ownerEntryType->id;
                $entry->title = $slug;
                $entry->slug = $slug;
                $entry->setEnabledForSite(array_fill_keys($siteIds, true));
                $entry->setParentId($parentId);
                self::assertTrue($this->elements->saveElement($entry));
                $parentId = $entry->id;
            }

            $child = Entry::find()
                ->id($entry->id)
                ->siteId($primarySiteId)
                ->with('ancestors')
                ->one();
            $child->setEnabledForSite([$primarySiteId => true, $otherSiteId => true]);
            self::assertTrue($this->elements->saveElement($child));

            self::assertSame('pages/parent/child', (new Query())
                ->select('uri')
                ->from(Table::ELEMENTS_SITES)
                ->where(['siteId' => $otherSiteId, 'elementId' => $child->id])
                ->scalar());
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testPlacesStructureEntryUnderParentFromAnotherSite(): void
    {
        // Make sure the sites fixture is accounted for
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteId = 1000;

        $section = new Section([
            'name' => 'Cross-Site Parent Test Pages',
            'handle' => 'crossSiteParentTestPages',
            'type' => Section::TYPE_STRUCTURE,
            'propagationMethod' => PropagationMethod::Custom,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $primarySiteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => '{slug}',
            ]),
            new Section_SiteSettings([
                'siteId' => $otherSiteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => "{parent.uri ?? 'pages'}/{slug}",
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        try {
            $parentId = null;
            // The parent only exists in the primary site, and the child only in the other site
            foreach (['parent' => $primarySiteId, 'child' => $otherSiteId] as $slug => $siteId) {
                $entry = new Entry();
                $entry->siteId = $siteId;
                $entry->sectionId = $section->id;
                $entry->typeId = $this->ownerEntryType->id;
                $entry->title = $slug;
                $entry->slug = $slug;
                $entry->setEnabledForSite([$siteId => true]);
                $entry->setParentId($parentId);
                self::assertTrue($this->elements->saveElement($entry));
                $parentId = $entry->id;
            }

            self::assertSame(2, Entry::find()->id($entry->id)->siteId($otherSiteId)->status(null)->one()->level);
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testAuthorizeDeleteForSiteEvent(): void
    {
        $entry = $this->_createOwnerEntry();
        $user = new User();
        self::assertFalse($entry->canDeleteForSite($user));

        $entry->on(Element::EVENT_AUTHORIZE_DELETE_FOR_SITE, function (AuthorizationCheckEvent $event): void {
            $event->authorized = true;
        });
        self::assertTrue($entry->canDeleteForSite($user));
    }

    public function testGlobalSetSaveRequiresEditGlobalSetPermission(): void
    {
        $edition = Craft::$app->edition;
        Craft::$app->edition = CmsEdition::Pro;

        try {
            $globalSet = GlobalSet::find()->handle('aGlobalSet')->one();
            $otherGlobalSet = GlobalSet::find()->handle('aDifferentGlobalSet')->one();
            self::assertNotNull($globalSet);
            self::assertNotNull($otherGlobalSet);

            $user = User::find()->admin(false)->status(null)->one();
            self::assertNotNull($user);
            $userPermissions = Craft::$app->getUserPermissions();

            // A control panel user without the global set permission can't save it
            $userPermissions->saveUserPermissions($user->id, ['accessCp']);
            self::assertFalse($globalSet->canSave($user));

            // The permission for one global set only allows saving that set
            $userPermissions->saveUserPermissions($user->id, ['accessCp', "editGlobalSet:$globalSet->uid"]);
            self::assertTrue($globalSet->canSave($user));
            self::assertFalse($otherGlobalSet->canSave($user));

            // Admins can still save any global set
            $admin = User::find()->admin()->status(null)->one();
            self::assertNotNull($admin);
            self::assertTrue($otherGlobalSet->canSave($admin));
        } finally {
            Craft::$app->edition = $edition;
        }
    }

    public function testMergeElementsUpdatesChildUrisWhenPrevailingElementTakesOverStructureNode(): void
    {
        // Make sure the sites fixture is accounted for
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);

        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteId = 1000;
        $createSection = function (string $handle, string $type, array $uriFormats): Section {
            $section = new Section([
                'name' => $handle,
                'handle' => $handle,
                'type' => $type,
                'enableVersioning' => false,
                'propagationMethod' => PropagationMethod::All,
            ]);
            $section->setEntryTypes([$this->ownerEntryType]);
            $section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
                'siteId' => $siteId,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => $uriFormats[$siteId],
            ]), array_keys($uriFormats)));
            self::assertTrue(Craft::$app->getEntries()->saveSection($section));
            return $section;
        };
        // The merge happens in the primary site, where children's URIs don't depend on their parent
        $pagesSection = $createSection('mergePages', Section::TYPE_STRUCTURE, [
            $primarySiteId => 'pages/{slug}',
            $otherSiteId => "{parent.uri ?? 'pages'}/{slug}",
        ]);
        $newsSection = $createSection('mergeNews', Section::TYPE_CHANNEL, [
            $primarySiteId => 'news/{slug}',
            $otherSiteId => 'news/{slug}',
        ]);

        $createEntry = function (Section $section, string $slug, ?Entry $parent = null): Entry {
            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $this->ownerEntryType->id;
            $entry->title = $slug;
            $entry->slug = $slug;
            $entry->setParentId($parent?->id);
            self::assertTrue($this->elements->saveElement($entry));
            return $entry;
        };
        $uri = fn (Entry $entry, int $siteId) => (new Query())
            ->select('uri')
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $entry->id, 'siteId' => $siteId])
            ->scalar();

        $queue = Craft::$app->getQueue();
        if (!$queue instanceof QueueInterface) {
            self::fail('The queue doesn’t implement ' . QueueInterface::class);
        }

        try {
            $mergedParent = $createEntry($pagesSection, 'old-parent');
            $child = $createEntry($pagesSection, 'child', $mergedParent);
            $grandchild = $createEntry($pagesSection, 'grandchild', $child);
            $prevailing = $createEntry($newsSection, 'new-parent');
            // Run the URI jobs queued when the entries were placed in the structure
            $queue->run();

            self::assertSame('pages/old-parent/child/grandchild', $uri($grandchild, $otherSiteId));

            self::assertTrue($this->elements->mergeElements($mergedParent, $prevailing));
            $queue->run();

            self::assertSame($prevailing->id, Entry::find()->id($child->id)->one()->getParent()?->id);
            self::assertSame('pages/child', $uri($child, $primarySiteId));
            self::assertSame('news/new-parent/child', $uri($child, $otherSiteId));
            self::assertSame('news/new-parent/child/grandchild', $uri($grandchild, $otherSiteId));
        } finally {
            Craft::$app->getEntries()->deleteSection($pagesSection);
            Craft::$app->getEntries()->deleteSection($newsSection);
        }
    }

    public function testEntrySectionOnlyChangesByMoving(): void
    {
        $otherSection = new Section([
            'name' => 'Section Change Target',
            'handle' => 'sectionChangeTarget',
            'type' => Section::TYPE_CHANNEL,
            'propagationMethod' => PropagationMethod::All,
        ]);
        $otherSection->setEntryTypes([$this->ownerEntryType]);
        $otherSection->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($otherSection));

        try {
            // New entries still get their section from the request
            $newEntry = new Entry();
            $newEntry->setAttributesFromRequest(['sectionId' => $otherSection->id]);
            self::assertSame($otherSection->id, $newEntry->sectionId);

            $entry = new Entry();
            $entry->sectionId = $this->section->id;
            $entry->typeId = $this->ownerEntryType->id;
            $entry->title = 'Section Change Entry';
            self::assertTrue($this->elements->saveElement($entry));

            // Existing entries and their drafts ignore a requested section
            $entry->setAttributesFromRequest(['sectionId' => $otherSection->id]);
            self::assertSame($this->section->id, $entry->sectionId);

            $draft = Craft::$app->getDrafts()->createDraft($entry);
            $draft->setAttributesFromRequest(['sectionId' => $otherSection->id]);
            self::assertSame($this->section->id, $draft->sectionId);

            // A draft that's in another section anyway can't be applied
            $draft->sectionId = $otherSection->id;
            self::assertTrue($this->elements->saveElement($draft, false));
            try {
                Craft::$app->getDrafts()->applyDraft($draft);
                self::fail('Applying a draft in another section should fail.');
            } catch (InvalidArgumentException) {
            }
            self::assertSame(
                $this->section->id,
                (int)Entry::find()->id($entry->id)->status(null)->select(['entries.sectionId'])->scalar(),
            );
        } finally {
            Craft::$app->getEntries()->deleteSection($otherSection);
        }
    }

    private function _createStructureSection(string $handle): Section
    {
        $section = new Section([
            'name' => $handle,
            'handle' => $handle,
            'type' => Section::TYPE_STRUCTURE,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'hasUrls' => true,
                'uriFormat' => "{parent.uri ?? 'pages'}/{slug}",
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        return $section;
    }

    private function _saveStructureEntry(Section $section, string $slug, ?int $parentId = null): Entry
    {
        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $this->ownerEntryType->id;
        $entry->title = $slug;
        $entry->slug = $slug;
        $entry->setParentId($parentId);
        self::assertTrue($this->elements->saveElement($entry));

        return $entry;
    }

    private function _primaryUri(int $elementId): ?string
    {
        return (new Query())
            ->select(['uri'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $elementId, 'siteId' => Craft::$app->getSites()->getPrimarySite()->id])
            ->scalar() ?: null;
    }

    private function _createTwoSiteSection(string $handle, PropagationMethod $propagationMethod, bool $enableVersioning = false): Section
    {
        // Make sure the sites fixture is accounted for
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);

        $section = new Section([
            'name' => $handle,
            'handle' => $handle,
            'type' => Section::TYPE_CHANNEL,
            'enableVersioning' => $enableVersioning,
            'propagationMethod' => $propagationMethod,
        ]);
        $section->setEntryTypes([$this->ownerEntryType]);
        $section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'enabledByDefault' => true,
            'hasUrls' => false,
        ]), [Craft::$app->getSites()->getPrimarySite()->id, 1000]));
        if (!Craft::$app->getEntries()->saveSection($section)) {
            throw new RuntimeException('Could not save section.');
        }

        return $section;
    }

    /**
     * Creates an entry in both of the section’s sites, with a title that isn’t translatable.
     */
    private function _createEntryInTwoSites(Section $section): Entry
    {
        $this->ownerEntryType->titleTranslationMethod = Field::TRANSLATION_METHOD_NONE;
        Craft::$app->getEntries()->saveEntryType($this->ownerEntryType);

        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $this->ownerEntryType->id;
        $entry->title = 'Original';
        self::assertTrue($this->elements->saveElement($entry));

        return $entry;
    }

    private function _createOwnerEntry(): Entry
    {
        $owner = new Entry();
        $owner->sectionId = $this->section->id;
        $owner->typeId = $this->ownerEntryType->id;
        $owner->title = 'Delete For Site Owner Entry';
        $owner->setFieldValue('reorderTestMatrix', [
            'new1' => ['type' => 'reorderTestBlock', 'fields' => ['blockText' => 'Nested']],
        ]);

        if (!$this->elements->saveElement($owner)) {
            throw new RuntimeException('Could not save owner entry: ' . implode(', ', $owner->getFirstErrors()));
        }

        return $owner;
    }
}
