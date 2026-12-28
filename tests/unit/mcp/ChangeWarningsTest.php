<?php

namespace crafttests\unit\mcp;

use Craft;
use craft\base\ElementInterface;
use craft\elements\conditions\entries\EntryCondition;
use craft\elements\conditions\entries\SectionConditionRule;
use craft\elements\conditions\users\GroupConditionRule;
use craft\elements\conditions\users\UserCondition;
use craft\elements\deletionblockers\DeletionBlockerInterface;
use craft\elements\deletionblockers\ReplaceableDeletionBlockerInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\DefineDeletionBlockersEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\conditions\TextFieldConditionRule;
use craft\fields\Entries as EntriesField;
use craft\fields\PlainText;
use craft\mcp\ServerFactory;
use craft\models\EntryType;
use craft\models\ImageTransform;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\UserGroup;
use craft\queue\BaseJob;
use craft\queue\QueueInterface;
use craft\services\DeletionBlockers;
use craft\test\TestCase;
use Mcp\Server\Transport\StdioTransport;
use yii\base\BaseObject;
use yii\base\Event;

/** Deletes and field layout changes say what they’ll affect, such as entries that relate to an element or conditions left naming something that’s gone. */
class ChangeWarningsTest extends TestCase
{
    private PlainText $summary;
    private PlainText $notes;
    private EntryType $article;
    private EntryType $page;

