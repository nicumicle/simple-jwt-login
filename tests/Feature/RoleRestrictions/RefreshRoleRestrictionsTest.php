<?php

namespace SimpleJwtLoginTests\Feature\RoleRestrictions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * /auth/refresh applies the role restrictions, and a refused refresh does not use up the refresh token.
 */
class RefreshRoleRestrictionsTest extends FeatureTestCase
{
    use RoleRestrictionFixtures;

    private const REFRESH = ['authorization' => ['refresh_token_enabled' => '1']];

    /**
     * @param array<string,mixed>|null $authorization
     * @param string[]                 $roles
     */
    #[DataProvider('scenarioProvider')]
    #[TestDox('/auth/refresh follows the role restrictions ($_dataName)')]
    public function testRefreshFollowsTheRoleRestrictions(?array $authorization, array $roles, ?string $filter, bool $allowed): void
    {
        $this->applySettings(null, null, self::REFRESH);
        [$email, $password] = $this->createUserWithRoles($roles);
        $refreshToken = $this->refreshTokenFor($email, $password);

        $this->applySettings($authorization, $filter, self::REFRESH);
        $response = $this->jsonRequest(
            'POST',
            '/simple-jwt-login/v1/auth/refresh',
            ['refresh_token' => $refreshToken],
            $this->filterHeader($filter)
        );

        $this->assertJwtDecision($response, $allowed);
        if ($allowed) {
            return;
        }

        // The refused refresh did not consume the token: it works once the restriction is lifted.
        $this->applySettings(null, null, self::REFRESH);
        $retry = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth/refresh', ['refresh_token' => $refreshToken]);
        $this->assertJwtDecision($retry, true);
    }

    /**
     * @param string $email
     * @param string $password
     * @return string
     */
    private function refreshTokenFor(string $email, string $password): string
    {
        $response = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', ['email' => $email, 'password' => $password]);
        $body     = json_decode((string) $response->getBody(), true);
        $this->assertSame(200, $response->getStatusCode(), (string) json_encode($body));
        $this->assertNotEmpty($body['data']['refresh_token']);

        return (string) $body['data']['refresh_token'];
    }
}
