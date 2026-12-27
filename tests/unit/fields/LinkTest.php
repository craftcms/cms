<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\elements\exporters\Expanded;
use craft\events\EagerLoadElementsEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\data\LinkData;
use craft\fields\Entries;
use craft\fields\Link;
use craft\fields\linktypes\BaseElementLinkType;
use craft\fields\linktypes\Entry as EntryLinkType;
use craft\fields\linktypes\Url;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\services\Elements;
use craft\test\TestCase;
use crafttests\fixtures\EntryWithFieldsFixture;
use ReflectionProperty;
use WeakReference;
use yii\base\InvalidArgumentException;

/**
 * Unit tests for the Link custom field.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class LinkTest extends TestCase
{
    /**
     * A link serialized by Craft 5.13.0, before Link fields could be eager-loaded. `~` stands for a NUL byte.
     */
    private const LEGACY_PAYLOAD = <<<'TXT'
O:26:"craft\fields\data\LinkData":12:{s:9:"urlSuffix";N;s:6:"target";s:6:"_blank";s:5:"title";N;s:5:"class";N;s:2:"id";N;s:3:"rel";N;s:9:"ariaLabel";N;s:8:"download";b:0;s:33:"~craft\fields\data\LinkData~label";s:7:"Example";s:36:"~craft\fields\data\LinkData~filename";N;s:33:"~craft\fields\data\LinkData~value";s:19:"https://example.com";s:36:"~craft\fields\data\LinkData~linkType";O:26:"craft\fields\linktypes\Url":9:{s:27:"~yii\base\Component~_events";a:0:{}s:35:"~yii\base\Component~_eventWildcards";a:0:{}s:30:"~yii\base\Component~_behaviors";a:0:{}s:23:"~yii\base\Model~_errors";N;s:27:"~yii\base\Model~_validators";N;s:25:"~yii\base\Model~_scenario";s:7:"default";s:21:"allowRootRelativeUrls";b:0;s:12:"allowAnchors";b:0;s:18:"allowCustomSchemes";b:0;}}
TXT;

    public function _fixtures(): array
    {
        return [
            'entry-with-fields' => [
                'class' => EntryWithFieldsFixture::class,
            ],
        ];
    }

    public function testLinkedElementsOfQueriedElementsLoadTogether(): void
    {
        $live = $this->createEntry();
        $disabled = $this->createEntry(['enabled' => false]);
        $deleted = $this->createEntry();
        $ids = $this->createLinkOwners([
            $this->entryLink($live),
            $this->entryLink($disabled),
            ['type' => 'url', 'value' => 'https://example.com'],
            $this->entryLink($deleted),
        ]);
        Craft::$app->getElements()->deleteElement($deleted, true);
        $owners = Entry::find()->id($ids)->fixedOrder()->all();

        self::assertSame($live->id, $this->link($owners[0])->getElement()->id);

        Db::delete(Table::ELEMENTS, ['id' => [$live->id, $disabled->id]]);

        self::assertSame($disabled->id, $this->link($owners[1])->getElement()->id);
        self::assertSame('', $this->link($owners[1])->getUrl(false));
        self::assertSame('https://example.com', (string)$this->link($owners[2]));
        self::assertNull($this->link($owners[3])->getElement());
        self::assertSame('', $this->link($owners[3])->getUrl());
    }

    #[DataProvider('linkReadersProvider')]
    public function testReadingALinkLoadsTheLinkedElementsOfTheOtherQueriedElements(callable $read): void
    {
        $targets = [$this->createEntry(), $this->createEntry()];
        $ids = $this->createLinkOwners(array_map($this->entryLink(...), $targets));
        $owners = Entry::find()->id($ids)->fixedOrder()->all();

        $read($this->link($owners[0]));
        Db::delete(Table::ELEMENTS, ['id' => $targets[1]->id]);

        self::assertSame($targets[1]->id, $this->link($owners[1])->getElement()?->id);
    }

    public static function linkReadersProvider(): array
    {
        return [
            'getElement()' => [fn (LinkData $link): ?\craft\base\ElementInterface => $link->getElement()],
            'getUrl()' => [fn (LinkData $link): string => $link->getUrl()],
            'getValue()' => [fn (LinkData $link): string => $link->getValue()],
            'getLabel()' => [fn (LinkData $link): ?string => $link->getLabel()],
            'getFilename(false)' => [fn (LinkData $link): ?string => $link->getFilename(false)],
        ];
    }

    public function testLinkedElementsAndTheirNestedElementsCanBeEagerLoaded(): void
    {
        $targets = [$this->createEntry(), $this->createEntry()];
        $ids = $this->createLinkOwners(array_map($this->entryLink(...), $targets));
        $owners = Entry::find()->id($ids)->fixedOrder()->with(['linkField.matrixFirst'])->all();

        self::assertInstanceOf(LinkData::class, $owners[0]->getFieldValue('linkField'));
        self::assertSame(
            array_map(fn (Entry $target): ?int => $target->id, $targets),
            array_map(fn (Entry $owner): ?int => $this->link($owner)->getElement()->id, $owners),
        );
        self::assertTrue($this->link($owners[1])->getElement()->hasEagerLoadedElements('matrixFirst'));
    }

    public function testLinkColumnIsBlankForEntryTypesWithoutTheField(): void
    {
        $target = $this->createEntry([
            'sectionId' => 1003,
            'typeId' => 1003,
            'title' => 'Contact us',
            'uri' => 'contact',
        ]);
        [$ownerId] = $this->createLinkOwners([$this->entryLink($target)]);
        $field = Craft::$app->getFields()->getFieldByHandle('linkField');
        $query = Entry::find()->id([$ownerId, $target->id])->fixedOrder();
        $field->modifyElementIndexQuery($query);
        [$owner, $other] = $query->all();

        self::assertStringContainsString('Contact us', $owner->getAttributeHtml("field:$field->uid"));
        self::assertSame('', $other->getAttributeHtml("field:$field->uid"));
    }

    public function testLinksToSpecificAndCurrentSitesAreEagerLoadedTogether(): void
    {
        $targets = [$this->createEntry(), $this->createEntry()];
        $ids = $this->createLinkOwners([
            $this->entryLink($targets[0]),
            ['type' => 'entry', 'value' => "{entry:{$targets[1]->id}:url}"],
        ]);
        $owners = Entry::find()->id($ids)->fixedOrder()->with(['linkField'])->all();

        Db::delete(Table::ELEMENTS, ['id' => array_map(fn (Entry $target): ?int => $target->id, $targets)]);

        self::assertSame(
            array_map(fn (Entry $target): ?int => $target->id, $targets),
            array_map(fn (Entry $owner): ?int => $this->link($owner)->getElement()?->id, $owners),
        );
    }

    public function testEagerLoadedAndLazyLoadedLinksResolveToTheSameSite(): void
    {
        $sitesService = Craft::$app->getSites();
        $primarySiteId = $sitesService->getPrimarySite()->id;
        $otherSiteId = 1000;
        $entryType = $this->entryTypeWithField('multiSite', Craft::$app->getFields()->getFieldByHandle('plainTextField'), 'plainTextField');
        $section = $this->createSection('multiSite', [$entryType], [$primarySiteId, $otherSiteId]);

        try {
            $multiSiteTarget = $this->createEntry(['sectionId' => $section->id, 'typeId' => $entryType->id]);
            $primarySiteTarget = $this->createEntry();
            $ids = $this->createLinkOwners([
                ['type' => 'entry', 'value' => "{entry:$multiSiteTarget->id@$primarySiteId:url}"],
                ['type' => 'entry', 'value' => "{entry:$multiSiteTarget->id@$otherSiteId:url}"],
                ['type' => 'entry', 'value' => "{entry:$multiSiteTarget->id:url}"],
                ['type' => 'entry', 'value' => "{entry:$primarySiteTarget->id:url}"],
            ]);
            $sitesService->setCurrentSite($otherSiteId);
            $expected = [
                [$multiSiteTarget->id, $primarySiteId],
                [$multiSiteTarget->id, $otherSiteId],
                [$multiSiteTarget->id, $otherSiteId],
                [$primarySiteTarget->id, $primarySiteId],
            ];

            foreach ([[], ['linkField']] as $with) {
                $this->forgetFetchedElements();
                $owners = Entry::find()->id($ids)->siteId($primarySiteId)->fixedOrder()->with($with)->all();

                self::assertSame($expected, array_map(function (Entry $owner): array {
                    $element = $this->link($owner)->getElement();
                    return [$element?->id, $element?->siteId];
                }, $owners));
            }
        } finally {
            $sitesService->setCurrentSite($primarySiteId);
            Craft::$app->getEntries()->deleteSection($section);
            Craft::$app->getEntries()->deleteEntryType($entryType);
        }
    }

    public function testEagerLoadingPlansThatCouldLoadOtherElementsLeaveLinksAlone(): void
    {
        $target = $this->createEntry();
        $ids = $this->createLinkOwners([$this->entryLink($target), $this->entryLink($target)]);
        $plans = [
            [['linkField', ['slug' => 'not-a-target']]],
            [new EagerLoadPlan(['handle' => 'linkField', 'alias' => 'linkField', 'siteIds' => [$target->siteId]])],
            [new EagerLoadPlan(['handle' => 'linkField', 'alias' => 'linkField', 'configureQuery' => fn (ElementQueryInterface $query): \craft\elements\db\ElementQueryInterface => $query->slug('not-a-target')])],
        ];

        foreach ($plans as $with) {
            $this->forgetFetchedElements();
            $owners = Entry::find()->id($ids)->with($with)->all();

            self::assertSame($target->id, $this->link($owners[0])->getElement()?->id);
        }
    }

    public function testAliasedPlansGetTheLinkedElements(): void
    {
        $target = $this->createEntry();
        $ids = $this->createLinkOwners([$this->entryLink($target), ['type' => 'url', 'value' => 'https://example.com']]);
        $owners = Entry::find()->id($ids)->fixedOrder()->with(['linkField as linkedEntry'])->all();

        // Read the alias like a template would
        $linkedEntries = array_map(fn (Entry $owner) => $owner->__get('linkedEntry'), $owners);

        self::assertInstanceOf(ElementCollection::class, $linkedEntries[0]);
        self::assertSame([[$target->id], []], array_map(fn (ElementCollection $elements) => $elements->ids()->all(), $linkedEntries));
        self::assertSame($target->id, $this->link($owners[0])->getElement()?->id);
    }

    public function testLinkedElementsCanBeCounted(): void
    {
        $ids = $this->createLinkOwners([$this->entryLink($this->createEntry()), ['type' => 'url', 'value' => 'https://example.com']]);
        $owners = Entry::find()->id($ids)->fixedOrder()->with([['linkField', ['count' => true]]])->all();

        self::assertSame([1, 0], array_map(fn (Entry $owner): ?int => $owner->getEagerLoadedElementCount('linkField'), $owners));
        self::assertInstanceOf(LinkData::class, $owners[0]->getFieldValue('linkField'));
    }

    public function testProviderPlansLeaveTheLinksOfOtherProvidersAlone(): void
    {
        $this->withLinkFieldsSharingAHandle(function (Section $section, EntryType $typeA, EntryType $typeB): void {
            $targets = [$this->createEntry(), $this->createEntry()];
            $ownerIds = [
                $this->createOwner($section, $typeA, 'linkField', $this->entryLink($targets[0]))->id,
                $this->createOwner($section, $typeB, 'linkField', $this->entryLink($targets[1]))->id,
            ];
            $this->forgetFetchedElements();
            $owners = Entry::find()->id($ownerIds)->fixedOrder()->with(["$typeA->handle:linkField"])->all();

            self::assertSame($targets[1]->id, $this->link($owners[1])->getElement()?->id);
            self::assertSame($targets[1]->id, (new EntryLinkType())->element($this->entryLink($targets[1])['value'])?->id);
            self::assertSame($targets[0]->id, $this->link($owners[0])->getElement()?->id);
        });
    }

    public function testLinksOnlyLoadTogetherWithTheLinksOfTheSameField(): void
    {
        $this->withLinkFieldsSharingAHandle(function (Section $section, EntryType $typeA, EntryType $typeB): void {
            $targets = [$this->createEntry(), $this->createEntry(), $this->createEntry()];
            $ownerIds = [
                $this->createOwner($section, $typeA, 'linkField', $this->entryLink($targets[0]))->id,
                $this->createOwner($section, $typeA, 'linkField', $this->entryLink($targets[1]))->id,
                $this->createOwner($section, $typeB, 'linkField', $this->entryLink($targets[2]))->id,
            ];
            $this->forgetFetchedElements();
            $owners = Entry::find()->id($ownerIds)->fixedOrder()->all();

            $this->link($owners[0])->getElement();
            Db::delete(Table::ELEMENTS, ['id' => [$targets[1]->id, $targets[2]->id]]);

            self::assertSame($targets[1]->id, $this->link($owners[1])->getElement()?->id);
            self::assertNull($this->link($owners[2])->getElement());
        });
    }

    public function testReadingAMissingLinkKeepsTheOtherLinksEagerLoadedElements(): void
    {
        $targets = [$this->createEntry(), $this->createEntry()];
        $deleted = $this->createEntry();
        $ids = $this->createLinkOwners([...array_map($this->entryLink(...), $targets), $this->entryLink($deleted)]);
        Craft::$app->getElements()->deleteElement($deleted, true);
        $owners = Entry::find()->id($ids)->fixedOrder()->with(['linkField.matrixFirst'])->all();

        self::assertNull($this->link($owners[2])->getElement());
        self::assertTrue($this->link($owners[0])->getElement()->hasEagerLoadedElements('matrixFirst'));
    }

    public function testCacheBlocksCollectTheirOwnLinkedElements(): void
    {
        $elementsService = Craft::$app->getElements();
        $targets = [$this->createEntry(), $this->createEntry(), $this->createEntry()];
        $ids = $this->createLinkOwners(array_map($this->entryLink(...), $targets));

        foreach ([[], ['linkField']] as $with) {
            $this->forgetFetchedElements();
            $owners = Entry::find()->id($ids)->fixedOrder()->with($with)->all();
            $collected = [];

            foreach ($owners as $i => $owner) {
                foreach ([fn (LinkData $link): string => $link->getUrl(), fn (LinkData $link): ?\craft\base\ElementInterface => $link->getElement()] as $read) {
                    $elementsService->startCollectingCacheInfo();
                    $read($this->link($owner));
                    [$dependency] = $elementsService->stopCollectingCacheInfo();
                    $collected[] = in_array("element::{$targets[$i]->id}", $dependency->tags ?? [], true);
                }
            }

            self::assertSame(array_fill(0, 6, true), $collected);
        }
    }

    public function testSourceElementsCanBeFreedAfterTheirLinksAreRead(): void
    {
        $targets = [$this->createEntry(), $this->createEntry()];
        $ids = $this->createLinkOwners(array_map($this->entryLink(...), $targets));

        foreach ([[], ['linkField']] as $with) {
            $owners = Entry::find()->id($ids)->with($with)->all();
            foreach ($owners as $owner) {
                $this->link($owner)->getUrl();
            }
            $source = WeakReference::create($owners[0]);
            unset($owners, $owner);
            gc_collect_cycles();

            self::assertNull($source->get());
        }
    }

    public function testEagerLoadedLinksProvideTheirRelationTargets(): void
    {
        $target = $this->createEntry();
        $ids = $this->createLinkOwners([$this->entryLink($target), $this->entryLink($target)]);
        $owners = Entry::find()->id($ids)->with(['linkField'])->all();

        $field = Craft::$app->getFields()->getFieldByHandle('linkField');
        self::assertInstanceOf(Link::class, $field);

        Db::delete(Table::ELEMENTS, ['id' => $target->id]);

        self::assertSame([$target->id], $field->getRelationTargetIds($owners[0]));
    }

    public function testEagerLoadedLinksAreLocalizedWhenPropagated(): void
    {
        $fieldsService = Craft::$app->getFields();
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteId = 1000;
        $field = new Link([
            'name' => 'Site Link',
            'handle' => 'siteLink',
            'types' => ['entry', 'url'],
            'translationMethod' => Field::TRANSLATION_METHOD_SITE,
        ]);
        self::assertTrue($fieldsService->saveField($field));
        $entryType = $this->entryTypeWithField('siteLinks', $field, 'siteLink');
        $section = $this->createSection('siteLinks', [$entryType], [$primarySiteId, $otherSiteId]);

        try {
            $target = $this->createEntry(['sectionId' => $section->id, 'typeId' => $entryType->id]);
            $link = ['type' => 'entry', 'value' => "{entry:$target->id@$primarySiteId:url}"];
            $ids = [
                $this->createOwner($section, $entryType, 'siteLink', $link)->id,
                $this->createOwner($section, $entryType, 'siteLink', $link)->id,
            ];
            $this->forgetFetchedElements();
            $source = Entry::find()->id($ids)->siteId($primarySiteId)->with(['siteLink'])->all()[0];

            $copy = new Entry([
                'sectionId' => $section->id,
                'typeId' => $entryType->id,
                'title' => StringHelper::randomString(),
            ]);
            $copy->setFieldValue('siteLink', $source->getFieldValue('siteLink'));
            self::assertTrue(Craft::$app->getElements()->saveElement($copy, false));

            $localized = Entry::find()->id($copy->id)->siteId($otherSiteId)->one();
            self::assertSame("{entry:$target->id@$otherSiteId:url}", $localized->getFieldValue('siteLink')->serialize()['value']);
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
            Craft::$app->getEntries()->deleteEntryType($entryType);
            $fieldsService->deleteField($field);
        }
    }

    public function testLinkTypesWithTheirOwnQueryArentEagerLoaded(): void
    {
        $typesProperty = new ReflectionProperty(Link::class, '_types');
        $types = Link::types();
        $typesProperty->setValue(null, [...$types, SlugScopedEntryLinkType::id() => SlugScopedEntryLinkType::class]);
        $fieldsService = Craft::$app->getFields();
        $field = new Link(['name' => 'Scoped Link', 'handle' => 'scopedLink', 'types' => [SlugScopedEntryLinkType::id()]]);
        self::assertTrue($fieldsService->saveField($field));
        $entryType = $this->entryTypeWithField('scopedLinks', $field, 'scopedLink');
        $section = $this->createSection('scopedLinks', [$entryType]);

        try {
            $target = $this->createEntry();
            $link = ['type' => SlugScopedEntryLinkType::id(), 'value' => $this->entryLink($target)['value']];
            $ids = [
                $this->createOwner($section, $entryType, 'scopedLink', $link)->id,
                $this->createOwner($section, $entryType, 'scopedLink', $link)->id,
            ];

            foreach ([[], ['scopedLink']] as $with) {
                $this->forgetFetchedElements();
                $owner = Entry::find()->id($ids)->with($with)->all()[0];
                $value = $owner->getFieldValue('scopedLink');

                self::assertInstanceOf(LinkData::class, $value);
                self::assertNull($value->getElement());
            }
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
            Craft::$app->getEntries()->deleteEntryType($entryType);
            $fieldsService->deleteField($field);
            $typesProperty->setValue(null, $types);
        }
    }

    public function testLinksThatHaventBeenReadCanBeSerialized(): void
    {
        $target = $this->createEntry();
        $ids = $this->createLinkOwners([$this->entryLink($target), $this->entryLink($target)]);
        $link = $this->link(Entry::find()->id($ids)->fixedOrder()->all()[0]);
        $serialized = serialize($link);

        self::assertStringNotContainsString('Closure', $serialized);
        self::assertSame($target->id, unserialize($serialized)->getElement()->id);
    }

    public function testLinksThatHaveBeenReadAreSerializedWithoutTheirElement(): void
    {
        $target = $this->createEntry();
        $ids = $this->createLinkOwners([$this->entryLink($target), $this->entryLink($target)]);
        $link = $this->link(Entry::find()->id($ids)->fixedOrder()->with(['linkField'])->all()[0]);
        $link->getElement();
        $serialized = serialize($link);

        self::assertStringNotContainsString(sprintf('O:%d:"%s"', strlen(Entry::class), Entry::class), $serialized);
        self::assertSame($target->id, unserialize($serialized)->getElement()->id);
    }

    public function testLinksSerializedBeforeEagerLoadingCanBeRestored(): void
    {
        $link = unserialize(str_replace('~', "\0", self::LEGACY_PAYLOAD));

        self::assertInstanceOf(LinkData::class, $link);
        self::assertSame('https://example.com', $link->getValue());
        self::assertSame('url', $link->getType());
        self::assertSame('Example', $link->getLabel());
        self::assertSame('_blank', $link->target);
    }

    public function testSerializedLinksCanBeRestored(): void
    {
        $link = unserialize(serialize(new LinkData('https://example.com', new Url(), ['target' => '_blank'])));

        self::assertSame('https://example.com', $link->getValue());
        self::assertSame('url', $link->getType());
        self::assertSame('_blank', $link->target);
    }

    public function testPrivatePropertiesOfLinkDataSubclassesAreKeptWhenSerialized(): void
    {
        $link = new NotedLinkData('https://example.com', new Url());
        $link->setNote('Kept');

        self::assertSame('Kept', unserialize(serialize($link))->note());
    }

    public function testRelationFieldsThatShareAHandleAreAllEagerLoaded(): void
    {
        $fieldsService = Craft::$app->getFields();
        $otherField = new Entries(['name' => 'Other Related', 'handle' => 'otherRelated']);
        self::assertTrue($fieldsService->saveField($otherField));
        $entryTypes = [
            $this->entryTypeWithField('relatedA', $fieldsService->getFieldByHandle('relatedEntry'), 'related'),
            $this->entryTypeWithField('relatedB', $otherField, 'related'),
        ];
        $section = $this->createSection('related', $entryTypes);

        try {
            $targets = [$this->createEntry(), $this->createEntry()];
            $ownerIds = [
                $this->createOwner($section, $entryTypes[0], 'related', [$targets[0]->id])->id,
                $this->createOwner($section, $entryTypes[1], 'related', [$targets[1]->id])->id,
            ];
            $owners = Entry::find()->id($ownerIds)->fixedOrder()->with(['related'])->all();

            self::assertSame(
                [[$targets[0]->id], [$targets[1]->id]],
                array_map(fn (Entry $owner) => $owner->getEagerLoadedElements('related')?->ids()->all(), $owners),
            );
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
            foreach ($entryTypes as $entryType) {
                Craft::$app->getEntries()->deleteEntryType($entryType);
            }
            $fieldsService->deleteField($otherField);
        }
    }

    public function testFieldsThatShareAHandleAreAllEagerLoaded(): void
    {
        $entryType = $this->entryTypeWithField('related', Craft::$app->getFields()->getFieldByHandle('relatedEntry'), 'linkField');
        $section = $this->createSection('related', [$entryType]);

        try {
            $target = $this->createEntry();
            [$linkOwnerId] = $this->createLinkOwners([['type' => 'url', 'value' => 'https://example.com']]);
            $entriesOwner = $this->createOwner($section, $entryType, 'linkField', [$target->id]);
            $owners = Entry::find()->id([$linkOwnerId, $entriesOwner->id])->fixedOrder()->with(['linkField'])->all();

            self::assertSame(
                [$target->id],
                array_map(fn (ElementInterface $element): ?int => $element->id, $owners[1]->getEagerLoadedElements('linkField')?->all() ?? []),
            );
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
            Craft::$app->getEntries()->deleteEntryType($entryType);
        }
    }

    public function testFieldsThatShareAHandleFetchTheirOwnValuesWhenOneSkipsEagerLoading(): void
    {
        $fieldsService = Craft::$app->getFields();
        $skippingField = new SkippingEntries(['name' => 'Skipping', 'handle' => 'skippingRelated']);
        self::assertTrue($fieldsService->saveField($skippingField));
        $entryTypes = [
            $this->entryTypeWithField('skipping', $skippingField, 'skippingRelated'),
            $this->entryTypeWithField('entries', $fieldsService->getFieldByHandle('relatedEntry'), 'skippingRelated'),
        ];
        $section = $this->createSection('skipping', $entryTypes);

        try {
            $targets = [$this->createEntry(), $this->createEntry()];
            $ownerIds = [
                $this->createOwner($section, $entryTypes[0], 'skippingRelated', [$targets[0]->id])->id,
                $this->createOwner($section, $entryTypes[1], 'skippingRelated', [$targets[1]->id])->id,
            ];
            $owners = Entry::find()->id($ownerIds)->fixedOrder()->with(['skippingRelated'])->all();

            self::assertSame(
                [[$targets[0]->id], [$targets[1]->id]],
                array_map(fn (Entry $owner) => $owner->getFieldValue('skippingRelated')->ids(), $owners),
            );
            self::assertFalse($owners[1]->hasEagerLoadedElements('skippingRelated'));
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
            foreach ($entryTypes as $entryType) {
                Craft::$app->getEntries()->deleteEntryType($entryType);
            }
            $fieldsService->deleteField($skippingField);
        }
    }

    public function testLinksWithAnUnknownTypeDontStopTheOtherLinksFromResolving(): void
    {
        $target = $this->createEntry();
        [$validId, $invalidId] = $this->createLinkOwners([$this->entryLink($target), ['type' => 'url', 'value' => 'https://example.com']]);
        $content = (new Query())->select('content')->from(Table::ELEMENTS_SITES)->where(['elementId' => $invalidId])->scalar();
        Db::update(Table::ELEMENTS_SITES, ['content' => Json::decode(preg_replace('/"type":\s*"url"/', '"type":"removedPlugin"', $content))], ['elementId' => $invalidId]);
        $owners = Entry::find()->id([$validId, $invalidId])->fixedOrder()->all();

        self::assertSame($target->id, $this->link($owners[0])->getElement()?->id);

        $this->expectException(InvalidArgumentException::class);
        $owners[1]->getFieldValue('linkField');
    }

    public function testLinksSkippedByTheirBatchStillResolve(): void
    {
        $target = $this->createEntry();
        $ids = $this->createLinkOwners([$this->entryLink($target), $this->entryLink($target)]);
        $skipPlans = function (EagerLoadElementsEvent $event): void {
            $event->with = [];
        };
        Craft::$app->getElements()->on(Elements::EVENT_BEFORE_EAGER_LOAD_ELEMENTS, $skipPlans);

        try {
            $owners = Entry::find()->id($ids)->fixedOrder()->all();

            self::assertSame($target->id, $this->link($owners[0])->getElement()?->id);
        } finally {
            Craft::$app->getElements()->off(Elements::EVENT_BEFORE_EAGER_LOAD_ELEMENTS, $skipPlans);
        }
    }

    public function testFetchedElementsAreKeptApartPerLinkType(): void
    {
        $target = $this->createEntry();
        $ids = $this->createLinkOwners([$this->entryLink($target), $this->entryLink($target)]);
        Entry::find()->id($ids)->with(['linkField'])->all();

        self::assertNull((new SlugScopedEntryLinkType())->element($this->entryLink($target)['value']));
    }

    public function testExpandedExportsDontEagerLoadLinkedElements(): void
    {
        $target = $this->createEntry();
        $ids = $this->createLinkOwners([$this->entryLink($target), ['type' => 'url', 'value' => 'https://example.com']]);
        $handles = [];
        $collectHandles = function (EagerLoadElementsEvent $event) use (&$handles): void {
            array_push($handles, ...array_map(fn (EagerLoadPlan $plan): ?string => $plan->handle, $event->with));
        };
        Craft::$app->getElements()->on(Elements::EVENT_BEFORE_EAGER_LOAD_ELEMENTS, $collectHandles);

        try {
            $data = (new Expanded())->export(Entry::find()->id($ids)->fixedOrder());
        } finally {
            Craft::$app->getElements()->off(Elements::EVENT_BEFORE_EAGER_LOAD_ELEMENTS, $collectHandles);
        }

        self::assertNotContains('linkField', $handles);
        self::assertSame(
            [$this->entryLink($target)['value'], 'https://example.com'],
            array_map(fn (array $row) => $row['linkField']['value'], $data),
        );
    }

    /**
     * Runs a test with a section whose two entry types each have a different Link field under the `linkField` handle.
     *
     * @param callable(Section,EntryType,EntryType):void $test
     */
    private function withLinkFieldsSharingAHandle(callable $test): void
    {
        $fieldsService = Craft::$app->getFields();
        $otherField = new Link(['name' => 'Other Link', 'handle' => 'otherLinkField', 'types' => ['entry', 'url']]);
        self::assertTrue($fieldsService->saveField($otherField));
        $typeA = $this->entryTypeWithField('linksA', $fieldsService->getFieldByHandle('linkField'), 'linkField');
        $typeB = $this->entryTypeWithField('linksB', $otherField, 'linkField');
        $section = $this->createSection('links', [$typeA, $typeB]);

        try {
            $test($section, $typeA, $typeB);
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
            Craft::$app->getEntries()->deleteEntryType($typeA);
            Craft::$app->getEntries()->deleteEntryType($typeB);
            $fieldsService->deleteField($otherField);
        }
    }

    private function entryTypeWithField(string $handle, FieldInterface $field, string $fieldHandle): EntryType
    {
        $layout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($layout);
        $tab->setElements([new CustomField($field, ['handle' => $fieldHandle])]);
        $layout->setTabs([$tab]);
        $entryType = new EntryType(['name' => $handle, 'handle' => $handle]);
        $entryType->setFieldLayout($layout);
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($entryType));

        return $entryType;
    }

    /**
     * @param EntryType[] $entryTypes
     * @param int[]|null $siteIds
     */
    private function createSection(string $handle, array $entryTypes, ?array $siteIds = null): Section
    {
        $section = new Section([
            'name' => $handle,
            'handle' => $handle,
            'type' => Section::TYPE_CHANNEL,
        ]);
        $section->setEntryTypes($entryTypes);
        $section->setSiteSettings(array_map(fn (int $siteId): \craft\models\Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => false,
        ]), $siteIds ?? [Craft::$app->getSites()->getPrimarySite()->id]));
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        return $section;
    }

    private function createOwner(Section $section, EntryType $entryType, string $fieldHandle, mixed $value): Entry
    {
        $owner = new Entry([
            'sectionId' => $section->id,
            'typeId' => $entryType->id,
            'title' => StringHelper::randomString(),
        ]);
        $owner->setFieldValue($fieldHandle, $value);
        self::assertTrue(Craft::$app->getElements()->saveElement($owner, false));

        return $owner;
    }

    private function createEntry(array $attributes = []): Entry
    {
        $entry = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => StringHelper::randomString(),
            ...$attributes,
        ]);
        Craft::$app->getElements()->saveElement($entry, false);

        return $entry;
    }

    /**
     * @param array[] $values
     * @return int[]
     */
    private function createLinkOwners(array $values): array
    {
        $ids = array_map(function (array $value): ?int {
            $owner = new Entry([
                'sectionId' => 1000,
                'typeId' => 1000,
                'title' => StringHelper::randomString(),
            ]);
            $owner->setFieldValue('linkField', $value);
            Craft::$app->getElements()->saveElement($owner, false);

            return $owner->id;
        }, $values);

        $this->forgetFetchedElements();

        return $ids;
    }

    private function forgetFetchedElements(): void
    {
        (new ReflectionProperty(BaseElementLinkType::class, 'fetchedElements'))->setValue(null, []);
    }

    private function link(Entry $owner): LinkData
    {
        $link = $owner->getFieldValue('linkField');
        self::assertInstanceOf(LinkData::class, $link);

        return $link;
    }

    private function entryLink(Entry $target): array
    {
        return ['type' => 'entry', 'value' => "{entry:$target->id@$target->siteId:url}"];
    }
}

class NotedLinkData extends LinkData
{
    private string $note = '';

    public function setNote(string $note): void
    {
        $this->note = $note;
    }

    public function note(): string
    {
        return $this->note;
    }
}

class SlugScopedEntryLinkType extends EntryLinkType
{
    public static function id(): string
    {
        return 'slugScopedEntry';
    }

    public function elementQuery(?string $value): ?ElementQueryInterface
    {
        return parent::elementQuery($value)?->slug('not-a-target');
    }
}

class SkippingEntries extends Entries
{
    public function getEagerLoadingMap(array $sourceElements): array|null|false
    {
        return null;
    }
}
