<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\ErrorCodes;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * The update-settings AI ability changes Security > Permissions only with "Allow changing roles".
 */
class AbilityPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    private const RUN = '/wp-abilities/v1/abilities/simple-jwt-login/update-settings/run';

    /**
     * Stored before each test, so "unchanged" is checked against real values.
     */
    private const STORED = [
        'get_jwt'        => ['enabled' => false, 'mode' => 'deny', 'roles' => [], 'block_no_role' => false],
        'autologin'      => ['enabled' => false, 'mode' => 'deny', 'roles' => [], 'block_no_role' => false],
        'reset_password' => ['enabled' => false, 'mode' => 'deny', 'roles' => [], 'block_no_role' => false],
        'delete_user'    => ['enabled' => false, 'mode' => 'deny', 'roles' => [], 'block_no_role' => false],
        'api_keys'       => ['enabled' => false, 'mode' => 'deny', 'roles' => [], 'block_no_role' => false],
        'oauth'          => ['enabled' => false, 'mode' => 'deny', 'roles' => [], 'block_no_role' => false],
        'token_lifetime' => ['enabled' => false, 'roles' => []],
        'role_ips'       => ['enabled' => false, 'roles' => []],
    ];

    /**
     * @return array<string, array{array<string,mixed>, bool}>
     */
    public static function changeProvider(): array
    {
        $changes = [
            'get_jwt enabled'       => ['get_jwt' => ['enabled' => true]],
            'get_jwt mode'          => ['get_jwt' => ['mode' => 'allow']],
            'get_jwt roles'         => ['get_jwt' => ['roles' => ['editor', self::$customRole]]],
            'get_jwt block no role' => ['get_jwt' => ['block_no_role' => true]],
            'autologin rule'        => ['autologin' => ['enabled' => true, 'roles' => ['editor']]],
            'reset password rule'   => ['reset_password' => ['enabled' => true, 'roles' => ['administrator']]],
            'delete user rule'      => ['delete_user' => ['enabled' => true, 'roles' => ['administrator']]],
            'api keys rule'         => ['api_keys' => ['enabled' => true, 'mode' => 'allow', 'roles' => ['editor']]],
            'oauth rule'            => ['oauth' => ['enabled' => true, 'roles' => ['subscriber']]],
            // A string: the input travels in the query string, where every scalar is one (JSON clients store 5).
            'token lifetimes'       => ['token_lifetime' => ['enabled' => true, 'roles' => ['editor' => ['jwt_ttl' => '5']]]],
            'allowed IPs per role'  => ['role_ips' => ['enabled' => true, 'roles' => ['editor' => '10.0.0.1']]],
        ];
        $rows = [];
        foreach ($changes as $name => $values) {
            $rows[$name . ', without permission'] = [$values, false];
            $rows[$name . ', with permission']    = [$values, true];
        }

        return $rows;
    }

    /**
     * @param array<string,mixed> $values
     */
    #[DataProvider('changeProvider')]
    #[TestDox('An AI agent changes permissions only with "Allow changing roles" ($_dataName)')]
    public function testAgentNeedsAllowChangeRoles(array $values, bool $allowChangeRoles): void
    {
        $this->applySettings(self::STORED, null, [
            'general'      => ['api_middleware' => ['enabled' => true]],
            'integrations' => ['3rdparty' => ['ai_abilities' => [
                'enabled'            => true,
                'access'             => 'read_write',
                'allow_change_roles' => $allowChangeRoles,
            ]]],
        ]);
        [$email, $password, $userId] = $this->createUserWithRoles(null);
        $this->promoteToAdmin($userId);
        $jwt = (string) $this->getJWTForUser($email, $password);

        $query    = http_build_query(['rest_route' => self::RUN, 'input' => [
            'section' => 'permissions',
            'values'  => $values,
        ]]);
        $response = $this->client->request('DELETE', self::API_URL . '/?' . $query, [
            'http_errors' => false,
            'headers'     => $this->authHeader($jwt),
        ]);
        if ($response->getStatusCode() === 404) {
            $this->markTestSkipped('The WordPress Abilities API (WordPress 6.9+) is not available.');
        }
        $body   = json_decode((string) $response->getBody(), true);
        $stored = $this->storedPermissions();

        if (!$allowChangeRoles) {
            $this->assertSame(400, $response->getStatusCode(), (string) json_encode($body));
            $this->assertSame(ErrorCodes::ERR_ABILITY_PERMISSION_DENIED, $body['data']['error_code']);
            $this->assertSamePermissions(self::STORED, $stored, 'Nothing changed.');
            return;
        }
        $this->assertSame(200, $response->getStatusCode(), (string) json_encode($body));
        $this->assertSamePermissions(array_replace_recursive(self::STORED, $values), $stored);
    }
}
