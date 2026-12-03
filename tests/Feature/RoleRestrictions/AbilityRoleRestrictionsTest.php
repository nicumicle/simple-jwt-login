<?php

namespace SimpleJwtLoginTests\Feature\RoleRestrictions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\ErrorCodes;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * The update-settings AI ability changes the role restrictions only with "Allow changing roles".
 */
class AbilityRoleRestrictionsTest extends FeatureTestCase
{
    use RoleRestrictionFixtures;

    private const RUN = '/wp-abilities/v1/abilities/simple-jwt-login/update-settings/run';

    /**
     * @return array<string, array{string, mixed, mixed, bool}>
     */
    public static function pathProvider(): array
    {
        $rows = [];
        $paths = [
            'role_restriction_enabled' => [true, false],
            'role_restriction_mode'    => ['allow', 'deny'],
            'roles'                    => [['editor', self::$customRole], []],
            'block_no_role'            => [true, false],
        ];
        foreach ($paths as $key => [$newValue, $oldValue]) {
            $rows[$key . ', without permission'] = [$key, $newValue, $oldValue, false];
            $rows[$key . ', with permission']    = [$key, $newValue, $oldValue, true];
        }

        return $rows;
    }

    /**
     * @param mixed $newValue
     * @param mixed $oldValue
     */
    #[DataProvider('pathProvider')]
    #[TestDox('An AI agent changes authorization.$key only with "Allow changing roles" ($_dataName)')]
    public function testAgentNeedsAllowChangeRoles(string $key, $newValue, $oldValue, bool $allowChangeRoles): void
    {
        // The defaults are stored explicitly, so "unchanged" is checked against a real value.
        $this->applySettings(
            ['role_restriction_enabled' => false, 'role_restriction_mode' => 'deny', 'roles' => [], 'block_no_role' => false],
            null,
            [
                'general'      => ['api_middleware' => ['enabled' => true]],
                'integrations' => ['3rdparty' => ['ai_abilities' => [
                    'enabled'            => true,
                    'access'             => 'read_write',
                    'allow_change_roles' => $allowChangeRoles,
                ]]],
            ]
        );
        [$email, $password, $userId] = $this->createUserWithRoles(null);
        $this->promoteToAdmin($userId);
        $jwt = (string) $this->getJWTForUser($email, $password);

        $query    = http_build_query(['rest_route' => self::RUN, 'input' => [
            'section' => 'authorization',
            'values'  => [$key => $newValue],
        ]]);
        $response = $this->client->request('DELETE', self::API_URL . '/?' . $query, [
            'http_errors' => false,
            'headers'     => $this->authHeader($jwt),
        ]);
        if ($response->getStatusCode() === 404) {
            $this->markTestSkipped('The WordPress Abilities API (WordPress 6.9+) is not available.');
        }
        $body   = json_decode((string) $response->getBody(), true);
        $stored = $this->storedAuthorization();

        if (!$allowChangeRoles) {
            $this->assertSame(400, $response->getStatusCode(), (string) json_encode($body));
            $this->assertSame(ErrorCodes::ERR_ABILITY_PERMISSION_DENIED, $body['data']['error_code']);
            $this->assertSame($oldValue, $stored[$key]);
            return;
        }
        $this->assertSame(200, $response->getStatusCode(), (string) json_encode($body));
        $this->assertSame($newValue, $stored[$key]);
    }
}
