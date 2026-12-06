<?php

namespace SimpleJwtLoginTests\Unit\Services;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Helpers\ServerHelper;
use SimpleJWTLogin\Libraries\JWT\JWT;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\ApiKey\ApiKeyRepositoryInterface;
use SimpleJWTLogin\Repositories\RefreshToken\Repository as RefreshTokenRepository;
use SimpleJWTLogin\Repositories\RevokedToken\Repository as RevokedTokenRepository;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;
use SimpleJWTLogin\Services\ApiKeys\CreateApiKeyService;
use SimpleJWTLogin\Services\DeleteUserService;
use SimpleJWTLogin\Services\LoginService;
use SimpleJWTLogin\Services\ResetPasswordService;

/**
 * Security > Permissions at each call site: auto-login, reset password, delete user and API keys.
 */
class PermissionsCallSitesTest extends TestCase
{
    const SECRET = 'fixture-secret';

    /**
     * @param array $permissions
     * @param array $sections overrides per settings section
     * @return string
     */
    private static function settings(array $permissions, array $sections = []): string
    {
        $settings = json_decode(
            (string) file_get_contents(__DIR__ . '/../Modules/Settings/fixtures/stored-settings.json'),
            true
        );
        foreach ($sections as $section => $values) {
            $settings[$section] = array_merge($settings[$section], $values);
        }
        $settings['permissions'] = $permissions;
        $settings['audit_log']   = ['enabled' => true, 'enabled_events' => [
            'auth.login_session.failed',
            'auth.delete_user.failed',
            'auth.password_reset.failed',
        ]];

        return (string) json_encode($settings);
    }

    /**
     * [permissions, user roles, client IP, expected error code (null = allowed)]
     */
    private static function ruleRows(string $action, int $code): array
    {
        $deny = [$action => ['enabled' => true, 'roles' => ['disabled']]];

        return [
            'defaults'               => [[], ['disabled'], null],
            'role refused'           => [$deny, ['disabled'], $code],
            'other role allowed'     => [$deny, ['editor'], null],
            'rule off'               => [[$action => ['enabled' => false, 'roles' => ['disabled']]], ['disabled'], null],
            'allow mode, not listed' => [[$action => ['enabled' => true, 'mode' => 'allow', 'roles' => ['editor']]], ['author'], $code],
            'no role, blocked'       => [[$action => ['enabled' => true, 'roles' => [], 'block_no_role' => true]], [], $code],
            'only its own rule'      => [['get_jwt' => ['enabled' => true, 'roles' => ['disabled']]], ['disabled'], null],
        ];
    }

    public static function autologinProvider(): array
    {
        $ips = ['enabled' => true, 'roles' => ['editor' => '10.0.0.1']];

        return self::ruleRows('autologin', ErrorCodes::ERR_AUTOLOGIN_ROLE_NOT_ALLOWED) + [
            'IP not allowed for the role' => [['role_ips' => $ips], ['editor'], ErrorCodes::ERR_ROLE_IP_NOT_ALLOWED],
            'IP allowed for the role'     => [['role_ips' => ['roles' => ['editor' => '127.0.0.1']] + $ips], ['editor'], null],
        ];
    }

