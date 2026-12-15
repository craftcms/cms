<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\functional;

use Craft;
use craft\config\OAuthConfig;
use craft\db\Query;
use craft\db\Table;
use FunctionalTester;

/**
 * Tests OAuth client registration.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.0
 */
class OAuthRegistrationCest
{
    private OAuthConfig $config;
    private int|false $registrationRateLimit;
    private int $registrationRateLimitDuration;

    public function _before(FunctionalTester $I): void
    {
        $this->config = Craft::$app->getConfig()->getOAuth();
        $this->registrationRateLimit = $this->config->registrationRateLimit;
        $this->registrationRateLimitDuration = $this->config->registrationRateLimitDuration;

        // Start each test with fresh rate limit allowances
        Craft::$app->getCache()->flush();
    }

    public function _after(FunctionalTester $I): void
    {
        $this->config->registrationRateLimit = $this->registrationRateLimit;
        $this->config->registrationRateLimitDuration = $this->registrationRateLimitDuration;
    }

    public function testRegistrationIsRateLimited(FunctionalTester $I): void
    {
        $this->config->registrationRateLimit = 2;
        $this->config->registrationRateLimitDuration = 3600;

        $this->register($I);
        $I->seeResponseCodeIs(201);
        $this->register($I);
        $I->seeResponseCodeIs(201);
        $this->register($I);
        $I->seeResponseCodeIs(429);

        // The limit only applies to registration
        $cpTrigger = Craft::$app->getConfig()->getGeneral()->cpTrigger;
        $I->amOnPage("/$cpTrigger/oauth/mcp/authorize");
        $I->dontSeeResponseCodeIs(429);

        // Disabling it lifts it
        $this->config->registrationRateLimit = false;
        $this->register($I);
        $I->seeResponseCodeIs(201);
    }

    public function testRegisteredClientsStartUnauthorized(FunctionalTester $I): void
    {
        // Garbage collection relies on this to find clients that were never authorized
        $this->register($I);
        $I->seeResponseCodeIs(201);
        $clientId = json_decode($I->grabPageSource(), true)['client_id'];
        $I->assertNull((new Query())->select('updated_at')->from(Table::OAUTH_CLIENTS)->where(['id' => $clientId])->scalar());
    }

    public function testConfidentialClientsGetASecret(FunctionalTester $I): void
    {
        $this->register($I, ['token_endpoint_auth_method' => 'client_secret_post']);
        $I->seeResponseCodeIs(201);
        $response = json_decode($I->grabPageSource(), true);
        $I->assertSame('client_secret_post', $response['token_endpoint_auth_method']);
        $I->assertSame(0, $response['client_secret_expires_at']);
        $hash = (new Query())->select('secret')->from(Table::OAUTH_CLIENTS)->where(['id' => $response['client_id']])->scalar();
        $I->assertNotSame($response['client_secret'], $hash);
        $I->assertTrue(password_verify($response['client_secret'], $hash));

        $cpTrigger = Craft::$app->getConfig()->getGeneral()->cpTrigger;
        $I->sendAjaxPostRequest("/$cpTrigger/oauth/mcp/token", [
            'grant_type' => 'refresh_token',
            'refresh_token' => 'token',
            'client_id' => $response['client_id'],
            'client_secret' => 'wrong',
        ]);
        $I->seeResponseCodeIs(401);
        $I->assertSame('invalid_client', json_decode($I->grabPageSource(), true)['error']);

        // Public clients don’t
        $this->register($I);
        $response = json_decode($I->grabPageSource(), true);
        $I->assertSame('none', $response['token_endpoint_auth_method']);
        $I->assertArrayNotHasKey('client_secret', $response);
        $I->assertNull((new Query())->select('secret')->from(Table::OAUTH_CLIENTS)->where(['id' => $response['client_id']])->scalar());

        $this->register($I, ['token_endpoint_auth_method' => 'private_key_jwt']);
        $I->seeResponseCodeIs(400);
    }

    private function register(FunctionalTester $I, array $data = []): void
    {
        $cpTrigger = Craft::$app->getConfig()->getGeneral()->cpTrigger;
        $I->sendAjaxPostRequest("/$cpTrigger/oauth/mcp/register", $data + [
            'client_name' => 'Test client',
            'redirect_uris' => ['https://client.example/callback'],
        ]);
    }
}
