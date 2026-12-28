<?php

namespace crafttests\unit\queue;

use Craft;
use craft\elements\Entry;
use craft\queue\jobs\FindAndReplace;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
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
}
