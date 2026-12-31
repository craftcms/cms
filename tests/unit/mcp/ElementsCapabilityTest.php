<?php

namespace crafttests\unit\mcp;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\mcp\ElementQueryCriteria;
use craft\mcp\HttpTransportMiddleware;
use craft\mcp\ServerFactory;
use craft\services\Mcp;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use crafttests\fixtures\NemFieldLayoutFixture;
use crafttests\fixtures\NemSectionFixture;
use crafttests\fixtures\UserFixture;
use crafttests\fixtures\UserGroupsFixture;
use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Server\Transport\StreamableHttpTransport;

/** Calls the elements_* tools through the MCP server, as clients do, so the SDK’s argument handling applies. */
class ElementsCapabilityTest extends TestCase
{
    private mixed $originalIdentity;

    public function _fixtures(): array
    {
        return [
            'entries' => ['class' => EntryFixture::class],
            'nemFieldLayout' => ['class' => NemFieldLayoutFixture::class],
            'nemSection' => ['class' => NemSectionFixture::class],
            'user-groups' => ['class' => UserGroupsFixture::class],
            'users' => ['class' => UserFixture::class],
        ];
    }

    protected function _before(): void
    {
        $this->originalIdentity = Craft::$app->getUser()->getIdentity();
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
    }

    protected function _after(): void
    {
        Craft::$app->getUser()->setIdentity($this->originalIdentity);
    }

    public function testListReturnsAllFieldsForNullFields(): void
    {
        // The SDK passes a parameter’s default for an explicit null, and elements_list defaults to metadata only
        $criteria = ['sectionId' => 1000, 'limit' => 1];

        self::assertArrayNotHasKey('plainTextField', $this->call('elements_list', ['type' => 'entries', 'criteria' => $criteria])['elements'][0]);
        self::assertSame('foo', $this->call('elements_list', ['type' => 'entries', 'criteria' => $criteria, 'fields' => null])['elements'][0]['plainTextField'] ?? null);
    }

    public function testListAcceptsOmittedCriteria(): void
    {
        self::assertNotEmpty($this->call('elements_list', ['type' => 'entries'])['elements']);
    }

    public function testListIgnoresQueryBuilderCriteria(): void
    {
        $criteria = ['sectionId' => 1000, 'limit' => 1];

        self::assertNotEmpty($this->call('elements_list', ['type' => 'entries', 'criteria' => [...$criteria, 'where' => '0=1']])['elements']);
        self::assertNotEmpty($this->call('elements_list', ['type' => 'entries', 'criteria' => [...$criteria, 'having' => '0=1', 'groupBy' => ['elements.id']]])['elements']);
        self::assertSame(
            $this->call('elements_list', ['type' => 'entries', 'criteria' => $criteria])['elements'],
            $this->call('elements_list', ['type' => 'entries', 'criteria' => [...$criteria, 'select' => ['title' => "'injected'"]]])['elements'],
        );
    }

    public function testListAcceptsColumnOrderBy(): void
    {
        $ids = array_column($this->call('elements_list', ['type' => 'entries', 'criteria' => ['orderBy' => 'elements.id desc', 'limit' => 2]])['elements'], 'id');

        self::assertCount(2, $ids);
        self::assertGreaterThan($ids[1], $ids[0]);
    }

    public function testListRejectsExpressionOrderBy(): void
    {
        $result = $this->call('elements_list', ['type' => 'entries', 'criteria' => ['orderBy' => '(SELECT 1)']], error: true);

        self::assertStringContainsString('orderBy', (string) $result['error']);
    }

    public function testSearchRejectsExpressionOrderBy(): void
    {
        $result = $this->call('search_query', ['query' => 'foo', 'types' => ['entries'], 'criteria' => ['orderBy' => '(SELECT 1)']], error: true);

        self::assertStringContainsString('orderBy', (string) $result['error']);
    }

