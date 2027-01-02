<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\Element;
use craft\elements\conditions\users\AdminConditionRule;
use craft\elements\db\EagerLoadPlan;
use craft\elements\deletionblockers\EntryAuthorsBlocker;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\DefineUrlEvent;
use craft\helpers\ArrayHelper;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use DateTime;
use UnitTester;

/**
 * Unit tests for entry elements
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.4.6
 */
class EntryElementTest extends TestCase
{
    protected UnitTester $tester;

    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
        ];
    }

    public function testNoEntriesBlockDeletionWithoutUsers(): void
    {
        $blocker = new EntryAuthorsBlocker(new ElementCollection(), false);
        self::assertFalse($blocker->isActive());
    }

    /**
     * A required title shouldn’t be validated when the Title field’s tab isn’t shown to the user.
     */
    #[DataProvider('titleValidationOnHiddenTabDataProvider')]
    public function testTitleValidationOnHiddenTab(bool $admin, bool $expected): void
    {
        $fieldLayout = Craft::$app->getEntries()->getEntryTypeById(1003)->getFieldLayout();
        $titleField = $fieldLayout->getField('title');
        $tab = ArrayHelper::firstWhere(
            $fieldLayout->getTabs(),
            fn (FieldLayoutTab $tab): bool => in_array($titleField, $tab->getElements(), true),
        );

        $condition = User::createCondition();
        $condition->addConditionRule(new AdminConditionRule(['value' => true]));
        $tab->setUserCondition($condition);
        Craft::$app->getUser()->setIdentity(new User(['id' => 9999, 'admin' => $admin]));

        try {
            $entry = Entry::find()->section('withUri1')->status(null)->one();
            $entry->title = '';

            self::assertTrue($titleField->required);
            self::assertSame($expected, $entry->validate(['title']));
        } finally {
            $tab->setUserCondition(null);
            Craft::$app->getUser()->setIdentity(null);
        }
    }

    public static function titleValidationOnHiddenTabDataProvider(): array
    {
        return [
            'admin' => [true, false],
            'non-admin' => [false, true],
        ];
    }

    #[DataProvider('getUrlDataProvider')]
    public function testGetUrl(string|callable|null $expected, ?string $uri, ?callable $beforeEvent, ?callable $afterEvent): void
    {
        $entry = new Entry();
        $entry->uri = $uri;

        if ($beforeEvent) {
            $entry->on(Element::EVENT_BEFORE_DEFINE_URL, $beforeEvent);
        }

        if ($afterEvent) {
            $entry->on(Element::EVENT_DEFINE_URL, $afterEvent);
        }

        if (is_callable($expected)) {
            $expected = $expected($entry->siteId);
        }

        self::assertSame($expected, $entry->getUrl());
    }

    /**
     * Element indexes’ Link column should only link to entries that the site will route to.
     */
    #[DataProvider('linkAttributeHtmlDataProvider')]
    public function testLinkAttributeHtml(bool $expected, array $config): void
    {
        $entry = new Entry($config + ['uri' => 'foo/bar', 'postDate' => new DateTime('-1 day')]);
        $html = $entry->getAttributeHtml('link');

        if ($expected) {
            self::assertStringContainsString(UrlHelper::siteUrl('foo/bar', siteId: $entry->siteId), $html);
        } else {
            self::assertSame('', $html);
        }
    }

    public static function linkAttributeHtmlDataProvider(): array
    {
        return [
            'live' => [true, []],
            'pending' => [false, ['postDate' => new DateTime('+1 day')]],
            'expired' => [false, ['expiryDate' => new DateTime('-1 hour')]],
            'disabled' => [false, ['enabled' => false]],
            'disabled for site' => [false, ['enabledForSite' => false]],
            'archived' => [false, ['archived' => true]],
        ];
    }

    public static function getUrlDataProvider(): array
    {
        return [
            [
                null,
                null,
                null,
                null,
            ],
            [
                fn (int $siteId): string => UrlHelper::siteUrl('foo/bar', siteId: $siteId),
                'foo/bar',
                null,
                null,
            ],
            [
                fn (int $siteId): string => UrlHelper::siteUrl('foo/bar', siteId: $siteId),
                'foo/bar',
                function (DefineUrlEvent $event): void {
                    $event->url = null;
                },
                function (DefineUrlEvent $event): void {
                    $event->url = null;
                },
            ],
            [
                null,
                'foo/bar',
                function (DefineUrlEvent $event): void {
                    $event->url = null;
                    $event->handled = true;
                },
                null,
            ],
            [
                null,
                'foo/bar',
                null,
                function (DefineUrlEvent $event): void {
                    $event->url = null;
                    $event->handled = true;
                },
            ],
            [
                '#',
                'foo/bar',
                function (DefineUrlEvent $event): void {
                    $event->url = '#';
                },
                function (DefineUrlEvent $event): void {
                    $event->url = null;
                },
            ],
            [
                fn (int $siteId): string => UrlHelper::siteUrl('foo/bar', ['baz' => 'qux'], siteId: $siteId),
                'foo/bar',
                null,
                function (DefineUrlEvent $event): void {
                    $event->url = UrlHelper::urlWithParams($event->url, ['baz' => 'qux']);
                },
            ],
        ];
    }

    /**
     * `owner`/`primaryOwner` are magic properties that resolve to `getOwner()`/`getPrimaryOwner()`
     * (via `NestedElementTrait`, used by nested entries such as Matrix blocks). Since eager-loading
     * those handles bypasses the generic `Element::$_eagerLoadedElements` array (see
     * `NestedElementTrait::setEagerLoadedElements()`), property access should always match the
     * dedicated getters, whether or not the owner has been eager-loaded.
     */
    #[DataProvider('ownerHandleDataProvider')]
    public function testOwnerPropertyMatchesGetter(string $handle): void
    {
        // No owner set at all
        $nested = new Entry(['id' => 1]);
        $getter = $handle === 'owner' ? $nested->getOwner() : $nested->getPrimaryOwner();
        self::assertNull($getter);
        self::assertSame($getter, $nested->$handle);

        // Owner set directly, not via eager-loading
        $owner = new Entry(['id' => 100]);
        if ($handle === 'owner') {
            $nested->setOwner($owner);
        } else {
            $nested->setPrimaryOwner($owner);
        }
        $getter = $handle === 'owner' ? $nested->getOwner() : $nested->getPrimaryOwner();
        self::assertSame($owner, $getter);
        self::assertSame($getter, $nested->$handle);

        // Owner eager-loaded
        $nested2 = new Entry(['id' => 2]);
        $plan = new EagerLoadPlan(['handle' => $handle]);
        $nested2->setEagerLoadedElements($handle, [$owner], $plan);
        $getter = $handle === 'owner' ? $nested2->getOwner() : $nested2->getPrimaryOwner();
        self::assertSame($owner, $getter);
        self::assertSame($getter, $nested2->$handle);

        // No owner eager-loaded (empty result)
        $nested3 = new Entry(['id' => 3]);
        $nested3->setEagerLoadedElements($handle, [], $plan);
        $getter = $handle === 'owner' ? $nested3->getOwner() : $nested3->getPrimaryOwner();
        self::assertNull($getter);
        self::assertSame($getter, $nested3->$handle);
    }

    public static function ownerHandleDataProvider(): array
    {
        return [
            'owner' => ['owner'],
            'primaryOwner' => ['primaryOwner'],
        ];
    }

    /**
     * Counts eager-loaded with the field layout provider’s handle, such as for `_count` in an entry type fragment,
     * should be found by the field handle alone, even when the elements themselves weren’t loaded.
     */
    public function testEagerLoadedElementCountWithProviderHandle(): void
    {
        $entry = $this->make(Entry::class, [
            'getFieldLayout' => $this->make(FieldLayout::class, [
                'provider' => $this->make(EntryType::class, ['handle' => 'news']),
            ]),
        ]);
        $entry->setEagerLoadedElementCount('news:related', 3);

        self::assertSame(3, $entry->getEagerLoadedElementCount('related'));
        self::assertNull($entry->getEagerLoadedElementCount('other'));
    }

    /**
     * `author`/`authors` are magic properties that resolve to `getAuthor()`/`getAuthors()`. Since
     * eager-loading those handles bypasses the generic `Element::$_eagerLoadedElements` array (see
     * `Entry::setEagerLoadedElements()`), property access should always match the dedicated
     * getters, whether or not the authors have been eager-loaded.
     */
    public function testAuthorAuthorsPropertyMatchesGetter(): void
    {
        // No authors set at all
        $entry = new Entry(['id' => 4]);
        self::assertNull($entry->getAuthor());
        self::assertSame($entry->getAuthor(), $entry->author);
        self::assertSame($entry->getAuthors(), $entry->authors);

        // Authors set directly, not via eager-loading
        $author1 = new User(['id' => 400]);
        $author2 = new User(['id' => 401]);
        $entry->setAuthors([$author1, $author2]);
        self::assertSame($author1, $entry->getAuthor());
        self::assertSame($entry->getAuthor(), $entry->author);
        self::assertSame($entry->getAuthors(), $entry->authors);

        // Authors eager-loaded
        $entry2 = new Entry(['id' => 5]);
        $plan = new EagerLoadPlan(['handle' => 'authors']);
        $entry2->setEagerLoadedElements('authors', [$author1, $author2], $plan);
        self::assertSame($author1, $entry2->getAuthor());
        self::assertSame($entry2->getAuthor(), $entry2->author);
        self::assertSame($entry2->getAuthors(), $entry2->authors);

        // No authors eager-loaded (empty result)
        $entry3 = new Entry(['id' => 6]);
        $entry3->setEagerLoadedElements('authors', [], $plan);
        self::assertNull($entry3->getAuthor());
        self::assertSame($entry3->getAuthor(), $entry3->author);
        self::assertSame($entry3->getAuthors(), $entry3->authors);
    }

    public function testNestedEntryAuthorsAreReadOnlyDuringInlineEditing(): void
    {
        $entry = new Entry(['fieldId' => 1, 'primaryOwnerId' => 2]);
        $entry->setAuthors([new User(['id' => 400, 'username' => 'alex'])]);

        $html = $entry->getInlineAttributeInputHtml('authors');
        self::assertStringContainsString('alex', $html);
        self::assertStringNotContainsString('authorIds', $html);
    }

    public function testJsonEncode(): void
    {
        $entry = Entry::find()->section('withUri1')->status(null)->one();

        $fromTwig = Craft::$app->getView()->renderString('{{ entry|json_encode }}', ['entry' => $entry]);
        $fromPhp = json_encode($entry, JSON_THROW_ON_ERROR);

        foreach ([$fromPhp, $fromTwig] as $json) {
            $arr = Json::decode($json);
            self::assertSame($entry->id, $arr['id']);
            self::assertSame($entry->uid, $arr['uid']);
            self::assertSame($entry->title, $arr['title']);
        }
    }
}
