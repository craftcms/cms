<?php

namespace crafttests\unit\queue;

use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Entries as EntriesField;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\queue\jobs\ReplaceRelations;
use craft\queue\QueueInterface;
use craft\test\TestCase;

/** The Replace relations action updates every element that relates to the replaced one. */
class ReplaceRelationsTest extends TestCase
{
    public function testReplacesRelationsInDraftsAndDisabledElements(): void
    {
        $admin = User::find()->admin()->one();
        $field = new EntriesField(['name' => 'Replace Links', 'handle' => 'replaceLinks', 'sources' => '*']);
        self::assertTrue(Craft::$app->getFields()->saveField($field), json_encode($field->getErrors()));
        $entryType = new EntryType(['name' => 'Replace Page', 'handle' => 'replacePage']);
        $entryType->setFieldLayout(Craft::$app->getFields()->createLayout(['type' => Entry::class, 'tabs' => [
            ['name' => 'Content', 'elements' => [['type' => CustomField::class, 'fieldUid' => $field->uid]]],
        ]]));
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), json_encode($entryType->getErrors()));
        $section = new Section([
            'name' => 'Replace Posts',
            'handle' => 'replacePosts',
            'type' => Section::TYPE_CHANNEL,
            'siteSettings' => [new Section_SiteSettings(['siteId' => Craft::$app->getSites()->getPrimarySite()->id, 'hasUrls' => false])],
        ]);
        $section->setEntryTypes([$entryType]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section), json_encode($section->getErrors()));

        try {
            $entry = function (string $title, array $links = [], bool $enabled = true) use ($section, $entryType, $admin): Entry {
                $entry = new Entry(['sectionId' => $section->id, 'typeId' => $entryType->id, 'authorId' => $admin->id, 'title' => $title, 'enabled' => $enabled]);
                $entry->setFieldValue('replaceLinks', $links);
                self::assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
                return $entry;
            };
            $old = $entry('Old');
            $new = $entry('New');
            $other = $entry('Other');
            $disabled = $entry('Disabled', [$old->id], false);
            $draftSource = $entry('Draft Source', [$other->id]);
            $draft = Craft::$app->getDrafts()->createDraft($draftSource, $admin->id);
            $draft->setFieldValue('replaceLinks', [$old->id]);
            self::assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));

            // Another user's unsaved changes to an entry
            $editor = new User(['username' => 'replaceEditor', 'email' => 'replace-editor@example.com']);
            self::assertTrue(Craft::$app->getElements()->saveElement($editor), json_encode($editor->getErrors()));
            $provisionalSource = $entry('Provisional Source', [$other->id]);
            $provisional = Craft::$app->getDrafts()->createDraft($provisionalSource, $editor->id, provisional: true);
            $provisional->setFieldValue('replaceLinks', [$old->id]);
            self::assertTrue(Craft::$app->getElements()->saveElement($provisional), json_encode($provisional->getErrors()));

            // The same sources DeleteElementsController::actionReplaceRelations() collects
            $sourceIds = Entry::find()
                ->siteId('*')
                ->unique()
                ->relatedTo(['targetElement' => [$old->id]])
                ->status(null)
                ->drafts(null)
                ->provisionalDrafts(null)
                ->revisions(null)
                ->ids();
            $queue = Craft::$app->getQueue();
            self::assertInstanceOf(QueueInterface::class, $queue);
            $queue->push(new ReplaceRelations([
                'sourceElementType' => Entry::class,
                'targetElementType' => Entry::class,
                'sourceIds' => $sourceIds,
                'oldTargetIds' => [$old->id],
                'newTargetId' => $new->id,
            ]));
            $queue->run();

            $links = fn (Entry $entry) => $entry->getFieldValue('replaceLinks')->status(null)->ids();
            self::assertSame([$new->id], $links(Entry::find()->id($disabled->id)->status(null)->one()));
            self::assertSame([$new->id], $links(Entry::find()->draftId($draft->draftId)->status(null)->one()));
            self::assertSame([$new->id], $links(Entry::find()->id($provisional->id)->drafts(null)->provisionalDrafts(null)->status(null)->one()));
            self::assertSame([$other->id], $links(Entry::find()->id($provisionalSource->id)->status(null)->one()));
            self::assertSame([$other->id], $links(Entry::find()->id($draftSource->id)->status(null)->one()));
        } finally {
            Craft::$app->getEntries()->deleteSection($section);
            Craft::$app->getEntries()->deleteEntryType($entryType);
            Craft::$app->getFields()->deleteField($field);
            if ($editor = User::find()->username('replaceEditor')->status(null)->one()) {
                Craft::$app->getElements()->deleteElement($editor, true);
            }
        }
    }
}