    #[DataProvider('autologinProvider')]
    public function testAutologin(array $permissions, array $roles, ?int $expectedCode): void
    {
        $wordPressData = $this->createMock(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(self::settings($permissions, ['login' => ['enabled' => true]]));
        $wordPressData->method('sanitizeTextField')->willReturnArgument(0);
        $wordPressData->method('getUserDetailsByEmail')->willReturn('user');
        $wordPressData->method('isInstanceOfuser')->willReturn(true);
        $wordPressData->method('getUserProperty')->willReturnCallback(function () {
            return func_get_arg(1) === 'ID' ? 7 : 'user@example.com';
        });
        $wordPressData->method('getUserRoles')->willReturn($roles);
        $wordPressData->method('getAdminUrl')->willReturn('https://admin.test');
        $wordPressData->expects($expectedCode === null ? $this->once() : $this->never())->method('loginUser');
        if ($expectedCode !== null) {
            $wordPressData->expects($this->once())->method('doAction')->with(
                SimpleJWTLoginHooks::AUDIT_AUTH_LOGIN_SESSION_FAILED,
                7,
                'user@example.com',
                $this->isString()
            );
            $this->expectException(Exception::class);
            $this->expectExceptionCode($expectedCode);
        }

        (new LoginService())
            ->withRequest(['JWT' => JWT::encode(['email' => 'user@example.com'], self::SECRET, 'HS256')])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '127.0.0.1']))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($wordPressData))
            ->withRevokedTokenRepository($this->createStub(RevokedTokenRepository::class))
            ->makeAction();
    }

    public static function deleteUserProvider(): array
    {
        return self::ruleRows('delete_user', ErrorCodes::ERR_DELETE_USER_ROLE_NOT_ALLOWED);
    }

    #[DataProvider('deleteUserProvider')]
    public function testDeleteUser(array $permissions, array $roles, ?int $expectedCode): void
    {
        $refused       = $expectedCode !== null;
        $wordPressData = $this->createMock(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(self::settings($permissions));
        $wordPressData->method('sanitizeTextField')->willReturnArgument(0);
        $wordPressData->method('getUserDetailsByEmail')->willReturn('user');
        $wordPressData->method('isInstanceOfuser')->willReturn(true);
        $wordPressData->method('getUserProperty')->willReturn(7);
        $wordPressData->method('getUserRoles')->willReturn($roles);
        $wordPressData->method('createResponse')->willReturnArgument(0);
        $wordPressData->expects($refused ? $this->never() : $this->once())->method('deleteUser')->willReturn(true);
        $tokens = $this->createMock(RefreshTokenRepository::class);
        $tokens->expects($refused ? $this->never() : $this->once())->method('deleteByUserId');
        if ($refused) {
            $wordPressData->expects($this->once())->method('doAction')->with(
                SimpleJWTLoginHooks::AUDIT_AUTH_DELETE_USER_FAILED,
                7,
                '7',
                'This user can not be deleted.'
            );
            $this->expectException(Exception::class);
            $this->expectExceptionCode($expectedCode);
        }

        $response = (new DeleteUserService())
            ->withRequest(['JWT' => JWT::encode(['email' => 'user@example.com'], self::SECRET, 'HS256')])
            ->withCookies([])
            ->withSession([])
            ->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '127.0.0.1']))
            ->withSettings(new SimpleJWTLoginSettings($wordPressData))
            ->withRefreshTokenRepository($tokens)
            ->withRevokedTokenRepository($this->createStub(RevokedTokenRepository::class))
            ->makeAction();

        $this->assertTrue($response['success']);
    }

    public static function resetPasswordProvider(): array
    {
        return self::ruleRows('reset_password', ErrorCodes::ERR_RESET_PASSWORD_ROLE_NOT_ALLOWED);
    }

    /**
     * Sending a code: a refused role gets the same answer as an unknown email, and no code is made.
     */
    #[DataProvider('resetPasswordProvider')]
    public function testSendResetCodeAnswersARefusedRoleLikeAnUnknownEmail(array $permissions, array $roles, ?int $refusedWith): void
    {
        $refused       = $refusedWith !== null;
        $wordPressData = $this->createMock(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(self::settings($permissions, ['reset_password' => ['enabled' => true]]));
        $wordPressData->method('sanitizeTextField')->willReturnArgument(0);
        $wordPressData->method('isEmail')->willReturn(true);
        $wordPressData->method('getUserDetailsByEmail')->willReturn('user');
        $wordPressData->method('getUserProperty')->willReturn(7);
        $wordPressData->method('getUserRoles')->willReturn($roles);
        $wordPressData->expects($refused ? $this->never() : $this->once())->method('generateAndGetPasswordResetKey');
        $wordPressData->expects($this->once())
            ->method('createResponse')
            ->with(['success' => true, 'data' => ['message' => 'The Code has been saved into the database.']])
            ->willReturn(true);
        if ($refused) {
            $wordPressData->expects($this->once())->method('doAction')->with(
                SimpleJWTLoginHooks::AUDIT_AUTH_PASSWORD_RESET_FAILED,
                7,
                'user@example.com',
                'This user is not allowed to change the password.'
            );
        }

        $this->assertTrue((new ResetPasswordService())
            ->withRequest(['email' => 'user@example.com'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REQUEST_METHOD' => 'POST']))
            ->withSettings(new SimpleJWTLoginSettings($wordPressData))
            ->withRevokedTokenRepository($this->createStub(RevokedTokenRepository::class))
            ->makeAction());
    }

    #[DataProvider('resetPasswordProvider')]
    public function testChangePasswordWithACode(array $permissions, array $roles, ?int $expectedCode): void
    {
        $wordPressData = $this->createMock(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(self::settings($permissions, ['reset_password' => ['enabled' => true]]));
        $wordPressData->method('sanitizeTextField')->willReturnArgument(0);
        $wordPressData->method('wpSlash')->willReturnArgument(0);
        $wordPressData->method('isEmail')->willReturn(true);
        $wordPressData->method('checkPasswordResetKeyByEmail')->willReturn('user');
        $wordPressData->method('getUserProperty')->willReturn(7);
        $wordPressData->method('getUserRoles')->willReturn($roles);
        $wordPressData->method('createResponse')->willReturn(true);
        $wordPressData->expects($expectedCode === null ? $this->once() : $this->never())->method('resetPassword');
        if ($expectedCode !== null) {
            $wordPressData->expects($this->once())->method('doAction')->with(
                SimpleJWTLoginHooks::AUDIT_AUTH_PASSWORD_RESET_FAILED,
                7,
                'user@example.com',
                'This user is not allowed to change the password.'
            );
            $this->expectException(Exception::class);
            $this->expectExceptionCode($expectedCode);
        }

        $this->assertTrue((new ResetPasswordService())
            ->withRequest(['email' => 'user@example.com', 'code' => 'abc', 'new_password' => 'New-Pass-1'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REQUEST_METHOD' => 'PUT']))
            ->withSettings(new SimpleJWTLoginSettings($wordPressData))
            ->withRevokedTokenRepository($this->createStub(RevokedTokenRepository::class))
            ->makeAction());
    }

    public function testChangePasswordWithAJwtChecksTheUserOfTheJwt(): void
    {
        $wordPressData = $this->createMock(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(self::settings(
            ['reset_password' => ['enabled' => true, 'roles' => ['disabled']]],
            ['reset_password' => ['enabled' => true, 'return_jwt' => true]]
        ));
        $wordPressData->method('sanitizeTextField')->willReturnArgument(0);
        $wordPressData->method('wpSlash')->willReturnArgument(0);
        $wordPressData->method('isEmail')->willReturn(true);
        $wordPressData->method('getUserDetailsByEmail')->willReturn('user');
        $wordPressData->method('isInstanceOfuser')->willReturn(true);
        $wordPressData->method('getUserProperty')->willReturnCallback(function () {
            return func_get_arg(1) === 'ID' ? 7 : 'user@example.com';
        });
        $wordPressData->method('getUserRoles')->willReturn(['disabled']);
        $wordPressData->expects($this->never())->method('resetPassword');

        $this->expectException(Exception::class);
        $this->expectExceptionCode(ErrorCodes::ERR_RESET_PASSWORD_ROLE_NOT_ALLOWED);

        (new ResetPasswordService())
            ->withRequest([
                'email'        => 'user@example.com',
                'new_password' => 'New-Pass-1',
                'JWT'          => JWT::encode(['email' => 'user@example.com'], self::SECRET, 'HS256'),
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REQUEST_METHOD' => 'PUT']))
            ->withSettings(new SimpleJWTLoginSettings($wordPressData))
            ->withRevokedTokenRepository($this->createStub(RevokedTokenRepository::class))
            ->makeAction();
    }

    public static function apiKeysProvider(): array
    {
        return self::ruleRows('api_keys', ErrorCodes::ERR_API_KEYS_ROLE_NOT_ALLOWED);
    }

    /**
     * Keys are created for the current user, so its role decides.
     */
    #[DataProvider('apiKeysProvider')]
    public function testCreateApiKey(array $permissions, array $roles, ?int $expectedCode): void
    {
        $wordPressData = $this->createStub(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(self::settings($permissions));
        $wordPressData->method('isUserLoggedIn')->willReturn(true);
        $wordPressData->method('currentUserCan')->willReturn(true);
        $wordPressData->method('getCurrentUserId')->willReturn(5);
        $wordPressData->method('getUserDetailsById')->willReturnCallback(function ($userId) {
            return 'user-' . $userId;
        });
        $wordPressData->method('getUserRoles')->willReturnCallback(function ($user) use ($roles) {
            $this->assertSame('user-5', $user);
            return $roles;
        });
        $wordPressData->method('createResponse')->willReturnArgument(0);
        $repository = $this->createMock(ApiKeyRepositoryInterface::class);
        $repository->expects($expectedCode === null ? $this->once() : $this->never())->method('insert')->willReturn(1);
        if ($expectedCode !== null) {
            $this->expectException(Exception::class);
            $this->expectExceptionCode($expectedCode);
        }

        $response = (new CreateApiKeyService())
            ->withRequest(['name' => 'Key', 'permissions' => ['read']])
            ->withSettings(new SimpleJWTLoginSettings($wordPressData))
            ->withApiKeyRepository($repository)
            ->makeAction();

        $this->assertTrue($response['success']);
    }
}
