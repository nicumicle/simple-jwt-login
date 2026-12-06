<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Modules\AuditEvents;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * Security > Permissions > Who can be deleted: DELETE /users refuses (137) and deletes nothing.
 */
class DeleteUserPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    private const DELETE = [
        'delete_user' => ['enabled' => true, 'auth_code' => false, 'ip_whitelist' => ''],
        'audit_log'   => ['enabled' => true, 'enabled_events' => [
            AuditEvents::AUTH_DELETE_USER_SUCCESS,
            AuditEvents::AUTH_DELETE_USER_FAILED,
        ]],
    ];

    /**
     * @param array<string,mixed>|null $rule
     * @param string[]                 $roles
     */
    #[DataProvider('scenarioProvider')]
    #[TestDox('DELETE /users follows the delete_user rule ($_dataName)')]
    public function testDeleteFollowsTheRule(?array $rule, array $roles, ?string $filter, bool $allowed): void
    {
        $this->applySettings(null, null, self::DELETE);
        [$email, $password, $userId] = $this->createUserWithRoles($roles);
        $jwt = (string) $this->getJWTForUser($email, $password);
        $this->applyRule('delete_user', $rule, $filter, self::DELETE);

        $response = $this->client->request('DELETE', self::API_URL . '?rest_route=/simple-jwt-login/v1/users&JWT=' . $jwt, [
            'http_errors' => false,
            'headers'     => $this->filterHeader($filter),
        ]);

        $this->assertSame(!$allowed, $this->userExists($userId));
        if ($allowed) {
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            return;
        }
        $this->assertRefused($response, ErrorCodes::ERR_DELETE_USER_ROLE_NOT_ALLOWED);
        $audit = $this->lastAuditRow($userId, AuditEvents::AUTH_DELETE_USER_FAILED);
        $this->assertNotNull($audit);
        $this->assertSame('This user can not be deleted.', $audit['message']);
    }
}
