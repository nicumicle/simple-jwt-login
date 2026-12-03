<?php

namespace SimpleJwtLoginTests\Unit\Services\Oauth;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Helpers\ServerHelper;
use SimpleJWTLogin\Modules\Settings\AuditLogSettings;
use SimpleJWTLogin\Modules\Settings\AuthenticationSettings;
use SimpleJWTLogin\Modules\Settings\GeneralSettings;
use SimpleJWTLogin\Modules\Settings\HooksSettings;
use SimpleJWTLogin\Modules\Settings\IntegrationsSettings;
use SimpleJWTLogin\Modules\Settings\JwtRulesSettings;
use SimpleJWTLogin\Modules\Settings\LoginSettings;
use SimpleJWTLogin\Modules\Settings\PermissionsSettings;
use SimpleJWTLogin\Modules\Settings\RegisterSettings;
use SimpleJWTLogin\Modules\Settings\ThirdParty\TwoFactorSettings;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;

class AbstractOauthTest extends TestCase
{
    /** @var \PHPUnit\Framework\MockObject\Stub|WordPressDataInterface */
    private $wpData;

    /** @var \PHPUnit\Framework\MockObject\Stub|SimpleJWTLoginSettings */
    private $settings;

    public function setUp(): void
    {
        parent::setUp();

        $this->wpData = $this->createStub(WordPressDataInterface::class);

        $generalSettings = $this->createStub(GeneralSettings::class);
        $generalSettings->method('isSafeRedirectEnabled')->willReturn(false);

        $tfaSettings = $this->createStub(TwoFactorSettings::class);
        $tfaSettings->method('isEnabled')->willReturn(false);

        $integrationsSettings = $this->createStub(IntegrationsSettings::class);
        $integrationsSettings->method('twoFactor')->willReturn($tfaSettings);

        $auditLogSettings = $this->createStub(AuditLogSettings::class);
        $auditLogSettings->method('isAuditEventEnabled')->willReturn(false);

        $registerSettings = $this->createStub(RegisterSettings::class);
        $registerSettings->method('getRandomPasswordLength')->willReturn(10);
        $registerSettings->method('getNewUserRoles')->willReturn(['subscriber']);

        $this->settings = $this->createStub(SimpleJWTLoginSettings::class);
        $this->settings->method('getGeneralSettings')->willReturn($generalSettings);
        $this->settings->method('getIntegrationsSettings')->willReturn($integrationsSettings);
        $this->settings->method('getAuditLogSettings')->willReturn($auditLogSettings);
        $this->settings->method('getRegisterSettings')->willReturn($registerSettings);
        $this->settings->method('getPermissionsSettings')->willReturn((new PermissionsSettings())->withSettings([]));
        $this->settings->method('getHooksSettings')->willReturn((new HooksSettings())->withSettings([]));
    }

    private function makeOauth($request = [], $method = 'GET')
    {
        return new ConcreteOauth($request, $method, $this->settings, $this->wpData);
    }

    public function testValidatePassesWhenCodeIsPresent()
    {
        $this->expectNotToPerformAssertions();
        $this->makeOauth(['code' => 'abc'])->validate();
    }

    public function testValidatePassesWhenTokenParamIsPresent()
    {
        $this->expectNotToPerformAssertions();
        $this->makeOauth(['access_token' => 'tok'])->validate();
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function missingCodeAndTokenProvider()
    {
        return [
            'POST without code or token'     => [[], 'POST'],
            'GET provider error callback'    => [['error' => 'access_denied', 'state' => 'x'], 'GET'],
        ];
    }

    #[DataProvider('missingCodeAndTokenProvider')]
    public function testValidateThrowsWhenBothCodeAndTokenAreMissing($request, $method)
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode(9003);
        $this->makeOauth($request, $method)->validate();
    }

    public function testValidatePassesForTheBrowserLoginStart()
    {
        $this->expectNotToPerformAssertions();
        $this->makeOauth([], 'GET')->validate();
    }

