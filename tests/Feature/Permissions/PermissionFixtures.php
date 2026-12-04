<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use GuzzleHttp\Cookie\CookieJar;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;

/**
 * Shared setup for the Security > Permissions feature tests. Only used by these tests, so the older
 * feature tests keep running exactly as before.
 *
 * Use it in a FeatureTestCase. Every test restores the site roles, the filter mu-plugin and deletes
 * the users it created, with their audit rows, tokens and API keys, in tearDown (also when the test
 * fails); TestBase restores the plugin settings.
 */
trait PermissionFixtures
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
     * @var string mu-plugin fixture that overrides the simple_jwt_login_user_can filter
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
            // Users already deleted by a test leave nothing to match: the queries just delete nothing.
            self::$dbCon->query(sprintf('DELETE FROM `%ssimple_jwt_login_audit_logs` WHERE user_id = %d', $prefix, $userId));
            self::$dbCon->query(sprintf('DELETE FROM `%ssimple_jwt_login_refresh_tokens` WHERE user_id = %d', $prefix, $userId));
            foreach (['simple_jwt_login_revoked_tokens', 'simple_jwt_login_api_keys'] as $table) {
                if ($this->tableExists($prefix . $table)) {
                    self::$dbCon->query(sprintf('DELETE FROM `%s%s` WHERE user_id = %d', $prefix, $table, $userId));
                }
            }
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
     * The role rule matrix shared by every permission and endpoint.
     *
     * Row: [rule of the action (null = permissions section missing), user roles ([] = no role),
     *       filter verdict sent to the test mu-plugin (null = no filter), allowed].
     *
     * @return array<string, array{array<string,mixed>|null, string[], string|null, bool}>
     */
    public static function scenarioProvider(): array
    {
        $deny   = ['enabled' => true, 'mode' => 'deny'];
        $allow  = ['enabled' => true, 'mode' => 'allow'];
        $off    = ['enabled' => false, 'mode' => 'deny', 'roles' => ['subscriber'], 'block_no_role' => true];
        $custom = self::$customRole;

        return [
            'defaults, section missing'                  => [null, ['subscriber'], null, true],
            'defaults, section missing, no role'         => [null, [], null, true],
            'switch off ignores restrictive settings'    => [$off, ['subscriber'], null, true],
            'switch off ignores block no role'           => [$off, [], null, true],
            'deny mode, role listed'                     => [$deny + ['roles' => ['subscriber']], ['subscriber'], null, false],
            'deny mode, role not listed'                 => [$deny + ['roles' => ['editor']], ['subscriber'], null, true],
            'deny mode, one of several roles listed'     => [
                $deny + ['roles' => ['editor']], ['subscriber', 'editor'], null, false,
            ],
            'deny mode, empty list'                      => [$deny + ['roles' => []], ['subscriber'], null, true],
            'allow mode, role listed'                    => [
                $allow + ['roles' => ['editor', 'subscriber']], ['subscriber'], null, true,
            ],
            'allow mode, role not listed'                => [$allow + ['roles' => ['editor']], ['subscriber'], null, false],
            'allow mode, empty list'                     => [$allow + ['roles' => []], ['subscriber'], null, true],
            'deny mode, no role, block off'              => [
                $deny + ['roles' => ['editor'], 'block_no_role' => false], [], null, true,
            ],
            'deny mode, no role, block on'               => [
                $deny + ['roles' => ['editor'], 'block_no_role' => true], [], null, false,
            ],
            'allow mode, empty list, no role, block off' => [
                $allow + ['roles' => [], 'block_no_role' => false], [], null, true,
            ],
            'allow mode, empty list, no role, block on'  => [
                $allow + ['roles' => [], 'block_no_role' => true], [], null, false,
            ],
            'allow mode, no role, block off, not listed' => [
                $allow + ['roles' => ['editor'], 'block_no_role' => false], [], null, false,
            ],
            'deny mode, custom role listed'              => [$deny + ['roles' => [$custom]], [$custom], null, false],
            'allow mode, custom role listed'             => [$allow + ['roles' => [$custom]], [$custom], null, true],
            'deny mode, custom role in other case'       => [
                $deny + ['roles' => [strtolower($custom)]], [$custom], null, true,
            ],
            'filter allows a denied role'                => [
                $deny + ['roles' => ['subscriber']], ['subscriber'], 'allow', true,
            ],
            'filter refuses with the switch off'         => [$off, ['subscriber'], 'deny', false],
        ];
    }

    /**
     * A smaller matrix for the endpoints whose test needs more requests per row.
     *
     * @return array<string, array{array<string,mixed>|null, string[], string|null, bool}>
     */
    public static function shortScenarioProvider(): array
    {
        return array_intersect_key(self::scenarioProvider(), array_flip([
            'defaults, section missing',
            'switch off ignores restrictive settings',
            'deny mode, role listed',
            'deny mode, role not listed',
            'allow mode, role not listed',
            'deny mode, no role, block on',
            'deny mode, custom role listed',
            'filter allows a denied role',
            'filter refuses with the switch off',
        ]));
    }

    /**
     * Fresh fixture settings + overrides. Never layered on a previous call (lists merge by index).
     *
     * @param array<string,mixed>|null $permissions null removes the permissions section
     * @param string|null              $filter enables the simple_jwt_login_user_can hook when set
     * @param array<string,mixed>      $overrides
     * @return void
     */
    protected function applySettings($permissions, $filter = null, array $overrides = [])
    {
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../../Unit/Modules/Settings/fixtures/stored-settings.json'),
            true
        );
        $settings = array_replace_recursive($fixture, [
            'register' => ['enabled' => true, 'auth_code' => false, 'new_user_profile' => 'subscriber'],
            'cors'     => ['enabled' => 0],
        ], $overrides);
        unset($settings['permissions']);
        if ($permissions !== null) {
            // Replace, not merge: a shorter roles list must not keep fixture items.
            $settings['permissions'] = $permissions;
        }
        if ($filter !== null) {
            $settings['hooks']['enabled_hooks'] = [SimpleJWTLoginHooks::HOOK_USER_CAN];
        }
        self::updateSimpleJWTOption($settings);
    }

    /**
     * applySettings() with one action's rule.
     *
     * @param string                   $action
     * @param array<string,mixed>|null $rule null removes the permissions section
     * @param string|null              $filter
     * @param array<string,mixed>      $overrides
     * @return void
     */
    protected function applyRule($action, $rule, $filter = null, array $overrides = [])
    {
        $this->applySettings($rule === null ? null : [$action => $rule], $filter, $overrides);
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
     * @param int $userId
     * @return bool
     */
    protected function userExists($userId)
    {
        $result = self::$dbCon->query(sprintf('SELECT ID FROM `%susers` WHERE ID = %d', self::getTablePrefix(), $userId));

        return $result->num_rows > 0;
    }

    /**
     * @param string|null $filter "allow" | "deny", optionally ":<action>" to apply to one action only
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
        $this->assertRefused($response, ErrorCodes::ERR_AUTHENTICATION_ROLE_NOT_ALLOWED);
        $this->assertArrayNotHasKey('jwt', $body['data']);
    }

    /**
     * @param \Psr\Http\Message\ResponseInterface $response
     * @param int                                  $errorCode
     * @return void
     */
    protected function assertRefused($response, $errorCode)
    {
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame(403, $response->getStatusCode(), (string) json_encode($body));
        $this->assertFalse($body['success']);
        $this->assertSame($errorCode, $body['data']['error_code']);
    }

    /**
     * @return array<string,mixed>
     */
    protected function storedPermissions()
    {
        $settings = (array) json_decode((string) $this->getWpOptionValue('simple_jwt_login_settings'), true);

        return isset($settings['permissions']) ? (array) $settings['permissions'] : [];
    }

    /**
     * assertSame on permissions, ignoring the key order of maps (lists keep their order).
     *
     * @param array<string,mixed> $expected
     * @param array<string,mixed> $actual
     * @param string $message
     */
    protected function assertSamePermissions(array $expected, array $actual, string $message = ''): void
    {
        $this->assertSame(self::sortKeys($expected), self::sortKeys($actual), $message);
    }

    /**
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function sortKeys(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::sortKeys($value);
            }
        }
        if ($values !== [] && array_keys($values) !== range(0, count($values) - 1)) {
            ksort($values);
        }

        return $values;
    }

    /**
     * Newest audit row of a user and event.
     *
     * @param int    $userId
     * @param string $event
     * @return array<string,string>|null
     */
    protected function lastAuditRow($userId, $event)
    {
        $result = self::$dbCon->query(sprintf(
            "SELECT * FROM `%ssimple_jwt_login_audit_logs` WHERE user_id = %d AND event_type = '%s' ORDER BY id DESC LIMIT 1",
            self::getTablePrefix(),
            $userId,
            self::$dbCon->real_escape_string($event)
        ));
        $row = $result->fetch_assoc();

        return $row ?: null;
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

    /**
     * @param string $table
     * @return bool
     */
    private function tableExists($table)
    {
        $result = self::$dbCon->query(sprintf("SHOW TABLES LIKE '%s'", self::$dbCon->real_escape_string($table)));

        return $result->num_rows > 0;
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