    /**
     * elements_list accepts criteria its schema doesn’t list, so apply() only sets the ones that are criteria.
     */
    public function testApplyOnlySetsCriteria(): void
    {
        $query = Entry::find();
        $criteria = (new ElementQueryCriteria())->apply($query, [
            'sectionId' => 1000,
            'site' => '*',
            'limit' => 5,
            'queryCacheDuration' => 3600,
            'elementType' => User::class,
            'asArray' => true,
            'cachedResult' => [],
        ]);

        self::assertEquals(['sectionId' => 1000, 'site' => '*', 'limit' => 5, 'offset' => 0], $criteria);
        self::assertSame(1000, $query->sectionId);
        self::assertSame(Craft::$app->getSites()->getAllSiteIds(), $query->siteId);
        self::assertSame(5, $query->limit);
        self::assertNull($query->queryCacheDuration);
        self::assertSame(Entry::class, $query->elementType);
        self::assertFalse($query->asArray);
        self::assertNull($query->getCachedResult());
    }

    public function testApplyKeepsEagerLoadingHandleList(): void
    {
        $query = Entry::find();
        $criteria = (new ElementQueryCriteria())->apply($query, ['with' => ['assetField', 'matrixField.entries']]);

        self::assertSame(['assetField', 'matrixField.entries'], $query->with);
        self::assertSame(['assetField', 'matrixField.entries'], $criteria['with']);
    }

    /**
     * The tool schemas reject these before apply() runs, so they're tested on apply() directly.
     */
    #[DataProvider('unsafeWithProvider')]
    public function testApplyDropsUnsafeEagerLoading(mixed $with): void
    {
        $query = Entry::find();
        $criteria = (new ElementQueryCriteria())->apply($query, ['with' => $with]);

        self::assertNull($query->with);
        self::assertArrayNotHasKey('with', $criteria);
    }

    public static function unsafeWithProvider(): array
    {
        return [
            'associative' => [['assetField' => 'assetField']],
            'nested criteria' => [[['assetField', ['where' => '0=1']]]],
            'mixed types' => [['assetField', 1]],
            'string' => ['assetField'],
        ];
    }

    public function testOnlyAdminsCanSetUserPhotoIds(): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        $admin = Craft::$app->getUser()->getIdentity();
        $manager = new User(['username' => 'mcp-user-manager', 'email' => 'mcp-user-manager@example.com']);
        self::assertTrue(Craft::$app->getElements()->saveElement($manager, false));
        Craft::$app->getUserPermissions()->saveUserPermissions($manager->id, ['accessCp', 'viewUsers', 'editUsers', 'registerUsers']);
        Craft::$app->getUser()->setIdentity(Craft::$app->getUsers()->getUserById($manager->id));

        // Saving a user moves their photo into the user photo volume, so the asset must not be chosen freely
        $error = $this->call('elements_create', [
            'type' => 'users',
            'attributes' => ['username' => 'mcp-photo-create', 'email' => 'mcp-photo-create@example.com', 'photoId' => 1],
        ], write: true, error: true)['error'];
        self::assertStringContainsString('photoId', (string) $error);
        self::assertNull(User::find()->username('mcp-photo-create')->status(null)->one());

        self::assertSame('Bob', $this->call('elements_create', [
            'type' => 'users',
            'attributes' => ['username' => 'mcp-photo-none', 'email' => 'mcp-photo-none@example.com', 'firstName' => 'Bob'],
            // The test user field layout has a required field
            'fields' => ['shortBio' => 'Bio'],
        ], write: true)['element']['firstName']);
        $this->assertInstanceOf(\yii\web\IdentityInterface::class, $admin);

