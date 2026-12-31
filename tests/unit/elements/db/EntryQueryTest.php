<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements\db;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\conditions\HasUrlConditionRule;
use craft\elements\conditions\TitleConditionRule;
use craft\elements\conditions\UriConditionRule;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\UserGroup;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use yii\db\Expression;

/**
 * Unit tests for entry queries.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 4.0.0
 */
class EntryQueryTest extends TestCase
{
    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
        ];
    }

    public function testOverlappingRelationCriteriaMatchEachEntryOnceInQueryOrder(): void
    {
        $fieldId = (new Query())->select('id')->from(Table::FIELDS)->scalar();
        $ids = Entry::find()->orderBy('elements.id')->limit(5)->ids();
        [$a, $b, $onlyA, $both, $onlyB] = $ids;

        foreach ([[$onlyA, $a], [$a, $both], [$both, $b], [$onlyB, $b]] as [$source, $target]) {
            Db::insert(Table::RELATIONS, [
                'fieldId' => $fieldId,
                'sourceId' => $source,
                'targetId' => $target,
                'sortOrder' => 1,
            ]);
        }

        $criteria = [$a, ['targetElement' => $b]];
        $query = fn (): \craft\elements\db\EntryQuery => Entry::find()->id($ids)->orderBy('elements.id DESC');

        self::assertSame([$onlyB, $both, $onlyA], $query()->relatedTo(['or', ...$criteria])->ids());
        self::assertSame([$both], $query()->relatedTo(['and', ...$criteria])->ids());
        self::assertSame([$b, $a], $query()->notRelatedTo(['or', ...$criteria])->ids());
    }

    #[DataProvider('textAttributes')]
    public function testEmptyTextAttribute(string $attribute): void
    {
        $ids = Entry::find()->limit(3)->ids();
        [$empty, $null, $filled] = $ids;
        Db::update(Table::ELEMENTS_SITES, [$attribute => ''], ['elementId' => $empty]);
        Db::update(Table::ELEMENTS_SITES, [$attribute => null], ['elementId' => $null]);
        Db::update(Table::ELEMENTS_SITES, [$attribute => 'example'], ['elementId' => $filled]);

        self::assertEqualsCanonicalizing([$empty, $null], Entry::find()->id($ids)->$attribute(':empty:')->ids());
        self::assertSame([$filled], Entry::find()->id($ids)->$attribute(':notempty:')->ids());
    }

    public static function textAttributes(): array
    {
        return [
            ['title'],
            ['slug'],
            ['uri'],
        ];
    }

    #[DataProvider('titleRuleValues')]
    public function testTitleRule(string $title, string $value, string $operator = '=', ?string $nearMatch = null): void
    {
        [$id, $otherId] = Entry::find()->limit(2)->ids();
        Db::update(Table::ELEMENTS_SITES, ['title' => $title], ['elementId' => $id]);
        if ($nearMatch !== null) {
            Db::update(Table::ELEMENTS_SITES, ['title' => $nearMatch], ['elementId' => $otherId]);
        }

        $query = Entry::find();
        $rule = new TitleConditionRule(['operator' => $operator, 'value' => $value]);
        $rule->modifyQuery($query);
        self::assertSame([$id], $query->ids());
    }

    public static function titleRuleValues(): array
    {
        return [
            ['not a, B', 'not a, B'],
            ['A, B*', 'A\, B\*'],
            ['*', '*'],
            [':empty:', ':empty:'],
            [':notempty:', ':notempty:'],
            ['and then', 'and th', 'bw'],
            ['ends in not a, B*', 'not a, B*', 'ew', 'ends in not a, Bx'],
            ['has not a, B* inside', 'not a, B*', '**', 'has not a, Bx inside'],
        ];
    }

    public function testUriRuleWithComma(): void
    {
        $id = Entry::find()->one()->id;
        Db::update(Table::ELEMENTS_SITES, ['uri' => 'foo,bar'], ['elementId' => $id]);

        $query = Entry::find();
        $rule = new UriConditionRule(['value' => 'foo,bar']);
        $rule->modifyQuery($query);
        self::assertSame([$id], $query->ids());
    }

    public function testEmptyUriHasNoUrl(): void
    {
        $entry = Entry::find()->one();
        $entry->uri = '';
        $rule = new HasUrlConditionRule(['value' => false]);
        self::assertTrue($rule->matchElement($entry));

        $entry->uri = Entry::HOMEPAGE_URI;
        self::assertFalse($rule->matchElement($entry));
    }

    public function testAuthorIds(): void
    {
        $query = Entry::find();

        $query->authorId(1);
        $this->assertSame(1, $query->authorId);

        $query->authorId(['and', 1, 2, 3]);
        $this->assertSame(['and', 1, 2, 3], $query->authorId);
    }

    public function testAuthorGroup(): void
    {
        $query = Entry::find();

        $group1 = new UserGroup(['id' => 1, 'handle' => 'foo']);
        $group2 = new UserGroup(['id' => 2, 'handle' => 'bar']);
        $group3 = new UserGroup(['id' => 3, 'handle' => 'baz']);

        $query->authorGroup($group1);
        self::assertSame([1], $query->authorGroupId);

        $query->authorGroup([$group1, $group2, $group3]);
        self::assertSame([1, 2, 3], $query->authorGroupId);
    }

    /**
     * @param string[] $permissions
     */
    #[DataProvider('ownDraftsDataProvider')]
    public function testEditableAndSavableMatchOwnDraftsOfPeerEntries(string $param, string $ability, array $permissions): void
    {
        Craft::$app->edition = CmsEdition::Pro;

        $section = Craft::$app->getEntries()->getSectionByHandle('withUri1');
        $user = $this->createUser(array_map(fn (string $permission): string => "$permission:$section->uid", $permissions));
        $peer = $this->createUser([]);

        $canonical = Entry::find()->section('withUri1')->status(null)->one();
        $ownDraft = Craft::$app->getDrafts()->createDraft($canonical, $user->id);
        $peerDraft = Craft::$app->getDrafts()->createDraft($canonical, $peer->id);

        // Deleting a draft’s creator sets its creatorId to null
        $orphanDraft = Craft::$app->getDrafts()->createDraft($canonical, $peer->id);
        Db::update(Table::DRAFTS, ['creatorId' => null], ['id' => $orphanDraft->draftId]);

        Craft::$app->getUser()->setIdentity($user);

        try {
            $elements = Craft::$app->getElements();
            self::assertTrue($elements->$ability($ownDraft, $user));
            self::assertFalse($elements->$ability($peerDraft, $user));
            self::assertFalse($elements->$ability($canonical, $user));

            $query = fn (bool $value) => Entry::find()
                ->section('withUri1')
                ->id([$canonical->id, $ownDraft->id, $peerDraft->id, $orphanDraft->id])
                ->drafts(null)
                ->status(null)
                ->$param($value)
                ->ids();

            self::assertSame([$ownDraft->id], $query(true));
            self::assertEqualsCanonicalizing([$canonical->id, $peerDraft->id, $orphanDraft->id], $query(false));
        } finally {
            Craft::$app->getUser()->setIdentity(null);
        }
    }

    public static function ownDraftsDataProvider(): array
    {
        return [
            'editable' => ['editable', 'canView', ['viewEntries']],
            'savable' => ['savable', 'canSave', ['viewEntries', 'createEntries']],
        ];
    }

    private function createUser(array $permissions): User
    {
        $user = new User([
            'username' => 'user-' . StringHelper::randomString(6),
            'email' => 'user-' . StringHelper::randomString(6) . '@example.com',
            'active' => true,
        ]);
        Craft::$app->getElements()->saveElement($user, false);
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
            'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
            ...$permissions,
        ]);

        return Craft::$app->getUsers()->getUserById($user->id);
    }

    /**
     * @see https://github.com/craftcms/cms/issues/21742
     */
    public function testNullLanguageIsIgnored(): void
    {
        $query = Entry::find()->siteId(2);

        Craft::configure($query, ['language' => null]);
        self::assertSame(2, $query->siteId);
    }

    public function testUniqueKeepsPlaceholderTextInLiterals(): void
    {
        self::assertTrue(Craft::$app->getIsMultiSite(false, true));

        $allIds = Entry::find()->site('*')->status(null)->ids();
        $uniqueIds = Entry::find()->site('*')->unique()->status(null)->ids();
        self::assertNotEmpty($uniqueIds);
        self::assertEqualsCanonicalizing(array_values(array_unique($allIds)), $uniqueIds);

        // A string literal holding a bound param's name must stay a literal. Rewriting the SQL text would paste the
        // param's quoted value into it, and the value's quote marks would break the SQL.
        $literal = Craft::$app->getDb()->quoteValue(':uniqueLiteralTest');
        $ids = Entry::find()
            ->site('*')
            ->unique()
            ->status(null)
            ->andWhere(new Expression("$literal <> :uniqueLiteralTest", [':uniqueLiteralTest' => "it's"]))
            ->ids();
        self::assertSame($uniqueIds, $ids);
    }
}
