<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\functional\users;

use Craft;
use craft\db\Table;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\UserGroup;
use FunctionalTester;

/**
 * Test editing of a user.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class EditUserCest
{
    /**
     * @var string
     */
    public string $cpTrigger;

    /**
     * @var User|null
     */
    public ?User $currentUser = null;

    /**
     * @param FunctionalTester $I
     */
    public function _before(FunctionalTester $I)
    {
        $this->currentUser = User::find()
            ->admin()
            ->one();

        $I->amLoggedInAs($this->currentUser);
        $this->cpTrigger = Craft::$app->getConfig()->getGeneral()->cpTrigger;

        Craft::$app->edition = CmsEdition::Pro;
    }

    /**
     * @param FunctionalTester $I
     */
    public function testMyAccountPage(FunctionalTester $I): void
    {
        $I->amOnPage('/' . $this->cpTrigger . '/myaccount');

        $I->see('My Account');

        $I->submitForm('#main-form', [
            'fullName' => 'IM A CHANGED FULLNAME',
        ]);

        $I->seeInTitle('Users');

        /** @var User $user */
        $user = User::find()
            ->id($this->currentUser->id)
            ->one();

        // Check that the Db was updated.
        $I->assertSame(
            'IM A CHANGED FULLNAME',
            $user->fullName
        );
    }

    public function testSavingPermissionsKeepsUnregisteredOnes(FunctionalTester $I): void
    {
        $group = new UserGroup(['name' => 'Editors', 'handle' => 'editors']);
        Craft::$app->getUserGroups()->saveGroup($group);
        // A permission that isn't registered right now, such as a disabled plugin's
        Craft::$app->getProjectConfig()->set("users.groups.$group->uid.permissions", ['accesscp', 'myplugin:useapi']);

        $I->amOnPage("/$this->cpTrigger/settings/users/groups/$group->id");
        $I->submitForm('#main-form', []);

        $permissions = Craft::$app->getUserPermissions()->getPermissionsByGroupId($group->id);
        $I->assertContains('accesscp', $permissions);
        $I->assertContains('myplugin:useapi', $permissions);
    }

    public function testSavingUserPermissionsKeepsOnlyTheirOwnUnregisteredOnes(FunctionalTester $I): void
    {
        $group = new UserGroup(['name' => 'Authors', 'handle' => 'authors']);
        Craft::$app->getUserGroups()->saveGroup($group);
        Craft::$app->getProjectConfig()->set("users.groups.$group->uid.permissions", ['accesscp', 'myplugin:fromgroup']);

        $user = new User([
            'username' => 'perms-' . StringHelper::randomString(6),
            'email' => 'perms-' . StringHelper::randomString(6) . '@example.com',
            'active' => true,
        ]);
        Craft::$app->getElements()->saveElement($user, false);
        Craft::$app->getUsers()->assignUserToGroups($user->id, [$group->id]);
        // A direct grant of a permission that isn't registered right now, such as a disabled plugin's
        Db::insert(Table::USERPERMISSIONS, ['name' => 'myplugin:direct']);
        Db::insert(Table::USERPERMISSIONS_USERS, [
            'permissionId' => Craft::$app->getDb()->getLastInsertID(Table::USERPERMISSIONS),
            'userId' => $user->id,
        ]);

        // Only the user's own grant is posted back, so removing the group can't turn its permissions into new grants
        $I->amOnPage("/$this->cpTrigger/users/$user->id/permissions");
        $I->seeElement('input[type=hidden][name="permissions[]"][value="myplugin:direct"]');
        $I->dontSeeElement('input[type=hidden][name="permissions[]"][value="myplugin:fromgroup"]');

        $I->submitForm('#main-form', []);

        Craft::$app->getUserPermissions()->reset();
        $I->assertContains('myplugin:direct', Craft::$app->getUserPermissions()->getPermissionsByUserId($user->id));
    }

    public function testTokensPageExplainsMissingOAuthKeys(FunctionalTester $I): void
    {
        $config = Craft::$app->getConfig()->getOAuth();
        $config->privateKey = '@undefined/oauth-private.key';
        $config->publicKey = '@storage/missing-oauth-public.key';

        $I->amOnPage('/' . $this->cpTrigger . '/myaccount/tokens');
        $I->seeResponseCodeIs(200);
        $I->see('Tokens can’t be created until Craft has OAuth signing keys.');
        $I->dontSeeElement('#new-token-btn');

        $config->privateKey = $config->publicKey = null;
    }

    public function testTokensPageExplainsInvalidOAuthKeys(FunctionalTester $I): void
    {
        $config = Craft::$app->getConfig()->getOAuth();
        $path = Craft::$app->getPath()->getStoragePath() . '/invalid-oauth.key';
        file_put_contents($path, 'not a key');
        $config->privateKey = $config->publicKey = $path;

        $I->amOnPage('/' . $this->cpTrigger . '/myaccount/tokens');
        $I->seeResponseCodeIs(200);
        $I->see('Tokens can’t be created until Craft has OAuth signing keys.');

        $config->privateKey = $config->publicKey = null;
        unlink($path);
    }

    public function testTokensCantBeCreatedWithoutOAuthKeys(FunctionalTester $I): void
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $elevatedSessionDuration = $general->elevatedSessionDuration;
        $general->elevatedSessionDuration = 0;
        $config = Craft::$app->getConfig()->getOAuth();
        $config->privateKey = $config->publicKey = '@storage/missing-oauth.key';

        $I->amOnPage('/' . $this->cpTrigger . '/myaccount');
        $csrfToken = $I->grabValueFrom(sprintf('#main-form input[name="%s"]', $general->csrfTokenName));
        $I->haveHttpHeader('Accept', 'application/json');

        $I->sendAjaxGetRequest('/' . $this->cpTrigger . '/actions/users/token-modal');
        $I->seeResponseCodeIs(400);
        $I->see('Tokens can’t be created until Craft has OAuth signing keys.');

        $I->sendAjaxPostRequest('/' . $this->cpTrigger . '/actions/users/create-token', [
            $general->csrfTokenName => $csrfToken,
            'name' => 'Build script',
            'scopes' => ['graphql:read'],
            'expiresIn' => '7',
        ]);
        $I->seeResponseCodeIs(400);
        $I->see('Tokens can’t be created until Craft has OAuth signing keys.');

        $config->privateKey = $config->publicKey = null;
        $general->elevatedSessionDuration = $elevatedSessionDuration;
    }

    public function testTokensPageIsHiddenFromNonAdminsWithoutOAuthKeys(FunctionalTester $I): void
    {
        $config = Craft::$app->getConfig()->getOAuth();
        $config->privateKey = $config->publicKey = '@storage/missing-oauth.key';

        $user = new User([
            'username' => 'tokens-' . StringHelper::randomString(6),
            'email' => 'tokens-' . StringHelper::randomString(6) . '@example.com',
            'active' => true,
        ]);
        Craft::$app->getElements()->saveElement($user, false);
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp']);
        $I->amLoggedInAs($user);

        $I->amOnPage('/' . $this->cpTrigger . '/myaccount');
        $I->seeResponseCodeIs(200);
        $I->dontSeeElement('a[href$="/myaccount/tokens"]');

        $I->amOnPage('/' . $this->cpTrigger . '/myaccount/tokens');
        $I->seeResponseCodeIs(403);

        $config->privateKey = $config->publicKey = null;
        Craft::$app->getElements()->deleteElement($user, true);
    }

    public function testTokensPageWithOAuthKeys(FunctionalTester $I): void
    {
        $config = Craft::$app->getConfig()->getOAuth();
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $config->privateKey);
        $config->publicKey = openssl_pkey_get_details($key)['key'];

        $I->amOnPage('/' . $this->cpTrigger . '/myaccount/tokens');
        $I->dontSee('Tokens can’t be created until Craft has OAuth signing keys.');
        $I->seeElement('#new-token-btn');

        $config->privateKey = $config->publicKey = null;
    }
}
