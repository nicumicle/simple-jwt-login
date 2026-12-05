<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Modules\AuditEvents;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * Security > Permissions > Who can auto-login: /autologin refuses (135) before a WordPress session is created.
 */
class AutologinPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    private const AUTOLOGIN = [
        'login'     => ['enabled' => true, 'fail_redirect' => '', 'redirect' => 0],
        'general'   => ['security' => ['safe_redirect' => false]],
        'audit_log' => ['enabled' => true, 'enabled_events' => [
            AuditEvents::AUTH_LOGIN_SESSION_SUCCESS,
            AuditEvents::AUTH_LOGIN_SESSION_FAILED,
        ]],
    ];

    /**
     * @param array<string,mixed>|null $rule
     * @param string[]                 $roles
     */
    #[DataProvider('scenarioProvider')]
    #[TestDox('/autologin follows the autologin rule ($_dataName)')]
    public function testAutologinFollowsTheRule(?array $rule, array $roles, ?string $filter, bool $allowed): void
    {
        $this->applySettings(null, null, self::AUTOLOGIN);
        [$email, $password, $userId] = $this->createUserWithRoles($roles);
        $jwt = (string) $this->getJWTForUser($email, $password);
        $this->applyRule('autologin', $rule, $filter, self::AUTOLOGIN);

        $response = $this->autologin($jwt, $this->filterHeader($filter));

        if ($allowed) {
            $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());
            $this->assertTrue($this->hasSession($userId));
            return;
        }
        $this->assertRefused($response, ErrorCodes::ERR_AUTOLOGIN_ROLE_NOT_ALLOWED);
        $this->assertFalse($this->hasSession($userId), 'No WordPress session was created.');
        $audit = $this->lastAuditRow($userId, AuditEvents::AUTH_LOGIN_SESSION_FAILED);
        $this->assertNotNull($audit);
        $this->assertSame('This user is not allowed to auto-login.', $audit['message']);
    }

    #[TestDox('The get_jwt rule does not refuse /autologin with a JWT issued before')]
    public function testGetJwtRuleDoesNotApply(): void
    {
        $this->applySettings(null, null, self::AUTOLOGIN);
        [$email, $password, $userId] = $this->createUserWithRoles(['subscriber']);
        $jwt = (string) $this->getJWTForUser($email, $password);
        $this->applyRule('get_jwt', ['enabled' => true, 'mode' => 'deny', 'roles' => ['subscriber']], null, self::AUTOLOGIN);

        $this->assertSame(302, $this->autologin($jwt)->getStatusCode());
        $this->assertTrue($this->hasSession($userId));
    }

    /**
     * @return array<string, array{array<string,mixed>, string[], bool}>
     */
    public static function roleIpProvider(): array
    {
        $allowedIps = '127.0.0.1, ::1, 172.*.*.*, 192.168.*.*';

        return [
            'IP in the role list'               => [['enabled' => true, 'roles' => ['subscriber' => $allowedIps]], ['subscriber'], true],
            'IP not in the role list'           => [['enabled' => true, 'roles' => ['subscriber' => '10.9.9.9']], ['subscriber'], false],
            'role without a list'               => [['enabled' => true, 'roles' => ['editor' => '10.9.9.9']], ['subscriber'], true],
            'one of several roles refuses'      => [
                ['enabled' => true, 'roles' => ['subscriber' => $allowedIps, 'editor' => '10.9.9.9']], ['subscriber', 'editor'], false,
            ],
            'lists switched off'                => [['enabled' => false, 'roles' => ['subscriber' => '10.9.9.9']], ['subscriber'], true],
        ];
    }

    /**
     * @param array<string,mixed> $roleIps
     * @param string[]            $roles
     */
    #[DataProvider('roleIpProvider')]
    #[TestDox('/autologin follows the allowed IPs per role ($_dataName)')]
    public function testAutologinFollowsTheAllowedIps(array $roleIps, array $roles, bool $allowed): void
    {
        $this->applySettings(null, null, self::AUTOLOGIN);
        [$email, $password, $userId] = $this->createUserWithRoles($roles);
        $jwt = (string) $this->getJWTForUser($email, $password);
        $this->applySettings(['role_ips' => $roleIps], null, self::AUTOLOGIN);

        $response = $this->autologin($jwt);

        $this->assertSame($allowed, $this->hasSession($userId));
        if ($allowed) {
            $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());
            return;
        }
        $this->assertRefused($response, ErrorCodes::ERR_ROLE_IP_NOT_ALLOWED);
    }

    /**
     * @param string               $jwt
     * @param array<string,string> $headers
     * @return \Psr\Http\Message\ResponseInterface
     */
    private function autologin(string $jwt, array $headers = [])
    {
        return $this->client->request('GET', self::API_URL . '?rest_route=/simple-jwt-login/v1/autologin&JWT=' . $jwt, [
            'http_errors'     => false,
            'allow_redirects' => false,
            'headers'         => $headers,
        ]);
    }

    /**
     * @param int $userId
     * @return bool
     */
    private function hasSession(int $userId): bool
    {
        $meta = $this->getUserMeta($userId);

        return !empty($meta['session_tokens']) && count((array) unserialize($meta['session_tokens'])) > 0;
    }
}
