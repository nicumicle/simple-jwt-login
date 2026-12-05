<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\ErrorCodes;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * Security > Permissions > Allowed IPs per role on /auth and /auth/refresh (140): the client IP must be
 * in the list of every role of the user that has a list. Checked after the password.
 */
class RoleIpPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    private const ALLOWED_IPS = '127.0.0.1, ::1, 172.*.*.*, 192.168.*.*';
    private const REFRESH     = ['authorization' => ['refresh_token_enabled' => '1']];

    /**
     * @return array<string, array{array<string,mixed>|null, string[], bool}>
     */
    public static function roleIpProvider(): array
    {
        $refused = '10.9.9.9, 10.9.*.*';

        return [
            'defaults, section missing'       => [null, ['subscriber'], true],
            'lists switched off'              => [['enabled' => false, 'roles' => ['subscriber' => $refused]], ['subscriber'], true],
            'IP in the role list'             => [['enabled' => true, 'roles' => ['subscriber' => self::ALLOWED_IPS]], ['subscriber'], true],
            'IP not in the role list'         => [['enabled' => true, 'roles' => ['subscriber' => $refused]], ['subscriber'], false],
            'role without a list'             => [['enabled' => true, 'roles' => ['editor' => $refused]], ['subscriber'], true],
            'every role with a list allows'   => [
                ['enabled' => true, 'roles' => ['subscriber' => self::ALLOWED_IPS, 'editor' => self::ALLOWED_IPS]], ['subscriber', 'editor'], true,
            ],
            'one of several roles refuses'    => [
                ['enabled' => true, 'roles' => ['subscriber' => self::ALLOWED_IPS, 'editor' => $refused]], ['subscriber', 'editor'], false,
            ],
            'no role'                         => [['enabled' => true, 'roles' => ['subscriber' => $refused]], [], true],
            'custom role refused'             => [['enabled' => true, 'roles' => [self::$customRole => $refused]], [self::$customRole], false],
        ];
    }

    /**
     * @param array<string,mixed>|null $roleIps
     * @param string[]                 $roles
     */
    #[DataProvider('roleIpProvider')]
    #[TestDox('/auth follows the allowed IPs per role ($_dataName)')]
    public function testAuth(?array $roleIps, array $roles, bool $allowed): void
    {
        $this->applySettings($roleIps === null ? null : ['role_ips' => $roleIps]);
        [$email, $password] = $this->createUserWithRoles($roles);

        $this->assertIpDecision(
            $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', ['email' => $email, 'password' => $password]),
            $allowed
        );
    }

    /**
     * @param array<string,mixed>|null $roleIps
     * @param string[]                 $roles
     */
    #[DataProvider('roleIpProvider')]
    #[TestDox('/auth/refresh follows the allowed IPs per role ($_dataName)')]
    public function testRefresh(?array $roleIps, array $roles, bool $allowed): void
    {
        $this->applySettings(null, null, self::REFRESH);
        [$email, $password] = $this->createUserWithRoles($roles);
        $login = json_decode((string) $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', [
            'email'    => $email,
            'password' => $password,
        ])->getBody(), true);
        $this->applySettings($roleIps === null ? null : ['role_ips' => $roleIps], null, self::REFRESH);

        $this->assertIpDecision(
            $this->jsonRequest('POST', '/simple-jwt-login/v1/auth/refresh', ['refresh_token' => $login['data']['refresh_token']]),
            $allowed
        );
    }

    #[TestDox('/auth checks the password before the allowed IPs')]
    public function testWrongPasswordIsReportedFirst(): void
    {
        $this->applySettings(['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '10.9.9.9']]]);
        [$email] = $this->createUserWithRoles(['subscriber']);

        $response = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', ['email' => $email, 'password' => 'wrong']);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(
            ErrorCodes::ERR_AUTHENTICATION_WRONG_CREDENTIALS,
            json_decode((string) $response->getBody(), true)['data']['error_code']
        );
    }

    /**
     * @param \Psr\Http\Message\ResponseInterface $response
     * @param bool                                 $allowed
     * @return void
     */
    private function assertIpDecision($response, bool $allowed): void
    {
        $body = json_decode((string) $response->getBody(), true);
        if ($allowed) {
            $this->assertSame(200, $response->getStatusCode(), (string) json_encode($body));
            $this->assertNotEmpty($body['data']['jwt']);
            return;
        }
        $this->assertRefused($response, ErrorCodes::ERR_ROLE_IP_NOT_ALLOWED);
        $this->assertArrayNotHasKey('jwt', $body['data']);
    }
}
