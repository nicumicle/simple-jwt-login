<?php

namespace SimpleJwtLoginTests\Feature\RoleRestrictions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * POST /users always creates the user; with "return JWT" on, a restricted role only gets no `jwt`.
 */
class RegisterRoleRestrictionsTest extends FeatureTestCase
{
    use RoleRestrictionFixtures;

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
     * @param array<string,mixed>|null $authorization
     * @param string[]                 $roles
     */
    #[DataProvider('registerScenarioProvider')]
    #[TestDox('/users with "return JWT" creates the user and follows the role restrictions ($_dataName)')]
    public function testRegisterReturnsAJwtOnlyToAllowedRoles(?array $authorization, array $roles, ?string $filter, bool $allowed): void
    {
        $this->applySettings($authorization, $filter, [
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
            'restrictions off'   => [null],
            'role is restricted' => [['role_restriction_enabled' => true, 'roles' => ['subscriber'], 'block_no_role' => true]],
        ];
    }

    /**
     * @param array<string,mixed>|null $authorization
     */
    #[DataProvider('returnJwtOffProvider')]
    #[TestDox('/users without "return JWT" is unchanged ($_dataName)')]
    public function testRegisterWithoutReturnJwtIsUnchanged(?array $authorization): void
    {
        $this->applySettings($authorization, null, ['register' => ['return_jwt' => false]]);

        $body = $this->register(null);

        $this->assertSame(['subscriber'], $body['data']['roles']);
        $this->assertArrayNotHasKey('jwt', $body['data']);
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