    public function testCallWithPostCodeReturnsSuccessOn200()
    {
        $oauth = $this->makeOauth(['code' => 'good-code'], 'POST');
        $oauth->exchangeStub = [
            'status_code' => 200,
            'response'    => ['access_token' => 'token-value'],
        ];

        $result = $oauth->call();

        $this->assertSame(
            ['success' => true, 'data' => ['access_token' => 'token-value']],
            $result
        );
        $this->assertSame('good-code', $oauth->lastExchangeCall['code']);
        $this->assertSame('https://example.com/oauth/callback', $oauth->lastExchangeCall['redirectUri']);
    }

    public function testCallWithPostCodeThrowsOnNon200()
    {
        $oauth = $this->makeOauth(['code' => 'bad-code'], 'POST');
        $oauth->exchangeStub = [
            'status_code' => 400,
            'response'    => ['error' => 'invalid_grant'],
        ];

        $this->expectException(Exception::class);
        $this->expectExceptionCode(9004);
        $oauth->call();
    }

    public function testCallReturnsEmptyArrayWhenNoMatchingBranch()
    {
        $oauth = $this->makeOauth(['code' => ''], 'POST');

        $this->assertSame([], $oauth->call());
    }

    public function testCallWithTokenThrowsWhenUserNotFoundAndCreateDisabled()
    {
        $this->wpData->method('getUserDetailsByEmail')->willReturn(null);
        $this->wpData->method('sanitizeTextField')->willReturnArgument(0);

        $oauth = $this->makeOauth(['access_token' => 'tok'], 'POST');
        $oauth->createUserEnabled = false;

        $this->expectException(Exception::class);
        $this->expectExceptionCode(9002);
        $oauth->call();
    }

