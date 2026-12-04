<?php

namespace SimpleJwtLoginTests\Unit\Services;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Helpers\ServerHelper;
use SimpleJWTLogin\Modules\Settings\AuthenticationSettings;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;
use SimpleJWTLogin\Services\RegisterUserService;

class RegisterUserServiceTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject|WordPressDataInterface
     */
    private $wordPressDataMock;

    public function setUp(): void
    {
        parent::setUp();
        $this->wordPressDataMock = $this
            ->createStub(WordPressDataInterface::class);
        $this->wordPressDataMock->method('sanitizeTextField')
            ->willReturnCallback(
                function ($parameter) {
                    return $parameter;
                }
            );
    }

    #[DataProvider('validationProvider')]
    /**
     * @param mixed $request
     * @param array $settings
     * @param string $exceptionMessage
     * @throws Exception
     */
    public function testValidation($request, $settings, $exceptionMessage)
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage($exceptionMessage);

        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));

        $isEmail = isset($request['email']) && $request['email'] !== '---';
        $this->wordPressDataMock->method('isEmail')
            ->willReturn($isEmail);

        $service = (new RegisterUserService())
            ->withRequest($request)
            ->withCookies([])
            ->withServerHelper(new ServerHelper([
                'REMOTE_ADDR' => '127.0.0.1'
            ]))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock));

        $service->makeAction();
    }

    public static function validationProvider()
    {
        return[
            'test_empty_settings' => [
                'request' => [],
                'settings' => [],
                'exceptionMessage' => 'Register is not allowed.',
            ],
            'test_register_is_not_allowed' => [
                'request' => [],
                'settings' => [
                    'allow_register' => false,
                ],
                'exceptionMessage' => 'Register is not allowed.',
            ],
            'test_default_auth_key_is_required' => [
                'request' => [],
                'settings' => [
                    'allow_register' => true,
                ],
                'exceptionMessage' => 'Auth Code is required.',
            ],
            'test_with_invalid_auth_code' => [
                'request' => [
                    'AUTH_KEY' => 1233
                ],
                'settings' => [
                    'allow_register' => true,
                    'auth_codes' => [
                        [
                            'code'            => 123,
                            'role'            => '',
                            'expiration_date' => '',
                        ]
                    ]
                ],
                'exceptionMessage' => 'Invalid Auth Code ( AUTH_KEY ) provided.',
            ],
            'test_without_email_and_password' => [
                'request' => [
                    'AUTH_KEY' => 123
                ],
                'settings' => [
                    'allow_register' => true,
                    'auth_codes' => [
                        [
                            'code'            => 123,
                            'role'            => '',
                            'expiration_date' => '',
                        ]
                    ]
                ],
                'exceptionMessage' => 'Missing email.',
            ],
            'test_only_with_email' => [
                'request' => [
                    'AUTH_KEY' => 123,
                    'email' => 'test@test.com',
                ],
                'settings' => [
                    'allow_register' => true,
                    'auth_codes' => [
                        [
                            'code'            => 123,
                            'role'            => '',
                            'expiration_date' => '',
                        ]
                    ]
                ],
                'exceptionMessage' => 'Missing password.',
            ],
            'test_only_with_password' => [
                'request' => [
                    'AUTH_KEY' => 123,
                    'password' => 'test',
                ],
                'settings' => [
                    'allow_register' => true,
                    'auth_codes' => [
                        [
                            'code'            => 123,
                            'role'            => '',
                            'expiration_date' => '',
                        ]
                    ]
                ],
                'exceptionMessage' => 'Missing email.',
            ],
            'test_username_too_long' => [
                'request' => [
                    'email'      => 'test@test.com',
                    'password'   => 'test',
                    'user_login' => str_repeat('a', 61),
                ],
                'settings' => [
                    'allow_register'        => true,
                    'require_register_auth' => false,
                ],
                'exceptionMessage' => 'Username must be less than 60 characters.',
            ],
            'user_login sent as an array' => [
                'request' => [
                    'email'      => 'test@test.com',
                    'password'   => 'test',
                    'user_login' => [null, null],
                ],
                'settings' => [
                    'allow_register'        => true,
                    'require_register_auth' => false,
                ],
                'exceptionMessage' => 'The user_login parameter must be a text value.',
            ],
            'email sent as an array' => [
                'request' => [
                    'email'    => ['test@test.com'],
                    'password' => 'test',
                ],
                'settings' => [
                    'allow_register'        => true,
                    'require_register_auth' => false,
                ],
                'exceptionMessage' => 'Invalid email address.',
            ],
            'password sent as an array' => [
                'request' => [
                    'email'    => 'test@test.com',
                    'password' => ['test'],
                ],
                'settings' => [
                    'allow_register'        => true,
                    'require_register_auth' => false,
                ],
                'exceptionMessage' => 'Missing password.',
            ],
            'test_email_too_long' => [
                'request' => [
                    'email'    => str_repeat('a', 55) . '@t.com',
                    'password' => 'test',
                ],
                'settings' => [
                    'allow_register'        => true,
                    'require_register_auth' => false,
                ],
                'exceptionMessage' => 'Email must be less than 60 characters.',
            ],
            'test_with_invalid_email' => [
                'request' => [
                    'AUTH_KEY' => 123,
                    'email' => '---',
                    'password' => 'test',
                ],
                'settings' => [
                    'allow_register' => true,
                    'auth_codes' => [
                        [
                            'code'            => 123,
                            'role'            => '',
                            'expiration_date' => '',
                        ]
                    ]
                ],
                'exceptionMessage' => 'Invalid email address.',
            ],
            'test_register_domain' => [
                'request' => [
                    'AUTH_KEY' => 123,
                    'email' => 'test@simplejwtlogin.com',
                    'password' => 'test',
                ],
                'settings' => [
                    'allow_register' => true,
                    'auth_codes' => [
                        [
                            'code'            => 123,
                            'role'            => '',
                            'expiration_date' => '',
                        ]
                    ],
                    'register_domain' => 'google.com,test.com',
                ],
                'exceptionMessage' => 'This website does not allows users from this domain.',
            ],
            'test_register_ip' => [
                'request' => [
                    'AUTH_KEY' => 123,
                    'email' => 'test@test.com',
                    'password' => 'test',
                ],
                'settings' => [
                    'allow_register' => true,
                    'auth_codes' => [
                        [
                            'code'            => 123,
                            'role'            => '',
                            'expiration_date' => '',
                        ]
                    ],
                    'register_ip' => '127.0.1.1',
                    'register_domain' => 'google.com,test.com',
                ],
                'exceptionMessage' => 'This IP[127.0.0.1] is not allowed to register users.',
            ],

        ];
    }

    public function testRegisteredUserAlreadyExists()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('User already exists.');
        $this->expectExceptionCode(ErrorCodes::ERR_REGISTER_USER_ALREADY_EXISTS);

        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_register' => true,
                'require_register_auth' => false,
            ]));

        $this->wordPressDataMock->method('isEmail')
            ->willReturn(true);
        $this->wordPressDataMock->method('checkUserExistsByUsernameAndEmail')
            ->willReturn(true);

        $service = (new RegisterUserService())
            ->withRequest([
                'email' => 'test@test.com',
                'password' => 123,
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([
                'REMOTE_ADDR' => '127.0.0.1'
            ]))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock));

        $service->makeAction();
    }

    public function testWithRandomPasswordAndRedirectAfterRegister()
    {
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_register' => true,
                'require_register_auth' => false,
                'random_password' => true,
                'auth_codes' => [
                    [
                        'code'            => '123',
                        'role'            => 'admin',
                        'expiration_date' => '',
                    ]
                ],
                'allowed_user_meta' => 'test,test2',
                'enabled_hooks' => [
                    SimpleJWTLoginHooks::REGISTER_ACTION_NAME,
                    SimpleJWTLoginHooks::LOGIN_ACTION_NAME
                ],
                'allow_autologin' => true,
                'register_force_login' => true,
            ]));

        $this->wordPressDataMock->method('isEmail')
            ->willReturn(true);
        $this->wordPressDataMock->method('checkUserExistsByUsernameAndEmail')
            ->willReturn(false);

        $this->wordPressDataMock->method('createUser')
            ->willReturn(true);
        $this->wordPressDataMock->method('getUserIdFromUser')
            ->willReturn(1);

        $this->wordPressDataMock->method('getAdminUrl')
            ->willReturn('https://admin.com');
        $service = (new RegisterUserService())
            ->withRequest([
                'email' => 'test@test.com',
                'password' => 123,
                'user_meta' => json_encode(['test' => 123]),
                'AUTH_KEY' => '123',
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([
                'REMOTE_ADDR' => '127.0.0.1'
            ]))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock));

        $result = $service->makeAction();
        $this->assertNull($result);
    }

    public function testPrivilegeUserMetaKeysAreNeverSetEvenWhenAllowed()
    {
        $this->wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $this->wordPressDataMock->method('sanitizeTextField')->willReturnArgument(0);
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_register'        => true,
                'require_register_auth' => false,
                'random_password'       => true,
                'allowed_user_meta'     => 'nickname,wp_capabilities,wp_user_level,session_tokens,WP_2_CAPABILITIES',
            ]));
        $this->wordPressDataMock->method('isEmail')->willReturn(true);
        $this->wordPressDataMock->method('checkUserExistsByUsernameAndEmail')->willReturn(false);
        $this->wordPressDataMock->method('createUser')->willReturn(true);
        $this->wordPressDataMock->method('getUserIdFromUser')->willReturn(7);
        $this->wordPressDataMock->method('wordpressUserToArray')->willReturn([]);
        $this->wordPressDataMock->expects($this->once())
            ->method('updateUserMeta')
            ->with(7, 'nickname', 'neo');

        (new RegisterUserService())
            ->withRequest([
                'email'     => 'test@test.com',
                'password'  => 123,
                'user_meta' => json_encode([
                    'nickname'          => 'neo',
                    'wp_capabilities'   => 'a:1:{s:13:"administrator";b:1;}',
                    'wp_user_level'     => '10',
                    'session_tokens'    => 'x',
                    'WP_2_CAPABILITIES' => 'x',
                ]),
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '127.0.0.1']))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->makeAction();
    }

    public function testRegisterSuccessWithJwtFromAuth()
    {
        $this->wordPressDataMock->method('isEmail')
            ->willReturn(true);
        $this->wordPressDataMock->method('checkUserExistsByUsernameAndEmail')
            ->willReturn(false);
        $this->wordPressDataMock->method('getSiteUrl')
            ->willReturn('http://test.com');

        $authSettings = new AuthenticationSettings();
        $authSettings->withWordPressData($this->wordPressDataMock);
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => true,
                'allow_register' => true,
                'require_register_auth' => false,
                'random_password' => false,
                'decryption_key' => '123',
                'register_jwt' => true,
                'jwt_payload' => $authSettings->getJwtPayloadParameters(),
            ]));


        $this->wordPressDataMock->method('createUser')
            ->willReturn([]);
        $this->wordPressDataMock->method('getUserIdFromUser')
            ->willReturn(1);
        $this->wordPressDataMock->method('wordpressUserToArray')
            ->willReturn([
                'user_pass' => '123',
                'user_activation_key' => '1700000000:$P$hash',
                'email' => 'user@test.com',
                'some_param' => 'test',
            ]);
        $this->wordPressDataMock->method('createResponse')
            ->willReturnCallback(function ($result) {
                return $result;
            });

        $service = (new RegisterUserService())
            ->withRequest([
                'email' => 'test@test.com',
                'password' => 123,
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([
                'REMOTE_ADDR' => '127.0.0.1'
            ]))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock));

        /** @var array $result */
        $result = $service->makeAction();

        $this->assertArrayHasKey('success', $result);
        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('data', $result);
        $this->assertArrayHasKey('jwt', $result['data']);
        $this->assertArrayNotHasKey('activation_key', $result['data']);
        $this->assertArrayNotHasKey('pass', $result['data']);
    }

    #[DataProvider('specialCharsPasswordProvider')]
    public function testSpecialCharsPasswordIsSlashedBeforeCreateUser(string $rawPassword): void
    {
        $expectedPassword = addslashes($rawPassword);

        $wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $wordPressDataMock->method('sanitizeTextField')->willReturnArgument(0);
        $wordPressDataMock->method('wpSlash')->willReturnCallback('addslashes');
        $wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_register'        => true,
                'require_register_auth' => false,
                'random_password'       => false,
            ]));
        $wordPressDataMock->method('isEmail')->willReturn(true);
        $wordPressDataMock->method('checkUserExistsByUsernameAndEmail')->willReturn(false);
        $wordPressDataMock->method('getUserIdFromUser')->willReturn(1);
        $wordPressDataMock->method('wordpressUserToArray')->willReturn(['email' => 'test@test.com']);
        $wordPressDataMock->method('getUserRoles')->willReturn(['subscriber']);
        $wordPressDataMock->method('getUserProperty')->willReturn('test@test.com');
        $wordPressDataMock->method('createResponse')->willReturnArgument(0);
        $wordPressDataMock->expects($this->once())
            ->method('createUser')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->identicalTo($expectedPassword),
                $this->anything(),
                $this->anything()
            )
            ->willReturn([]);

        $service = (new RegisterUserService())
            ->withRequest(['email' => 'test@test.com', 'password' => $rawPassword])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '127.0.0.1']))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($wordPressDataMock));

        $service->makeAction();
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

    public function testRegisterWithoutAuthPayload()
    {
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_authentication' => false,
                'allow_register' => true,
                'require_register_auth' => false,
                'random_password' => false,
                'decryption_key' => '123',
                'register_jwt' => true,
            ]));

        $this->wordPressDataMock->method('isEmail')
            ->willReturn(true);
        $this->wordPressDataMock->method('checkUserExistsByUsernameAndEmail')
            ->willReturn(false);
        $this->wordPressDataMock->method('getSiteUrl')
            ->willReturn('http://test.com');
        $this->wordPressDataMock->method('createUser')
            ->willReturn([]);
        $this->wordPressDataMock->method('getUserIdFromUser')
            ->willReturn(1);
        $this->wordPressDataMock->method('getUserProperty')
            ->willReturn('test');
        $this->wordPressDataMock->method('wordpressUserToArray')
            ->willReturn([
                'user_pass' => '123',
                'email' => 'user@test.com',
                'some_param' => 'test',
            ]);
        $this->wordPressDataMock->method('createResponse')
            ->willReturnCallback(function ($result) {
                return $result;
            });

        $service = (new RegisterUserService())
            ->withRequest([
                'email' => 'test@test.com',
                'password' => 123,
            ])
            ->withCookies([])
            ->withServerHelper(new ServerHelper([
                'REMOTE_ADDR' => '127.0.0.1'
            ]))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock));

        /** @var array $result */
        $result = $service->makeAction();

        $this->assertArrayHasKey('success', $result);
        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('data', $result);
        $this->assertArrayHasKey('jwt', $result['data']);
    }

    /**
     * @return array<string, array{array, bool}>
     */
    public static function registerRoleRestrictionProvider(): array
    {
        return [
            'restrictions off'     => [[], true],
            'role allowed'         => [['get_jwt' => ['enabled' => true, 'roles' => ['editor']]], true],
            'role denied'          => [['get_jwt' => ['enabled' => true, 'roles' => ['subscriber']]], false],
            'IP allowed for role'  => [['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '127.0.0.1']]], true],
            'IP refused for role'  => [['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '10.0.0.1']]], false],
        ];
    }

    /**
     * Registration succeeds either way: a refused role (or IP) only leaves the JWT out.
     */
    #[DataProvider('registerRoleRestrictionProvider')]
    public function testRegisterReturnsNoJwtToARefusedRole(array $permissions, bool $allowed)
    {
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                '_schema_version' => 3,
                'general'         => ['decryption_key' => '123'],
                'permissions'     => $permissions,
                'register'        => ['enabled' => true, 'auth_code' => false, 'return_jwt' => true],
            ]));
        $this->wordPressDataMock->method('isEmail')->willReturn(true);
        $this->wordPressDataMock->method('checkUserExistsByUsernameAndEmail')->willReturn(false);
        $this->wordPressDataMock->method('createUser')->willReturn([]);
        $this->wordPressDataMock->method('getUserIdFromUser')->willReturn(1);
        $this->wordPressDataMock->method('getUserProperty')->willReturn('test');
        $this->wordPressDataMock->method('wordpressUserToArray')->willReturn([]);
        $this->wordPressDataMock->method('getUserRoles')->willReturn(['subscriber']);
        $this->wordPressDataMock->method('createResponse')->willReturnArgument(0);

        $result = (new RegisterUserService())
            ->withRequest(['email' => 'test@test.com', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '127.0.0.1']))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->makeAction();

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['data']['id']);
        $this->assertSame($allowed, array_key_exists('jwt', $result['data']));
    }

    /**
     * @return array<string, array{array, bool}>
     */
    public static function forceLoginRoleRestrictionProvider(): array
    {
        return [
            'restrictions off'    => [[], true],
            'role allowed'        => [['autologin' => ['enabled' => true, 'roles' => ['editor']]], true],
            'role denied'         => [['autologin' => ['enabled' => true, 'roles' => ['subscriber']]], false],
            'get_jwt rule only'   => [['get_jwt' => ['enabled' => true, 'roles' => ['subscriber']]], true],
            'IP allowed for role' => [['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '127.0.0.1']]], true],
            'IP refused for role' => [['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '10.0.0.1']]], false],
        ];
    }

    /**
     * "Force login after register" is auto-login: a refused role (or IP) is registered but gets no WordPress session.
     */
    #[DataProvider('forceLoginRoleRestrictionProvider')]
    public function testForceLoginAfterRegisterFollowsTheAutologinPermissions(array $permissions, bool $loggedIn)
    {
        $this->wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $this->wordPressDataMock->method('sanitizeTextField')->willReturnArgument(0);
        $this->wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                '_schema_version' => 3,
                'general'         => ['decryption_key' => '123'],
                'login'           => ['enabled' => true],
                'permissions'     => $permissions,
                'register'        => ['enabled' => true, 'auth_code' => false, 'force_login' => true],
            ]));
        $this->wordPressDataMock->method('isEmail')->willReturn(true);
        $this->wordPressDataMock->method('checkUserExistsByUsernameAndEmail')->willReturn(false);
        $this->wordPressDataMock->method('createUser')->willReturn([]);
        $this->wordPressDataMock->method('getUserIdFromUser')->willReturn(1);
        $this->wordPressDataMock->method('getUserProperty')->willReturn('test');
        $this->wordPressDataMock->method('wordpressUserToArray')->willReturn([]);
        $this->wordPressDataMock->method('getUserRoles')->willReturn(['subscriber']);
        $this->wordPressDataMock->method('createResponse')->willReturnArgument(0);
        $this->wordPressDataMock->method('getAdminUrl')->willReturn('https://admin.com');
        $this->wordPressDataMock->expects($loggedIn ? $this->once() : $this->never())->method('loginUser');

        $result = (new RegisterUserService())
            ->withRequest(['email' => 'test@test.com', 'password' => 'pass'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '127.0.0.1']))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressDataMock))
            ->makeAction();

        if (!$loggedIn) {
            $this->assertTrue($result['success']);
            $this->assertSame(1, $result['data']['id']);
        }
    }

    public function testWelcomeEmailIsSentWhenEnabled()
    {
        $wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $wordPressDataMock->method('sanitizeTextField')->willReturnArgument(0);
        $wordPressDataMock->method('wpSlash')->willReturnArgument(0);
        $wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_register'              => true,
                'require_register_auth'       => false,
                'random_password'             => false,
                'register_send_welcome_email' => true,
            ]));
        $wordPressDataMock->method('isEmail')->willReturn(true);
        $wordPressDataMock->method('checkUserExistsByUsernameAndEmail')->willReturn(false);
        $wordPressDataMock->method('createUser')->willReturn([]);
        $wordPressDataMock->method('getUserIdFromUser')->willReturn(1);
        $wordPressDataMock->method('getUserProperty')->willReturn('test@test.com');
        $wordPressDataMock->method('wordpressUserToArray')->willReturn(['email' => 'test@test.com']);
        $wordPressDataMock->method('getUserRoles')->willReturn(['subscriber']);
        $wordPressDataMock->method('createResponse')->willReturnArgument(0);

        $wordPressDataMock->expects($this->once())
            ->method('sendNewUserNotification');

        $service = (new RegisterUserService())
            ->withRequest(['email' => 'test@test.com', 'password' => 'pass123'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '127.0.0.1']))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($wordPressDataMock));

        $service->makeAction();
    }

    public function testWelcomeEmailIsNotSentWhenDisabled()
    {
        $wordPressDataMock = $this->createMock(WordPressDataInterface::class);
        $wordPressDataMock->method('sanitizeTextField')->willReturnArgument(0);
        $wordPressDataMock->method('wpSlash')->willReturnArgument(0);
        $wordPressDataMock->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                'allow_register'             => true,
                'require_register_auth'      => false,
                'random_password'            => false,
                'register_send_welcome_email' => false,
            ]));
        $wordPressDataMock->method('isEmail')->willReturn(true);
        $wordPressDataMock->method('checkUserExistsByUsernameAndEmail')->willReturn(false);
        $wordPressDataMock->method('createUser')->willReturn([]);
        $wordPressDataMock->method('getUserIdFromUser')->willReturn(1);
        $wordPressDataMock->method('getUserProperty')->willReturn('test@test.com');
        $wordPressDataMock->method('wordpressUserToArray')->willReturn(['email' => 'test@test.com']);
        $wordPressDataMock->method('getUserRoles')->willReturn(['subscriber']);
        $wordPressDataMock->method('createResponse')->willReturnArgument(0);

        $wordPressDataMock->expects($this->never())
            ->method('sendNewUserNotification');

        $service = (new RegisterUserService())
            ->withRequest(['email' => 'test@test.com', 'password' => 'pass123'])
            ->withCookies([])
            ->withServerHelper(new ServerHelper(['REMOTE_ADDR' => '127.0.0.1']))
            ->withSession([])
            ->withSettings(new SimpleJWTLoginSettings($wordPressDataMock));

        $service->makeAction();
    }
}