        Craft::$app->getUser()->setIdentity($admin);
        self::assertNull($this->call('elements_create', [
            'type' => 'users',
            'attributes' => ['username' => 'mcp-photo-admin', 'email' => 'mcp-photo-admin@example.com', 'photoId' => null],
            // The test user field layout has a required field
            'fields' => ['shortBio' => 'Bio'],
        ], scopes: [Mcp::SCOPE_READ, Mcp::SCOPE_WRITE, Mcp::SCOPE_ADMIN])['element']['photoId']);
    }

    public function testSavesReturnTheNestedEntriesOfSavedFields(): void
    {
        $owner = $this->call('elements_create', [
            'type' => 'entries',
            'attributes' => ['sectionId' => 3000, 'typeId' => 3000, 'title' => 'MCP nested owner'],
            'fields' => ['nemMatrix' => ['entries' => [['nemBlock' => ['nemText' => 'Live']]]]],
        ], write: true)['element'];
        [$nested] = $owner['nemMatrix'];
        self::assertSame('nemBlock', $nested['entryType']);

        // A draft saves its own copy of a nested entry it changes, which clients need the ID of to keep editing it
        $draftId = $this->call('drafts_create', ['type' => 'entries', 'id' => $owner['id']], write: true)['draft']['id'];
        $draft = $this->call('elements_update', [
            'type' => 'entries',
            'id' => $draftId,
            'fields' => ['nemMatrix' => ['entries' => [['nemBlock' => ['id' => (string) $nested['id'], 'nemText' => 'Draft']]]]],
        ], write: true)['element'];
        [$copy] = $draft['nemMatrix'];

        self::assertNotSame($nested['id'], $copy['id']);
        self::assertSame('Draft', Entry::find()->id($copy['id'])->status(null)->one()->getFieldValue('nemText'));
        self::assertSame('Live', Entry::find()->id($nested['id'])->status(null)->one()->getFieldValue('nemText'));
    }

    public function testListOrdersAnOwnersNestedEntriesByPosition(): void
    {
        $owner = $this->call('elements_create', [
            'type' => 'entries',
            'attributes' => ['sectionId' => 3000, 'typeId' => 3000, 'title' => 'MCP nested order'],
            'fields' => ['nemMatrix' => ['entries' => [
                ['nemBlock' => ['nemText' => 'A']],
                ['nemBlock' => ['nemText' => 'B']],
                ['nemBlock' => ['nemText' => 'C']],
            ]]],
        ], write: true)['element'];
        [$a, $b, $c] = array_column($owner['nemMatrix'], 'id');
        $this->call('elements_update', [
            'type' => 'entries',
            'id' => $owner['id'],
            'fields' => ['nemMatrix' => ['sortOrder' => [$c, $a, $b]]],
        ], write: true);

        $list = fn (array $criteria): array => array_column($this->call('elements_list', ['type' => 'entries', 'criteria' => $criteria])['elements'], 'id');

        self::assertSame([$c, $a, $b], $list(['ownerId' => $owner['id']]));
        self::assertSame([$c, $b, $a], $list(['ownerId' => $owner['id'], 'orderBy' => 'elements.id desc']));

        // Queries that don't join the owners table still list
        self::assertNotEmpty($list(['ownerId' => null]));
        $this->call('elements_list', ['type' => 'addresses', 'criteria' => ['ownerId' => User::find()->admin()->one()->id]]);
    }

    public function testMovesNestedEntries(): void
    {
        $owner = $this->call('elements_create', [
            'type' => 'entries',
            'attributes' => ['sectionId' => 3000, 'typeId' => 3000, 'title' => 'MCP nested move'],
            'fields' => ['nemMatrix' => ['entries' => [
                ['nemBlock' => ['nemText' => 'A']],
                ['nemBlock' => ['nemText' => 'B', 'nemInnerMatrix' => ['entries' => [
                    ['nemBlock' => ['nemText' => 'X', 'nemInnerMatrix' => ['entries' => [['nemBlock' => ['nemText' => 'X1']]]]]],
                    ['nemBlock' => ['nemText' => 'Y']],
                ]]]],
            ]]],
        ], write: true)['element'];
        [$a, $b] = array_column($owner['nemMatrix'], 'id');
        $ownerId = $owner['id'];
        $texts = fn (int $ownerId, string $field): array => array_map(
            fn (Entry $entry): mixed => $entry->getFieldValue('nemText'),
            Entry::find()->owner(Entry::find()->id($ownerId)->drafts(null)->status(null)->one())->field($field)->drafts(null)->status(null)->all(),
        );
        [$x] = Entry::find()->ownerId($b)->field('nemInnerMatrix')->ids();

        // A dot path returns the whole tree along it in one call
        $tree = $this->call('elements_get', ['type' => 'entries', 'id' => $ownerId, 'fields' => ['nemMatrix.nemInnerMatrix.nemInnerMatrix']])['element'];
        self::assertSame('X1', Entry::find()->id($tree['nemMatrix'][1]['nemInnerMatrix'][0]['nemInnerMatrix'][0]['id'])->one()->getFieldValue('nemText'));

        // Within a field, the entry keeps its ID
        $moved = $this->call('nested_entries_move', ['id' => $b, 'ownerId' => $ownerId, 'position' => ['index' => 0]], write: true);
        self::assertSame($b, $moved['id']);
        self::assertSame([$b, $a], array_column($moved['entries'], 'id'));

        // Into another owner, a copy with its nested entries replaces it
        $moved = $this->call('nested_entries_move', ['id' => $x, 'ownerId' => $b, 'toOwnerId' => $ownerId, 'toField' => 'nemMatrix', 'position' => ['before' => $a]], write: true);
        self::assertNotSame($x, $moved['id']);
        self::assertSame([$b, $moved['id'], $a], array_column($moved['entries'], 'id'));
        self::assertSame(['X1'], $texts($moved['id'], 'nemInnerMatrix'));
        self::assertSame(['Y'], $texts($b, 'nemInnerMatrix'));

        // In a draft, only the draft changes
        $draftId = $this->call('drafts_create', ['type' => 'entries', 'id' => $ownerId], write: true)['draft']['id'];
        $this->call('nested_entries_move', ['id' => $a, 'ownerId' => $draftId, 'position' => ['index' => 0]], write: true);
        self::assertSame(['A', 'B', 'X'], $texts($draftId, 'nemMatrix'));
        self::assertSame(['B', 'X', 'A'], $texts($ownerId, 'nemMatrix'));

        // Out of a nested entry the draft has its own copy of, only the draft changes too
        $draftB = $this->call('elements_update', [
            'type' => 'entries',
            'id' => $draftId,
            'fields' => ['nemMatrix' => ['entries' => [['nemBlock' => ['id' => (string) $b, 'nemText' => 'B']]]]],
        ], write: true)['element']['nemMatrix'][1]['id'];
        [$y] = Entry::find()->ownerId($draftB)->field('nemInnerMatrix')->drafts(null)->status(null)->ids();
        $this->call('nested_entries_move', ['id' => $y, 'ownerId' => $draftB, 'toOwnerId' => $draftId, 'toField' => 'nemMatrix'], write: true);
        self::assertSame(['A', 'B', 'X', 'Y'], $texts($draftId, 'nemMatrix'));
        self::assertSame(['B', 'X', 'A'], $texts($ownerId, 'nemMatrix'));
        self::assertSame(['Y'], $texts($b, 'nemInnerMatrix'));

        self::assertStringContainsString('into itself', (string) $this->call('nested_entries_move', ['id' => $b, 'ownerId' => $ownerId, 'toOwnerId' => $b, 'toField' => 'nemInnerMatrix'], write: true, error: true)['error']);
    }

    public function testMovesNestedEntriesInTheGivenSite(): void
    {
        $ownerId = $this->call('elements_create', [
            'type' => 'entries',
            'attributes' => ['sectionId' => 3000, 'typeId' => 3000, 'title' => 'MCP localized move'],
        ], write: true)['element']['id'];
        // The field doesn’t propagate, so these entries exist only in site 1000
        $owner = $this->call('elements_update', [
            'type' => 'entries',
            'id' => $ownerId,
            'siteId' => 1000,
            'fields' => ['nemMatrix' => ['entries' => [['nemBlock' => ['nemText' => 'A']], ['nemBlock' => ['nemText' => 'B']]]]],
        ], write: true)['element'];
        [$a, $b] = array_column($owner['nemMatrix'], 'id');

        $moved = $this->call('nested_entries_move', ['id' => $b, 'ownerId' => $ownerId, 'siteId' => 1000, 'position' => ['index' => 0]], write: true);

        self::assertSame([$b, $a], array_column($moved['entries'], 'id'));
    }

    public function testDeletesRequireAccessToTheRequestedSite(): void
    {
        // The section propagates to sites 1 and 1000
        $entryId = $this->call('elements_create', [
            'type' => 'entries',
            'attributes' => ['sectionId' => 3000, 'typeId' => 3000, 'title' => 'MCP site-scoped delete'],
        ], write: true)['element']['id'];
        $draftId = $this->call('drafts_create', ['type' => 'entries', 'id' => $entryId], write: true)['draft']['id'];

        $sectionUid = 'nem-section----------------------uid';
        $user = new User(['username' => 'mcp-site-deleter', 'email' => 'mcp-site-deleter@example.com', 'active' => true]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user, false));
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
            'accessCp',
            sprintf('editSite:%s', Craft::$app->getSites()->getSiteById(1)->uid),
            "viewEntries:$sectionUid",
            "deleteEntries:$sectionUid",
            "viewPeerEntries:$sectionUid",
            "deletePeerEntries:$sectionUid",
            "viewPeerEntryDrafts:$sectionUid",
            "deletePeerEntryDrafts:$sectionUid",
        ]);

        try {
            Craft::$app->getUser()->setIdentity(User::find()->id($user->id)->status(null)->one());

            // Site 1000 isn't editable by the user, so neither the draft nor the entry can be deleted through it
            $this->call('drafts_delete', ['type' => 'entries', 'id' => $draftId, 'siteId' => 1000], write: true, error: true);
            $this->call('elements_delete', ['type' => 'entries', 'id' => $entryId, 'siteId' => 1000], write: true, error: true);

            foreach ([1, 1000] as $siteId) {
                self::assertNotNull(Entry::find()->id($entryId)->siteId($siteId)->status(null)->one());
                self::assertNotNull(Entry::find()->id($draftId)->drafts()->siteId($siteId)->status(null)->one());
            }

            // Through site 1, which the user can edit, deleting still works as it does in the control panel
            self::assertSame(['deleted' => true], $this->call('drafts_delete', ['type' => 'entries', 'id' => $draftId, 'siteId' => 1], write: true));
            self::assertSame(['deleted' => true], $this->call('elements_delete', ['type' => 'entries', 'id' => $entryId, 'siteId' => 1], write: true));
            self::assertNull(Entry::find()->id($entryId)->siteId(1)->status(null)->one());
        } finally {
            Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
            Craft::$app->getElements()->deleteElement($user, true);
        }
    }

    public function testPreviewUrlsTokenizeDisabledEntriesAndDrafts(): void
    {
        $entryId = $this->call('elements_create', [
            'type' => 'entries',
            'attributes' => ['sectionId' => 1003, 'typeId' => 1003, 'title' => 'MCP preview', 'enabled' => false],
        ], write: true)['element']['id'];
        $entry = Entry::find()->id($entryId)->status(null)->one();
        $section = $entry->getSection();
        $section->previewTargets = [['label' => 'Primary entry page', 'urlFormat' => '{url}']];
        $draftId = $this->call('drafts_create', ['type' => 'entries', 'id' => $entry->id], write: true)['draft']['id'];
        $tokenRoute = function (string $url): array|false {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
            return Craft::$app->getTokens()->getTokenRoute($params[Craft::$app->getConfig()->getGeneral()->tokenParam]);
        };

        $result = $this->call('elements_preview_url', ['type' => 'entries', 'id' => $entry->id]);
        [$target] = $result['targets'];
        self::assertStringStartsWith($entry->getUrl() . '?', $target['url']);
        self::assertSame(['preview/preview', [
            'elementType' => Entry::class,
            'canonicalId' => $entry->id,
            'siteId' => $entry->siteId,
            'draftId' => null,
        ]], $tokenRoute($target['url']));
        self::assertGreaterThan(time(), strtotime($result['expires_at']));

        // A draft's URL previews the draft, not its canonical entry
        $draftUrl = $this->call('elements_preview_url', ['type' => 'entries', 'id' => $draftId])['targets'][0]['url'];
        self::assertSame(['preview/preview', [
            'elementType' => Entry::class,
            'canonicalId' => $entry->id,
            'siteId' => $entry->siteId,
            'draftId' => Entry::find()->id($draftId)->drafts()->status(null)->one()->draftId,
        ]], $tokenRoute($draftUrl));

        // Users have no URLs
        $error = $this->call('elements_preview_url', ['type' => 'users', 'id' => User::find()->admin()->one()->id], error: true)['error'];
        self::assertStringContainsString('no URL to preview', (string) $error);

        // Users who can't view the entry can't get a URL for it
        $user = new User(['username' => 'mcp-previewer', 'email' => 'mcp-previewer@example.com', 'active' => true]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user, false));
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp']);

        try {
            Craft::$app->getUser()->setIdentity(User::find()->id($user->id)->status(null)->one());
            $error = $this->call('elements_preview_url', ['type' => 'entries', 'id' => $entry->id], error: true)['error'];
            self::assertStringContainsString('not found', (string) $error);
        } finally {
            Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
            Craft::$app->getElements()->deleteElement($user, true);
        }
    }

    public function testAdminWithoutFullAccessCannotSetRestrictedUserAttributes(): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        /** @var User $target */
        $target = User::find()->admin(false)->status(null)->addSelect(['users.password'])->one();
        $password = $target->password;

        foreach ([['admin' => true], ['newPassword' => 'Changed-password-1'], ['username' => 'renamed'], ['email' => 'renamed@crafttest.com']] as $attributes) {
            $result = $this->call('elements_update', ['type' => 'users', 'id' => $target->id, 'attributes' => $attributes], write: true, error: true);
            self::assertStringContainsString(array_key_first($attributes), (string) $result['error']);
            self::assertStringContainsString('restricted user attributes', (string) $result['error']);
        }

        $result = $this->call('elements_create', ['type' => 'users', 'attributes' => [
            'email' => 'mcp-admin@crafttest.com',
            'username' => 'mcp-admin',
            'admin' => true,
        ]], write: true, error: true);
        self::assertStringContainsString('admin', (string) $result['error']);
        self::assertNull(User::find()->username('mcp-admin')->status(null)->one());

        $saved = User::find()->id($target->id)->status(null)->addSelect(['users.password'])->one();
        self::assertFalse($saved->admin);
        self::assertSame($password, $saved->password);
        self::assertSame($target->username, $saved->username);
        self::assertSame($target->email, $saved->email);

        // Attributes any user with the right permissions may set still work
        $updated = $this->call('elements_update', ['type' => 'users', 'id' => $target->id, 'attributes' => ['firstName' => 'Renamed']], write: true)['element'];
        self::assertSame('Renamed', $updated['firstName']);
    }

    public function testAdminWithFullAccessCanSetRestrictedUserAttributes(): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        /** @var User $target */
        $target = User::find()->admin(false)->status(null)->one();

        $updated = $this->call('elements_update', ['type' => 'users', 'id' => $target->id, 'attributes' => ['admin' => true]], scopes: [Mcp::SCOPE_READ, Mcp::SCOPE_WRITE, Mcp::SCOPE_ADMIN])['element'];

        self::assertTrue($updated['admin']);
        self::assertTrue(User::find()->id($target->id)->status(null)->one()->admin);
    }

    public function testAdminWithoutFullAccessCannotAssignPermissions(): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        /** @var User $target */
        $target = User::find()->admin(false)->status(null)->one();
        $fullAccess = [Mcp::SCOPE_READ, Mcp::SCOPE_WRITE, Mcp::SCOPE_ADMIN];
        // Nested permissions are only saved with their parents
        $permissions = ['accessCp', 'viewUsers', 'editUsers', 'administrateUsers'];
        // Each MCP request runs in its own process, so drop the permissions this one has cached
        $has = function (string $permission) use ($target): bool {
            Craft::$app->getUserPermissions()->reset();
            return Craft::$app->getUserPermissions()->doesUserHavePermission($target->id, $permission);
        };

        $result = $this->call('user_permissions_user_set', ['permissions' => $permissions, 'userId' => $target->id], write: true, error: true);
        self::assertStringContainsString('requires full access', (string) $result['error']);
        $result = $this->call('user_permissions_user_update', ['add' => $permissions, 'userId' => $target->id], write: true, error: true);
        self::assertStringContainsString('requires full access', (string) $result['error']);
        self::assertFalse($has('administrateUsers'));
        self::assertFalse($has('accessCp'));

        // With full access the admin can assign them, and without it they can still keep or remove what the user has
        $this->call('user_permissions_user_set', ['permissions' => $permissions, 'userId' => $target->id], scopes: $fullAccess);
        self::assertTrue($has('administrateUsers'));
        $this->call('user_permissions_user_update', ['remove' => ['administrateUsers'], 'userId' => $target->id], write: true);
        self::assertFalse($has('administrateUsers'));
        self::assertTrue($has('editUsers'));

        // An admin target has every permission, but that doesn't let a client without full access grant new ones
        Db::update(Table::USERS, ['admin' => true], ['id' => $target->id]);
        $result = $this->call('user_permissions_user_update', ['add' => ['administrateUsers'], 'userId' => $target->id], write: true, error: true);
        self::assertStringContainsString('requires full access', (string) $result['error']);
        Db::update(Table::USERS, ['admin' => false], ['id' => $target->id]);
        self::assertFalse($has('administrateUsers'));
    }

    public function testAdminWithoutFullAccessCannotCopyGroupPermissions(): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        /** @var User $target */
        $target = User::find()->admin(false)->status(null)->one();
        Craft::$app->getUserPermissions()->saveGroupPermissions(1000, ['accessCp']);
        Craft::$app->getUsers()->assignUserToGroups($target->id, [1000]);

        // The user has accessCp through its group, but a client without full access can't make it a direct grant
        $result = $this->call('user_permissions_user_set', ['permissions' => ['accessCp'], 'userId' => $target->id], write: true, error: true);
        self::assertStringContainsString('requires full access', (string) $result['error']);
        self::assertSame([], $this->call('user_permissions_user_get', ['userId' => $target->id])['directPermissions']);
    }

    private function call(string $tool, array $arguments, bool $write = false, bool $error = false, ?array $scopes = null): array
    {
        Craft::$app->get('mcp')->tokenScopes = $scopes ?? ($write ? [Mcp::SCOPE_READ, Mcp::SCOPE_WRITE] : [Mcp::SCOPE_READ]);
        $container = Craft::$app->get('mcp')->getCapabilityContainer();
        $request = new ServerRequest('POST', 'http://localhost/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => $tool,
        ], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => $tool,
            'arguments' => $arguments,
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => (object)[],
            ],
        ]]));
        $response = $container->get(ServerFactory::class)->authenticated()->run(new StreamableHttpTransport(
            request: $request,
            middleware: $container->get(HttpTransportMiddleware::class)->forRequest($request),
        ));
        $body = (string)$response->getBody();
        $result = json_decode($body, true)['result'] ?? null;
        self::assertIsArray($result, $body);
        self::assertSame($error, $result['isError'] ?? false, $body);

        if ($error) {
            return ['error' => $result['content'][0]['text']];
        }

        return $result['structuredContent'] ?? json_decode($result['content'][0]['text'], true);
    }
}
