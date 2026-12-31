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
use craft\controllers\ElementIndexesController;
use craft\db\Table;
use craft\elements\conditions\entries\AuthorConditionRule;
use craft\elements\conditions\entries\EntryCondition;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\DefineSourceSortOptionsEvent;
use craft\events\DefineSourceTableAttributesEvent;
use craft\events\RegisterElementFieldLayoutsEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\services\ElementSources;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use DateTime;
use DOMDocument;
use DOMElement;
use DOMXPath;
use yii\base\Event;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Unit tests for ElementIndexesController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.5
 */
class ElementIndexesControllerTest extends TestCase
{
    private ?string $originalRequestMethod = null;
    private array $sections = [];

    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
        ];
    }

    public function testSaveElements(): void
    {
        $entry = $this->entry('Theories of life');

        $response = $this->saveElements([
            "element-$entry->id" => ['title' => 'Changed'],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame('Changed', $this->entry('Changed')->title);
    }

    public function testTrashedRowsHaveNoInlineInputs(): void
    {
        Craft::$app->getRequest()->setIsCpRequest(true);
        $entry = $this->entry('Theories of life');
        $table = fn (bool $trashed): string => Entry::indexHtml(
            Entry::find()->id($entry->id)->status(null)->trashed($trashed),
            [],
            ['mode' => 'table', 'tableColumns' => ['slug'], 'inlineEditing' => true, 'nestedInputNamespace' => 'inline'],
            '*', 'embedded-index', true, true, false,
        );

        $name = "inline[element-$entry->id][slug]";
        self::assertStringContainsString($name, $table(false));
        self::assertTrue(Craft::$app->getElements()->deleteElement($entry));
        $html = $table(true);
        self::assertStringContainsString($entry->title, $html);
        self::assertStringNotContainsString($name, $html);
    }

    /**
     * @see https://github.com/craftcms/cms/issues/22442
     */
    public function testInlineEditsAreSavedToProvisionalDraft(): void
    {
        [$entry, $summary, $text] = $this->entryWithTexts('Live summary', 'Live text');
        $draft = $this->provisionalDraft($entry, [$summary => 'Unfinished summary']);
        $this->saveFieldValues($entry, [$text => 'Newer text']);

        // Both the unsaved changes and the latest live values are shown, whether the index is being edited or not
        $html = $this->tableHtml($entry, ['slug', $summary, $text], false);
        self::assertStringContainsString('Unfinished summary', $html);
        self::assertStringContainsString('Newer text', $html);

        $html = $this->tableHtml($entry, ['slug', $summary, $text], true);
        self::assertStringContainsString(sprintf('data-id="%s"', $entry->id), $html);
        self::assertStringContainsString(sprintf('data-input-id="%s"', $draft->id), $html);
        $data = $this->inputValues($html);
        self::assertSame(["element-$draft->id"], array_keys($data));
        self::assertSame([$summary => 'Unfinished summary', $text => 'Newer text'], $data["element-$draft->id"]['fields']);

        // The live entry gets changed once more before the inline edit is saved.
        // (Merge dates only have seconds, so pretend that the last merge was a while ago.)
        Db::update(Table::ELEMENTS, ['dateLastMerged' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $draft->id]);
        $this->saveFieldValues($entry, [$text => 'Newest text']);
        $data["element-$draft->id"]['slug'] = 'new-slug';
        $response = $this->saveElements($data);
        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));

        $live = Entry::find()->id($entry->id)->one();
        self::assertSame($entry->slug, $live->slug);
        self::assertSame('Live summary', $live->getFieldValue($summary));
        self::assertSame('Newest text', $live->getFieldValue($text));

        $draft = Entry::find()->draftOf($entry)->provisionalDrafts()->status(null)->one();
        self::assertSame('new-slug', $draft->slug);
        self::assertSame('Unfinished summary', $draft->getFieldValue($summary));
        // The other field was posted too, but it wasn’t changed
        self::assertSame([$summary], $draft->getModifiedFields());

        Craft::$app->getDrafts()->applyDraft($draft);
        $live = Entry::find()->id($entry->id)->one();
        self::assertSame('new-slug', $live->slug);
        self::assertSame('Unfinished summary', $live->getFieldValue($summary));
        self::assertSame('Newest text', $live->getFieldValue($text));
    }

    public function testInlineEditingIgnoresOtherUsersProvisionalDrafts(): void
    {
        [$entry, $summary] = $this->entryWithTexts('Live summary', 'Live text');
        $user = new User(['username' => 'colleague', 'email' => 'colleague@example.com']);
        self::assertTrue(Craft::$app->getElements()->saveElement($user), json_encode($user->getErrors()));
        $this->provisionalDraft($entry, [$summary => 'Unfinished summary'], $user);

        $data = $this->inputValues($this->tableHtml($entry, [$summary], true));
        self::assertSame(["element-$entry->id" => ['fields' => [$summary => 'Live summary']]], $data);
    }

    public function testSaveElementsWithInvalidProvisionalDraft(): void
    {
        [$entry, $summary] = $this->entryWithTexts('Live summary', 'Live text');
        $draft = $this->provisionalDraft($entry, [$summary => 'Unfinished summary']);

        $response = $this->saveElements(["element-$draft->id" => ['title' => str_repeat('a', 256)]]);

        // Table rows are identified by the canonical ID
        self::assertSame([$entry->id], array_keys($response->data['errors']));
        self::assertArrayHasKey('title', $response->data['errors'][$entry->id]);
    }

    #[DataProvider('forgedIdDataProvider')]
    public function testSaveElementsWithForgedId(string $attribute): void
    {
        $entry = $this->entry('Theories of life');
        $target = $this->entry('With URL 1');
        $value = $attribute === 'uid' ? $target->uid : $target->id;

        try {
            $this->saveElements([
                "element-$entry->id" => [
                    $attribute => $value,
                    'title' => 'Changed',
                ],
            ]);
            self::fail('Posting an element ID wasn’t rejected.');
        } catch (BadRequestHttpException $e) {
            self::assertSame('Changing an element’s ID is not allowed.', $e->getMessage());
        }

        // Neither entry was changed
        self::assertInstanceOf(Entry::class, $this->entry('Theories of life'));
        self::assertInstanceOf(Entry::class, $this->entry('With URL 1'));
        self::assertNull($this->entry('Changed'));
    }

    public static function forgedIdDataProvider(): array
    {
        return [
            'id' => ['id'],
            'uid' => ['uid'],
            'canonicalId' => ['canonicalId'],
        ];
    }

    public function testAllEntriesOffersOnlyTheFieldsOfEditableSections(): void
    {
        // Both sections' layouts have the same instance of a shared field, which makes one column
        $sharedField = new PlainText(['name' => 'Shared', 'handle' => 'sharedField']);
        self::assertTrue(Craft::$app->getFields()->saveField($sharedField), json_encode($sharedField->getErrors()));
        // Only Heading's layout has this instance of it, which makes a column of its own
        $heading = $this->sectionWithField('Heading', $sharedField, new CustomField($sharedField, ['uid' => StringHelper::UUID(), 'handle' => 'privateText', 'label' => 'Private text']));
        $summary = $this->sectionWithField('Summary', $sharedField);
        // An entry type without a layout, which shouldn't take plugin layouts with it
        $empty = $this->sectionWithField('Empty', $sharedField);
        Db::update(Table::ENTRYTYPES, ['fieldLayoutId' => null], ['id' => $empty['entryType']->id]);
        Craft::$app->getEntries()->refreshEntryTypes();
        $pluginField = new PlainText(['name' => 'Plugin', 'handle' => 'pluginField']);
        self::assertTrue(Craft::$app->getFields()->saveField($pluginField), json_encode($pluginField->getErrors()));
        $listenerField = new PlainText(['name' => 'Listener', 'handle' => 'listenerField']);
        self::assertTrue(Craft::$app->getFields()->saveField($listenerField), json_encode($listenerField->getErrors()));
        $pluginLayout = $this->fieldLayout(new CustomField($pluginField, ['uid' => StringHelper::UUID()]));
        $sourceConfigPath = 'elementSources.' . Entry::class;
        $elementSources = Craft::$app->getElementSources();
        $request = Craft::$app->getRequest();
        $isConsoleRequest = $request->getIsConsoleRequest();

        try {
            $user = new User([
                'username' => 'postsEditor',
                'email' => 'posts-editor@example.com',
            ]);
            self::assertTrue(Craft::$app->getElements()->saveElement($user), json_encode($user->getErrors()));
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
                'accessCp',
                "viewEntries:{$summary['section']->uid}",
            ]);
            Craft::$app->getUser()->setIdentity($user);
            // Sources are memoized for the user who first asked for them
            Element::forgetSources();
            Craft::$app->set('elementSources', new ElementSources());

            // A plugin adds a layout to All entries, and a column it makes a default
            Event::on(Entry::class, Element::EVENT_REGISTER_FIELD_LAYOUTS, function (RegisterElementFieldLayoutsEvent $event) use ($pluginLayout): void {
                if ($event->source === '*') {
                    $event->fieldLayouts[] = $pluginLayout;
                }
            });
            Craft::$app->getElementSources()->on(ElementSources::EVENT_DEFINE_SOURCE_TABLE_ATTRIBUTES, function (DefineSourceTableAttributesEvent $event) use ($listenerField): void {
                $event->attributes['pluginColumn'] = ['label' => 'Plugin column'];
                $event->attributes["field:$listenerField->uid"] = ['label' => 'Listener'];
            });
            // Its column and sort option for a field that's in no layout stay too
            Craft::$app->getElementSources()->on(ElementSources::EVENT_DEFINE_SOURCE_SORT_OPTIONS, function (DefineSourceSortOptionsEvent $event) use ($listenerField): void {
                $event->sortOptions[] = ['label' => 'Listener', 'orderBy' => 'elements.id', 'attribute' => "field:$listenerField->uid"];
            });
            Craft::$app->getProjectConfig()->set($sourceConfigPath, [
                [
                    'type' => ElementSources::TYPE_NATIVE,
                    'key' => '*',
                    'tableAttributes' => ['pluginColumn', "field:{$summary['field']->uid}", "field:{$heading['field']->uid}"],
                ],
            ]);

            // Console requests can edit every section
            $request->setIsConsoleRequest(false);
            $request->setIsCpRequest(true);
            $request->setBodyParams([
                'elementType' => Entry::class,
                'context' => 'index',
                'source' => '*',
            ]);
            $request->getHeaders()->set('Accept', 'application/json');

            $controller = new ElementIndexesController('element-indexes', Craft::$app);
            self::assertTrue($controller->beforeAction($controller->createAction('source-attribute-info')));
            $data = $controller->actionSourceAttributeInfo()->data;

            $labels = function (array $options): array {
                $labels = array_values(array_unique(array_intersect(array_column($options, 'label'), ['Summary', 'Heading', 'Plugin', 'Shared text', 'Private text', 'Listener'])));
                sort($labels);
                return $labels;
            };
            self::assertSame(['Listener', 'Plugin', 'Shared text', 'Summary'], $labels($data['sortOptions']));
            self::assertSame(['Listener', 'Plugin', 'Shared text', 'Summary'], $labels($data['tableColumns']));
            self::assertSame(['pluginColumn', "field:{$summary['field']->uid}"], $data['defaultTableColumns']);

            // Sort options aren't grouped like columns, so only the listed section's instance of the shared field has one
            $summaryInstance = ArrayHelper::firstWhere($summary['entryType']->getFieldLayout()->getCustomFieldElements(), 'handle', 'sharedText');
            $instanceSortOptions = array_values(array_filter(array_column($data['sortOptions'], 'attr'), fn (string $attribute): bool => str_starts_with($attribute, 'fieldInstance:')));
            self::assertSame(["fieldInstance:$summaryInstance->uid"], $instanceSortOptions);

            // The element listing resolves the shared column by the ID the source's full layouts give it
            $sharedColumns = array_values(array_filter(array_column($data['tableColumns'], 'attr'), fn (string $attribute): bool => str_starts_with($attribute, 'fieldInstance:')));
            self::assertCount(1, $sharedColumns);
            $renderedColumns = array_column(Craft::$app->getElementSources()->getTableAttributes(Entry::class, '*', $sharedColumns), 0);
            self::assertContains($sharedColumns[0], $renderedColumns);
        } finally {
            Event::off(Entry::class, Element::EVENT_REGISTER_FIELD_LAYOUTS);
            Craft::$app->getProjectConfig()->remove($sourceConfigPath);
            Craft::$app->getFields()->deleteField($pluginField);
            Craft::$app->getFields()->deleteField($listenerField);
            Craft::$app->getFields()->deleteField($sharedField);
            $request->setIsConsoleRequest($isConsoleRequest);
            Element::forgetSources();
            Craft::$app->set('elementSources', $elementSources);
            if (isset($user->id)) {
                Craft::$app->getElements()->deleteElement($user, true);
            }
            foreach ([$summary, $heading, $empty] as $config) {
                Craft::$app->getEntries()->deleteSection($config['section']);
                Craft::$app->getEntries()->deleteEntryType($config['entryType']);
                Craft::$app->getFields()->deleteField($config['field']);
            }
        }
    }

    public function testConditionReferenceElementMustBeViewable(): void
    {
        $reference = $this->entry('Theories of life');

        // A control panel user without permission to view the entry
        $user = new User([
            'username' => 'cp-only',
            'email' => 'cp-only@crafttest.com',
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user), (string)json_encode($user->getErrors()));
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp']);
        Craft::$app->getUser()->setIdentity($user);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams([
            'elementType' => Entry::class,
            'referenceElementId' => $reference->id,
            'condition' => Craft::$app->getSecurity()->hashData(Json::encode([
                'class' => EntryCondition::class,
                'conditionRules' => [
                    [
                        'class' => AuthorConditionRule::class,
                        'operator' => 'in',
                        'elementIds' => '{{ object.authorId }}',
                    ],
                ],
            ])),
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new ElementIndexesController('element-indexes', Craft::$app);
        $controller->enableCsrfValidation = false;

        $this->expectException(ForbiddenHttpException::class);
        $this->expectExceptionMessage('User not authorized to view the reference element.');
        $controller->beforeAction($controller->createAction('get-elements'));
    }

    public function testUnsignedFilterTemplateIsRejected(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams([
            'elementType' => Entry::class,
            'source' => '*',
            'filterConfig' => [
                'class' => EntryCondition::class,
                'conditionRules' => [
                    [
                        'class' => AuthorConditionRule::class,
                        'operator' => 'in',
                        'elementIds' => '{{ currentUser.id }}',
                    ],
                ],
            ],
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new ElementIndexesController('element-indexes', Craft::$app);
        $controller->enableCsrfValidation = false;

        // Filter conditions come from the request, so their element IDs must not be evaluated as templates
        $this->expectException(BadRequestHttpException::class);
        $controller->beforeAction($controller->createAction('get-elements'));
    }

    protected function _before(): void
    {
        parent::_before();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
    }

    protected function _after(): void
    {
        foreach ($this->sections as $config) {
            Craft::$app->getEntries()->deleteSection($config['section']);
            Craft::$app->getEntries()->deleteEntryType($config['entryType']);
            Craft::$app->getFields()->deleteField($config['field']);
            Craft::$app->getFields()->deleteField($config['sharedField']);
        }
        $this->sections = [];
        Craft::$app->getUser()->logout(false);
        Craft::$app->getRequest()->setIsCpRequest(null);
        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }
        parent::_after();
    }

    private function entry(string $title): ?Entry
    {
        return Entry::find()->title($title)->status(null)->one();
    }

    private function saveElements(array $data): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams([
            'elementType' => Entry::class,
            'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
            'namespace' => 'ns',
            'ns' => $data,
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new ElementIndexesController('element-indexes', Craft::$app);
        $controller->enableCsrfValidation = false;
        self::assertTrue($controller->beforeAction($controller->createAction('save-elements')));
        return $controller->actionSaveElements();
    }

    /**
     * Saves an entry with two Plain Text fields.
     *
     * @return array{Entry, string, string} The entry and the fields’ handles
     */
    private function entryWithTexts(string $summary, string $text): array
    {
        $sharedField = new PlainText(['name' => 'Shared', 'handle' => 'sharedField']);
        self::assertTrue(Craft::$app->getFields()->saveField($sharedField), json_encode($sharedField->getErrors()));
        $config = $this->sectionWithField('Summary', $sharedField);
        $this->sections[] = [...$config, 'sharedField' => $sharedField];

        $entry = new Entry([
            'sectionId' => $config['section']->id,
            'typeId' => $config['entryType']->id,
            'title' => 'Entry with texts',
        ]);
        $entry->setFieldValues(['summaryField' => $summary, 'sharedText' => $text]);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));

        return [$entry, 'summaryField', 'sharedText'];
    }

    private function saveFieldValues(Entry $entry, array $values): void
    {
        $entry = Entry::find()->id($entry->id)->one();
        $entry->setFieldValues($values);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
    }

    private function provisionalDraft(Entry $entry, array $values, ?User $creator = null): Entry
    {
        $creatorId = $creator->id ?? Craft::$app->getUser()->getId();
        $draft = Craft::$app->getDrafts()->createDraft($entry, $creatorId, provisional: true);
        $draft->setFieldValues($values);
        self::assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
        return $draft;
    }

    /**
     * Returns the element index table for an entry.
     *
     * @param string[] $columns Attribute names or field handles
     */
    private function tableHtml(Entry $entry, array $columns, bool $inlineEditing): string
    {
        Craft::$app->getRequest()->setIsCpRequest(true);
        $fieldLayout = $entry->getFieldLayout();
        $tableColumns = array_map(function (string $column) use ($fieldLayout): string {
            $field = $fieldLayout->getFieldByHandle($column);
            return match (true) {
                $field === null => $column,
                isset($field->layoutElement->handle) => "fieldInstance:{$field->layoutElement->uid}",
                default => "field:$field->uid",
            };
        }, $columns);

        return Entry::indexHtml(
            Entry::find()->id($entry->id)->status(null),
            [],
            ['mode' => 'table', 'tableColumns' => $tableColumns, 'inlineEditing' => $inlineEditing, 'nestedInputNamespace' => 'ns'],
            '*', 'index', true, true, false,
        );
    }

    /**
     * Returns the values that would be posted for a table’s inputs.
     */
    private function inputValues(string $html): array
    {
        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $params = [];
        foreach ((new DOMXPath($dom))->query('//input[@name]|//textarea[@name]') as $input) {
            /** @var DOMElement $input */
            $value = $input->nodeName === 'textarea' ? $input->textContent : $input->getAttribute('value');
            $params[] = urlencode($input->getAttribute('name')) . '=' . urlencode($value);
        }
        parse_str(implode('&', $params), $values);
        return $values['ns'] ?? [];
    }

    /**
     * Saves a section whose only entry type has a Plain Text field with the given name.
     *
     * @return array{field: PlainText, entryType: EntryType, section: Section}
     */
    private function sectionWithField(string $name, PlainText $sharedField, CustomField ...$extraLayoutElements): array
    {
        $handle = lcfirst($name);
        $field = new PlainText(['name' => $name, 'handle' => "{$handle}Field"]);
        self::assertTrue(Craft::$app->getFields()->saveField($field), json_encode($field->getErrors()));

        $entryType = new EntryType(['name' => $name, 'handle' => "{$handle}EntryType"]);
        $entryType->setFieldLayout($this->fieldLayout(
            new CustomField($field, ['uid' => StringHelper::UUID()]),
            new CustomField($sharedField, ['uid' => StringHelper::UUID(), 'handle' => 'sharedText', 'label' => 'Shared text']),
            ...$extraLayoutElements,
        ));
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), json_encode($entryType->getErrors()));

        $section = new Section(['name' => $name, 'handle' => "{$handle}Section", 'type' => Section::TYPE_CHANNEL]);
        $section->setEntryTypes([$entryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'hasUrls' => false,
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section), json_encode($section->getErrors()));

        return ['field' => $field, 'entryType' => $entryType, 'section' => $section];
    }

    private function fieldLayout(CustomField ...$layoutElements): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements($layoutElements);
        $fieldLayout->setTabs([$tab]);

        return $fieldLayout;
    }
}
