<?php

namespace SimpleJwtLoginTests\Feature\RoleRestrictions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * Role restrictions only apply when a JWT is issued: a JWT issued before the role became restricted keeps working.
 */
class IssuedTokenRoleRestrictionsTest extends FeatureTestCase
{
    use RoleRestrictionFixtures;

    private const MIDDLEWARE = ['general' => ['api_middleware' => ['enabled' => true]]];

    /**
     * @return array<string, array{array<string,mixed>, string[]}>
     */
    public static function restrictedLaterProvider(): array
    {
        return [
            'deny mode lists the role'  => [['role_restriction_mode' => 'deny', 'roles' => ['subscriber']], ['subscriber']],
            'allow mode leaves it out'  => [['role_restriction_mode' => 'allow', 'roles' => ['editor']], ['subscriber']],
            'role removed, no role blocked' => [['block_no_role' => true], []],
        ];
    }

    /**
     * @param array<string,mixed> $restriction
     * @param string[]            $rolesLater
     */
    #[DataProvider('restrictedLaterProvider')]
    #[TestDox('A JWT issued before the restriction keeps working ($_dataName)')]
    public function testIssuedJwtKeepsWorking(array $restriction, array $rolesLater): void
    {
        $this->applySettings(null, null, self::MIDDLEWARE);
        [$email, $password, $userId] = $this->createUserWithRoles(['subscriber']);
        $jwt = (string) $this->getJWTForUser($email, $password);
        $this->assertNotSame('', $jwt);

        $this->applySettings(['role_restriction_enabled' => true] + $restriction, null, self::MIDDLEWARE);
        $this->setRoles($userId, $rolesLater);
        $this->assertJwtDecision(
            $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', ['email' => $email, 'password' => $password]),
            false
        );

        $validate = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth/validate', ['JWT' => $jwt]);
        $this->assertSame(200, $validate->getStatusCode(), (string) $validate->getBody());
        $this->assertSame($userId, (int) json_decode((string) $validate->getBody(), true)['data']['user']['ID']);

        $usersMe = $this->jsonRequest('GET', '/wp/v2/users/me', [], $this->authHeader($jwt));
        $this->assertSame(200, $usersMe->getStatusCode(), (string) $usersMe->getBody());
        $this->assertSame($userId, (int) json_decode((string) $usersMe->getBody(), true)['id']);
    }
}