    protected function _before(): void
    {
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        $this->summary = new PlainText(['name' => 'Warning Summary', 'handle' => 'warningSummary']);
        $this->notes = new PlainText(['name' => 'Warning Notes', 'handle' => 'warningNotes']);
        Craft::$app->getFields()->saveField($this->summary);
        Craft::$app->getFields()->saveField($this->notes);

        foreach (['article' => 'Warning Article', 'page' => 'Warning Page'] as $property => $name) {
            $entryType = new EntryType(['name' => $name, 'handle' => 'warning' . ucfirst($property)]);
            $entryType->setFieldLayout(Craft::$app->getFields()->createLayout(['type' => Entry::class, 'tabs' => [
                ['name' => 'Content', 'elements' => [
                    ['type' => CustomField::class, 'fieldUid' => $this->summary->uid],
                    ['type' => CustomField::class, 'fieldUid' => $this->notes->uid],
                ]],
            ]]));
            self::assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), json_encode($entryType->getErrors()));
            $this->$property = $entryType;
        }
    }

    protected function _after(): void
    {
        foreach ([$this->article, $this->page] as $entryType) {
            Craft::$app->getEntries()->deleteEntryType($entryType);
        }
        Craft::$app->getFields()->deleteField($this->summary);
        Craft::$app->getFields()->deleteField($this->notes);
        Craft::$app->getUser()->setIdentity(null);
    }

    public function testDeletesWaitForTheirBlockersToBeAcknowledged(): void
    {
        $group = new UserGroup(['name' => 'Warning Group', 'handle' => 'warningGroup']);
        $unused = new UserGroup(['name' => 'Warning Unused', 'handle' => 'warningUnused']);
        foreach ([$group, $unused] as $userGroup) {
            self::assertTrue(Craft::$app->getUserGroups()->saveGroup($userGroup), json_encode($userGroup->getErrors()));
        }

        // Only the group can see the Article layout's Notes field
        $this->article->setFieldLayout(Craft::$app->getFields()->createLayout(['type' => Entry::class, 'tabs' => [
            ['name' => 'Content', 'elements' => [
                ['type' => CustomField::class, 'fieldUid' => $this->summary->uid],
                ['type' => CustomField::class, 'fieldUid' => $this->notes->uid, 'userCondition' => [
                    'class' => UserCondition::class,
                    'conditionRules' => [['class' => GroupConditionRule::class, 'operator' => 'in', 'values' => [$group->uid]]],
                ]],
            ]],
        ]]));
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($this->article), json_encode($this->article->getErrors()));

        $section = new Section([
            'name' => 'Warning Blog',
            'handle' => 'warningBlog',
            'type' => Section::TYPE_CHANNEL,
            'siteSettings' => [new Section_SiteSettings(['siteId' => Craft::$app->getSites()->getPrimarySite()->id, 'hasUrls' => false])],
        ]);
        $section->setEntryTypes([$this->page]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section), json_encode($section->getErrors()));

        $entry = new Entry(['sectionId' => $section->id, 'typeId' => $this->page->id, 'title' => 'Warning Entry']);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));

        $relatedFields = [];
        $relationField = function (string $handle) use ($section, &$relatedFields): EntriesField {
            $field = $relatedFields[] = new EntriesField(['name' => $handle, 'handle' => $handle, 'sources' => ['singles']]);
            $field->setSelectionCondition(['class' => EntryCondition::class, 'conditionRules' => [
                ['class' => SectionConditionRule::class, 'operator' => 'in', 'values' => [$section->uid]],
            ]]);
            self::assertTrue(Craft::$app->getFields()->saveField($field), json_encode($field->getErrors()));
            return $field;
        };
        $related = $relationField('warningRelated');
        $selectionItem = fn (EntriesField $field): array => [
            'label' => $field->name,
            'description' => 'The field’s selection condition will no longer limit entries to Warning Blog.',
            'fix' => ['tool' => 'configuration_update', 'type' => 'fields', 'identifier' => ['uid' => $field->uid]],
        ];
        $delete = fn (string $type, string $handle, ?string $acknowledgement = null): array => $this->structured('configuration_delete', array_filter([
            'type' => $type,
            'identifier' => ['handle' => $handle],
            'acknowledgement' => $acknowledgement,
        ]));

        try {
            // Nothing is deleted until the blockers are acknowledged
            $refused = $delete('user-groups', 'warningGroup');
            self::assertSame([[
                'key' => 'conditions',
                'summary' => '1 condition refers to it.',
                'items' => [[
                    'label' => 'Warning Article › Content › Warning Notes',
                    'description' => 'The field will be hidden from everyone, including admins, because its current user condition only allows Warning Group.',
                    'fix' => ['tool' => 'configuration_update', 'type' => 'entry-types', 'identifier' => ['uid' => $this->article->uid]],
                ]],
            ]], $refused['blockers']);
            self::assertFalse($refused['deleted']);
            self::assertNotNull(Craft::$app->getUserGroups()->getGroupByHandle('warningGroup'));
            self::assertFalse($delete('user-groups', 'warningGroup', 'made-up')['deleted']);
            self::assertSame(['type' => 'user-groups', 'deleted' => true], $delete('user-groups', 'warningGroup', $refused['acknowledgement']));

            // Every blocker the control panel shows is listed, not just conditions
            $refused = $delete('sections', 'warningBlog');
            self::assertSame([
                [
                    'key' => 'elements',
                    'summary' => 'The section contains 1 entry.',
                    'items' => [['label' => 'Entries', 'count' => 1, 'description' => 'The section contains 1 entry.']],
                ],
                ['key' => 'conditions', 'summary' => '1 condition refers to it.', 'items' => [$selectionItem($related)]],
            ], $refused['blockers']);

            // An acknowledgement only covers the blockers it was returned with
            $other = $relationField('warningOtherRelated');
            $changed = $delete('sections', 'warningBlog', $refused['acknowledgement']);
            self::assertFalse($changed['deleted']);
            self::assertEqualsCanonicalizing([$selectionItem($related), $selectionItem($other)], $changed['blockers'][1]['items']);
            self::assertSame(['type' => 'sections', 'deleted' => true], $delete('sections', 'warningBlog', $changed['acknowledgement']));

            self::assertSame(['type' => 'user-groups', 'deleted' => true], $delete('user-groups', 'warningUnused'));
        } finally {
            foreach ($relatedFields as $field) {
                Craft::$app->getFields()->deleteField($field);
            }
            if ($section = Craft::$app->getEntries()->getSectionByHandle('warningBlog')) {
                Craft::$app->getEntries()->deleteSection($section);
            }
            foreach (['warningGroup', 'warningUnused'] as $handle) {
                if ($userGroup = Craft::$app->getUserGroups()->getGroupByHandle($handle)) {
                    Craft::$app->getUserGroups()->deleteGroup($userGroup);
                }
            }
        }
    }

    public function testElementDeletesWaitForTheirBlockersToBeAcknowledged(): void
    {
        $links = new EntriesField(['name' => 'Warning Links', 'handle' => 'warningLinks', 'sources' => '*']);
        self::assertTrue(Craft::$app->getFields()->saveField($links), json_encode($links->getErrors()));
        $this->page->setFieldLayout(Craft::$app->getFields()->createLayout(['type' => Entry::class, 'tabs' => [
            ['name' => 'Content', 'elements' => [['type' => CustomField::class, 'fieldUid' => $links->uid]]],
        ]]));
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($this->page), json_encode($this->page->getErrors()));

        $section = new Section([
            'name' => 'Warning Posts',
            'handle' => 'warningPosts',
            'type' => Section::TYPE_CHANNEL,
            'siteSettings' => [new Section_SiteSettings(['siteId' => Craft::$app->getSites()->getPrimarySite()->id, 'hasUrls' => false])],
        ]);
        $section->setEntryTypes([$this->page]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section), json_encode($section->getErrors()));

        $author = new User(['username' => 'warningAuthor', 'email' => 'warning-author@example.com']);
        self::assertTrue(Craft::$app->getElements()->saveElement($author), json_encode($author->getErrors()));
        $admin = User::find()->admin()->one();

        $entry = function (string $title, array $attributes = []) use ($section): Entry {
            $entry = new Entry(['sectionId' => $section->id, 'typeId' => $this->page->id, 'title' => $title, ...$attributes]);
            self::assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
            return $entry;
        };
        $target = $entry('Warning Target');
        $replaced = $entry('Warning Replaced');
        $replacement = $entry('Warning Replacement');
        $source = $entry('Warning Source');
        $source->setFieldValue('warningLinks', [$target->id, $replaced->id]);
        self::assertTrue(Craft::$app->getElements()->saveElement($source), json_encode($source->getErrors()));
        $authored = $entry('Warning Authored', ['authorId' => $author->id]);

        try {
            // Entries that relate to an entry block its deletion until acknowledged
            $refused = $this->structured('elements_delete', ['type' => 'entries', 'id' => $target->id]);
            self::assertSame([['summary' => 'The entry is related by 1 other entry.', 'replaceable' => true]], $refused['blockers']);
            self::assertFalse($refused['deleted']);
            self::assertNotNull(Entry::find()->id($target->id)->status(null)->one());
            self::assertSame(['deleted' => true], $this->structured('elements_delete', ['type' => 'entries', 'id' => $target->id, 'acknowledgement' => $refused['acknowledgement']]));

            // Replacing the relations takes care of them, as the control panel’s “Replace relations” action does
            self::assertTrue($this->callTool('elements_delete', ['type' => 'entries', 'id' => $replaced->id, 'replaceRelationsWith' => $replaced->id])['isError'] ?? false);
            self::assertSame(['deleted' => true], $this->structured('elements_delete', ['type' => 'entries', 'id' => $replaced->id, 'replaceRelationsWith' => $replacement->id]));
            $queue = Craft::$app->getQueue();
            self::assertInstanceOf(QueueInterface::class, $queue);
            $queue->run();
            self::assertSame([$replacement->id], Entry::find()->id($source->id)->status(null)->one()->getFieldValue('warningLinks')->status(null)->ids());

            // Hard deletes remove the relations before the queued job could replace them
            $hard = $entry('Warning Hard');
            self::assertTrue($this->callTool('elements_delete', ['type' => 'entries', 'id' => $hard->id, 'hardDelete' => true, 'replaceRelationsWith' => $replacement->id])['isError'] ?? false);
            self::assertNotNull(Entry::find()->id($hard->id)->one());

            // As in the control panel, the replacement must be an element the user can edit
            $editor = new User(['username' => 'warningEditor', 'email' => 'warning-editor@example.com']);
            self::assertTrue(Craft::$app->getElements()->saveElement($editor), json_encode($editor->getErrors()));
            Craft::$app->getUserPermissions()->saveUserPermissions($editor->id, ['accessCp', ...array_map(fn ($permission): string => "$permission:$section->uid", ['viewEntries', 'viewPeerEntries', 'saveEntries', 'deleteEntries'])]);
            $own = $entry('Warning Own', ['authorId' => $editor->id]);
            $ownReplacement = $entry('Warning Own Replacement', ['authorId' => $editor->id]);
            Craft::$app->getUser()->setIdentity($editor);
            self::assertTrue($this->callTool('elements_delete', ['type' => 'entries', 'id' => $own->id, 'replaceRelationsWith' => $replacement->id])['isError'] ?? false);
            self::assertSame(['deleted' => true], $this->structured('elements_delete', ['type' => 'entries', 'id' => $own->id, 'replaceRelationsWith' => $ownReplacement->id]));
            Craft::$app->getUser()->setIdentity($admin);

            // So do the entries a user authors, unless they're transferred to another user
            $refused = $this->structured('elements_delete', ['type' => 'users', 'id' => $author->id]);
            self::assertSame('1 entry has the user assigned as an author.', $refused['blockers'][0]['summary']);
            self::assertSame(['deleted' => true], $this->structured('elements_delete', ['type' => 'users', 'id' => $author->id, 'transferContentTo' => $admin->id]));
            self::assertSame([$admin->id], Entry::find()->id($authored->id)->status(null)->one()->getAuthorIds());

            self::assertTrue($this->callTool('elements_delete', ['type' => 'entries', 'id' => $source->id, 'transferContentTo' => $admin->id])['isError'] ?? false);
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
            Craft::$app->getFields()->deleteField($links);
            Craft::$app->getUser()->setIdentity($admin);
            foreach (['warningAuthor', 'warningEditor'] as $username) {
                if ($user = User::find()->username($username)->status(null)->trashed(null)->one()) {
                    Craft::$app->getElements()->deleteElement($user, true);
                }
            }
        }
    }

    public function testReplacementsResolveEveryReplaceableBlocker(): void
    {
        $section = new Section([
            'name' => 'Warning Forms',
            'handle' => 'warningForms',
            'type' => Section::TYPE_CHANNEL,
            'siteSettings' => [new Section_SiteSettings(['siteId' => Craft::$app->getSites()->getPrimarySite()->id, 'hasUrls' => false])],
        ]);
        $section->setEntryTypes([$this->page]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section), json_encode($section->getErrors()));
        $entry = function (string $title) use ($section): Entry {
            $entry = new Entry(['sectionId' => $section->id, 'typeId' => $this->page->id, 'title' => $title]);
            self::assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
            return $entry;
        };
        $target = $entry('Warning Form Page');
        $replacement = $entry('Warning Other Form Page');

        // A plugin stores references to entries in its own table, and other plugin data refers to them too
        $handler = function (DefineDeletionBlockersEvent $event) use ($target): void {
            if ($event->type === 'element' && $event->subject->ids()->all() === [$target->id]) {
                $event->blockers[] = new McpTestFormReferencesBlocker(['elementIds' => [$target->id]]);
                $event->blockers[] = new McpTestReportsBlocker();
            }
        };
        Event::on(DeletionBlockers::class, DeletionBlockers::EVENT_DEFINE_BLOCKERS, $handler);
        McpTestReplaceFormReferences::$replaced = [];

        try {
            self::assertSame([
                ['summary' => '1 form redirects to the entry.', 'replaceable' => true],
                ['summary' => 'Reports include the entry.'],
            ], $this->structured('elements_delete', ['type' => 'entries', 'id' => $target->id])['blockers']);

            // Replacing references takes care of the plugin’s blocker, but not of blockers it can’t replace
            $refused = $this->structured('elements_delete', ['type' => 'entries', 'id' => $target->id, 'replaceRelationsWith' => $replacement->id]);
            self::assertSame([['summary' => 'Reports include the entry.']], $refused['blockers']);
            self::assertSame(['deleted' => true], $this->structured('elements_delete', ['type' => 'entries', 'id' => $target->id, 'replaceRelationsWith' => $replacement->id, 'acknowledgement' => $refused['acknowledgement']]));

            $queue = Craft::$app->getQueue();
            self::assertInstanceOf(QueueInterface::class, $queue);
            $queue->run();
            self::assertSame([[[$target->id], $replacement->id]], McpTestReplaceFormReferences::$replaced);
        } finally {
            Event::off(DeletionBlockers::class, DeletionBlockers::EVENT_DEFINE_BLOCKERS, $handler);
            Craft::$app->getEntries()->deleteSection($section);
        }
    }

    public function testEveryConfigurationTypeGetsHandlersBlockers(): void
    {
        $transform = new ImageTransform(['name' => 'Warning Thumb', 'handle' => 'warningThumb', 'width' => 100]);
        self::assertTrue(Craft::$app->getImageTransforms()->saveTransform($transform), json_encode($transform->getErrors()));
        $handler = function (DefineDeletionBlockersEvent $event): void {
            if ($event->type === 'image-transform') {
                $event->blockers[] = new class() extends BaseObject implements DeletionBlockerInterface {
                    public function isActive(): bool
                    {
                        return true;
                    }

                    public function getSummary(): string
                    {
                        return 'Templates use the transform.';
                    }

                    public function getDetails(): ?string
                    {
                        return null;
                    }

                    public function getActions(): array
                    {
                        return [];
                    }
                };
            }
        };
        Event::on(DeletionBlockers::class, DeletionBlockers::EVENT_DEFINE_BLOCKERS, $handler);

        try {
            $refused = $this->structured('configuration_delete', ['type' => 'image-transforms', 'identifier' => ['handle' => 'warningThumb']]);
            self::assertSame([['summary' => 'Templates use the transform.']], $refused['blockers']);
        } finally {
            Event::off(DeletionBlockers::class, DeletionBlockers::EVENT_DEFINE_BLOCKERS, $handler);
            Craft::$app->getImageTransforms()->deleteTransform($transform);
        }
    }

    public function testLayoutChangesWarnOnceAFieldLeavesEveryLayoutItsConditionsCanFindItIn(): void
    {
        // Relation field selection conditions find fields in any entry type's layout
        $related = new EntriesField(['name' => 'Warning Related', 'handle' => 'warningRelated']);
        $related->setSelectionCondition(['class' => EntryCondition::class, 'elementType' => Entry::class, 'conditionRules' => [
            ['class' => TextFieldConditionRule::class, 'fieldUid' => $this->summary->uid, 'operator' => '=', 'value' => 'Yes'],
        ]]);
        self::assertTrue(Craft::$app->getFields()->saveField($related), json_encode($related->getErrors()));
        // The Page layout's own condition for Warning Notes goes away with it
        $this->page->setFieldLayout(Craft::$app->getFields()->createLayout(['type' => Entry::class, 'tabs' => [
            ['name' => 'Content', 'elements' => [
                ['type' => CustomField::class, 'fieldUid' => $this->summary->uid],
                ['type' => CustomField::class, 'fieldUid' => $this->notes->uid, 'elementCondition' => [
                    'class' => EntryCondition::class,
                    'elementType' => Entry::class,
                    'conditionRules' => [['class' => TextFieldConditionRule::class, 'fieldUid' => $this->summary->uid, 'operator' => '=', 'value' => 'Yes']],
                ]],
            ]],
        ]]));
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($this->page), json_encode($this->page->getErrors()));
        $withoutSummary = ['tabs' => [['name' => 'Content', 'elements' => [['type' => CustomField::class, 'fieldUid' => $this->notes->uid]]]]];

        try {
            // The Page layout still has Warning Summary
            self::assertArrayNotHasKey('warnings', $this->structured('configuration_update', ['type' => 'entry-types', 'identifier' => ['handle' => 'warningArticle'], 'attributes' => ['fieldLayout' => $withoutSummary]]));

            // Elements can be passed as JSON, and the Page layout keeps Warning Summary
            self::assertArrayNotHasKey('warnings', $this->structured('configuration_update', ['type' => 'entry-types', 'identifier' => ['handle' => 'warningPage'], 'attributes' => ['fieldLayout' => ['tabs' => [['name' => 'Content', 'elements' => json_encode([
                ['type' => CustomField::class, 'fieldUid' => $this->summary->uid],
                ['type' => CustomField::class, 'fieldUid' => $this->notes->uid],
            ])]]]]]));

            // Creates have no layout to compare against
            $created = $this->structured('configuration_create', ['type' => 'entry-types', 'attributes' => ['name' => 'Warning Created', 'handle' => 'warningCreated', 'fieldLayout' => $withoutSummary]]);
            self::assertArrayNotHasKey('warnings', $created);

            self::assertSame([[
                'label' => 'Warning Related',
                'description' => 'The field’s selection condition will no longer filter by Warning Summary.',
                'fix' => ['tool' => 'configuration_update', 'type' => 'fields', 'identifier' => ['uid' => $related->uid]],
            ]], $this->structured('configuration_update', ['type' => 'entry-types', 'identifier' => ['handle' => 'warningPage'], 'attributes' => ['fieldLayout' => $withoutSummary]])['warnings'] ?? null);

            self::assertArrayNotHasKey('warnings', $this->structured('configuration_update', ['type' => 'entry-types', 'identifier' => ['handle' => 'warningPage'], 'attributes' => ['name' => 'Warning Page 2']]));
        } finally {
            Craft::$app->getFields()->deleteField($related);
            if ($created = Craft::$app->getEntries()->getEntryTypeByHandle('warningCreated')) {
                Craft::$app->getEntries()->deleteEntryType($created);
            }
        }
    }

    private function structured(string $name, array $arguments): array
    {
        $result = $this->callTool($name, $arguments);
        self::assertFalse($result['isError'] ?? false, json_encode($result));

        return $result['structuredContent'];
    }

    private function callTool(string $name, array $arguments): array
    {
        $input = tmpfile();
        foreach ([
            ['jsonrpc' => '2.0', 'id' => 'init', 'method' => 'initialize', 'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object)[],
                'clientInfo' => ['name' => 'change-warnings-test', 'version' => '1.0'],
            ]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 'call', 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]],
        ] as $message) {
            fwrite($input, json_encode($message) . "\n");
        }
        rewind($input);
        $outputPath = tempnam(sys_get_temp_dir(), 'craft-mcp-stdio-');

        Craft::$app->get('mcp')->getCapabilityContainer()->get(ServerFactory::class)->stdio()->run(new StdioTransport($input, fopen($outputPath, 'w')));

        foreach (array_filter(explode("\n", (string)file_get_contents($outputPath))) as $line) {
            $response = json_decode($line, true);
            if (($response['id'] ?? null) === 'call') {
                unlink($outputPath);
                return $response['result'] ?? $response;
            }
        }

        self::fail("$name returned no response.");
    }
}

