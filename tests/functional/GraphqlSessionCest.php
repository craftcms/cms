<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\functional;

use Craft;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use craft\models\GqlToken;
use FunctionalTester;

/**
 * Tests GraphQL API requests authenticated with the session, from domains listed in the `statefulDomains` config setting.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class GraphqlSessionCest
{
    private const ORIGIN = 'https://spa.example.com';

    /**
     * Only users who can query other users have a `users` field, so its presence shows which schema a request got.
     */
    private const QUERY = '{ ping users(email: "nobody@example.com") { id } }';

    public function _before(FunctionalTester $I): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        Craft::$app->getConfig()->getGeneral()->statefulDomains = ['spa.example.com'];

        // Enable the public schema, which can't query users
        $gql = Craft::$app->getGql();
        $token = $gql->getPublicToken();
        $token->enabled = true;
        $schema = $token->getSchema();
        $schema->scope = [$this->siteScope()];
        $gql->saveSchema($schema);
        $gql->saveToken($token);
    }

    public function _after(FunctionalTester $I): void
    {
        Craft::$app->getConfig()->getGeneral()->statefulDomains = [];
    }

    public function testSignedInUsersGetTheirOwnSchema(FunctionalTester $I): void
    {
        $I->amLoggedInAs($this->user(['viewUsers']));
        $csrf = $this->csrfToken($I);

        $data = $this->graphql($I, ['Origin' => self::ORIGIN, 'X-CSRF-Token' => $csrf]);
        $I->assertSame(['ping' => 'pong', 'users' => []], $data['data']);

        $headers = Craft::$app->getResponse()->getHeaders();
        $I->assertSame(self::ORIGIN, $headers->get('Access-Control-Allow-Origin'));
        $I->assertSame('true', $headers->get('Access-Control-Allow-Credentials'));
        $I->assertTrue(Craft::$app->getGql()->getActiveSchema()->session);
    }

    public function testUsersWithoutGraphqlAccessGetThePublicSchema(FunctionalTester $I): void
    {
        $I->amLoggedInAs($this->user(['viewUsers'], false));
        $csrf = $this->csrfToken($I);

        $data = $this->graphql($I, ['Origin' => self::ORIGIN, 'X-CSRF-Token' => $csrf]);
        $I->assertStringContainsString('Cannot query field "users"', $data['errors'][0]['message']);
    }

    public function testSignedInRequestsNeedAValidCsrfToken(FunctionalTester $I): void
    {
        $I->amLoggedInAs($this->user(['viewUsers']));
        $this->csrfToken($I);

        $this->graphql($I, ['Origin' => self::ORIGIN], 400);
        $this->graphql($I, ['Origin' => self::ORIGIN, 'X-CSRF-Token' => 'nope'], 400);
    }

    public function testGuestsGetThePublicSchemaWithTheirSession(FunctionalTester $I): void
    {
        // Without a CSRF token, nothing changes for guests
        $data = $this->graphql($I, ['Origin' => self::ORIGIN], query: '{ ping }');
        $I->assertSame('pong', $data['data']['ping']);
        $I->assertFalse(Craft::$app->getGql()->getActiveSchema()->session);

        $csrf = $this->csrfToken($I);
        $data = $this->graphql($I, ['Origin' => self::ORIGIN, 'X-CSRF-Token' => $csrf], query: '{ ping }');
        $I->assertSame('pong', $data['data']['ping']);
        $I->assertTrue(Craft::$app->getGql()->getActiveSchema()->session);

        $this->graphql($I, ['Origin' => self::ORIGIN, 'X-CSRF-Token' => 'nope'], 400, '{ ping }');
    }

    public function testUnlistedOriginsDontGetTheSession(FunctionalTester $I): void
    {
        $I->amLoggedInAs($this->user(['viewUsers']));
        $csrf = $this->csrfToken($I);

        // Treated like any other request without a token, so the user's own schema doesn't apply
        $data = $this->graphql($I, ['Origin' => 'https://evil.example.com', 'X-CSRF-Token' => $csrf]);
        $I->assertStringContainsString('Cannot query field "users"', $data['errors'][0]['message']);
        $I->assertNotSame('https://evil.example.com', Craft::$app->getResponse()->getHeaders()->get('Access-Control-Allow-Origin'));
        $I->assertFalse(Craft::$app->getGql()->getActiveSchema()->session);
    }

    public function testGraphqlTokensTakePrecedence(FunctionalTester $I): void
    {
        $gql = Craft::$app->getGql();
        $schema = new GqlSchema(['name' => 'Ping only', 'scope' => [$this->siteScope()]]);
        $gql->saveSchema($schema);
        $token = new GqlToken([
            'name' => 'Ping only',
            'accessToken' => StringHelper::randomString(32),
            'enabled' => true,
            'schemaId' => $schema->id,
        ]);
        $gql->saveToken($token);

        $I->amLoggedInAs($this->user(['viewUsers']));

        // No CSRF token is needed, and the token's schema can't query users
        $data = $this->graphql($I, ['Origin' => self::ORIGIN, 'X-Craft-Gql-Token' => $token->accessToken]);
        $I->assertStringContainsString('Cannot query field "users"', $data['errors'][0]['message']);
    }

    public function testResponsesVaryByOrigin(FunctionalTester $I): void
    {
        // Caches must not give a response without CORS headers to a stateful domain
        $this->graphql($I, [], query: '{ ping }');
        $I->assertContains('Origin', $this->vary());

        Craft::$app->getConfig()->getGeneral()->statefulDomains = [];
        $this->graphql($I, [], query: '{ ping }');
        $I->assertNotContains('Origin', $this->vary());
    }

    private function siteScope(): string
    {
        return 'sites.' . Craft::$app->getSites()->getPrimarySite()->uid . ':read';
    }

    private function user(array $permissions, bool $accessGraphql = true): User
    {
        if ($accessGraphql) {
            $permissions[] = 'accessGraphql';
        }

        $user = new User([
            'username' => 'gql-' . StringHelper::randomString(6),
            'email' => 'gql-' . StringHelper::randomString(6) . '@example.com',
            'active' => true,
        ]);
        Craft::$app->getElements()->saveElement($user, false);
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);

        return $user;
    }

    private function csrfToken(FunctionalTester $I): string
    {
        $I->haveHttpHeader('Accept', 'application/json');
        $I->amOnPage('/actions/users/session-info');
        $I->deleteHeader('Accept');

        return Json::decode($I->grabPageSource())['csrfTokenValue'];
    }

    private function graphql(FunctionalTester $I, array $headers, int $status = 200, string $query = self::QUERY): array
    {
        Craft::$app->getGql()->flushCaches();
        foreach (['Origin', 'X-CSRF-Token', 'X-Craft-Gql-Token'] as $name) {
            $I->deleteHeader($name);
        }
        foreach ($headers as $name => $value) {
            $I->haveHttpHeader($name, $value);
        }
        $I->sendAjaxPostRequest('/actions/graphql/api', ['query' => $query]);
        $I->seeResponseCodeIs($status);

        return Json::decode($I->grabPageSource()) ?? [];
    }

    private function vary(): array
    {
        return array_map(trim(...), explode(',', implode(',', (array)Craft::$app->getResponse()->getHeaders()->get('Vary', [], false))));
    }
}
