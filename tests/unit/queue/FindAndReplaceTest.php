<?php

namespace crafttests\unit\queue;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\queue\jobs\FindAndReplace;
use craft\services\Search;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use RuntimeException;
use yii\queue\sync\Queue;

class FindAndReplaceTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['entries' => ['class' => EntryFixture::class]];
    }

    public function testRefreshesCachedEntriesAndSearchResults(): void
    {
        $entry = Entry::find()->title('Theories of life')->one();
        Craft::$app->getSearch()->indexElementAttributes($entry);
        $cachedTitle = fn () => Entry::find()->id($entry->id)->cache()->one()->title;
        $matches = fn (string $title): bool => Entry::find()->id($entry->id)->search("title::\"$title\"")->exists();
        self::assertSame('Theories of life', $cachedTitle());
        self::assertTrue($matches('Theories of life'));

        $job = new FindAndReplace(['find' => 'Theories of life', 'replace' => 'Origins of life']);
        $job->execute(new Queue());

        self::assertFalse($matches('Theories of life'));
        self::assertTrue($matches('Origins of life'));
        self::assertSame('Origins of life', $cachedTitle());
    }

    public function testIndexingFailureRollsBackReplacement(): void
    {
        $entry = Entry::find()->title('Theories of life')->one();
        $search = Craft::$app->getSearch();
        $search->indexElementAttributes($entry);
        $fail = static fn (): never => throw new RuntimeException('Indexing failed');
        $search->on(Search::EVENT_BEFORE_INDEX_KEYWORDS, $fail);
        try {
            $job = new FindAndReplace(['find' => 'Theories of life', 'replace' => 'Origins of life']);
            $job->execute(new Queue());
            self::fail('Expected indexing to fail.');
        } catch (RuntimeException $e) {
            self::assertSame('Indexing failed', $e->getMessage());
        } finally {
            $search->off(Search::EVENT_BEFORE_INDEX_KEYWORDS, $fail);
        }

        self::assertSame('Theories of life', Entry::findOne($entry->id)->title);
        self::assertTrue(Entry::find()->id($entry->id)->search('title::"Theories of life"')->exists());
    }

    public function testUpdatesMatrixKeywordsForBothTheEntryAndItsDraft(): void
    {
        $owner = new Entry(['sectionId' => 1013, 'typeId' => 1013, 'authorId' => 1, 'title' => 'Flowers']);
        $owner->setFieldValue('matrixCardsField', [
            'new1' => ['type' => 'withPlainTextAsTitle', 'fields' => ['plainTextField6' => 'Sunflower']],
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($owner));
        $owner = Entry::findOne($owner->id);
        $draft = Craft::$app->getDrafts()->createDraft($owner);
        $field = $owner->getFieldLayout()->getFieldByHandle('matrixCardsField');
        $field->searchable = true;
        $keywords = fn (int $id): string => (string)(new Query())->select('keywords')->from(Table::SEARCHINDEX)
            ->where(['elementId' => $id, 'siteId' => $owner->siteId, 'fieldId' => (string)$field->id])->scalar();
        foreach ([$owner, $draft] as $entry) {
            Craft::$app->getSearch()->indexElementAttributes($entry);
            self::assertStringContainsString('sunflower', $keywords($entry->id));
        }

        $job = new FindAndReplace(['find' => 'Sunflower', 'replace' => 'Bluebell']);
        $job->execute(new Queue());

        foreach ([$owner, $draft] as $entry) {
            self::assertStringContainsString('bluebell', $keywords($entry->id));
            self::assertStringNotContainsString('sunflower', $keywords($entry->id));
        }
    }
}
