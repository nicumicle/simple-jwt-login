<?php

namespace SimpleJwtLoginTests\Unit\Services;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Helpers\ServerHelper;
use SimpleJWTLogin\Libraries\JWT\JWT;
use SimpleJWTLogin\Modules\Settings\LoginSettings;
use SimpleJWTLogin\Modules\Settings\ProtectEndpointSettings;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\ApiKey\ApiKeyRepositoryInterface;
use SimpleJWTLogin\Repositories\RevokedToken\Repository as RevokedTokenRepository;
use SimpleJWTLogin\Repositories\Wordpress\WordPressRepository;
use SimpleJWTLogin\Services\ProtectEndpointService;
use SimpleJWTLogin\Services\RouteService;
use stdClass;

class ProtectEndpointServiceTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject|WordPressData
     */
    private $wordPressData;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject|RevokedTokenRepository
     */
    private $revokedTokenRepoMock;

    public function setUp(): void
    {
        parent::setUp();

        $this->wordPressData = $this->createStub(WordPressRepository::class);
        $this->wordPressData->method('getSiteUrl')
            ->willReturn('http://test.com');
        $this->wordPressData->method('getAdminUrl')
            ->willReturn('http://test.com/wp-admin/');
        $this->revokedTokenRepoMock = $this->createStub(RevokedTokenRepository::class);
    }


    #[DataProvider('accessProvider')]
    /**
     * @param bool $expectedResult
     * @param string $requestMethod
     * @param array $request
     * @param array $settings
     */
    public function testHasAccess($expectedResult, $requestMethod, $request, $settings)
    {
        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode([
                ProtectEndpointSettings::PROPERTY_GROUP => $settings
            ]));
        $this->wordPressData->method('isUserLoggedIn')
            ->willReturn(false);

        $routeServiceMock = $this->createStub(RouteService::class);
        $routeServiceMock->method('getUserFromJwt')
            ->willThrowException(new Exception());

        $routeService = (new RouteService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressData));
        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest($request)
            ->withRequestMethod($requestMethod)
            ->withCookies([])
            ->withServerHelper(new ServerHelper([]))
            ->withRouteService($routeService)
            ->withSettings(
                new SimpleJWTLoginSettings(
                    $this->wordPressData
                )
            )
            ->withSession([]);

        $result = $service->hasAccess($request['rest_route']);
        $this->assertSame($expectedResult, $result);
    }

    /**
     * @param string $ruleUrl
     * @return array
     */
    private static function specificRuleCase($ruleUrl)
    {
        return [
            'expectedResult' => false,
            'requestMethod' => 'GET',
            'request' => ['rest_route' => '/wp/v2/users'],
            'settings' => [
                'enabled' => true,
                'action' => ProtectEndpointSettings::SPECIFIC_ENDPOINTS,
                'protect' => [$ruleUrl],
            ],
        ];
    }

    /**
     * @param bool $expectedResult
     * @param string $route
     * @param string $defaultAction
     * @param array $rules [url, match, type]
     * @return array
     */
    private static function ruleCase($expectedResult, $route, $defaultAction, array $rules = [])
    {
        return [
            'expectedResult' => $expectedResult,
            'requestMethod' => 'GET',
            'request' => ['rest_route' => $route],
            'settings' => [
                'enabled' => true,
                'default_action' => $defaultAction,
                'rules_url' => $rules === [] ? [''] : array_column($rules, 0),
                'rules_match' => array_column($rules, 1),
                'rules_type' => array_column($rules, 2),
            ],
        ];
    }

    /**
     * @return array[]
     */
    public static function accessProvider()
    {
        $protectAll = ProtectEndpointSettings::DEFAULT_PROTECT_ALL;
        $allowAll = ProtectEndpointSettings::DEFAULT_ALLOW_ALL;
        $exact = ProtectEndpointSettings::ENDPOINT_MATCH_EXACT;
        $startsWith = ProtectEndpointSettings::ENDPOINT_MATCH_START_WITH;
        $protected = ProtectEndpointSettings::RULE_TYPE_PROTECTED;
        $other = ['/wp-json/wp/v2/posts', $startsWith, $protected];

        return [
            // The REST index (/wp-json/) is public discovery, blocked only by a rule for it.
            'rest index with protect all and no rules' => self::ruleCase(true, '/', $protectAll),
            'rest index with allow all and other rules' => self::ruleCase(true, '/', $allowAll, [$other]),
            'rest index with protect all and other rules' => self::ruleCase(true, '/', $protectAll, [$other]),
            // The handler passes '' when the dispatched route is unknown.
            'unknown empty route with allow all' => self::ruleCase(false, '', $allowAll),
            'rest index with a trailing slash' => self::ruleCase(true, '//', $protectAll),
            'rest index protected by an exact rule' => self::ruleCase(false, '/', $allowAll, [['/wp-json/', $exact, $protected]]),
            'rest index protected by a starts with rule' => self::ruleCase(false, '/', $allowAll, [['/wp-json', $startsWith, $protected]]),
            'rest index protected by a rest_route rule' => self::ruleCase(false, '/', $allowAll, [['/?rest_route=/', $exact, $protected]]),
            'rest index rule does not protect other routes' => self::ruleCase(true, '/wp/v2/posts', $allowAll, [['/wp-json/', $startsWith, $protected]]),
            'protect all still protects other routes' => self::ruleCase(false, '/wp/v2/posts', $protectAll),

            'test-not-enabled' => [
                'expectedResult' => true,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => 'test/'
                ],
                'settings' => [
                    'enabled' => false,
                    'action' => ProtectEndpointSettings::ALL_ENDPOINTS,
                    'whitelist' => [
                    ],
                    'protect' => [
                        '/wp-json/v2/posts'
                    ],
                ]
            ],
            'test-enabled-all-endpoints' => [
                'expectedResult' => true,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => '/v2/posts/'
                ],
                'settings' => [
                    'enabled' => true,
                    'action' => ProtectEndpointSettings::ALL_ENDPOINTS,
                    'whitelist' => [
                        '/wp-json/v2/posts'
                    ]
                ]
            ],
            'test-enabled-all-endpoints-with-method' => [
                'expectedResult' => true,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => '/v2/posts/'
                ],
                'settings' => [
                    'enabled' => true,
                    'action' => ProtectEndpointSettings::ALL_ENDPOINTS,
                    'whitelist' => [
                        '/wp-json/v2/posts'
                    ],
                    'whitelist_method' => [
                        'GET',
                    ]
                ]
            ],
            'test-enabled-all-endpoints-with-no-whitelist' => [
                'expectedResult' => false,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => '/v2/posts/'
                ],
                'settings' => [
                    'enabled' => true,
                    'action' => ProtectEndpointSettings::ALL_ENDPOINTS,
                    'whitelist' => [
                    ]
                ]
            ],
            'test-enabled-specific-endpoints' => [
                'expectedResult' => false,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => '/wp/v2/posts/'
                ],
                'settings' => [
                    'enabled' => true,
                    'action' => ProtectEndpointSettings::SPECIFIC_ENDPOINTS,
                    'protect' => [
                        '/wp-json/wp/v2/posts'
                    ]
                ]
            ],
            // Rules saved with the URL form the request came in, not the dispatched route.
            'specific endpoint saved with index.php' => self::specificRuleCase('/index.php/wp-json/wp/v2/users'),
            'specific endpoint saved with a subdirectory' => self::specificRuleCase('/blog/wp-json/wp/v2/users'),
            'specific endpoint saved as a full url' => self::specificRuleCase('https://test.com/wp-json/wp/v2/users'),
            'specific endpoint saved as rest_route' => self::specificRuleCase('/index.php?rest_route=/wp/v2/users'),
            'test-enabled-specific-endpoints-with-method' => [
                'expectedResult' => false,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => '/wp/v2/posts/'
                ],
                'settings' => [
                    'enabled' => true,
                    'action' => ProtectEndpointSettings::SPECIFIC_ENDPOINTS,
                    'protect' => [
                        '/wp-json/wp/v2/posts'
                    ],
                    'protect_method' => [
                        'GET',
                    ]
                ]
            ],
            'test-enabled-specific-endpoints-with-method-all' => [
                'expectedResult' => false,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => '/wp/v2/posts/'
                ],
                'settings' => [
                    'enabled' => true,
                    'action' => ProtectEndpointSettings::SPECIFIC_ENDPOINTS,
                    'protect' => [
                        '/wp-json/wp/v2/posts'
                    ],
                    'protect_method' => [
                        'ALL',
                    ]
                ]
            ],
            'test-enabled-specific-endpoints-with-different-method' => [
                'expectedResult' => true,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => '/wp/v2/posts/'
                ],
                'settings' => [
                    'enabled' => true,
                    'action' => ProtectEndpointSettings::SPECIFIC_ENDPOINTS,
                    'protect' => [
                        '/wp-json/wp/v2/posts'
                    ],
                    'protect_method' => [
                        'POST',
                    ]
                ]
            ],
            'test-enabled-specific-endpoints-2' => [
                'expectedResult' => false,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => '/wp/v2/posts/'
                ],
                'settings' => [
                    'enabled' => true,
                    'action' => ProtectEndpointSettings::SPECIFIC_ENDPOINTS,
                    'protect' => [
                        '/wp/v2/posts',
                    ]
                ]
            ],
            'test-enabled-all-endpoints_on_wp_admin' => [
                'expectedResult' => true,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => '/wp-admin/something'
                ],
                'settings' => [
                    'enabled' => true,
                    'action' => ProtectEndpointSettings::ALL_ENDPOINTS,
                    'whitelist' => [
                        '/wp-json/v2/posts',
                        '',
                    ]
                ]
            ],
            'test_allow_all_with_no_matching_rule' => [
                'expectedResult' => true,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => '/wp/v2/other'
                ],
                'settings' => [
                    'enabled'        => true,
                    'default_action' => ProtectEndpointSettings::DEFAULT_ALLOW_ALL,
                    'rules_url'      => ['/wp/v2/posts'],
                    'rules_type'     => [ProtectEndpointSettings::RULE_TYPE_PROTECTED],
                ]
            ],
            'test_empty_endpoint' => [
                'expectedResult' => false,
                'requestMethod' => 'GET',
                'request' => [
                    'rest_route' => 'wp-json'
                ],
                'settings' => [
                    'enabled' => true,
                    'action' => ProtectEndpointSettings::ALL_ENDPOINTS,
                    'whitelist' => [
                        'wp-json/v2/posts',
                        '',
                    ]
                ]
            ],
        ];
    }

    public function testCallProtectedEndpointWithInvalidJWT()
    {
        $settings = [
            'decryption_key' => 'test',
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled' => true,
                'action' => ProtectEndpointSettings::ALL_ENDPOINTS,
                'whitelist' => [
                ],
                'protect' => [
                    '/wp-json/v2/posts'
                ],
            ]
        ];

        $request = [
            'rest_route' => '/wp/v2/posts/',
            'JWT' => JWT::encode(['user' => 1], 'test', 'HS256'),
        ];

        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isInstanceOfuser')
            ->willReturn(false);

        $routeService = (new RouteService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressData))
            ->withRequest($request)
            ->withSession([])
            ->withCookies([]);

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest($request)
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper(new ServerHelper([]))
            ->withRouteService($routeService)
            ->withSettings(
                new SimpleJWTLoginSettings(
                    $this->wordPressData
                )
            )
            ->withSession([]);

        $result = $service->hasAccess('/wp/v2/posts/');
        $this->assertFalse($result);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function apiKeyOwnerProvider()
    {
        return [
            'owner exists' => [true],
            'owner was deleted in wp-admin' => [false],
        ];
    }

    #[DataProvider('apiKeyOwnerProvider')]
    public function testApiKeyGrantsAccessWhenJwtMissing($ownerExists)
    {
        $rawKey = 'test-api-key-value';
        $keyHash = hash('sha256', $rawKey);

        $keyRow = (object) [
            'id'          => 1,
            'user_id'     => 42,
            'permissions' => json_encode(['read']),
            'key_hash'    => $keyHash,
        ];

        $apiKeyRepo = $this->createStub(ApiKeyRepositoryInterface::class);
        $apiKeyRepo->method('getByKeyHash')->willReturn($keyRow);
        $apiKeyRepo->method('touchLastUsed')->willReturn(null);

        $settings = [
            'decryption_key' => 'test',
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled' => true,
                'action'  => ProtectEndpointSettings::ALL_ENDPOINTS,
                'whitelist' => [],
            ],
            'api_keys' => [
                'enabled'     => true,
                'header_name' => 'x-api-key',
            ],
        ];

        $userStub = new stdClass();
        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isUserLoggedIn')
            ->willReturn(false);
        $this->wordPressData->method('getUserDetailsById')
            ->willReturn($ownerExists ? $userStub : false);
        $this->wordPressData->method('isInstanceOfuser')
            ->willReturn($ownerExists);
        $this->wordPressData->method('setCurrentUser')
            ->willReturnCallback(function ($user) {
                // The real repository fatals on anything but a WP_User.
                $this->assertNotFalse($user);
            });

        $routeService = (new RouteService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressData))
            ->withRequest([])
            ->withSession([])
            ->withCookies([]);

        $serverHelper = new ServerHelper([
            'HTTP_X_API_KEY' => $rawKey,
            'REQUEST_METHOD' => 'GET',
        ]);

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest([])
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper($serverHelper)
            ->withRouteService($routeService)
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressData))
            ->withSession([])
            ->withApiKeyRepository($apiKeyRepo);

        $result = $service->hasAccess('/wp/v2/posts');
        $this->assertSame($ownerExists, $result);
    }

    public function testApiKeyAuthSkippedWhenRepositoryNotSet()
    {
        $settings = [
            'decryption_key' => 'test',
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled' => true,
                'action'  => ProtectEndpointSettings::ALL_ENDPOINTS,
                'whitelist' => [],
            ],
            'api_keys' => [
                'enabled'     => true,
                'header_name' => 'x-api-key',
            ],
        ];

        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isUserLoggedIn')
            ->willReturn(false);

        $routeService = (new RouteService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressData))
            ->withRequest([])
            ->withSession([])
            ->withCookies([]);

        $serverHelper = new ServerHelper([
            'HTTP_X_API_KEY' => 'some-key',
            'REQUEST_METHOD' => 'GET',
        ]);

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest([])
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper($serverHelper)
            ->withRouteService($routeService)
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressData))
            ->withSession([]);

        $result = $service->hasAccess('/wp/v2/posts');
        $this->assertFalse($result);
    }

    public function testSimpleJwtLoginEndpointsAreNotProtected()
    {
        $settings = [
            'decryption_key' => 'test',
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled' => true,
                'action' => ProtectEndpointSettings::ALL_ENDPOINTS,
                'whitelist' => [
                ],
                'protect' => [
                ],
            ]
        ];

        $request = [
            'rest_route' => '/simple-jwt-login/v1/auth',
            'JWT' => JWT::encode(['user' => 1], 'test', 'HS256'),
        ];

        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isInstanceOfuser')
            ->willReturn(true);

        $routeService = (new RouteService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressData))
            ->withRequest($request)
            ->withSession([])
            ->withCookies([]);

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest($request)
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper(new ServerHelper([]))
            ->withRouteService($routeService)
            ->withSettings(
                new SimpleJWTLoginSettings(
                    $this->wordPressData
                )
            )
            ->withSession([]);

        $result = $service->hasAccess('/simple-jwt-login/v1/auth');
        $this->assertTrue($result);
    }

    public function testRoleCheckPassesWhenUserHasRequiredRole()
    {
        $user = new stdClass();
        $user->ID = 5;
        $user->roles = ['editor'];

        $settings = [
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled'        => true,
                'default_action' => ProtectEndpointSettings::DEFAULT_ALLOW_ALL,
                'rules_url'      => ['/wp/v2/posts'],
                'rules_type'     => [ProtectEndpointSettings::RULE_TYPE_PROTECTED_ROLES],
                'rules_roles'    => ['administrator, editor'],
            ],
        ];

        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isUserLoggedIn')->willReturn(false);
        $this->wordPressData->method('getUserProperty')->willReturn(5);
        $this->wordPressData->method('getUserMeta')->willReturn([]);
        $this->wordPressData->method('getUserRoles')->willReturn(['editor']);
        $this->wordPressData->method('setCurrentUser')->willReturn(null);

        $jwtSettings = new SimpleJWTLoginSettings($this->wordPressData);

        $routeServiceMock = $this->createStub(RouteService::class);
        $routeServiceMock->method('getUserFromJwt')->willReturn($user);

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest(['rest_route' => '/wp/v2/posts', 'JWT' => 'fake-jwt'])
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper(new ServerHelper(['HTTP_AUTHORIZATION' => 'Bearer fake-jwt']))
            ->withRouteService($routeServiceMock)
            ->withSettings($jwtSettings)
            ->withSession([]);

        $result = $service->hasAccess('/wp/v2/posts');
        $this->assertTrue($result);
    }

    public function testRoleCheckThrowsWhenUserLacksRequiredRole()
    {
        $user = new stdClass();
        $user->ID = 7;
        $user->roles = ['subscriber'];

        $settings = [
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled'        => true,
                'default_action' => ProtectEndpointSettings::DEFAULT_ALLOW_ALL,
                'rules_url'      => ['/wp/v2/posts'],
                'rules_type'     => [ProtectEndpointSettings::RULE_TYPE_PROTECTED_ROLES],
                'rules_roles'    => ['administrator'],
            ],
        ];

        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isUserLoggedIn')->willReturn(false);
        $this->wordPressData->method('getUserProperty')->willReturn(7);
        $this->wordPressData->method('getUserMeta')->willReturn([]);
        $this->wordPressData->method('getUserRoles')->willReturn(['subscriber']);
        $this->wordPressData->method('setCurrentUser')->willReturn(null);

        $jwtSettings = new SimpleJWTLoginSettings($this->wordPressData);

        $routeServiceMock = $this->createStub(RouteService::class);
        $routeServiceMock->method('getUserFromJwt')->willReturn($user);

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest(['rest_route' => '/wp/v2/posts', 'JWT' => 'fake-jwt'])
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper(new ServerHelper(['HTTP_AUTHORIZATION' => 'Bearer fake-jwt']))
            ->withRouteService($routeServiceMock)
            ->withSettings($jwtSettings)
            ->withSession([]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('You do not have the required role to access this endpoint.');
        $service->hasAccess('/wp/v2/posts');
    }

    public function testNoRolesRequiredAllowsAnyAuthenticatedUser()
    {
        $user = new stdClass();
        $user->ID = 9;
        $user->roles = ['subscriber'];

        $settings = [
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled'        => true,
                'default_action' => ProtectEndpointSettings::DEFAULT_ALLOW_ALL,
                'rules_url'      => ['/wp/v2/posts'],
                'rules_type'     => [ProtectEndpointSettings::RULE_TYPE_PROTECTED],
                'rules_roles'    => [''],
            ],
        ];

        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isUserLoggedIn')->willReturn(false);
        $this->wordPressData->method('getUserProperty')->willReturn(9);
        $this->wordPressData->method('getUserMeta')->willReturn([]);
        $this->wordPressData->method('getUserRoles')->willReturn(['subscriber']);
        $this->wordPressData->method('setCurrentUser')->willReturn(null);

        $jwtSettings = new SimpleJWTLoginSettings($this->wordPressData);

        $routeServiceMock = $this->createStub(RouteService::class);
        $routeServiceMock->method('getUserFromJwt')->willReturn($user);

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest(['rest_route' => '/wp/v2/posts', 'JWT' => 'fake-jwt'])
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper(new ServerHelper(['HTTP_AUTHORIZATION' => 'Bearer fake-jwt']))
            ->withRouteService($routeServiceMock)
            ->withSettings($jwtSettings)
            ->withSession([]);

        $result = $service->hasAccess('/wp/v2/posts');
        $this->assertTrue($result);
    }

    public function testJwtRequiredRuleIgnoresSavedRoles()
    {
        $user = new stdClass();
        $user->ID = 11;
        $user->roles = ['subscriber'];

        // Rule is "JWT required" but still has saved roles from a previous
        // "JWT + Roles" configuration. The saved roles must be ignored.
        $settings = [
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled'        => true,
                'default_action' => ProtectEndpointSettings::DEFAULT_ALLOW_ALL,
                'rules_url'      => ['/wp/v2/posts'],
                'rules_type'     => [ProtectEndpointSettings::RULE_TYPE_PROTECTED],
                'rules_roles'    => ['administrator'],
            ],
        ];

        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isUserLoggedIn')->willReturn(false);
        $this->wordPressData->method('getUserProperty')->willReturn(11);
        $this->wordPressData->method('getUserMeta')->willReturn([]);
        $this->wordPressData->method('getUserRoles')->willReturn(['subscriber']);
        $this->wordPressData->method('setCurrentUser')->willReturn(null);

        $jwtSettings = new SimpleJWTLoginSettings($this->wordPressData);

        $routeServiceMock = $this->createStub(RouteService::class);
        $routeServiceMock->method('getUserFromJwt')->willReturn($user);

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest(['rest_route' => '/wp/v2/posts', 'JWT' => 'fake-jwt'])
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper(new ServerHelper(['HTTP_AUTHORIZATION' => 'Bearer fake-jwt']))
            ->withRouteService($routeServiceMock)
            ->withSettings($jwtSettings)
            ->withSession([]);

        $result = $service->hasAccess('/wp/v2/posts');
        $this->assertTrue($result);
    }

    public static function cookieAuthenticatedUserProvider()
    {
        return [
            'subscriber cookie, administrator-only rule' => [
                ProtectEndpointSettings::RULE_TYPE_PROTECTED_ROLES,
                'administrator',
                ['subscriber'],
                false,
            ],
            'administrator cookie, administrator-only rule' => [
                ProtectEndpointSettings::RULE_TYPE_PROTECTED_ROLES,
                'administrator',
                ['administrator'],
                true,
            ],
            'subscriber cookie, jwt required rule without roles' => [
                ProtectEndpointSettings::RULE_TYPE_PROTECTED,
                '',
                ['subscriber'],
                true,
            ],
            'subscriber cookie, public rule' => [
                ProtectEndpointSettings::RULE_TYPE_PUBLIC,
                '',
                ['subscriber'],
                true,
            ],
        ];
    }

    /**
     * @param string $ruleType
     * @param string $ruleRoles
     * @param array $userRoles
     * @param bool $expectedResult
     */
    #[DataProvider('cookieAuthenticatedUserProvider')]
    public function testCookieAuthenticatedUserIsSubjectToEndpointRules(
        $ruleType,
        $ruleRoles,
        $userRoles,
        $expectedResult
    ) {
        $user = new stdClass();
        $user->ID = 3;
        $user->roles = $userRoles;

        $settings = [
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled'        => true,
                'default_action' => ProtectEndpointSettings::DEFAULT_ALLOW_ALL,
                'rules_url'      => ['/example/v1/admin-only'],
                'rules_type'     => [$ruleType],
                'rules_roles'    => [$ruleRoles],
            ],
        ];

        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isUserLoggedIn')->willReturn(true);
        $this->wordPressData->method('getCurrentUserId')->willReturn(3);
        $this->wordPressData->method('getUserDetailsById')->willReturn($user);
        $this->wordPressData->method('getUserRoles')->willReturn($userRoles);

        $routeServiceMock = $this->createStub(RouteService::class);
        $routeServiceMock->method('getUserFromJwt')->willThrowException(new Exception());

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest(['rest_route' => '/example/v1/admin-only'])
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper(new ServerHelper([]))
            ->withRouteService($routeServiceMock)
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressData))
            ->withSession([]);

        $result = $service->hasAccess('/example/v1/admin-only');
        $this->assertSame($expectedResult, $result);
    }

    public static function apiKeyOwnerRoleProvider()
    {
        return [
            'subscriber key owner, administrator-only rule' => [['subscriber'], false],
            'administrator key owner, administrator-only rule' => [['administrator'], true],
        ];
    }

    /**
     * @param array $ownerRoles
     * @param bool $expectedResult
     */
    #[DataProvider('apiKeyOwnerRoleProvider')]
    public function testApiKeyOwnerIsSubjectToRequiredRoles($ownerRoles, $expectedResult)
    {
        $rawKey = 'test-api-key-value';
        $keyRow = (object) [
            'id'          => 1,
            'user_id'     => 42,
            'permissions' => json_encode(['read']),
            'key_hash'    => hash('sha256', $rawKey),
        ];

        $apiKeyRepo = $this->createStub(ApiKeyRepositoryInterface::class);
        $apiKeyRepo->method('getByKeyHash')->willReturn($keyRow);

        $settings = [
            'decryption_key' => 'test',
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled'        => true,
                'default_action' => ProtectEndpointSettings::DEFAULT_ALLOW_ALL,
                'rules_url'      => ['/example/v1/admin-only'],
                'rules_type'     => [ProtectEndpointSettings::RULE_TYPE_PROTECTED_ROLES],
                'rules_roles'    => ['administrator'],
            ],
            'api_keys' => [
                'enabled'     => true,
                'header_name' => 'x-api-key',
            ],
        ];

        $owner = new stdClass();
        $owner->ID = 42;
        $owner->roles = $ownerRoles;

        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isUserLoggedIn')->willReturn(false);
        $this->wordPressData->method('getUserDetailsById')->willReturn($owner);
        $this->wordPressData->method('isInstanceOfuser')->willReturn(true);
        $this->wordPressData->method('getUserRoles')->willReturn($ownerRoles);

        $routeServiceMock = $this->createStub(RouteService::class);
        $routeServiceMock->method('getUserFromJwt')->willThrowException(new Exception());

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($this->revokedTokenRepoMock)
            ->withRequest(['rest_route' => '/example/v1/admin-only'])
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper(new ServerHelper(['HTTP_X_API_KEY' => $rawKey, 'REQUEST_METHOD' => 'GET']))
            ->withRouteService($routeServiceMock)
            ->withSettings(new SimpleJWTLoginSettings($this->wordPressData))
            ->withSession([])
            ->withApiKeyRepository($apiKeyRepo);

        $result = $service->hasAccess('/example/v1/admin-only');
        $this->assertSame($expectedResult, $result);
    }

    public function testRevokedTokenIsCheckedOnlyOncePerRequest()
    {
        $user = new stdClass();
        $user->ID = 13;

        $settings = [
            'decryption_key'         => '123',
            'jwt_login_by'           => LoginSettings::JWT_LOGIN_BY_WORDPRESS_USER_ID,
            'jwt_login_by_parameter' => 'id',
            ProtectEndpointSettings::PROPERTY_GROUP => [
                'enabled'        => true,
                'default_action' => ProtectEndpointSettings::DEFAULT_ALLOW_ALL,
                'rules_url'      => ['/wp/v2/posts'],
                'rules_type'     => [ProtectEndpointSettings::RULE_TYPE_PROTECTED],
                'rules_roles'    => [''],
            ],
        ];

        $this->wordPressData->method('getOptionFromDatabase')
            ->willReturn(json_encode($settings));
        $this->wordPressData->method('isUserLoggedIn')->willReturn(false);
        $this->wordPressData->method('getUserDetailsById')->willReturn($user);
        $this->wordPressData->method('isInstanceOfuser')->willReturn(true);
        $this->wordPressData->method('getUserProperty')->willReturn(13);

        $revokedTokenRepo = $this->createMock(RevokedTokenRepository::class);
        $revokedTokenRepo->expects($this->once())
            ->method('existsForUser')
            ->willReturn(false);

        $jwt = JWT::encode(['id' => 13], '123');
        $jwtSettings = new SimpleJWTLoginSettings($this->wordPressData);
        $serverHelper = new ServerHelper(['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        $routeService = (new RouteService())
            ->withSession([])
            ->withRequest([])
            ->withCookies([])
            ->withServerHelper($serverHelper)
            ->withSettings($jwtSettings)
            ->withRevokedTokenRepository($revokedTokenRepo);

        $service = (new ProtectEndpointService())
            ->withRevokedTokenRepository($revokedTokenRepo)
            ->withRequest(['rest_route' => '/wp/v2/posts'])
            ->withCookies([])
            ->withRequestMethod('GET')
            ->withServerHelper($serverHelper)
            ->withRouteService($routeService)
            ->withSettings($jwtSettings)
            ->withSession([]);

        $this->assertTrue($service->hasAccess('/wp/v2/posts'));
    }
}
