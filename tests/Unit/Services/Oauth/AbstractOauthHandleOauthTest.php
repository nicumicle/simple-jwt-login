<?php

namespace SimpleJwtLoginTests\Unit\Services\Oauth;

use SimpleJWTLogin\ErrorCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Modules\Settings\AuditLogSettings;
use SimpleJWTLogin\Modules\Settings\AuthenticationSettings;
use SimpleJWTLogin\Modules\Settings\GeneralSettings;
use SimpleJWTLogin\Modules\Settings\HooksSettings;
use SimpleJWTLogin\Modules\Settings\IntegrationsSettings;
use SimpleJWTLogin\Modules\Settings\PermissionsSettings;
use SimpleJWTLogin\Modules\Settings\RegisterSettings;
use SimpleJWTLogin\Modules\Settings\ThirdParty\TwoFactorSettings;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;
use SimpleJWTLogin\Services\Integrations\TwoFactor\TwoFactorBridge;
use stdClass;

class AbstractOauthHandleOauthTest extends TestCase
{
    /** @var \PHPUnit\Framework\MockObject\MockObject|WordPressDataInterface */
    private $wpData;

    /** @var \PHPUnit\Framework\MockObject\MockObject|SimpleJWTLoginSettings */
    private $settings;

    public function setUp(): void
    {
        parent::setUp();

        $this->wpData = $this->createMock(WordPressDataInterface::class);

        $generalSettings = $this->createStub(GeneralSettings::class);
        $generalSettings->method('isSafeRedirectEnabled')->willReturn(false);

        $tfaSettings = $this->createStub(TwoFactorSettings::class);
        $tfaSettings->method('isEnabled')->willReturn(false);

        $integrationsSettings = $this->createStub(IntegrationsSettings::class);
        $integrationsSettings->method('twoFactor')->willReturn($tfaSettings);

        $auditLogSettings = $this->createStub(AuditLogSettings::class);
        $auditLogSettings->method('isAuditEventEnabled')->willReturn(false);

        $this->settings = $this->createStub(SimpleJWTLoginSettings::class);
        $this->settings->method('getGeneralSettings')->willReturn($generalSettings);
        $this->settings->method('getIntegrationsSettings')->willReturn($integrationsSettings);
        $this->settings->method('getAuditLogSettings')->willReturn($auditLogSettings);
        $this->settings->method('getRegisterSettings')->willReturn($this->makeRegisterSettingsStub());
        // Permissions off.
        $this->settings->method('getAuthenticationSettings')->willReturn(new AuthenticationSettings());
        $this->settings->method('getHooksSettings')->willReturn(new HooksSettings());
        $this->settings->method('getPermissionsSettings')->willReturn(new PermissionsSettings());
        $this->settings->method('generateExampleLink')
            ->willReturn('http://localhost/wp-json/simple-jwt-login/v1/oauth/token?provider=testprovider');
    }

    private function makeRegisterSettingsStub()
    {
        $registerSettings = $this->createStub(RegisterSettings::class);
        $registerSettings->method('getRandomPasswordLength')->willReturn(10);
        $registerSettings->method('getNewUserRoles')->willReturn(['subscriber']);
        return $registerSettings;
    }

    private const STATE = 'browser-state';

    /**
     * A browser callback carries the state that the login start stored in this browser's cookie.
     */
    private function makeOauth($request = [], $method = 'GET', $settings = null)
    {
        $oauth = new ConcreteOauth(
            $request + ['state' => self::STATE],
            $method,
            $settings !== null ? $settings : $this->settings,
            $this->wpData
        );
        $oauth->withCookies(['sjl_oauth_state_testprovider' => self::STATE]);

        return $oauth;
    }

