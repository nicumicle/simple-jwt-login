<?php

namespace SimpleJwtLoginTests\Feature\Authentication;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\ErrorCodes;
use SimpleJwtLoginTests\Feature\FeatureTestCase;
use SimpleJwtLoginTests\Feature\RoleRestrictions\RoleRestrictionFixtures;

/**
 * Role restrictions of the Authentication settings: /auth refuses a JWT to restricted roles.
 */
class RoleRestrictionsTest extends FeatureTestCase
{
    use RoleRestrictionFixtures;

    /**
     * @param array<string,mixed>|null $authorization
     * @param string[]                 $roles
     */
    #[DataProvider('scenarioProvider')]
    #[TestDox('/auth follows the role restrictions ($_dataName)')]
    public function testAuthFollowsTheRoleRestrictions(?array $authorization, array $roles, ?string $filter, bool $allowed): void
    {
        $this->applySettings($authorization, $filter);
        [$email, $password] = $this->createUserWithRoles($roles);

        $response = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', [
            'email'    => $email,
            'password' => $password,
        ], $this->filterHeader($filter));

        $this->assertJwtDecision($response, $allowed);
    }

    #[TestDox('/auth checks the password before the role')]
    public function testWrongPasswordIsReportedBeforeTheRole(): void
    {
        $this->applySettings(['role_restriction_enabled' => true, 'role_restriction_mode' => 'deny', 'roles' => ['subscriber']]);
        [$email] = $this->createUserWithRoles(['subscriber']);

        $response = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', [
            'email'    => $email,
            'password' => 'wrong',
        ]);
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(401, $response->getStatusCode(), (string) json_encode($body));
        $this->assertSame(ErrorCodes::ERR_AUTHENTICATION_WRONG_CREDENTIALS, $body['data']['error_code']);
    }
}
