<?php

namespace SimpleJwtLoginTests\Feature\RoleRestrictions;

use GuzzleHttp\Cookie\CookieJar;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;

/**
 * Shared setup for the role restriction feature tests. Only used by the new role restriction tests,
 * so the older feature tests keep running exactly as before.
 *
 * Use it in a FeatureTestCase. Every test restores the site roles, the filter mu-plugin and deletes
 * the users it created in tearDown (also when the test fails); TestBase restores the plugin settings.
 */
trait RoleRestrictionFixtures
{
    /**
     * Role name with capitals and spaces, as typed in "Other roles".
     *
     * @var string
     */
    protected static $customRole = 'QA Role Tester';

    /**
     * @var int[]
     */
    private $createdUserIds = [];

    /**
     * @var string|null serialized {prefix}user_roles option before the test
     */
    private $originalUserRoles = null;

    /**
     * @var string mu-plugin fixture that overrides the simple_jwt_login_user_can_authenticate filter
     */
    protected static $filterFile = 'sjl-test-role-filter.php';

    /**
     * @var string
     */
    protected static $muPluginsDir = '/var/www/html/wp-content/mu-plugins';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        copy(
            __DIR__ . '/../fixtures/' . self::$filterFile,
            self::$muPluginsDir . '/' . self::$filterFile
        );
    }

    public static function tearDownAfterClass(): void
    {
        if (is_file(self::$muPluginsDir . '/' . self::$filterFile)) {
            unlink(self::$muPluginsDir . '/' . self::$filterFile);
        }
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->registerCustomRole();
    }

    public function tearDown(): void
    {
        $prefix = self::getTablePrefix();
        foreach ($this->createdUserIds as $userId) {
            self::$dbCon->query(sprintf('DELETE FROM `%susermeta` WHERE user_id = %d', $prefix, $userId));
            self::$dbCon->query(sprintf('DELETE FROM `%susers` WHERE ID = %d', $prefix, $userId));
        }
        $this->createdUserIds = [];
        if ($this->originalUserRoles !== null) {
            $this->writeUserRolesOption($this->originalUserRoles);
            $this->originalUserRoles = null;
        }
        parent::tearDown();
    }

    /**
     * The matrix shared by every endpoint that issues a JWT.
     *
     * Row: [authorization settings (null = role keys missing), user roles ([] = no role),
     *       filter verdict sent to the test mu-plugin (null = no filter), allowed].
     *
     * @return array<string, array{array<string,mixed>|null, string[], string|null, bool}>
     */
    public static function scenarioProvider(): array
    {
        $deny   = ['role_restriction_enabled' => true, 'role_restriction_mode' => 'deny'];
        $allow  = ['role_restriction_enabled' => true, 'role_restriction_mode' => 'allow'];
        $off    = [
            'role_restriction_enabled' => false,
            'role_restriction_mode'    => 'deny',
            'roles'                    => ['subscriber'],
            'block_no_role'            => true,
        ];
        $custom = self::$customRole;

        return [
            'defaults, role keys missing'               => [null, ['subscriber'], null, true],
            'defaults, role keys missing, no role'      => [null, [], null, true],
            'switch off ignores restrictive settings'   => [$off, ['subscriber'], null, true],
            'switch off ignores block no role'          => [$off, [], null, true],
            'deny mode, role listed'                    => [$deny + ['roles' => ['subscriber']], ['subscriber'], null, false],
            'deny mode, role not listed'                => [$deny + ['roles' => ['editor']], ['subscriber'], null, true],
            'deny mode, one of several roles listed'    => [
                $deny + ['roles' => ['editor']], ['subscriber', 'editor'], null, false,
            ],
            'deny mode, empty list'                     => [$deny + ['roles' => []], ['subscriber'], null, true],
            'allow mode, role listed'                   => [
                $allow + ['roles' => ['editor', 'subscriber']], ['subscriber'], null, true,
            ],
            'allow mode, role not listed'               => [$allow + ['roles' => ['editor']], ['subscriber'], null, false],
            'allow mode, empty list'                    => [$allow + ['roles' => []], ['subscriber'], null, true],
            'deny mode, no role, block off'             => [
                $deny + ['roles' => ['editor'], 'block_no_role' => false], [], null, true,
            ],
            'deny mode, no role, block on'              => [
                $deny + ['roles' => ['editor'], 'block_no_role' => true], [], null, false,
            ],
            'allow mode, empty list, no role, block off' => [
                $allow + ['roles' => [], 'block_no_role' => false], [], null, true,
            ],
            'allow mode, empty list, no role, block on' => [
                $allow + ['roles' => [], 'block_no_role' => true], [], null, false,
            ],
            'allow mode, no role, block off, not listed' => [
                $allow + ['roles' => ['editor'], 'block_no_role' => false], [], null, false,
            ],
            'deny mode, custom role listed'             => [$deny + ['roles' => [$custom]], [$custom], null, false],
            'allow mode, custom role listed'            => [$allow + ['roles' => [$custom]], [$custom], null, true],
            'deny mode, custom role in other case'      => [
                $deny + ['roles' => [strtolower($custom)]], [$custom], null, true,
            ],
            'filter allows a denied role'               => [
                $deny + ['roles' => ['subscriber']], ['subscriber'], 'allow', true,
            ],
            'filter refuses with the switch off'        => [$off, ['subscriber'], 'deny', false],
        ];
    }

    /**
     * Fresh fixture settings + overrides. Never layered on a previous call (lists merge by index).
     *
     * @param array<string,mixed>|null $authorization null removes the role restriction keys
     * @param string|null              $filter
     * @param array<string,mixed>      $overrides
     * @return void
     */
    protected function applySettings($authorization, $filter = null, array $overrides = [])
    {
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../../Unit/Modules/Settings/fixtures/stored-settings.json'),
            true
        );
        $settings = array_replace_recursive($fixture, [
            'register' => ['enabled' => true, 'auth_code' => false, 'new_user_profile' => 'subscriber'],
            'cors'     => ['enabled' => 0],
        ], $overrides);
        if ($authorization === null) {
            unset(
                $settings['authorization']['role_restriction_enabled'],
                $settings['authorization']['role_restriction_mode'],
                $settings['authorization']['roles'],
                $settings['authorization']['block_no_role']
            );
        }
        if ($authorization !== null) {
            // Replace, not merge: a shorter roles list must not keep fixture items.
            $settings['authorization'] = array_replace($settings['authorization'], $authorization);
        }
        if ($filter !== null) {
            $settings['hooks']['enabled_hooks'] = [SimpleJWTLoginHooks::HOOK_USER_CAN_AUTHENTICATE];
        }
        self::updateSimpleJWTOption($settings);
    }

    /**
     * Register a user through /users (with the current settings) and give it the roles.
     *
     * @param string[]|null $roles null keeps the role given at registration
     * @return array{string, string, int} [email, password, userId]
     */
    protected function createUserWithRoles($roles)
    {
        [$email, $password, $status] = $this->createUser();
        $this->assertSame(200, $status, 'register failed');
        $userId = $this->lookupUserId($email);
        $this->createdUserIds[] = $userId;
        if ($roles !== null) {
            $this->setRoles($userId, $roles);
        }

        return [$email, $password, $userId];
    }

    /**
     * @param int      $userId
     * @param string[] $roles [] = "No role for this site"
     * @return void
     */
    protected function setRoles($userId, array $roles)
    {
        $prefix = self::getTablePrefix();
        self::$dbCon->query(sprintf(
            "UPDATE `%susermeta` SET meta_value = '%s' WHERE user_id = %d AND meta_key = '%scapabilities'",
            $prefix,
            self::$dbCon->real_escape_string(serialize(array_fill_keys($roles, true))),
            $userId,
            $prefix
        ));
    }

    /**
     * @param int $userId
     * @return void
     */
    protected function trackUser($userId)
    {
        $this->createdUserIds[] = $userId;
    }

    /**
     * @param string|null $filter
     * @return array<string,string>
     */
    protected function filterHeader($filter)
    {
        return $filter === null ? [] : ['X-Sjl-Test-Role-Filter' => $filter];
    }

    /**
     * @param \Psr\Http\Message\ResponseInterface $response
     * @param bool                                 $allowed
     * @return void
     */
    protected function assertJwtDecision($response, $allowed)
    {
        $body = json_decode((string) $response->getBody(), true);
        if ($allowed) {
            $this->assertSame(200, $response->getStatusCode(), (string) json_encode($body));
            $this->assertNotEmpty($body['data']['jwt']);
            return;
        }
        $this->assertSame(403, $response->getStatusCode(), (string) json_encode($body));
        $this->assertSame(ErrorCodes::ERR_AUTHENTICATION_ROLE_NOT_ALLOWED, $body['data']['error_code']);
        $this->assertArrayNotHasKey('jwt', $body['data']);
    }

    /**
     * @return array<string,mixed>
     */
    protected function storedAuthorization()
    {
        return (array) json_decode((string) $this->getWpOptionValue('simple_jwt_login_settings'), true)['authorization'];
    }

    /**
     * WordPress session cookies of a user (wp-login.php).
     *
     * @param string $login
     * @param string $password
     * @return CookieJar
     */
    protected function loginJar($login, $password)
    {
        $jar = CookieJar::fromArray(['wordpress_test_cookie' => 'WP Cookie check'], 'localhost');
        $this->client->request('POST', self::API_URL . '/wp-login.php', [
            'http_errors'     => false,
            'allow_redirects' => false,
            'cookies'         => $jar,
            'form_params'     => ['log' => $login, 'pwd' => $password, 'testcookie' => '1'],
        ]);
        $loggedIn = array_filter($jar->toArray(), function ($cookie) {
            return strpos($cookie['Name'], 'wordpress_logged_in_') === 0;
        });
        $this->assertNotEmpty($loggedIn, 'WordPress login failed');

        return $jar;
    }

    private function registerCustomRole()
    {
        $table  = self::getTablePrefix() . 'options';
        $name   = self::getTablePrefix() . 'user_roles';
        $result = self::$dbCon->query("SELECT option_value FROM `{$table}` WHERE option_name = '{$name}' LIMIT 1");
        $row    = $result->fetch_assoc();
        $this->assertNotEmpty($row, 'user_roles option not found');
        $this->originalUserRoles = (string) $row['option_value'];

        $roles = unserialize($this->originalUserRoles);
        $roles[self::$customRole] = ['name' => self::$customRole, 'capabilities' => ['read' => true]];
        $this->writeUserRolesOption(serialize($roles));
    }

    /**
     * @param string $value
     * @return void
     */
    private function writeUserRolesOption($value)
    {
        $table = self::getTablePrefix() . 'options';
        $name  = self::getTablePrefix() . 'user_roles';
        self::$dbCon->query(sprintf(
            "UPDATE `%s` SET option_value = '%s' WHERE option_name = '%s' LIMIT 1",
            $table,
            self::$dbCon->real_escape_string($value),
            $name
        ));
    }
}