    public static function errorResponseProvider()
    {
        return [
            'non-200 status code' => [
                'exchangeResult' => [
                    'status_code' => 400,
                    'response'    => [
                        'error'             => 'invalid_grant',
                        'error_description' => 'Token has been expired or revoked.',
                    ],
                ],
                'errorFragment' => 'Token has been expired or revoked.',
            ],
            '200 with error body - bad code' => [
                'exchangeResult' => [
                    'status_code' => 200,
                    'response'    => [
                        'error'             => 'bad_verification_code',
                        'error_description' => 'The code passed is incorrect or expired.',
                    ],
                ],
                'errorFragment' => 'The code passed is incorrect or expired.',
            ],
            '200 with error body - redirect uri mismatch' => [
                'exchangeResult' => [
                    'status_code' => 200,
                    'response'    => [
                        'error'             => 'redirect_uri_mismatch',
                        'error_description' => 'The redirect_uri MUST match the registered callback URL.',
                    ],
                ],
                'errorFragment' => 'The redirect_uri MUST match the registered callback URL.',
            ],
            '200 with error body - incorrect credentials' => [
                'exchangeResult' => [
                    'status_code' => 200,
                    'response'    => [
                        'error'             => 'incorrect_client_credentials',
                        'error_description' => 'The client_id and/or client_secret passed are incorrect.',
                    ],
                ],
                'errorFragment' => 'The client_id and/or client_secret passed are incorrect.',
            ],
            'non-200 with a Graph API error object (Facebook)' => [
                'exchangeResult' => [
                    'status_code' => 400,
                    'response'    => [
                        'error' => ['message' => 'Invalid verification code format.', 'type' => 'OAuthException'],
                    ],
                ],
                'errorFragment' => 'Invalid verification code format.',
            ],
        ];
    }

    /**
     * @return array<string, array{array<string, string>, array<string, string>}>
     */
    public static function invalidStateProvider()
    {
        $cookie = 'sjl_oauth_state_testprovider';

        return [
            'no state, no cookie'         => [[], []],
            'state, no cookie'            => [['state' => 'attacker'], []],
            'cookie, no state'            => [[], [$cookie => 'victim']],
            'state differs from cookie'   => [['state' => 'attacker'], [$cookie => 'victim']],
            'cookie of another provider'  => [['state' => 'victim'], ['sjl_oauth_state_google' => 'victim']],
        ];
    }

    #[DataProvider('invalidStateProvider')]
    public function testHandleOauthRejectsCallbackWithoutMatchingStateBeforeExchange($request, $cookies)
    {
        $capturedUrl = null;
        $this->wpData->method('getLoginURL')
            ->willReturnCallback(function ($params) {
                return 'http://localhost/wp-login.php?' . http_build_query($params);
            });
        $this->wpData->expects($this->once())
            ->method('redirect')
            ->willReturnCallback(function ($url) use (&$capturedUrl) {
                $capturedUrl = $url;
            });

        $oauth = new ConcreteOauth(['code' => 'attacker-code'] + $request, 'GET', $this->settings, $this->wpData);
        $oauth->withCookies($cookies);
        $oauth->handleOauth('attacker-code');

        $this->assertSame('', $oauth->lastExchangeCall['code'], 'The code must not be exchanged.');
        $this->assertStringContainsString(urlencode('The OAuth state is invalid.'), (string) $capturedUrl);
    }

    public function testHandleOauthClearsTheStateCookie()
    {
        $this->wpData->method('getLoginURL')->willReturn('http://localhost/wp-login.php');
        $this->wpData->expects($this->once())
            ->method('setCookie')
            ->with('sjl_oauth_state_testprovider', '', $this->lessThan(time()));

        $this->makeOauth(['code' => 'some-code'])->handleOauth('some-code');
    }

    public function testCallStartsTheBrowserLoginWithAStateCookie()
    {
        $this->settings->method('generateExampleLink')
            ->willReturn('http://localhost/?rest_route=/simple-jwt-login/v1/oauth/token&amp;provider=testprovider');
        $this->wpData->method('generatePassword')->willReturn('random-state');

        $cookieExpiry = null;
        $this->wpData->expects($this->once())
            ->method('setCookie')
            ->willReturnCallback(function ($name, $value, $expire) use (&$cookieExpiry) {
                $this->assertSame('sjl_oauth_state_testprovider', $name);
                $this->assertSame('random-state', $value);
                $cookieExpiry = $expire;
            });
        $this->wpData->expects($this->once())->method('redirect');
        $this->wpData->expects($this->never())->method('redirectSafe');

        $oauth = new ConcreteOauth([], 'GET', $this->settings, $this->wpData);
        $oauth->call();

        $this->assertSame('', $oauth->lastExchangeCall['code']);
        $this->assertGreaterThan(time(), $cookieExpiry);
        $this->assertLessThanOrEqual(time() + 600, $cookieExpiry);
    }

