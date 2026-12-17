<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields\data;

use Craft;
use craft\elements\Entry;
use craft\fields\data\LinkData;
use craft\fields\linktypes\Entry as EntryLinkType;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;

/**
 * Unit tests for LinkData
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class LinkDataTest extends TestCase
{
    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
        ];
    }

    /**
     * Each cache block that reads a link must be invalidated when its linked element changes, even when an earlier
     * block already fetched the element.
     */
    public function testEachCacheBlockCollectsTheLinkedElement(): void
    {
        /** @var Entry $target */
        $target = Entry::find()->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
        $link = new LinkData("{entry:$target->id@$target->siteId:url}", new EntryLinkType());
        $elementsService = Craft::$app->getElements();
        $collected = [];

        foreach ([fn() => $link->getUrl(), fn() => $link->getUrl(), fn() => $link->getElement(), fn() => $link->getElement()] as $read) {
            $elementsService->startCollectingCacheInfo();
            $read();
            [$dependency] = $elementsService->stopCollectingCacheInfo();
            $collected[] = in_array("element::$target->id", $dependency?->tags ?? [], true);
        }

        self::assertSame([true, true, true, true], $collected);
    }

    /**
     * A cache block that reads a link to a missing element must be invalidated once the element exists again.
     */
    public function testCacheBlocksCollectTheQueryTagsOfAMissingLinkedElement(): void
    {
        /** @var Entry $target */
        $target = Entry::find()->status(null)->orderBy(['elements.id' => SORT_ASC])->one();
        Craft::$app->getElements()->deleteElement($target);
        $type = new EntryLinkType();
        $value = "{entry:$target->id@$target->siteId:url}";
        self::assertNull($type->element($value));

        $elementsService = Craft::$app->getElements();
        $elementsService->startCollectingCacheInfo();
        self::assertNull($type->element($value));
        [$dependency] = $elementsService->stopCollectingCacheInfo();

        self::assertContains("element::$target->id", $dependency?->tags ?? []);
    }
}
