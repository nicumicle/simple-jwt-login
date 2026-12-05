<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * POST /users always creates the user; with "return JWT" on, a refused role (or IP) only gets no `jwt`.
 */
class RegisterPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    /**
     * The scenario rows a registration can reach: a new user has exactly the new_user_profile role,
     * so the no-role and several-roles rows are covered by the other endpoints only.
     *
     * @return array<string, array{array<string,mixed>|null, string[], string|null, bool}>
     */
    public static function registerScenarioProvider(): array
    {
        return array_filter(self::scenarioProvider(), function ($row) {
            return count($row[1]) === 1;
        });
    }

    /**
     * @param array<string,mixed>|null $rule
     * @param string[]                 $roles
     */
    #[DataProvider('registerScenarioProvider')]
    #[TestDox('/users with "return JWT" creates the user and follows the get_jwt rule ($_dataName)')]
    public function testRegisterReturnsAJwtOnlyToAllowedRoles(?array $rule, array $roles, ?string $filter, bool $allowed): void
    {
        $this->applyRule('get_jwt', $rule, $filter, [
            'register' => ['return_jwt' => true, 'new_user_profile' => $roles[0]],
        ]);

        $body = $this->register($filter);

        $this->assertSame($roles, $body['data']['roles']);
        $this->assertSame($allowed, isset($body['data']['jwt']), (string) json_encode($body));
    }

    /**
     * @return array<string, array{array<string,mixed>|null}>
     */
    public static function returnJwtOffProvider(): array
    {
        return [
            'permissions off'    => [null],
            'role is refused'    => [['get_jwt' => ['enabled' => true, 'roles' => ['subscriber'], 'block_no_role' => true]]],
            'IP is not allowed'  => [['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '10.9.9.9']]]],
        ];
    }

    /**
     * @param array<string,mixed>|null $permissions
     */
    #[DataProvider('returnJwtOffProvider')]
    #[TestDox('/users without "return JWT" is unchanged ($_dataName)')]
    public function testRegisterWithoutReturnJwtIsUnchanged(?array $permissions): void
    {
        $this->applySettings($permissions, null, ['register' => ['return_jwt' => false]]);

        $body = $this->register(null);

        $this->assertSame(['subscriber'], $body['data']['roles']);
        $this->assertArrayNotHasKey('jwt', $body['data']);
    }

    /**
     * @return array<string, array{array<string,mixed>, bool}>
     */
    public static function roleIpProvider(): array
    {
        return [
            'IP of the client allowed' => [['enabled' => true, 'roles' => ['subscriber' => '127.0.0.1, ::1, 172.*.*.*']], true],
            'IP of the client refused' => [['enabled' => true, 'roles' => ['subscriber' => '10.9.9.9']], false],
            'lists switched off'       => [['enabled' => false, 'roles' => ['subscriber' => '10.9.9.9']], true],
        ];
    }

    /**
     * @param array<string,mixed> $roleIps
     */
    #[DataProvider('roleIpProvider')]
    #[TestDox('/users with "return JWT" follows the allowed IPs per role ($_dataName)')]
    public function testRegisterFollowsTheAllowedIpsPerRole(array $roleIps, bool $allowed): void
    {
        $this->applySettings(['role_ips' => $roleIps], null, ['register' => ['return_jwt' => true]]);

        $body = $this->register(null);

        $this->assertSame($allowed, isset($body['data']['jwt']), (string) json_encode($body));
    }

    /**
     * Register through the API and check the user exists.
     *
     * @param string|null $filter
     * @return array<string,mixed> response body
     */
    private function register(?string $filter): array
    {
        $email    = 'sjl_role_' . bin2hex(random_bytes(5)) . '@lab.invalid';
        $response = $this->jsonRequest('POST', '/simple-jwt-login/v1/users', [
            'email'    => $email,
            'password' => 'Xk9!qz_' . bin2hex(random_bytes(6)),
        ], $this->filterHeader($filter));
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode(), (string) json_encode($body));
        $this->assertTrue($body['success']);
        $this->trackUser($this->lookupUserId($email));

        return $body;
    }
}