    #[DataProvider('errorResponseProvider')]
    public function testHandleOauthRedirectsToLoginWithErrorOnFailedExchange(
        $exchangeResult,
        $errorFragment
    ) {
        $capturedUrl = null;

        $this->wpData->method('getLoginURL')
            ->willReturnCallback(function ($params) {
                return 'http://localhost/wp-login.php?' . http_build_query($params);
            });

        $this->wpData->expects($this->once())
            ->method('redirect')
            ->willReturnCallback(function ($url) use (&$capturedUrl) {
                $capturedUrl = $url;
            });

        $this->wpData->method('doAction')->willReturn(null);

        $oauth = $this->makeOauth(['code' => 'test-code-abc']);
        $oauth->exchangeStub = $exchangeResult;

        $oauth->handleOauth('test-code-abc');

        $this->assertNotNull($capturedUrl, 'redirect() should have been called');
        $this->assertStringContainsString(
            urlencode($errorFragment),
            $capturedUrl
        );
    }

    public function testHandleOauthRedirectsToLoginWithErrorWhenUserNotFound()
    {
        $capturedUrl = null;

        $this->wpData->method('getUserDetailsByEmail')->willReturn(null);
        $this->wpData->method('getLoginURL')
            ->willReturnCallback(function ($params) {
                return 'http://localhost/wp-login.php?' . http_build_query($params);
            });
        $this->wpData->expects($this->once())
            ->method('redirect')
            ->willReturnCallback(function ($url) use (&$capturedUrl) {
                $capturedUrl = $url;
            });
        $this->wpData->method('doAction')->willReturn(null);

        $oauth = $this->makeOauth(['code' => 'valid-code']);
        $oauth->exchangeStub = [
            'status_code' => 200,
            'response'    => ['access_token' => 'some-token'],
        ];

        $oauth->handleOauth('valid-code');

        $this->assertNotNull($capturedUrl, 'redirect() should have been called');
        $this->assertStringContainsString('error=', $capturedUrl, 'Login URL must include an error parameter');
        $this->assertStringContainsString('User+not+found', $capturedUrl);
    }

    public function testHandleOauthProceedsToEmailFetchOnSuccess()
    {
        $user = new stdClass();
        $user->ID = 1;
        $user->user_email = 'user@example.com';

        $this->wpData->method('getUserDetailsByEmail')->willReturn($user);
        $this->wpData->method('getUserProperty')
            ->willReturnCallback(function ($user, $prop) {
                return $user->$prop;
            });
        $this->wpData->method('doAction')->willReturn(null);
        $this->wpData->method('getAdminUrl')->willReturn('http://localhost/wp-admin/');
        $this->wpData->expects($this->once())->method('redirect')
            ->with('http://localhost/wp-admin/');

        $oauth = $this->makeOauth(['code' => 'valid-code']);
        $oauth->exchangeStub = [
            'status_code' => 200,
            'response'    => ['access_token' => 'ghp_valid_token'],
        ];

        $oauth->handleOauth('valid-code');
    }

    private function makeSettingsWith2FAEnabled()
    {
        $generalSettings = $this->createStub(GeneralSettings::class);
        $generalSettings->method('isSafeRedirectEnabled')->willReturn(false);
        $generalSettings->method('getJWTDecryptAlgorithm')->willReturn('HS256');
        $generalSettings->method('getDecryptionKey')->willReturn('test-secret');

        $tfaSettings = $this->createStub(TwoFactorSettings::class);
        $tfaSettings->method('isEnabled')->willReturn(true);
        $tfaSettings->method('getInterimTtl')->willReturn(5);

        $integrationsSettings = $this->createStub(IntegrationsSettings::class);
        $integrationsSettings->method('twoFactor')->willReturn($tfaSettings);

        $auditLogSettings = $this->createStub(AuditLogSettings::class);
        $auditLogSettings->method('isAuditEventEnabled')->willReturn(false);

        $settings = $this->createStub(SimpleJWTLoginSettings::class);
        $settings->method('getGeneralSettings')->willReturn($generalSettings);
        $settings->method('getIntegrationsSettings')->willReturn($integrationsSettings);
        $settings->method('getAuditLogSettings')->willReturn($auditLogSettings);
        $settings->method('getRegisterSettings')->willReturn($this->makeRegisterSettingsStub());
        $settings->method('getAuthenticationSettings')->willReturn(new AuthenticationSettings());
        $settings->method('getHooksSettings')->willReturn(new HooksSettings());
        $settings->method('getPermissionsSettings')->willReturn(new PermissionsSettings());
        $settings->method('generateExampleLink')
            ->willReturn('http://localhost/wp-json/simple-jwt-login/v1/oauth/token?provider=testprovider');

        return $settings;
    }

