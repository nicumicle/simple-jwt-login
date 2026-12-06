<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\Modules\AuditEvents;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * Audit log rows written when the get_jwt rule or the allowed IPs per role refuse (or allow) a JWT.
 */
class AuditPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    private const ROLE_MESSAGE  = 'This user is not allowed to authenticate.';
    private const IP_MESSAGE    = 'This user is not allowed to sign in from this IP address.';
    private const WRONG_MESSAGE = 'Wrong user credentials.';
    private const DENY          = ['get_jwt' => ['enabled' => true, 'mode' => 'deny', 'roles' => ['subscriber']]];
    private const IP_REFUSED    = ['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '10.9.9.9']]];
    private const LOGIN_EVENTS  = [AuditEvents::AUTH_LOGIN_SUCCESS, AuditEvents::AUTH_LOGIN_FAILED];

    /**
     * @return array<string, array{bool, array<string,mixed>|null, string, array<int, array{string, string, string|null}>}>
     */
    public static function authProvider(): array
    {
        return [
            'refused by role'                  => [
                true, self::DENY, '1234', [[AuditEvents::AUTH_LOGIN_FAILED, 'failure', self::ROLE_MESSAGE]],
            ],
            'refused by the role IP list'      => [
                true, self::IP_REFUSED, '1234', [[AuditEvents::AUTH_LOGIN_FAILED, 'failure', self::IP_MESSAGE]],
            ],
            'allowed'                          => [true, null, '1234', [[AuditEvents::AUTH_LOGIN_SUCCESS, 'success', null]]],
            'wrong password, restricted role'  => [
                true, self::DENY, 'wrong', [[AuditEvents::AUTH_LOGIN_FAILED, 'failure', self::WRONG_MESSAGE]],
            ],
            'wrong password, refused IP'       => [
                true, self::IP_REFUSED, 'wrong', [[AuditEvents::AUTH_LOGIN_FAILED, 'failure', self::WRONG_MESSAGE]],
            ],
            'audit log disabled, refused'      => [false, self::DENY, '1234', []],
        ];
    }

    /**
     * @param array<string,mixed>|null                        $permissions
     * @param array<int, array{string, string, string|null}> $expectedRows
     */
    #[DataProvider('authProvider')]
    #[TestDox('/auth writes the expected audit rows ($_dataName)')]
    public function testAuthAuditRows(bool $auditEnabled, ?array $permissions, string $password, array $expectedRows): void
    {
        $this->applySettings($permissions, null, $this->audit($auditEnabled));
        [$email, , $userId] = $this->createUserWithRoles(['subscriber']);

        $response = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', ['email' => $email, 'password' => $password]);
        $this->assertNotSame(500, $response->getStatusCode());

        $this->assertSame($expectedRows, $this->rowsFor($userId, self::LOGIN_EVENTS));
    }

    #[TestDox('/auth/refresh refused by role writes one refresh failed row')]
    public function testRefreshRefusalIsAudited(): void
    {
        $settings = $this->audit(true) + ['authorization' => ['refresh_token_enabled' => '1']];
        $this->applySettings(null, null, $settings);
        [$email, $password, $userId] = $this->createUserWithRoles(['subscriber']);
        $login = json_decode((string) $this->jsonRequest('POST', '/simple-jwt-login/v1/auth', [
            'email'    => $email,
            'password' => $password,
        ])->getBody(), true);
        $this->applySettings(self::DENY, null, $settings);

        $response = $this->jsonRequest('POST', '/simple-jwt-login/v1/auth/refresh', [
            'refresh_token' => $login['data']['refresh_token'],
        ]);
        $this->assertJwtDecision($response, false);

        $this->assertSame(
            [[AuditEvents::AUTH_REFRESH_TOKEN_FAILED, 'failure', self::ROLE_MESSAGE]],
            $this->rowsFor($userId, [AuditEvents::AUTH_REFRESH_TOKEN_SUCCESS, AuditEvents::AUTH_REFRESH_TOKEN_FAILED])
        );
    }

    #[TestDox('/users with "return JWT" and a restricted role audits a successful registration only')]
    public function testRegisterWithRestrictedRoleAuditsOnlySuccess(): void
    {
        $this->applySettings(self::DENY, null, $this->audit(true) + ['register' => ['return_jwt' => true]]);

        [$email, , $userId] = $this->createUserWithRoles(null);
        $this->assertNotEmpty($email);

        $this->assertSame(
            [[AuditEvents::AUTH_REGISTER_SUCCESS, 'success', null]],
            $this->rowsFor($userId, array_merge([AuditEvents::AUTH_REGISTER_SUCCESS, AuditEvents::AUTH_REGISTER_FAILED], self::LOGIN_EVENTS))
        );
    }

    /**
     * @param bool $enabled
     * @return array<string,mixed>
     */
    private function audit(bool $enabled): array
    {
        return ['audit_log' => ['enabled' => $enabled, 'enabled_events' => [
            AuditEvents::AUTH_LOGIN_SUCCESS,
            AuditEvents::AUTH_LOGIN_FAILED,
            AuditEvents::AUTH_REFRESH_TOKEN_SUCCESS,
            AuditEvents::AUTH_REFRESH_TOKEN_FAILED,
            AuditEvents::AUTH_REGISTER_SUCCESS,
            AuditEvents::AUTH_REGISTER_FAILED,
        ]]];
    }

    /**
     * @param int      $userId
     * @param string[] $events
     * @return array<int, array{string, string, string|null}>
     */
    private function rowsFor(int $userId, array $events): array
    {
        $result = self::$dbCon->query(sprintf(
            "SELECT event_type, status, message FROM `%ssimple_jwt_login_audit_logs` WHERE user_id = %d AND event_type IN ('%s') ORDER BY id",
            self::getTablePrefix(),
            $userId,
            implode("','", $events)
        ));

        return $result->fetch_all(MYSQLI_NUM);
    }
}
