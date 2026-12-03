<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * The get_jwt rule only applies when a JWT is issued: a JWT issued before the role became refused keeps working.
 */
class IssuedTokenPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    private const MIDDLEWARE = ['general' => ['api_middleware' => ['enabled' => true]]];

    /**
     * @return array<string, array{array<string,mixed>, string[]}>
     */
    public static function restrictedLaterProvider(): array
    {
        return [
            'deny mode lists the role'      => [['mode' => 'deny', 'roles' => ['subscriber']], ['subscriber']],
            'allow mode leaves it out'      => [['mode' => 'allow', 'roles' => ['editor']], ['subscriber']],
            'role removed, no role blocked' => [['block_no_role' => true], []],
        ];
    }

    /**
     * @param array<string,mixed> $rule
     * @param string[]            $rolesLater
     */
    #[DataProvider('restrictedLaterProvider')]
    #[TestDox('A JWT issued before the rule keeps working ($_dataName)')]
    public function testIssuedJwtKeepsWorking(array $rule, array $rolesLater): void
    {
        $this->applySettings(null, null, self::MIDDLEWARE);
        [$email, $password, $userId] = $this->createUserWithRoles(['subscriber']);
        $jwt = (string) $this->getJWTForUser($email, $password);
        $this->assertNotSame('', $jwt);

        $this->applyRule('get_jwt', ['enabled' => true] + $rule, null, self::MIDDLEWARE);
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