    public function testHandleOauthRedirectsToTwoFactorPageWhenUserHas2FA()
    {
        $user = new stdClass();
        $user->ID = 42;
        $user->user_email = 'user@example.com';

        $this->wpData->method('getUserDetailsByEmail')->willReturn($user);
        $this->wpData->method('getUserProperty')
            ->willReturnCallback(function ($u, $prop) {
                return $u->$prop;
            });
        $this->wpData->method('sanitizeTextField')->willReturnArgument(0);
        $this->wpData->method('doAction')->willReturn(null);
        $this->wpData->method('getAdminUrl')->willReturn('http://localhost/wp-admin/');
        $this->wpData->method('getLoginURL')
            ->willReturnCallback(function ($params) {
                return 'http://localhost/wp-login.php?' . http_build_query($params);
            });

        $this->wpData->expects($this->never())->method('redirect');
        $this->wpData->expects($this->never())->method('loginUser');

        $bridge = $this->createStub(TwoFactorBridge::class);
        $bridge->method('isAvailable')->willReturn(true);
        $bridge->method('isUserUsing2FA')->willReturn(true);
        $bridge->method('createNonce')->willReturn(['key' => 'test-nonce-key', 'expiration' => time() + 300]);
        $bridge->method('getPrimaryProvider')->willReturn(null);

        $oauth = $this->makeOauth(['code' => 'valid-code']);
        $oauth->withTwoFactorBridge($bridge);
        $oauth->exchangeStub = [
            'status_code' => 200,
            'response'    => ['access_token' => 'ghp_valid_token'],
        ];

        $oauth->handleOauth('valid-code');

        $capturedUrl = $oauth->htmlRedirectUrl;
        $this->assertNotNull($capturedUrl, 'doHtmlRedirect() should have been called');
        $this->assertStringContainsString('action=validate_2fa', $capturedUrl);
        $this->assertStringContainsString('wp-auth-id=42', $capturedUrl);
        $this->assertStringContainsString('wp-auth-nonce=test-nonce-key', $capturedUrl);
    }

    public function testHandleOauthLogsInDirectlyWhenUserHasNo2FA()
    {
        $user = new stdClass();
        $user->ID = 7;
        $user->user_email = 'user@example.com';

        $this->wpData->method('getUserDetailsByEmail')->willReturn($user);
        $this->wpData->method('getUserProperty')
            ->willReturnCallback(function ($u, $prop) {
                return $u->$prop;
            });
        $this->wpData->method('doAction')->willReturn(null);
        $this->wpData->method('getAdminUrl')->willReturn('http://localhost/wp-admin/');
        $this->wpData->expects($this->once())->method('loginUser');
        $this->wpData->expects($this->once())->method('redirect')->with('http://localhost/wp-admin/');

        $bridge = $this->createStub(TwoFactorBridge::class);
        $bridge->method('isAvailable')->willReturn(true);
        $bridge->method('isUserUsing2FA')->willReturn(false);

        $oauth = $this->makeOauth(['code' => 'valid-code'], 'GET', $this->makeSettingsWith2FAEnabled());
        $oauth->withTwoFactorBridge($bridge);
        $oauth->exchangeStub = [
            'status_code' => 200,
            'response'    => ['access_token' => 'ghp_valid_token'],
        ];

        $oauth->handleOauth('valid-code');
    }

    public function testCreateWpJwtForEmailCreatesUserWhenNotFoundAndCreateEnabled()
    {
        $createdUser = new stdClass();
        $createdUser->ID = 99;
        $createdUser->user_email = 'new@example.com';

        $this->wpData->method('getUserDetailsByEmail')->willReturn(null);
        $this->wpData->method('sanitizeTextField')->willReturnArgument(0);
        $this->wpData->method('generatePassword')->willReturn('generatedPass123!');
        $this->wpData->method('getUserProperty')
            ->willReturnCallback(function ($u, $prop) {
                return $u->$prop;
            });
        $this->wpData->method('doAction')->willReturn(null);

        $this->wpData->expects($this->once())
            ->method('createUser')
            ->willReturn($createdUser);

        $bridge = $this->createStub(TwoFactorBridge::class);
        $bridge->method('isAvailable')->willReturn(true);
        $bridge->method('isUserUsing2FA')->willReturn(true);
        $bridge->method('createNonce')->willReturn(['key' => 'nonce-new', 'expiration' => time() + 300]);
        $bridge->method('getPrimaryProvider')->willReturn(null);

        $oauth = new ConcreteOauth(
            ['access_token' => 'some-token'],
            'POST',
            $this->makeSettingsWith2FAEnabled(),
            $this->wpData
        );
        $oauth->createUserEnabled = true;
        $oauth->withTwoFactorBridge($bridge);

        $result = $oauth->call();

        $this->assertTrue($result['success']);
        $this->assertTrue($result['data']['two_factor_required']);
        $this->assertArrayHasKey('jwt', $result['data']);
    }

