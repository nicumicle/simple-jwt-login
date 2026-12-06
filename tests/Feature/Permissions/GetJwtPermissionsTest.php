<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\ErrorCodes;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * Security > Permissions > Who can get a JWT: /auth refuses a JWT to refused roles.
 */
class GetJwtPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    /**
     * @param array<string,mixed>|null $rule
     * @param string[]                 $roles
     */
    #[DataProvider('scenarioProvider')]
    #[TestDox('/auth follows the get_jwt rule ($_dataName)')]
    public function testAuthFollowsTheRule(?array $rule, array $roles, ?string $filter, bool $allowed): void
    {
        $this->applyRule('get_jwt', $rule, $filter);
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
        $this->applyRule('get_jwt', ['enabled' => true, 'mode' => 'deny', 'roles' => ['subscriber']]);
        [$email] = $this->createUserWithRoles(['subscriber']);

        $response = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', [
            'email'    => $email,
            'password' => 'wrong',
        ]);
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(401, $response->getStatusCode(), (string) json_encode($body));
        $this->assertSame(ErrorCodes::ERR_AUTHENTICATION_WRONG_CREDENTIALS, $body['data']['error_code']);
    }

    /**
     * @return array<string, array{array<string,mixed>, string|null}>
     */
    public static function otherActionProvider(): array
    {
        $deny = ['enabled' => true, 'mode' => 'deny', 'roles' => ['subscriber'], 'block_no_role' => true];

        return [
            'autologin rule'      => [['autologin' => $deny], null],
            'reset password rule' => [['reset_password' => $deny], null],
            'delete user rule'    => [['delete_user' => $deny], null],
            'api keys rule'       => [['api_keys' => $deny], null],
            'oauth rule'          => [['oauth' => $deny], null],
            'filter for another action' => [[], 'deny:autologin'],
        ];
    }

    /**
     * @param array<string,mixed> $permissions
     */
    #[DataProvider('otherActionProvider')]
    #[TestDox('/auth ignores the rules of other actions ($_dataName)')]
    public function testOtherActionsDoNotRefuseAJwt(array $permissions, ?string $filter): void
    {
        $this->applySettings($permissions, $filter);
        [$email, $password] = $this->createUserWithRoles(['subscriber']);

        $response = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', [
            'email'    => $email,
            'password' => $password,
        ], $this->filterHeader($filter));

        $this->assertJwtDecision($response, true);
    }
}