    /**
     * @param array $permissions stored permissions section
     * @param bool $existingUser false = OAuth would create the user (new user role: subscriber)
     */
    #[DataProvider('jwtFlowPermissionProvider')]
    public function testCallWithTokenAppliesPermissions(array $permissions, bool $existingUser, ?int $expectedCode)
    {
        $auditLogSettings = $this->createStub(AuditLogSettings::class);
        $auditLogSettings->method('isAuditEventEnabled')->willReturn(true);
        $registerSettings = $this->createStub(RegisterSettings::class);
        $registerSettings->method('isRegisterAllowed')->willReturn(true);
        $registerSettings->method('getNewUserRoles')->willReturn(['subscriber']);
        $registerSettings->method('getRandomPasswordLength')->willReturn(10);
        $settings = $this->permissionSettings($permissions, $auditLogSettings, $registerSettings);

        $wpData = $this->createMock(WordPressDataInterface::class);
        $wpData->method('sanitizeTextField')->willReturnArgument(0);
        $wpData->method('getUserDetailsByEmail')->willReturn($existingUser ? 'user' : null);
        $wpData->method('getUserRoles')->willReturn(['disabled']);
        $wpData->method('getUserProperty')->willReturnCallback(function () {
            return func_get_arg(1) === 'ID' ? 5 : 'user@example.com';
        });
        $wpData->method('createUser')->willReturn('new-user');
        $wpData->expects($expectedCode !== null || $existingUser ? $this->never() : $this->once())->method('createUser');
        $wpData->expects($this->once())
            ->method('doAction')
            ->with(...($expectedCode !== null
                ? [SimpleJWTLoginHooks::AUDIT_AUTH_OAUTH_FAILED, $existingUser ? 5 : null, 'user@example.com', $this->isString()]
                : [SimpleJWTLoginHooks::AUDIT_AUTH_OAUTH_SUCCESS, 5, 'user@example.com']));

        $oauth = new ConcreteOauth(['access_token' => 'tok'], 'POST', $settings, $wpData);
        $oauth->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '10.9.9.9']));
        $oauth->createUserEnabled = true;

        try {
            $result = $oauth->call();
            $this->assertNull($expectedCode, 'OAuth should have been refused.');
            $this->assertTrue($result['success']);
        } catch (Exception $exception) {
            $this->assertSame($expectedCode, $exception->getCode(), $exception->getMessage());
        }
    }

    public static function jwtFlowPermissionProvider(): array
    {
        $deny = ['enabled' => true, 'mode' => 'deny', 'roles' => ['disabled', 'subscriber']];

        return [
            'defaults change nothing'             => [[], true, null],
            'oauth rule refuses the role'         => [['oauth' => $deny], true, ErrorCodes::ERR_OAUTH_ROLE_NOT_ALLOWED],
            'get_jwt rule refuses the role'       => [['get_jwt' => $deny], true, ErrorCodes::ERR_AUTHENTICATION_ROLE_NOT_ALLOWED],
            'oauth rule disabled'                 => [['oauth' => ['enabled' => false] + $deny], true, null],
            'new user refused before creation'    => [['oauth' => $deny], false, ErrorCodes::ERR_OAUTH_ROLE_NOT_ALLOWED],
            'new user allowed is created'         => [['oauth' => ['roles' => ['disabled']] + $deny], false, null],
            'role IP list refuses the client IP'  => [['role_ips' => ['enabled' => true, 'roles' => ['disabled' => '127.0.0.1']]], true, ErrorCodes::ERR_ROLE_IP_NOT_ALLOWED],
            'role IP list allows the client IP'   => [['role_ips' => ['enabled' => true, 'roles' => ['disabled' => '10.9.*.*']]], true, null],
            'new user role IP list refuses'       => [['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '127.0.0.1']]], false, ErrorCodes::ERR_ROLE_IP_NOT_ALLOWED],
        ];
    }

    #[DataProvider('browserFlowPermissionProvider')]
    public function testHandleOauthAppliesPermissionsBeforeLogin(array $permissions, bool $existingUser, bool $refused)
    {
        $auditLogSettings = $this->createStub(AuditLogSettings::class);
        $auditLogSettings->method('isAuditEventEnabled')->willReturn(false);
        $registerSettings = $this->createStub(RegisterSettings::class);
        $registerSettings->method('isRegisterAllowed')->willReturn(true);
        $registerSettings->method('getNewUserRoles')->willReturn(['subscriber']);
        $registerSettings->method('getRandomPasswordLength')->willReturn(10);
        $settings = $this->permissionSettings($permissions, $auditLogSettings, $registerSettings);

        $wpData = $this->createMock(WordPressDataInterface::class);
        $wpData->method('getUserDetailsByEmail')->willReturn($existingUser ? 'user' : null);
        $wpData->method('getUserRoles')->willReturn(['disabled']);
        $wpData->method('createUser')->willReturn('new-user');
        $wpData->method('getLoginURL')->willReturnCallback(function ($args) {
            return 'login?error=' . $args['error'];
        });
        $wpData->expects($refused ? $this->never() : $this->once())->method('loginUser');
        $wpData->expects($refused || $existingUser ? $this->never() : $this->once())->method('createUser');
        $wpData->expects($this->once())
            ->method('redirect')
            ->with($refused ? 'login?error=This user is not allowed to log in with OAuth.' : $this->anything());

        $oauth = new ConcreteOauth(['code' => 'c', 'state' => 'st'], 'GET', $settings, $wpData);
        $oauth->withCookies(['sjl_oauth_state_testprovider' => 'st']);
        $oauth->exchangeStub = ['status_code' => 200, 'response' => ['access_token' => 'tok']];
        $oauth->createUserEnabled = true;
        $oauth->handleOauth('code');
    }

    public static function browserFlowPermissionProvider(): array
    {
        $deny = ['enabled' => true, 'mode' => 'deny', 'roles' => ['disabled', 'subscriber']];

        return [
            'defaults log the user in'          => [[], true, false],
            'refused role is not logged in'     => [['oauth' => $deny], true, true],
            'get_jwt rule does not apply'       => [['get_jwt' => $deny], true, false],
            'refused new user is not created'   => [['oauth' => $deny], false, true],
            'allowed new user is created'       => [[], false, false],
        ];
    }

    private function permissionSettings(array $permissions, $auditLogSettings, $registerSettings)
    {
        $generalSettings = $this->createStub(GeneralSettings::class);
        $generalSettings->method('isSafeRedirectEnabled')->willReturn(false);
        $generalSettings->method('getJWTDecryptAlgorithm')->willReturn('HS256');
        $generalSettings->method('getDecryptionKey')->willReturn('secret');
        $generalSettings->method('getDecryptionSource')->willReturn(GeneralSettings::DECRYPTION_SOURCE_SETTINGS);
        $tfaSettings = $this->createStub(TwoFactorSettings::class);
        $tfaSettings->method('isEnabled')->willReturn(false);
        $integrationsSettings = $this->createStub(IntegrationsSettings::class);
        $integrationsSettings->method('twoFactor')->willReturn($tfaSettings);

        $settings = $this->createStub(SimpleJWTLoginSettings::class);
        $settings->method('getPermissionsSettings')->willReturn(
            (new PermissionsSettings())->withSettings(['permissions' => $permissions])
        );
        $settings->method('getHooksSettings')->willReturn((new HooksSettings())->withSettings([]));
        $settings->method('getAuthenticationSettings')->willReturn((new AuthenticationSettings())->withSettings([]));
        $settings->method('getLoginSettings')->willReturn((new LoginSettings())->withSettings([]));
        $settings->method('getJwtRulesSettings')->willReturn((new JwtRulesSettings())->withSettings([]));
        $settings->method('generateExampleLink')->willReturn('http://localhost/oauth/token');
        $settings->method('getAuditLogSettings')->willReturn($auditLogSettings);
        $settings->method('getRegisterSettings')->willReturn($registerSettings);
        $settings->method('getGeneralSettings')->willReturn($generalSettings);
        $settings->method('getIntegrationsSettings')->willReturn($integrationsSettings);

        return $settings;
    }

    public function testDoRedirectUsesSafeRedirectWhenEnabled()
    {
        $generalSettings = $this->createStub(GeneralSettings::class);
        $generalSettings->method('isSafeRedirectEnabled')->willReturn(true);

        $auditLogSettings = $this->createStub(AuditLogSettings::class);
        $auditLogSettings->method('isAuditEventEnabled')->willReturn(false);

        $settings = $this->createStub(SimpleJWTLoginSettings::class);
        $settings->method('getGeneralSettings')->willReturn($generalSettings);
        $settings->method('getAuditLogSettings')->willReturn($auditLogSettings);
        $settings->method('generateExampleLink')->willReturn('http://localhost/token');

        $wpData = $this->createMock(WordPressDataInterface::class);
        $wpData->method('getLoginURL')->willReturn('http://localhost/wp-login.php?error=x');
        $wpData->expects($this->once())->method('redirectSafe');
        $wpData->expects($this->never())->method('redirect');

        $oauth = new ConcreteOauth(['code' => 'c'], 'GET', $settings, $wpData);
        // Non-200 exchange forces the error redirect path through doRedirect().
        $oauth->exchangeStub = ['status_code' => 500, 'response' => ['error' => 'server_error']];

        $oauth->handleOauth('c');

        $this->addToAssertionCount(1);
    }

    public function testExchangeCodeUsesWordPressHttpStubs()
    {
        // ConcreteOauth overrides exchangeCode; this anonymous subclass exercises
        // the real AbstractOauth::exchangeCode against the bootstrap WP HTTP stubs.
        $oauth = new ConcreteOauthRealExchange([], 'POST', $this->settings, $this->wpData);

        $result = $oauth->exchangeCode('the-code', 'https://example.com/cb');

        $this->assertArrayHasKey('status_code', $result);
        $this->assertArrayHasKey('response', $result);
        $this->assertSame(0, $result['status_code']);
    }
}