/** References to entries that a plugin keeps in its own table, which it can move to another entry. */
class McpTestFormReferencesBlocker extends BaseObject implements ReplaceableDeletionBlockerInterface
{
    /** @var int[] */
    public array $elementIds = [];

    public function getReplacementJobs(ElementInterface $replacement): array
    {
        return [new McpTestReplaceFormReferences(['oldIds' => $this->elementIds, 'newId' => $replacement->id])];
    }

    public function isActive(): bool
    {
        return true;
    }

    public function getSummary(): string
    {
        return '1 form redirects to the entry.';
    }

    public function getDetails(): ?string
    {
        return null;
    }

    public function getActions(): array
    {
        return [];
    }
}

class McpTestReplaceFormReferences extends BaseJob
{
    /** @var list<array{int[], int}> */
    public static array $replaced = [];
    /** @var int[] */
    public array $oldIds = [];
    public int $newId;

    public function execute($queue): void
    {
        self::$replaced[] = [$this->oldIds, $this->newId];
    }

    protected function defaultDescription(): ?string
    {
        return null;
    }
}

class McpTestReportsBlocker extends BaseObject implements DeletionBlockerInterface
{
    public function isActive(): bool
    {
        return true;
    }

    public function getSummary(): string
    {
        return 'Reports include the entry.';
    }

    public function getDetails(): ?string
    {
        return null;
    }

    public function getActions(): array
    {
        return [];
    }
}