    public function testTwoFactorNonceCreateFailureIsAServerError()
    {
        $user = new stdClass();
        $user->ID = 99;
        $user->user_email = 'user@example.com';

        $this->wpData->method('getUserDetailsByEmail')->willReturn($user);
        $this->wpData->method('sanitizeTextField')->willReturnArgument(0);
        $this->wpData->method('getUserProperty')
            ->willReturnCallback(function ($u, $prop) {
                return $u->$prop;
            });
        $this->wpData->expects($this->never())->method('createUser');

        $bridge = $this->createStub(TwoFactorBridge::class);
        $bridge->method('isAvailable')->willReturn(true);
        $bridge->method('isUserUsing2FA')->willReturn(true);
        $bridge->method('createNonce')->willReturn(false);

        $oauth = new ConcreteOauth(
            ['access_token' => 'some-token'],
            'POST',
            $this->makeSettingsWith2FAEnabled(),
            $this->wpData
        );
        $oauth->withTwoFactorBridge($bridge);

        $this->expectException(\Exception::class);
        $this->expectExceptionCode(ErrorCodes::ERR_TWO_FACTOR_NONCE_CREATE_FAILED);

        $oauth->call();
    }

    public function testHandleOauthCreatesUserWhenNotFoundAndCreateEnabled()
    {
        $createdUser = new stdClass();
        $createdUser->ID = 77;
        $createdUser->user_email = 'new@example.com';

        $this->wpData->method('getUserDetailsByEmail')->willReturn(null);
        $this->wpData->method('generatePassword')->willReturn('generatedPass123!');
        $this->wpData->method('getUserProperty')
            ->willReturnCallback(function ($u, $prop) {
                return $u->$prop;
            });
        $this->wpData->method('doAction')->willReturn(null);
        $this->wpData->method('getAdminUrl')->willReturn('http://localhost/wp-admin/');
        $this->wpData->method('createUser')->willReturn($createdUser);

        $this->wpData->expects($this->once())->method('loginUser');
        $this->wpData->expects($this->once())->method('redirect')->with('http://localhost/wp-admin/');

        $bridge = $this->createStub(TwoFactorBridge::class);
        $bridge->method('isAvailable')->willReturn(false);

        $oauth = $this->makeOauth(['code' => 'valid-code']);
        $oauth->createUserEnabled = true;
        $oauth->withTwoFactorBridge($bridge);
        $oauth->exchangeStub = [
            'status_code' => 200,
            'response'    => ['access_token' => 'ghp_valid_token'],
        ];

        $oauth->handleOauth('valid-code');
    }

    public function testCreateWpJwtForEmailReturnsTwoFactorChallengeWhenUserHas2FA()
    {
        $user = new stdClass();
        $user->ID = 55;
        $user->user_email = 'user@example.com';

        $this->wpData->method('getUserDetailsByEmail')->willReturn($user);
        $this->wpData->method('getUserProperty')
            ->willReturnCallback(function ($u, $prop) {
                return $u->$prop;
            });
        $this->wpData->method('sanitizeTextField')->willReturnArgument(0);
        $this->wpData->expects($this->never())->method('loginUser');

        $bridge = $this->createStub(TwoFactorBridge::class);
        $bridge->method('isAvailable')->willReturn(true);
        $bridge->method('isUserUsing2FA')->willReturn(true);
        $bridge->method('createNonce')->willReturn(['key' => 'nonce-abc', 'expiration' => time() + 300]);
        $bridge->method('getPrimaryProvider')->willReturn(null);

        $oauth = new ConcreteOauth(
            ['access_token' => 'some-token'],
            'POST',
            $this->makeSettingsWith2FAEnabled(),
            $this->wpData
        );
        $oauth->withTwoFactorBridge($bridge);

        $result = $oauth->call();

        $this->assertTrue($result['success']);
        $this->assertTrue($result['data']['two_factor_required']);
        $this->assertArrayHasKey('jwt', $result['data']);
        // Marks the challenge as an OAuth login: completing it also checks the oauth permission.
        $payload = json_decode((string) base64_decode(strtr(explode('.', $result['data']['jwt'])[1], '-_', '+/')), true);
        $this->assertSame(1, $payload[\SimpleJWTLogin\Services\AuthenticateService::TFA_OAUTH_CLAIM]);
    }
}
