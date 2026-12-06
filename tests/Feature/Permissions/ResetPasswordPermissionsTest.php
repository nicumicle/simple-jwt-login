<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Modules\AuditEvents;
use SimpleJWTLogin\Modules\Settings\ResetPasswordSettings;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * Security > Permissions > Who can reset the password.
 * Sending the code answers a refused role exactly like an unknown email; changing the password answers 136.
 */
class ResetPasswordPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    private const ROUTE    = '/simple-jwt-login/v1/user/reset_password';
    private const MESSAGE  = 'The Code has been saved into the database.';
    private const RESET    = [
        'reset_password' => [
            'enabled'    => true,
            'auth_code'  => false,
            'flow'       => ResetPasswordSettings::FLOW_JUST_SAVE_IN_DB,
            'return_jwt' => true,
        ],
        'audit_log'      => ['enabled' => true, 'enabled_events' => [
            AuditEvents::AUTH_PASSWORD_RESET_REQUEST,
            AuditEvents::AUTH_PASSWORD_RESET_FAILED,
            AuditEvents::AUTH_PASSWORD_RESET_SUCCESS,
        ]],
    ];

    /**
     * @param array<string,mixed>|null $rule
     * @param string[]                 $roles
     */
    #[DataProvider('scenarioProvider')]
    #[TestDox('Sending the reset code follows the reset_password rule without telling ($_dataName)')]
    public function testSendCodeFollowsTheRule(?array $rule, array $roles, ?string $filter, bool $allowed): void
    {
        $this->applyRule('reset_password', $rule, $filter, self::RESET);
        [$email, , $userId] = $this->createUserWithRoles($roles);

        $response = $this->jsonRequest('POST', self::ROUTE, ['email' => $email], $this->filterHeader($filter));
        $unknown  = $this->unknownEmailResponse();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame((string) $unknown->getBody(), (string) $response->getBody(), 'Same answer as an unknown email.');
        $this->assertSame(self::MESSAGE, json_decode((string) $response->getBody(), true)['data']['message']);
        $this->assertSame($allowed, $this->activationKey($userId) !== '', 'A reset code is saved only when allowed.');
        if ($allowed) {
            return;
        }
        $audit = $this->lastAuditRow($userId, AuditEvents::AUTH_PASSWORD_RESET_FAILED);
        $this->assertNotNull($audit);
        $this->assertSame('This user is not allowed to change the password.', $audit['message']);
    }

    /**
     * @param array<string,mixed>|null $rule
     * @param string[]                 $roles
     */
    #[DataProvider('shortScenarioProvider')]
    #[TestDox('Changing the password with a JWT follows the reset_password rule ($_dataName)')]
    public function testChangePasswordFollowsTheRule(?array $rule, array $roles, ?string $filter, bool $allowed): void
    {
        $this->applySettings(null, null, self::RESET);
        [$email, $password, $userId] = $this->createUserWithRoles($roles);
        $jwt = (string) $this->getJWTForUser($email, $password);
        $this->applyRule('reset_password', $rule, $filter, self::RESET);

        $response = $this->jsonRequest('PUT', self::ROUTE, [
            'email'        => $email,
            'new_password' => 'NewPass5678!',
            'JWT'          => $jwt,
        ], $this->filterHeader($filter));

        [$oldPasswordStatus] = $this->authUser($email, $password);
        if ($allowed) {
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $this->assertSame(401, $oldPasswordStatus, 'The password changed.');
            return;
        }
        $this->assertRefused($response, ErrorCodes::ERR_RESET_PASSWORD_ROLE_NOT_ALLOWED);
        $this->assertSame(200, $oldPasswordStatus, 'The password did not change.');
        $audit = $this->lastAuditRow($userId, AuditEvents::AUTH_PASSWORD_RESET_FAILED);
        $this->assertNotNull($audit, 'The refusal is audited with the user.');
        $this->assertSame('This user is not allowed to change the password.', $audit['message']);
    }

    /**
     * Ask a code for an email without account, and delete the anonymous audit row it writes.
     *
     * @return \Psr\Http\Message\ResponseInterface
     */
    private function unknownEmailResponse()
    {
        $table  = self::getTablePrefix() . 'simple_jwt_login_audit_logs';
        $lastId = (int) self::$dbCon->query("SELECT COALESCE(MAX(id), 0) AS id FROM `{$table}`")->fetch_assoc()['id'];

        $response = $this->jsonRequest('POST', self::ROUTE, ['email' => 'sjl_nobody_' . bin2hex(random_bytes(4)) . '@lab.invalid']);

        self::$dbCon->query(sprintf(
            "DELETE FROM `%s` WHERE id > %d AND user_id IS NULL AND event_type = '%s'",
            $table,
            $lastId,
            AuditEvents::AUTH_PASSWORD_RESET_FAILED
        ));

        return $response;
    }

    /**
     * @param int $userId
     * @return string
     */
    private function activationKey(int $userId): string
    {
        $result = self::$dbCon->query(sprintf(
            'SELECT user_activation_key FROM `%susers` WHERE ID = %d',
            self::getTablePrefix(),
            $userId
        ));

        return (string) $result->fetch_assoc()['user_activation_key'];
    }
}
