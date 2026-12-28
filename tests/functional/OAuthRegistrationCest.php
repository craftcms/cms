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
    private ?string $privateKey = null;
    private ?string $publicKey = null;

    public function _before(FunctionalTester $I): void
    {
        $this->config = Craft::$app->getConfig()->getOAuth();
        $this->registrationRateLimit = $this->config->registrationRateLimit;
        $this->privateKey = $this->config->privateKey;
        $this->publicKey = $this->config->publicKey;
        $this->registrationRateLimitDuration = $this->config->registrationRateLimitDuration;

        // Start each test with fresh rate limit allowances
        Craft::$app->getCache()->flush();
    }

    public function _after(FunctionalTester $I): void
    {
        $this->config->registrationRateLimit = $this->registrationRateLimit;
        $this->config->registrationRateLimitDuration = $this->registrationRateLimitDuration;
        $this->config->privateKey = $this->privateKey;
        $this->config->publicKey = $this->publicKey;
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

        // The right secret gets past client authentication whether it's padded or sent via HTTP basic auth, as League
        // reads it, and fails later on the bogus refresh token instead
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $this->config->privateKey);
        $this->config->publicKey = openssl_pkey_get_details($key)['key'];
        $tokenUrl = "/$cpTrigger/oauth/mcp/token";
        $refresh = ['grant_type' => 'refresh_token', 'refresh_token' => 'token'];
        $I->sendAjaxPostRequest($tokenUrl, $refresh + ['client_id' => $response['client_id'], 'client_secret' => " {$response['client_secret']} "]);
        $I->assertSame('invalid_grant', json_decode($I->grabPageSource(), true)['error']);
        $I->haveHttpHeader('Authorization', 'Basic ' . base64_encode("{$response['client_id']}:{$response['client_secret']}"));
        $I->sendAjaxPostRequest($tokenUrl, $refresh + ['client_secret' => ' ']);
        $I->assertSame('invalid_grant', json_decode($I->grabPageSource(), true)['error']);
        // League rejects malformed body credentials as malformed, without falling back to the Basic header's
        $I->haveHttpHeader('Authorization', 'Basic ' . base64_encode("{$response['client_id']}:wrong"));
        $I->sendAjaxPostRequest($tokenUrl, $refresh + ['client_secret' => ['wrong']]);
        $I->assertSame('invalid_request', json_decode($I->grabPageSource(), true)['error']);
        $I->deleteHeader('Authorization');

        // Public clients don’t
        $this->register($I);
        $response = json_decode($I->grabPageSource(), true);
        $I->assertSame('none', $response['token_endpoint_auth_method']);
        $I->assertArrayNotHasKey('client_secret', $response);
        $I->assertNull((new Query())->select('secret')->from(Table::OAUTH_CLIENTS)->where(['id' => $response['client_id']])->scalar());

        $this->register($I, ['token_endpoint_auth_method' => 'private_key_jwt']);
        $I->seeResponseCodeIs(400);
    }

    public function testBasicAuthIsUnavailableWithBasicHttpAuthLogins(FunctionalTester $I): void
    {
        // enableBasicHttpAuth treats HTTP basic auth headers as user credentials
        $general = Craft::$app->getConfig()->getGeneral();
        $general->enableBasicHttpAuth = true;
        try {
            $I->assertSame(['none', 'client_secret_post'], Craft::$app->getOAuth()->metadata('mcp')['token_endpoint_auth_methods_supported']);
            $this->register($I, ['token_endpoint_auth_method' => 'client_secret_basic']);
            $I->seeResponseCodeIs(400);
            $this->register($I, ['token_endpoint_auth_method' => 'client_secret_post']);
            $I->seeResponseCodeIs(201);
        } finally {
            $general->enableBasicHttpAuth = false;
        }
        $I->assertContains('client_secret_basic', Craft::$app->getOAuth()->metadata('mcp')['token_endpoint_auth_methods_supported']);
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
