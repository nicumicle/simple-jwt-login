<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\ErrorCodes;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * Security > Permissions > Who can create API keys: POST /api-keys refuses (138) and "My API Keys" hides the form.
 */
class ApiKeysPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    private const API_KEYS = ['api_keys' => ['enabled' => true, 'allow_user_api_keys' => true]];

    /**
     * A user without a role has no "read" capability, so it can never create a key: the allowed
     * no-role rows are left out, the refused ones stay (the role check answers first).
     *
     * @return array<string, array{array<string,mixed>|null, string[], string|null, bool}>
     */
    public static function apiKeysScenarioProvider(): array
    {
        return array_filter(self::scenarioProvider(), function ($row) {
            return $row[1] !== [] || !$row[3];
        });
    }

    /**
     * @param array<string,mixed>|null $rule
     * @param string[]                 $roles
     */
    #[DataProvider('apiKeysScenarioProvider')]
    #[TestDox('POST /api-keys follows the api_keys rule ($_dataName)')]
    public function testCreateFollowsTheRule(?array $rule, array $roles, ?string $filter, bool $allowed): void
    {
        self::ensureApiKeyTable();
        $this->applySettings(null, null, self::API_KEYS);
        [$email, $password, $userId] = $this->createUserWithRoles($roles);
        $jwt = (string) $this->getJWTForUser($email, $password);
        $this->applyRule('api_keys', $rule, $filter, self::API_KEYS);

        $response = $this->jsonRequest(
            'POST',
            '/simple-jwt-login/v1/api-keys',
            ['name' => 'permissions-test', 'permissions' => ['read']],
            $this->authHeader($jwt) + $this->filterHeader($filter)
        );

        $this->assertSame($allowed ? 1 : 0, $this->keyCount($userId), (string) $response->getBody());
        if ($allowed) {
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            return;
        }
        $this->assertRefused($response, ErrorCodes::ERR_API_KEYS_ROLE_NOT_ALLOWED);
    }

    /**
     * @return array<string, array{array<string,mixed>|null, bool}>
     */
    public static function pageProvider(): array
    {
        return [
            'permissions off'    => [null, true],
            'role is allowed'    => [['api_keys' => ['enabled' => true, 'mode' => 'deny', 'roles' => ['subscriber']]], true],
            'role is refused'    => [['api_keys' => ['enabled' => true, 'mode' => 'deny', 'roles' => ['editor']]], false],
        ];
    }

    /**
     * @param array<string,mixed>|null $permissions
     */
    #[DataProvider('pageProvider')]
    #[TestDox('My API Keys shows the create form only to allowed roles ($_dataName)')]
    public function testMyApiKeysPage(?array $permissions, bool $allowed): void
    {
        self::ensureApiKeyTable();
        $this->applySettings($permissions, null, self::API_KEYS);
        // An editor: WooCommerce (active in the test site) sends subscribers from wp-admin to "My account".
        [$email, $password] = $this->createUserWithRoles(['editor']);
        $jar = $this->loginJar($email, $password);

        $page = $this->client->request('GET', self::API_URL . '/wp-admin/admin.php?page=sjl-user-api-keys', [
            'http_errors'     => false,
            'allow_redirects' => false,
            'cookies'         => $jar,
        ]);
        $html = (string) $page->getBody();

        $this->assertSame(200, $page->getStatusCode());
        $this->assertStringContainsString('No API keys found.', $html, 'The list of keys is still shown.');
        $this->assertSame($allowed, strpos($html, 'id="sjl-ak-name"') !== false, 'Create form');
        $this->assertSame(!$allowed, strpos($html, 'id="sjl-ak-create-refused"') !== false, 'Refusal note');
    }

    /**
     * @param int $userId
     * @return int
     */
    private function keyCount(int $userId): int
    {
        $result = self::$dbCon->query(sprintf(
            'SELECT COUNT(*) AS total FROM `%ssimple_jwt_login_api_keys` WHERE user_id = %d',
            self::getTablePrefix(),
            $userId
        ));

        return (int) $result->fetch_assoc()['total'];
    }
}
