<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * Security > Permissions > Token lifetime per role: the shortest value among the user's roles,
 * a role without a value counts as the global lifetime (60 / 20160 minutes in the fixture).
 */
class TokenLifetimePermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    private const REFRESH = ['authorization' => ['refresh_token_enabled' => '1', 'ttl' => '60', 'refresh_ttl' => '20160']];

    /**
     * @return array<string, array{array<string,mixed>|null, string[], int, int}>
     */
    public static function lifetimeProvider(): array
    {
        $lifetimes = ['subscriber' => ['jwt_ttl' => 5, 'refresh_ttl' => 30], 'editor' => ['jwt_ttl' => 15]];

        return [
            'defaults, section missing'       => [null, ['subscriber'], 60, 20160],
            'switch off'                      => [['enabled' => false, 'roles' => $lifetimes], ['subscriber'], 60, 20160],
            'role with both values'           => [['enabled' => true, 'roles' => $lifetimes], ['subscriber'], 5, 30],
            'role with the JWT value only'    => [['enabled' => true, 'roles' => $lifetimes], ['editor'], 15, 20160],
            'role without values'             => [['enabled' => true, 'roles' => $lifetimes], ['author'], 60, 20160],
            'several roles, shortest wins'    => [['enabled' => true, 'roles' => $lifetimes], ['editor', 'subscriber'], 5, 30],
            'value longer than the global one' => [
                ['enabled' => true, 'roles' => ['subscriber' => ['jwt_ttl' => 600, 'refresh_ttl' => 50000]]], ['subscriber'], 600, 50000,
            ],
            'longer value, other role global' => [
                ['enabled' => true, 'roles' => ['subscriber' => ['jwt_ttl' => 600]]], ['subscriber', 'author'], 60, 20160,
            ],
            'no role'                         => [['enabled' => true, 'roles' => $lifetimes], [], 60, 20160],
        ];
    }

    /**
     * @param array<string,mixed>|null $tokenLifetime
     * @param string[]                 $roles
     */
    #[DataProvider('lifetimeProvider')]
    #[TestDox('/auth and /auth/refresh use the token lifetime per role ($_dataName)')]
    public function testLifetimes(?array $tokenLifetime, array $roles, int $jwtMinutes, int $refreshMinutes): void
    {
        $this->applySettings($tokenLifetime === null ? null : ['token_lifetime' => $tokenLifetime], null, self::REFRESH);
        [$email, $password, $userId] = $this->createUserWithRoles($roles);

        $auth = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', ['email' => $email, 'password' => $password]);
        $body = json_decode((string) $auth->getBody(), true);
        $this->assertSame(200, $auth->getStatusCode(), (string) json_encode($body));
        $this->assertJwtLifetime($jwtMinutes, (string) $body['data']['jwt']);
        $this->assertSame([$refreshMinutes], $this->refreshLifetimes($userId));

        $refresh = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth/refresh', ['refresh_token' => $body['data']['refresh_token']]);
        $body    = json_decode((string) $refresh->getBody(), true);
        $this->assertSame(200, $refresh->getStatusCode(), (string) json_encode($body));
        $this->assertJwtLifetime($jwtMinutes, (string) $body['data']['jwt']);
        $this->assertSame([$refreshMinutes], $this->refreshLifetimes($userId), 'The rotated refresh token too.');
    }

    /**
     * @param int    $minutes
     * @param string $jwt
     * @return void
     */
    private function assertJwtLifetime(int $minutes, string $jwt): void
    {
        $payload = json_decode((string) base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);
        $this->assertEqualsWithDelta(time() + $minutes * 60, (int) $payload['exp'], 30, 'JWT exp');
    }

    /**
     * Lifetime in minutes of each stored refresh token of the user.
     *
     * @param int $userId
     * @return int[]
     */
    private function refreshLifetimes(int $userId): array
    {
        $result = self::$dbCon->query(sprintf(
            'SELECT ROUND(TIMESTAMPDIFF(SECOND, created_at, expires_at) / 60) AS minutes FROM `%ssimple_jwt_login_refresh_tokens` WHERE user_id = %d',
            self::getTablePrefix(),
            $userId
        ));

        return array_map('intval', array_column($result->fetch_all(MYSQLI_ASSOC), 'minutes'));
    }
}
