<?php

namespace SimpleJwtLoginTests\Unit\Services;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Helpers\ServerHelper;
use SimpleJWTLogin\Repositories\RefreshToken\Repository as RefreshTokenRepositoryInterface;
use SimpleJWTLogin\Modules\Settings\AuthenticationSettings;
use SimpleJWTLogin\Modules\Settings\HooksSettings;
use SimpleJWTLogin\Modules\Settings\JwtRulesSettings;
use SimpleJWTLogin\Modules\Settings\LoginSettings;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;
use SimpleJWTLogin\Services\AuthenticateService;

class AuthenticateServiceTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject|WordPressDataInterface
     */
    private $wordPressDataMock;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject|RefreshTokenRepositoryInterface
     */
    private $refreshTokenRepoMock;

    public function setUp(): void
    {
        parent::setUp();
        $this->wordPressDataMock = $this
            ->createStub(WordPressDataInterface::class);

        $this->refreshTokenRepoMock = $this->createStub(RefreshTokenRepositoryInterface::class);
    }

    #[DataProvider('validationProvider')]
    /**
     * @param array $settings
     * @param array $request
     * @param string $exceptionMessage
     *
     * @throws Exception
     */
    public function testValidation($settings, $request, $exceptionMessage)
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage($exceptionMessage);
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $authService = (new AuthenticateService())
            ->withRequest($request)
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();
    }

    /**
     * @return array[]
     */
    public static function validationProvider()
    {
        return [
            [
                'settings' => [],
                'request' => [],
                'exceptionMessage' => 'Authentication is not enabled.',
            ],
            [
                'settings' => [
                    'allow_authentication' => '0',
                ],
                'request' => [],
                'exceptionMessage' => 'Authentication is not enabled.'
            ],
            [
                'settings' => [
                    'allow_authentication' => '1',
                ],
                'request' => [],
                'exceptionMessage' => 'The email, username, or login parameter is missing from the request.'
            ],
            [
                'settings' => [
                    'allow_authentication' => '1',
                ],
                'request' => [
                    'email' => 'test@test.com',
                ],
                'exceptionMessage' => 'The password or password_hash parameter is missing from request.'
            ],
            [
                'settings' => [
                    'allow_authentication' => '1',
                ],
                'request' => [
                    'username' => 'testuser',
                ],
                'exceptionMessage' => 'The password or password_hash parameter is missing from request.'
            ],
            'password_hash_not_enabled' => [
                'settings' => [
                    'allow_authentication' => '1',
                ],
                'request' => [
                    'username' => 'testuser',
                    'password_hash' => 'some-stored-hash',
                ],
                'exceptionMessage' => 'Authentication with password_hash is not enabled.'
            ],
            'missing_auth_code' => [
                'settings' => [
                    'allow_authentication' => 1,
                    'auth_requires_auth_code' => true,
                ],
                'request' => [
                    'username' => 'test@test.com',
                    'password' => '123',
                ],
                'exceptionMessage' => 'Auth Code is required.',
            ],
            'invalid_auth_code' => [
                'settings' => [
                    'allow_authentication' => 1,
                    'auth_requires_auth_code' => true,
                    'auth_codes' => [
                        ['code' => 'valid-code', 'role' => '', 'expiration_date' => ''],
                    ],
                ],
                'request' => [
                    'username' => 'test@test.com',
                    'password' => '123',
                    'AUTH_KEY' => 'wrong-code',
                ],
                'exceptionMessage' => 'Invalid Auth Code ( AUTH_KEY ) provided.',
            ],
        ];
    }

    public function testIpLimitation()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('You are not allowed to Authenticate from this IP:');
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode(
                [
                    'allow_authentication' => 1,
                    'auth_ip' => '127.0.0.1',
                ]
            ));
        $authService = (new AuthenticateService())
            ->withRequest([
                'email' => 'test@test.com',
                'password' => '123'
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '127.0.0.2']))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();
    }

    public function testUserNotFoundWithEmail()
    {
        $this->wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Wrong user credentials.');
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
            ]));
        $this->wordPressDataMock->method('getUserDetailsByEmail')
            ->willReturn(null);
        // An unknown user must cost the same password hashing time as a wrong password.
        $this->wordPressDataMock->expects($this->once())
            ->method('simulatePasswordCheck')
            ->with('123');
        $authService = (new AuthenticateService())
            ->withRequest([
                'email' => 'test@test.com',
                'password' => '123'
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();
    }

    public function testUserNotFoundWithUsername()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Wrong user credentials.');
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
            ]));
        $this->wordPressDataMock->method('getUserByUserLogin')
                                ->willReturn(null);
        $authService = (new AuthenticateService())
            ->withRequest([
                'username' => 'test@test.com',
                'password' => '123'
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();
    }

    public function testWrongUserCredentials()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Wrong user credentials.');

        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
            ]));
        $this->wordPressDataMock
            ->method('getUserByUserLogin')
            ->willReturn('user');
        $this->wordPressDataMock
            ->method('getUserPassword')
            ->willReturn('1234');
        $this->wordPressDataMock
            ->method('checkPassword')
            ->willReturn(false);
        $authService = (new AuthenticateService())
            ->withRequest([
                'username' => 'test@test.com',
                'password' => '123'
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();
    }

    public function testWrongUserCredentialsWithHash()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Wrong user credentials.');

        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'auth_password_hash_enabled' => 1,
            ]));
        $this->wordPressDataMock
            ->method('getUserByUserLogin')
            ->willReturn('user');
        $this->wordPressDataMock
            ->method('getUserPassword')
            ->willReturn('1234');
        $this->wordPressDataMock
            ->method('checkPassword')
            ->willReturn(false);
        $authService = (new AuthenticateService())
            ->withRequest([
                'username' => 'test@test.com',
                'password_hash' => '123'
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();
    }

    public function testSuccessFlowWithFullPayload()
    {
        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'auth_requires_auth_code' => true,
                'jwt_payload' => [
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_IAT,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_EMAIL,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_EXP,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_ID,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_SITE,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_USERNAME
                ],
                'enabled_hooks' => [
                    SimpleJWTLoginHooks::JWT_PAYLOAD_ACTION_NAME
                ],
                'auth_codes' => [
                    [
                        'code' => '123',
                        'role' => '',
                        'expiration_date' => '',
                    ]
                ]
            ]));
        $this->wordPressDataMock
            ->method('getUserByUserLogin')
            ->willReturn('user');
        $this->wordPressDataMock
            ->method('getUserPassword')
            ->willReturn('1234');
        $this->wordPressDataMock
            ->method('checkPassword')
            ->willReturn(true);
        $this->wordPressDataMock
            ->method('createResponse')
            ->willReturn(true);
        $this->refreshTokenRepoMock->method('insert')->willReturn(true);

        $authService = (new AuthenticateService())
            ->withRequest(
                [
                    'username' => 'test@test.com',
                    'password' => '123',
                    'AUTH_KEY' => '123',
                ]
            )
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $result = $authService->makeAction();
        $this->assertTrue($result);
    }

    public function testGeneratePayloadDoesNotLeakAttackerSuppliedEmailClaim()
    {
        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                // Admin only allows "exp" to be present in the JWT payload.
                'jwt_payload' => [
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_EXP,
                ],
            ]));
        $this->wordPressDataMock
            ->method('getUserProperty')
            ->willReturn('subscriber@test.com');

        $jwtSettings = new SimpleJWTLoginSettings($this->wordPressDataMock);

        // Attacker-controlled payload sent to /auth, impersonating an admin.
        $attackerPayload = [
            'email' => 'admin@test.com',
        ];

        $payload = AuthenticateService::generatePayload(
            $attackerPayload,
            $this->wordPressDataMock,
            $jwtSettings,
            'subscriber-user'
        );

        $this->assertArrayNotHasKey(
            'email',
            $payload
        );
    }

    /**
     * @param array<string,mixed> $authorization
     */
    private function generatePayloadWithAuthorization(array $authorization, array $requestPayload = []): array
    {
        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                '_schema_version' => SimpleJWTLoginSettings::SCHEMA_VERSION,
                'authorization'   => $authorization,
            ]));

        return AuthenticateService::generatePayload(
            $requestPayload,
            $this->wordPressDataMock,
            new SimpleJWTLoginSettings($this->wordPressDataMock),
            'user'
        );
    }

    public function testGeneratePayloadAddsAUniqueRandomJti(): void
    {
        $authorization = ['enabled' => '1', 'jwt_payload' => [AuthenticationSettings::JWT_PAYLOAD_PARAM_JTI]];

        $first  = $this->generatePayloadWithAuthorization($authorization);
        $second = $this->generatePayloadWithAuthorization($authorization);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first['jti']);
        $this->assertNotSame($first['jti'], $second['jti']);
    }

    public function testGeneratePayloadEnablesJtiWhenThePayloadWasNeverConfigured(): void
    {
        $payload = $this->generatePayloadWithAuthorization(['enabled' => '1']);

        $this->assertArrayHasKey('jti', $payload);
    }

    public function testGeneratePayloadOmitsJtiWhenUnchecked(): void
    {
        $payload = $this->generatePayloadWithAuthorization([
            'enabled'     => '1',
            'jwt_payload' => [AuthenticationSettings::JWT_PAYLOAD_PARAM_EXP],
        ]);

        $this->assertArrayNotHasKey('jti', $payload);
    }

    public function testGeneratePayloadIgnoresAClientSuppliedJti(): void
    {
        $payload = $this->generatePayloadWithAuthorization(
            ['enabled' => '1', 'jwt_payload' => [AuthenticationSettings::JWT_PAYLOAD_PARAM_JTI]],
            ['jti' => 'attacker-chosen']
        );

        $this->assertNotSame('attacker-chosen', $payload['jti']);
    }

    /**
     * @param string $loginByParameter The admin-configured jwt_login_by_parameter.
     * @param array $attackerPayload The claims an attacker POSTs to /auth.
     * @param array $leafPath Dot-exploded path whose leaf must be absent after stripping.
     */
    #[DataProvider('jwtLoginByParameterLeakProvider')]
    public function testGeneratePayloadDoesNotLeakAttackerSuppliedJwtLoginByParameterClaim(
        $loginByParameter,
        $attackerPayload,
        $leafPath
    ) {
        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'jwt_payload' => [
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_EXP,
                ],
                // Admin configured autologin to resolve users by this claim.
                'jwt_login_by_parameter' => $loginByParameter,
            ]));
        $this->wordPressDataMock
            ->method('getUserProperty')
            ->willReturn('subscriber-uid');

        $jwtSettings = new SimpleJWTLoginSettings($this->wordPressDataMock);

        $payload = AuthenticateService::generatePayload(
            $attackerPayload,
            $this->wordPressDataMock,
            $jwtSettings,
            'subscriber-user'
        );

        // Walk to the parent of the leaf; the leaf key must have been stripped.
        $leaf = array_pop($leafPath);
        $container = $payload;
        foreach ($leafPath as $key) {
            $container = isset($container[$key]) ? $container[$key] : [];
        }

        $this->assertArrayNotHasKey(
            $leaf,
            (array)$container,
            'The login-by claim must be stripped so it cannot survive into the signed JWT.'
        );
    }

    /**
     * @return array<string, array>
     */
    public static function jwtLoginByParameterLeakProvider()
    {
        return [
            'flat claim' => [
                'custom_uid',
                ['custom_uid' => 'admin-uid'],
                ['custom_uid'],
            ],
            'nested claim (2 levels)' => [
                'data.id',
                ['data' => ['id' => 1]],
                ['data', 'id'],
            ],
            'deeply nested claim (3 levels)' => [
                'data.something.id',
                ['data' => ['something' => ['id' => 1]]],
                ['data', 'something', 'id'],
            ],
            // The strip must not fail (no warning/exception) when the claim is absent.
            'flat claim absent from payload' => [
                'custom_uid',
                ['unrelated' => 'value'],
                ['custom_uid'],
            ],
            'nested claim entirely absent' => [
                'data.id',
                ['unrelated' => 'value'],
                ['data', 'id'],
            ],
            'nested leaf absent but parent present' => [
                'data.id',
                ['data' => ['other' => 'value']],
                ['data', 'id'],
            ],
            'nested intermediate is a scalar not array' => [
                'data.id',
                ['data' => 'scalar'],
                ['data', 'id'],
            ],
            'deep path missing intermediate level' => [
                'data.something.id',
                ['data' => ['other' => 'value']],
                ['data', 'something', 'id'],
            ],
        ];
    }

    public function testSuccessFlowWithFullPayloadAndPasshash()
    {
        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'auth_requires_auth_code' => true,
                'auth_password_hash_enabled' => 1,
                'jwt_payload' => [
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_IAT,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_EMAIL,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_EXP,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_ID,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_SITE,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_USERNAME
                ],
                'enabled_hooks' => [
                    SimpleJWTLoginHooks::JWT_PAYLOAD_ACTION_NAME
                ],
                'auth_codes' => [
                    [
                        'code' => '123',
                        'role' => '',
                        'expiration_date' => '',
                    ]
                ]
            ]));
        $this->wordPressDataMock
            ->method('getUserByUserLogin')
            ->willReturn('user');
        $this->wordPressDataMock
            ->method('getUserPassword')
            ->willReturn('1234');
        $this->wordPressDataMock
            ->method('checkPassword')
            ->willReturn(true);
        $this->wordPressDataMock
            ->method('createResponse')
            ->willReturn(true);
        $this->refreshTokenRepoMock->method('insert')->willReturn(true);

        $authService = (new AuthenticateService())
            ->withRequest(
                [
                    'username' => 'test@test.com',
                    'password_hash' => '123',
                    'AUTH_KEY' => '123',
                ]
            )
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $result = $authService->makeAction();
        $this->assertTrue($result);
    }

    public function testAuthResponseContainsRefreshToken()
    {
        /** @var array|null $capturedResponse */
        $capturedResponse = null;

        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication'   => 1,
                'allow_refresh_token'    => 1,
                'decryption_key'         => 'test-secret',
                'jwt_auth_refresh_ttl'   => 60,
            ]));
        $this->wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $this->wordPressDataMock->method('getUserPassword')->willReturn('pass');
        $this->wordPressDataMock->method('checkPassword')->willReturn(true);
        $this->wordPressDataMock->method('createResponse')
            ->willReturnCallback(function ($response) use (&$capturedResponse) {
                $capturedResponse = $response;
                return true;
            });
        $this->refreshTokenRepoMock->method('insert')->willReturn(true);

        $authService = (new AuthenticateService())
            ->withRequest(['username' => 'test', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();

        $this->assertNotNull($capturedResponse);
        $this->assertArrayHasKey('data', $capturedResponse);
        $this->assertArrayHasKey('refresh_token', $capturedResponse['data']);
        $this->assertNotEmpty($capturedResponse['data']['refresh_token']);
    }

    public function testInsertRefreshTokenIsCalledOnSuccessfulAuth()
    {
        $this->refreshTokenRepoMock = $this->createMock(RefreshTokenRepositoryInterface::class);
        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'allow_refresh_token'  => 1,
                'decryption_key'       => 'test-secret',
                'jwt_auth_refresh_ttl' => 60,
            ]));
        $this->wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $this->wordPressDataMock->method('getUserPassword')->willReturn('pass');
        $this->wordPressDataMock->method('checkPassword')->willReturn(true);
        $this->wordPressDataMock->method('createResponse')->willReturn(true);

        $this->refreshTokenRepoMock->expects($this->once())
            ->method('insert')
            ->with(
                $this->anything(),
                $this->isString(),
                $this->isInt()
            )
            ->willReturn(true);

        $authService = (new AuthenticateService())
            ->withRequest(['username' => 'test', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();
    }

    /**
     * A refresh token that could not be saved must never be handed to the client.
     */
    public function testRefreshTokenThatCouldNotBeSavedIsNotReturned()
    {
        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'allow_refresh_token'  => 1,
                'decryption_key'       => 'test-secret',
                'jwt_auth_refresh_ttl' => 60,
            ]));
        $this->wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $this->wordPressDataMock->method('checkPassword')->willReturn(true);
        $this->wordPressDataMock->method('createResponse')->willReturn(true);
        $this->refreshTokenRepoMock->method('insert')->willReturn(false);

        $this->expectExceptionCode(ErrorCodes::ERR_REFRESH_TOKEN_STORE_FAILED);

        (new AuthenticateService())
            ->withRequest(['username' => 'test', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock)
            ->makeAction();
    }

    #[DataProvider('specialCharsPasswordProvider')]
    public function testSpecialCharsPasswordIsSlashedBeforeCheckPassword(string $rawPassword): void
    {
        $expectedPassword = addslashes($rawPassword);

        $wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $wordPressDataMock->method('wpSlash')->willReturnCallback('addslashes');
        $wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode(['allow_authentication' => 1]));
        $wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $wordPressDataMock->method('getUserPassword')->willReturn('stored_hash');
        $wordPressDataMock->method('createResponse')->willReturn(true);
        $wordPressDataMock->expects($this->once())
            ->method('checkPassword')
            ->with(
                $this->identicalTo($expectedPassword),
                $this->isNull(),
                $this->anything()
            )
            ->willReturn(true);

        $authService = (new AuthenticateService())
            ->withRequest(['username' => 'testuser', 'password' => $rawPassword])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);

        $authService->makeAction();
    }

    /**
     * Base64 text never holds quotes or backslashes: the decoded password is what WordPress
     * must receive slashed, the same as the reset password endpoint does.
     *
     * @return array<string, array{string, string|null}>
     */
    public static function base64PasswordProvider(): array
    {
        return [
            'single quote'   => [base64_encode("it's"), addslashes("it's")],
            'backslash'      => [base64_encode('back\\slash'), addslashes('back\\slash')],
            'invalid base64' => ['not*base64!', null],
        ];
    }

    #[DataProvider('base64PasswordProvider')]
    public function testBase64PasswordIsDecodedBeforeItIsSlashed(string $sentPassword, ?string $expected): void
    {
        $wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $wordPressDataMock->method('wpSlash')->willReturnCallback('addslashes');
        $wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'auth_password_base64' => 1,
            ]));
        $wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $wordPressDataMock->method('createResponse')->willReturn(true);
        // Invalid base64 goes down the normal wrong-credentials path (checkPassword fires wp_login_failed).
        $wordPressDataMock->expects($this->once())
            ->method('checkPassword')
            ->with($this->identicalTo($expected), $this->isNull(), $this->anything())
            ->willReturn($expected !== null);
        // Invalid base64 must cost a hash like an unknown user, or the timing reveals that the user exists.
        $wordPressDataMock->expects($expected === null ? $this->once() : $this->never())
            ->method('simulatePasswordCheck')
            ->with($sentPassword);

        $authService = (new AuthenticateService())
            ->withRequest(['username' => 'testuser', 'password' => $sentPassword])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);

        if ($expected === null) {
            $this->expectExceptionCode(ErrorCodes::ERR_AUTHENTICATION_WRONG_CREDENTIALS);
        }
        $authService->makeAction();
    }

    public function testPasswordHashIsNotSlashedBeforeCheckPassword(): void
    {
        $rawHash = 'abc123def456';

        $wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $wordPressDataMock->method('wpSlash')->willReturnCallback('addslashes');
        $wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'auth_password_hash_enabled' => 1,
            ]));
        $wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $wordPressDataMock->method('getUserPassword')->willReturn('stored_hash');
        $wordPressDataMock->method('createResponse')->willReturn(true);
        $wordPressDataMock->expects($this->once())
            ->method('checkPassword')
            ->with(
                $this->isNull(),
                $this->identicalTo($rawHash),
                $this->anything()
            )
            ->willReturn(true);

        $authService = (new AuthenticateService())
            ->withRequest(['username' => 'testuser', 'password_hash' => $rawHash])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);

        $authService->makeAction();
    }

    public static function specialCharsPasswordProvider(): array
    {
        return [
            'double_quote'   => ['"hello"'],
            'single_quote'   => ["'hello'"],
            'backslash'      => ['back\\slash'],
            'null_byte'      => ["nul\x00byte"],
            'mixed_special'  => ["!@#\$%^&*\"'\\"],
        ];
    }

    public function testLoginParamWithEmailGoesDirectlyToEmailLookup(): void
    {
        $wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $wordPressDataMock->method('sanitizeTextField')
            ->willReturnArgument(0);
        $wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode(['allow_authentication' => 1]));
        $wordPressDataMock->expects($this->once())->method('getUserByUserLogin');
        $wordPressDataMock->expects($this->once())->method('getUserDetailsByEmail')
            ->with('user@example.com')
            ->willReturn(null);

        $authService = (new AuthenticateService())
            ->withRequest(['login' => 'user@example.com', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);

        $this->expectException(Exception::class);
        $authService->makeAction();
    }

    public function testLoginParamWithUsernameGoesDirectlyToUserLoginLookup(): void
    {
        $wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $wordPressDataMock->method('sanitizeTextField')
            ->willReturnArgument(0);
        $wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode(['allow_authentication' => 1]));
        $wordPressDataMock->expects($this->never())->method('getUserDetailsByEmail');
        $wordPressDataMock->expects($this->once())->method('getUserByUserLogin')
            ->with('johndoe')
            ->willReturn(null);

        $authService = (new AuthenticateService())
            ->withRequest(['login' => 'johndoe', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);

        $this->expectException(Exception::class);
        $authService->makeAction();
    }

    public function testTwoFactorChallengeSkippedWhenIntegrationDisabled(): void
    {
        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode(['allow_authentication' => 1]));
        $this->wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $this->wordPressDataMock->method('getUserPassword')->willReturn('pass');
        $this->wordPressDataMock->method('checkPassword')->willReturn(true);
        $this->wordPressDataMock->method('createResponse')->willReturn(true);

        $bridge = $this->createStub(\SimpleJWTLogin\Services\Integrations\TwoFactor\TwoFactorBridge::class);
        $bridge->method('isAvailable')->willReturn(true);
        $bridge->method('isUserUsing2FA')->willReturn(true);

        $authService = (new AuthenticateService())
            ->withRequest(['username' => 'test', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock)
            ->withTwoFactorBridge($bridge);

        // Integration not enabled in settings, so normal JWT should be returned
        $result = $authService->makeAction();
        $this->assertTrue($result);
    }

    public function testTwoFactorChallengeIssuedWhenEnabled(): void
    {
        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(self::settingsWithTwoFactorEnabled());
        $this->wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $this->wordPressDataMock->method('getUserPassword')->willReturn('pass');
        $this->wordPressDataMock->method('checkPassword')->willReturn(true);
        $this->wordPressDataMock->method('getUserProperty')->willReturn(1);
        $this->wordPressDataMock->method('applyFilters')->willReturnArgument(1);
        $this->wordPressDataMock->method('createResponse')->willReturnArgument(0);

        $bridge = $this->createStub(\SimpleJWTLogin\Services\Integrations\TwoFactor\TwoFactorBridge::class);
        $bridge->method('isAvailable')->willReturn(true);
        $bridge->method('isUserUsing2FA')->willReturn(true);
        $bridge->method('getPrimaryProvider')->willReturn(null);
        $bridge->method('createNonce')->willReturn(['key' => 'test-nonce', 'expiration' => time() + 600]);

        $authService = (new AuthenticateService())
            ->withRequest(['username' => 'test', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock)
            ->withTwoFactorBridge($bridge);

        $result = $authService->makeAction();
        $this->assertTrue($result['data']['two_factor_required']);
    }

    public function testTwoFactorNonceCreateFailureIsAServerError(): void
    {
        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(self::settingsWithTwoFactorEnabled());
        $this->wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $this->wordPressDataMock->method('getUserPassword')->willReturn('pass');
        $this->wordPressDataMock->method('checkPassword')->willReturn(true);
        $this->wordPressDataMock->method('getUserProperty')->willReturn(1);
        $this->wordPressDataMock->method('applyFilters')->willReturnArgument(1);

        $bridge = $this->createStub(\SimpleJWTLogin\Services\Integrations\TwoFactor\TwoFactorBridge::class);
        $bridge->method('isAvailable')->willReturn(true);
        $bridge->method('isUserUsing2FA')->willReturn(true);
        $bridge->method('createNonce')->willReturn(false);

        $this->expectException(Exception::class);
        $this->expectExceptionCode(ErrorCodes::ERR_TWO_FACTOR_NONCE_CREATE_FAILED);

        (new AuthenticateService())
            ->withRequest(['username' => 'test', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock)
            ->withTwoFactorBridge($bridge)
            ->makeAction();
    }

    /**
     * The flat legacy format drops `integrations`, so 2FA needs the nested format.
     */
    /**
     * @return array<string, array{array, bool, int, string}>
     */
    public static function blockedRoleProvider(): array
    {
        $deny   = ['get_jwt' => ['enabled' => true, 'roles' => ['disabled']]];
        $ipList = ['role_ips' => ['enabled' => true, 'roles' => ['disabled' => '10.0.0.1']]];

        return [
            'wrong password is reported before the role' => [
                $deny,
                false,
                ErrorCodes::ERR_AUTHENTICATION_WRONG_CREDENTIALS,
                'Wrong user credentials.',
            ],
            'right password, blocked role' => [
                $deny,
                true,
                ErrorCodes::ERR_AUTHENTICATION_ROLE_NOT_ALLOWED,
                'This user is not allowed to authenticate.',
            ],
            'wrong password is reported before the role IP' => [
                $ipList,
                false,
                ErrorCodes::ERR_AUTHENTICATION_WRONG_CREDENTIALS,
                'Wrong user credentials.',
            ],
            'right password, IP not allowed for the role' => [
                $ipList,
                true,
                ErrorCodes::ERR_ROLE_IP_NOT_ALLOWED,
                'This user is not allowed to sign in from this IP address.',
            ],
        ];
    }

    /**
     * The role and its IPs are checked after the password (no account enumeration) and before the 2FA challenge.
     */
    #[DataProvider('blockedRoleProvider')]
    public function testBlockedRoleGetsNoJwtNorTwoFactorChallenge(
        array $permissions,
        bool $passwordMatches,
        int $expectedCode,
        string $auditMessage
    ): void {
        $settings = json_decode(self::settingsWithTwoFactorEnabled(), true);
        $settings['permissions'] = $permissions;
        $settings['audit_log'] = ['enabled' => true, 'enabled_events' => ['auth.login.failed']];

        $wordPressData = $this->createMock(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(json_encode($settings));
        $wordPressData->method('getUserByUserLogin')->willReturn('user');
        $wordPressData->method('checkPassword')->willReturn($passwordMatches);
        $wordPressData->method('getUserProperty')->willReturnCallback(function () {
            return func_get_arg(1) === 'ID' ? 7 : 'blocked@example.com';
        });
        $wordPressData->method('getUserRoles')->willReturn(['disabled']);
        $wordPressData->expects($this->once())
            ->method('doAction')
            ->with(
                SimpleJWTLoginHooks::AUDIT_AUTH_LOGIN_FAILED,
                7,
                'blocked@example.com',
                $auditMessage
            );

        $bridge = $this->createMock(\SimpleJWTLogin\Services\Integrations\TwoFactor\TwoFactorBridge::class);
        $bridge->method('isAvailable')->willReturn(true);
        $bridge->method('isUserUsing2FA')->willReturn(true);
        $bridge->expects($this->never())->method('createNonce');

        $this->expectException(Exception::class);
        $this->expectExceptionCode($expectedCode);

        (new AuthenticateService())
            ->withRequest(['username' => 'blocked', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '10.9.9.9']))
            ->withSettings(new SimpleJWTLoginSettings($wordPressData))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock)
            ->withTwoFactorBridge($bridge)
            ->makeAction();
    }

    public function testRoleRestrictionsAreOffByDefault(): void
    {
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode(['allow_authentication' => 1]));
        $this->wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $this->wordPressDataMock->method('checkPassword')->willReturn(true);
        $this->wordPressDataMock->method('getUserRoles')->willReturn([]);
        $this->wordPressDataMock->method('createResponse')->willReturnArgument(0);

        $result = (new AuthenticateService())
            ->withRequest(['username' => 'no-role', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock)
            ->makeAction();

        $this->assertNotEmpty($result['data']['jwt']);
    }

    /**
     * [token_lifetime, user roles, expected JWT minutes, expected refresh minutes] with global 60 / 1440.
     */
    public static function tokenLifetimeProvider(): array
    {
        $lifetimes = ['editor' => ['jwt_ttl' => 15, 'refresh_ttl' => 120], 'author' => ['jwt_ttl' => 30]];

        return [
            'defaults: global lifetimes'          => [[], ['editor'], 60, 1440],
            'switch off: global lifetimes'        => [['enabled' => false, 'roles' => $lifetimes], ['editor'], 60, 1440],
            'role lifetimes'                      => [['enabled' => true, 'roles' => $lifetimes], ['editor'], 15, 120],
            'only a JWT lifetime for the role'    => [['enabled' => true, 'roles' => $lifetimes], ['author'], 30, 1440],
            'several roles: shortest wins'        => [['enabled' => true, 'roles' => $lifetimes], ['author', 'editor'], 15, 120],
            'role without value keeps the global' => [['enabled' => true, 'roles' => $lifetimes], ['subscriber', 'author'], 30, 1440],
        ];
    }

    #[DataProvider('tokenLifetimeProvider')]
    public function testTokenLifetimePerRole(array $tokenLifetime, array $roles, int $jwtMinutes, int $refreshMinutes): void
    {
        $settings = json_decode(
            (string) file_get_contents(__DIR__ . '/../Modules/Settings/fixtures/stored-settings.json'),
            true
        );
        $settings['authorization'] = array_merge($settings['authorization'], [
            'enabled'               => 1,
            'ttl'                   => 60,
            'refresh_ttl'           => 1440,
            'refresh_token_enabled' => 1,
            'refresh_token_key'     => 'refresh-key',
        ]);
        $settings['permissions']['token_lifetime'] = $tokenLifetime;

        $wordPressData = $this->createStub(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(json_encode($settings));
        $wordPressData->method('getUserByUserLogin')->willReturn('user');
        $wordPressData->method('checkPassword')->willReturn(true);
        $wordPressData->method('getUserRoles')->willReturn($roles);
        $wordPressData->method('createResponse')->willReturnArgument(0);

        $refreshRepo = $this->createMock(\SimpleJWTLogin\Repositories\RefreshToken\Repository::class);
        $refreshRepo->expects($this->once())
            ->method('insert')
            ->with($this->anything(), $this->anything(), $this->callback(function ($expiresAt) use ($refreshMinutes) {
                return abs($expiresAt - (time() + $refreshMinutes * 60)) <= 2;
            }))
            ->willReturn(true);

        $result = (new AuthenticateService())
            ->withRequest(['username' => 'user', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($wordPressData))
            ->withRefreshTokenRepository($refreshRepo)
            ->makeAction();

        $payload = json_decode((string) base64_decode(strtr(explode('.', $result['data']['jwt'])[1], '-_', '+/')), true);
        $this->assertSame($jwtMinutes * 60, $payload['exp'] - $payload['iat']);
    }

    private static function settingsWithTwoFactorEnabled(): string
    {
        $settings = json_decode(
            (string) file_get_contents(__DIR__ . '/../Modules/Settings/fixtures/stored-settings.json'),
            true
        );
        $settings['integrations']['3rdparty']['two_factor']['enabled'] = true;

        return (string) json_encode($settings);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function twoFactorIntegrationProvider(): array
    {
        return [
            'integration enabled'  => [true],
            'integration disabled' => [false],
        ];
    }

    /**
     * The Two Factor plugin blocks API logins of its users. /auth follows this plugin's
     * settings instead: with the integration on it runs the 2FA challenge itself,
     * with the integration off the user logs in without 2FA.
     */
    #[DataProvider('twoFactorIntegrationProvider')]
    public function testTwoFactorPluginApiLoginBlockIsAlwaysLifted(bool $integrationEnabled): void
    {
        $wordPressData = $this->createMock(WordPressDataInterface::class);
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../Modules/Settings/fixtures/stored-settings.json'),
            true
        );
        $wordPressData->method('getOptionFromDatabase')->willReturn(json_encode(array_replace_recursive($fixture, [
            'integrations' => [
                '3rdparty' => ['two_factor' => ['enabled' => $integrationEnabled]],
            ],
        ])));
        $wordPressData->method('getUserByUserLogin')->willReturn('user');
        $wordPressData->method('isInstanceOfuser')->willReturn(true);
        $wordPressData->method('getUserProperty')->willReturn(1);
        $wordPressData->method('applyFilters')->willReturnArgument(1);
        $wordPressData->method('createResponse')->willReturn(true);
        $wordPressData->expects($this->once())
            ->method('checkPassword')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                ['two_factor_user_api_login_enable' => '__return_true']
            )
            ->willReturn(true);

        (new AuthenticateService())
            ->withRequest(['username' => 'test', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($wordPressData))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock)
            ->makeAction();
    }

    // ─── request['payload'] – string vs array input ─────────────────────────

    private function decodeJwtPayload(string $jwt): array
    {
        $parts = explode('.', $jwt);
        $payloadSegment = strtr($parts[1], '-_', '+/');
        $decoded = json_decode(base64_decode($payloadSegment), true);

        return is_array($decoded) ? $decoded : [];
    }

    public function testRequestPayloadAcceptsJsonEncodedString(): void
    {
        /** @var array|null $capturedResponse */
        $capturedResponse = null;

        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'decryption_key'       => 'test-secret',
            ]));
        $this->wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $this->wordPressDataMock->method('getUserPassword')->willReturn('pass');
        $this->wordPressDataMock->method('checkPassword')->willReturn(true);
        $this->wordPressDataMock->method('sanitizeTextField')->willReturnArgument(0);
        $this->wordPressDataMock->method('sanitizeArray')->willReturnArgument(0);
        $this->wordPressDataMock->method('createResponse')
            ->willReturnCallback(function ($response) use (&$capturedResponse) {
                $capturedResponse = $response;
                return true;
            });

        $authService = (new AuthenticateService())
            ->withRequest([
                'username' => 'test',
                'password' => 'pass',
                'payload'  => json_encode(['department' => 'engineering', 'region' => 'eu']),
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();

        $payload = $this->decodeJwtPayload($capturedResponse['data']['jwt']);
        $this->assertSame('engineering', $payload['department']);
        $this->assertSame('eu', $payload['region']);
    }

    public function testRequestPayloadAcceptsNativeArray(): void
    {
        /** @var array|null $capturedResponse */
        $capturedResponse = null;

        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'decryption_key'       => 'test-secret',
            ]));
        $this->wordPressDataMock->method('getUserByUserLogin')->willReturn('user');
        $this->wordPressDataMock->method('getUserPassword')->willReturn('pass');
        $this->wordPressDataMock->method('checkPassword')->willReturn(true);
        $this->wordPressDataMock->method('sanitizeArray')->willReturnArgument(0);
        $this->wordPressDataMock->method('createResponse')
            ->willReturnCallback(function ($response) use (&$capturedResponse) {
                $capturedResponse = $response;
                return true;
            });

        $authService = (new AuthenticateService())
            ->withRequest([
                'username' => 'test',
                'password' => 'pass',
                'payload'  => ['department' => 'engineering', 'region' => 'eu'],
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();

        $payload = $this->decodeJwtPayload($capturedResponse['data']['jwt']);
        $this->assertSame('engineering', $payload['department']);
        $this->assertSame('eu', $payload['region']);
    }

    public function testJwtPayloadActionHookCannotOverwriteReservedClaims(): void
    {
        /** @var array|null $capturedResponse */
        $capturedResponse = null;

        $this->wordPressDataMock
            ->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => 1,
                'decryption_key'       => 'test-secret',
                'jwt_payload'          => [
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_IAT,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_EMAIL,
                    AuthenticationSettings::JWT_PAYLOAD_PARAM_ID,
                ],
                'enabled_hooks'        => [
                    SimpleJWTLoginHooks::JWT_PAYLOAD_ACTION_NAME,
                ],
            ]));
        $this->wordPressDataMock->method('getUserByUserLogin')->willReturn('subscriber-user');
        $this->wordPressDataMock->method('getUserPassword')->willReturn('pass');
        $this->wordPressDataMock->method('checkPassword')->willReturn(true);
        $this->wordPressDataMock->method('getUserProperty')
            ->willReturnCallback(function () {
                $property = func_get_args()[1];
                if ($property === 'user_email') {
                    return 'subscriber@test.com';
                }
                if ($property === 'ID') {
                    return 42;
                }
                return null;
            });
        // A malicious or misconfigured plugin hook tries to impersonate another
        // account by overwriting the reserved email/id claims. It is still free
        // to inject its own non-reserved claims.
        $this->wordPressDataMock->method('applyFilters')
            ->willReturnCallback(function () {
                $hookName = func_get_args()[0];
                $payload  = func_get_args()[1];
                if ($hookName === SimpleJWTLoginHooks::JWT_PAYLOAD_ACTION_NAME) {
                    $payload['email'] = 'admin@test.com';
                    $payload['id'] = 1;
                    $payload['injected'] = 'evil';
                }
                return $payload;
            });
        $this->wordPressDataMock->method('createResponse')
            ->willReturnCallback(function ($response) use (&$capturedResponse) {
                $capturedResponse = $response;
                return true;
            });

        $authService = (new AuthenticateService())
            ->withRequest(['username' => 'test', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->withRefreshTokenRepository($this->refreshTokenRepoMock);
        $authService->makeAction();

        $payload = $this->decodeJwtPayload($capturedResponse['data']['jwt']);
        $this->assertSame('subscriber@test.com', $payload['email']);
        $this->assertSame(42, $payload['id']);
        $this->assertSame('evil', $payload['injected']);
    }

    // ─── generatePayload – custom claims ────────────────────────────────────

    private function buildJwtSettingsMockWithCustomPayloadClaims(array $customClaims): SimpleJWTLoginSettings
    {
        $wordPressDataStub = $this->createStub(WordPressDataInterface::class);

        $authSettings = (new AuthenticationSettings())
            ->withWordPressData($wordPressDataStub)
            ->withSettings(['authorization' => ['custom_claims' => ['payload' => $customClaims]]]);

        $hooksSettings = (new HooksSettings())
            ->withWordPressData($wordPressDataStub)
            ->withSettings([]);

        $loginSettings = (new LoginSettings())
            ->withWordPressData($wordPressDataStub)
            ->withSettings([]);

        $jwtSettingsMock = $this->createStub(SimpleJWTLoginSettings::class);
        $jwtSettingsMock->method('getAuthenticationSettings')->willReturn($authSettings);
        $jwtSettingsMock->method('getHooksSettings')->willReturn($hooksSettings);
        $jwtSettingsMock->method('getLoginSettings')->willReturn($loginSettings);
        $jwtSettingsMock->method('getJwtRulesSettings')->willReturn(
            (new JwtRulesSettings())->withWordPressData($wordPressDataStub)->withSettings([])
        );

        return $jwtSettingsMock;
    }

    public function testGeneratePayloadIncludesCustomPayloadClaims(): void
    {
        $wordPressDataStub = $this->createStub(WordPressDataInterface::class);
        $jwtSettings = $this->buildJwtSettingsMockWithCustomPayloadClaims([
            'key'   => ['department', 'region'],
            'value' => ['engineering', 'eu'],
        ]);

        $payload = AuthenticateService::generatePayload([], $wordPressDataStub, $jwtSettings, null);

        $this->assertArrayHasKey('department', $payload);
        $this->assertSame('engineering', $payload['department']);
        $this->assertArrayHasKey('region', $payload);
        $this->assertSame('eu', $payload['region']);
    }

    public function testGeneratePayloadDoesNotOverwriteProtectedKeys(): void
    {
        $wordPressDataStub = $this->createStub(WordPressDataInterface::class);
        $jwtSettings = $this->buildJwtSettingsMockWithCustomPayloadClaims([
            'key'   => ['iat', 'exp'],
            'value' => ['fake-iat', 'fake-exp'],
        ]);

        $timeBefore = time();
        $payload    = AuthenticateService::generatePayload([], $wordPressDataStub, $jwtSettings, null);
        $timeAfter  = time();

        $this->assertArrayHasKey('iat', $payload);
        $this->assertGreaterThanOrEqual($timeBefore, $payload['iat']);
        $this->assertLessThanOrEqual($timeAfter, $payload['iat']);
        $this->assertNotSame('fake-iat', $payload['iat']);
        $this->assertArrayNotHasKey('exp', $payload);
    }

    public function testGeneratePayloadCustomClaimDoesNotAppearWhenKeyIsEmpty(): void
    {
        $wordPressDataStub = $this->createStub(WordPressDataInterface::class);
        $jwtSettings = $this->buildJwtSettingsMockWithCustomPayloadClaims([
            'key'   => [''],
            'value' => ['should-be-skipped'],
        ]);

        $payload = AuthenticateService::generatePayload([], $wordPressDataStub, $jwtSettings, null);

        $this->assertArrayNotHasKey('', $payload);
        $this->assertArrayNotHasKey('should-be-skipped', $payload);
    }
}
