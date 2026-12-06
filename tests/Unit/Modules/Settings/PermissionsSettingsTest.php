<?php

namespace SimpleJwtLoginTests\Unit\Modules\Settings;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Modules\Settings\AuthCodesSettings;
use SimpleJWTLogin\Modules\Settings\PermissionsSettings;
use SimpleJWTLogin\Modules\Settings\SettingsErrors;
use SimpleJWTLogin\Modules\Settings\SettingsFactory;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;

class PermissionsSettingsTest extends TestCase
{
    /**
     * @var WordPressDataInterface
     */
    private $wordPressData;

    public function setUp(): void
    {
        parent::setUp();
        $this->wordPressData = $this->createStub(WordPressDataInterface::class);
        $this->wordPressData->method('sanitizeTextField')->willReturnArgument(0);
        $this->wordPressData->method('roleExists')->willReturnCallback(function ($role) {
            return $role !== 'dummy-role';
        });
    }

    private function buildWithSettings(array $permissions): PermissionsSettings
    {
        return (new PermissionsSettings())
            ->withWordPressData($this->wordPressData)
            ->withSettings(['permissions' => $permissions])
            ->withPost([]);
    }

    private function buildFromPost(array $post): PermissionsSettings
    {
        $settings = (new PermissionsSettings())
            ->withWordPressData($this->wordPressData)
            ->withSettings([])
            ->withPost($post);
        $settings->initSettingsFromPost();

        return $settings;
    }

    private function validate(array $post): void
    {
        (new PermissionsSettings())
            ->withWordPressData($this->wordPressData)
            ->withSettings([])
            ->withPost($post)
            ->validateSettings();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function actionProvider(): array
    {
        $data = [];
        foreach (PermissionsSettings::actions() as $action) {
            $data[$action] = [$action];
        }

        return $data;
    }

    public function testSectionIsRegisteredBeforeTheAuthCodes(): void
    {
        $parsers = array_values((new SettingsFactory())->getAll());
        $classes = array_map('get_class', $parsers);

        $this->assertContains(PermissionsSettings::class, $classes);
        $this->assertSame(AuthCodesSettings::class, end($classes), 'Auth codes must stay last.');
        $this->assertSame(['permissions' => null], (new PermissionsSettings())->getSettings());
    }

    // ─── Per-action rules ────────────────────────────────────────────────────

    /**
     * [stored rule, enabled, mode, roles, block no role]
     */
    public static function ruleGettersProvider(): array
    {
        $rows = [
            'missing keys are off' => [null, false, 'deny', [], false],
            'saved values' => [
                ['enabled' => true, 'mode' => 'allow', 'roles' => ['editor', 'Shop Manager'], 'block_no_role' => true],
                true,
                'allow',
                ['editor', 'Shop Manager'],
                true,
            ],
            'unknown mode is deny'        => [['mode' => 'ALLOW'], false, 'deny', [], false],
            'non-array roles are ignored' => [['roles' => 'editor'], false, 'deny', [], false],
            'non-string and empty items are dropped' => [
                ['roles' => ['editor', ['x'], 5, ' ', ' author ', 'editor']],
                false,
                'deny',
                ['editor', 'author'],
                false,
            ],
        ];
        $data = [];
        foreach (PermissionsSettings::actions() as $action) {
            foreach ($rows as $name => $row) {
                $data[$action . ': ' . $name] = array_merge([$action], $row);
            }
        }

        return $data;
    }

    #[DataProvider('ruleGettersProvider')]
    public function testRuleGetters(string $action, ?array $rule, bool $enabled, string $mode, array $roles, bool $noRole): void
    {
        $settings = $this->buildWithSettings($rule === null ? [] : [$action => $rule]);

        $this->assertSame($enabled, $settings->isRuleEnabled($action));
        $this->assertSame($mode, $settings->getMode($action));
        $this->assertSame($roles, $settings->getRoles($action));
        $this->assertSame($noRole, $settings->isNoRoleBlocked($action));
    }

    /**
     * Checked roles and the comma-separated "Other roles" are saved as one list.
     */
    public static function otherRolesMergeProvider(): array
    {
        return [
            'nothing posted'           => [[], []],
            'checked roles only'       => [['roles' => ['editor', 'author']], ['editor', 'author']],
            'other roles only'         => [['other_roles' => 'disabled, Pending Member'], ['disabled', 'Pending Member']],
            'merged and deduplicated'  => [
                ['roles' => ['editor', 'disabled'], 'other_roles' => ' disabled ,, legacy_role , '],
                ['editor', 'disabled', 'legacy_role'],
            ],
            'other roles not a string' => [['roles' => ['editor'], 'other_roles' => ['x']], ['editor']],
        ];
    }

    #[DataProvider('otherRolesMergeProvider')]
    public function testInitSettingsFromPostMergesOtherRoles(array $post, array $expected): void
    {
        foreach (PermissionsSettings::actions() as $action) {
            $settings = $this->buildFromPost(['permission_' . $action => $post]);
            $this->assertSame($expected, $settings->getRoles($action), $action);

            // AI saves rebuild the POST from the settings: everything round-trips through roles.
            $reloaded = $this->buildFromPost($settings->buildPostFromSettings());
            $this->assertSame($expected, $reloaded->getRoles($action), $action);
        }
    }

    #[DataProvider('actionProvider')]
    public function testInitSettingsFromPostPersistsARule(string $action): void
    {
        $settings = $this->buildFromPost(['permission_' . $action => [
            'enabled'       => '1',
            'mode'          => 'allow',
            'roles'         => ['editor'],
            'block_no_role' => '1',
        ]]);

        $this->assertTrue($settings->isRuleEnabled($action));
        $this->assertSame('allow', $settings->getMode($action));
        $this->assertSame(['editor'], $settings->getRoles($action));
        $this->assertTrue($settings->isNoRoleBlocked($action));
        foreach (array_diff(PermissionsSettings::actions(), [$action]) as $otherAction) {
            $this->assertFalse($settings->isRuleEnabled($otherAction), 'Rules are independent.');
        }

        $off = $this->buildFromPost(['permission_' . $action => ['enabled' => '0', 'block_no_role' => '0']]);
        $this->assertFalse($off->isRuleEnabled($action));
        $this->assertFalse($off->isNoRoleBlocked($action));
        $this->assertSame('deny', $off->getSettings()['permissions'][$action]['mode'], 'Missing mode is saved as deny.');
    }

    public static function invalidRuleProvider(): array
    {
        $rolesCode = 24000 + SettingsErrors::ERR_PERMISSIONS_INVALID_ROLES;
        $modeCode  = 24000 + SettingsErrors::ERR_PERMISSIONS_INVALID_ROLE_MODE;
        $rows = [
            'unknown mode'          => [['mode' => 'block'], $modeCode],
            'mode wrong case'       => [['mode' => 'Allow'], $modeCode],
            'empty mode'            => [['mode' => ''], $modeCode],
            'roles not a list'      => [['roles' => 'editor'], $rolesCode],
            'empty role'            => [['roles' => ['  ']], $rolesCode],
            'nested array'          => [['roles' => [['disabled']]], $rolesCode],
            'html'                  => [['roles' => ['<script>']], $rolesCode],
            'quote'                 => [['roles' => ['it\'s']], $rolesCode],
            'comma'                 => [['roles' => ['a,b']], $rolesCode],
            'control character'     => [['roles' => ["bad\nrole"]], $rolesCode],
            'too long'              => [['roles' => [str_repeat('r', 65)]], $rolesCode],
            'square brackets'       => [['roles' => ['a[b]']], $rolesCode],
            'closing bracket'       => [['roles' => ['ab]']], $rolesCode],
            'role does not exist'   => [['roles' => ['editor', 'dummy-role']], $rolesCode],
            'other role does not exist' => [['other_roles' => 'editor, dummy-role'], $rolesCode],
            'bracket in other roles' => [['other_roles' => 'editor, a[b'], $rolesCode],
            'other roles not text'  => [['other_roles' => ['x']], $rolesCode],
            'other roles with html' => [['other_roles' => 'editor, <b>'], $rolesCode],
        ];
        $data = [];
        foreach (PermissionsSettings::actions() as $action) {
            foreach ($rows as $name => $row) {
                $data[$action . ': ' . $name] = [['permission_' . $action => $row[0]], $row[1]];
            }
        }

        return $data;
    }

    #[DataProvider('invalidRuleProvider')]
    public function testValidateSettingsRejectsInvalidRules(array $post, int $expectedCode): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode($expectedCode);

        $this->validate($post);
    }

    public function testValidateSettingsAcceptsWordPressRoleNamesAndEmptyValues(): void
    {
        $this->expectNotToPerformAssertions();

        $post = [];
        foreach (PermissionsSettings::actions() as $action) {
            $post['permission_' . $action] = [
                'enabled'       => '1',
                'mode'          => 'deny',
                'roles'         => ['editor', 'Shop Manager', 'wpseo.editor', str_repeat('r', 64)],
                'other_roles'   => ' disabled, , Pending-Member ',
                'block_no_role' => '1',
            ];
        }
        $post['permission_token_lifetime'] = ['enabled' => '1', 'roles' => [
            'editor'      => ['jwt_ttl' => '15', 'refresh_ttl' => ''],
            'author'      => ['jwt_ttl' => '', 'refresh_ttl' => ' 60 '],
            'one year'    => ['jwt_ttl' => '525600', 'refresh_ttl' => 525600],
            'leading zero' => ['jwt_ttl' => '0015'],
        ]];
        $post['permission_role_ips'] = ['enabled' => '1', 'roles' => [
            'editor' => '10.0.0.1, 10.0.*.*, ::1, 255.255.*.*, 0.*.*.*, 192.168.0.199',
            'author' => '',
        ]];

        $this->validate($post);
        $this->validate([]);
    }

    // ─── Token lifetime per role ─────────────────────────────────────────────

    public function testTokenLifetimesFromPostKeepOnlyRolesWithAValue(): void
    {
        $settings = $this->buildFromPost(['permission_token_lifetime' => ['enabled' => '1', 'roles' => [
            'editor'     => ['jwt_ttl' => '15', 'refresh_ttl' => ''],
            'author'     => ['jwt_ttl' => '', 'refresh_ttl' => '60'],
            'subscriber' => ['jwt_ttl' => '', 'refresh_ttl' => ''],
            'broken'     => 'not-an-array',
        ]]]);

        $this->assertTrue($settings->isTokenLifetimeEnabled());
        $this->assertSame(['editor' => ['jwt_ttl' => 15], 'author' => ['refresh_ttl' => 60]], $settings->getTokenLifetimes());

        $reloaded = $this->buildFromPost($settings->buildPostFromSettings());
        $this->assertSame($settings->getSettings(), $reloaded->getSettings(), 'Round-trip through the admin form keys.');
    }

    public static function invalidLifetimeProvider(): array
    {
        $lifetimeCode = 24000 + SettingsErrors::ERR_PERMISSIONS_INVALID_LIFETIME;
        $rolesCode    = 24000 + SettingsErrors::ERR_PERMISSIONS_INVALID_ROLES;

        return [
            'zero'                         => [['editor' => ['jwt_ttl' => '0']], $lifetimeCode],
            'zeros'                        => [['editor' => ['jwt_ttl' => '000']], $lifetimeCode],
            'negative'                     => [['editor' => ['refresh_ttl' => '-5']], $lifetimeCode],
            'decimal'                      => [['editor' => ['jwt_ttl' => '1.5']], $lifetimeCode],
            'text'                         => [['editor' => ['jwt_ttl' => 'ten']], $lifetimeCode],
            'array value'                  => [['editor' => ['jwt_ttl' => ['10']]], $lifetimeCode],
            'unknown key'                  => [['editor' => ['ttl' => '10']], $lifetimeCode],
            'not a map'                    => [['editor' => '10'], $lifetimeCode],
            'JWT one year and a minute'    => [['editor' => ['jwt_ttl' => '525601']], $lifetimeCode],
            'refresh one year and a minute' => [['editor' => ['refresh_ttl' => 525601]], $lifetimeCode],
            'huge digit string'            => [['editor' => ['jwt_ttl' => str_repeat('9', 40)]], $lifetimeCode],
            'huge digit string, leading zeros' => [['editor' => ['refresh_ttl' => '000' . str_repeat('9', 25)]], $lifetimeCode],
            'bad role'                     => [['<b>' => ['jwt_ttl' => '10']], $rolesCode],
            'bracket in role'              => [['a[b' => ['jwt_ttl' => '10']], $rolesCode],
            'spaces around the role key'   => [[' editor ' => ['jwt_ttl' => '10']], $rolesCode],
            'trailing space in the role key' => [['editor ' => ['jwt_ttl' => '10']], $rolesCode],
        ];
    }

    #[DataProvider('invalidLifetimeProvider')]
    public function testValidateSettingsRejectsInvalidLifetimes(array $roles, int $expectedCode): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode($expectedCode);

        $this->validate(['permission_token_lifetime' => ['enabled' => '1', 'roles' => $roles]]);
    }

    /**
     * [token_lifetime, user roles, expected JWT minutes, expected refresh minutes] with global 60 / 1440.
     */
    public static function lifetimeForRolesProvider(): array
    {
        $lifetimes = [
            'editor'  => ['jwt_ttl' => 15, 'refresh_ttl' => 120],
            'author'  => ['jwt_ttl' => 30],
            'partner' => ['jwt_ttl' => 600, 'refresh_ttl' => 9000],
        ];
        $enabled = ['enabled' => true, 'roles' => $lifetimes];

        return [
            'defaults: global'                         => [[], ['editor'], 60, 1440],
            'off: global'                              => [['enabled' => false, 'roles' => $lifetimes], ['editor'], 60, 1440],
            'role value'                               => [$enabled,['editor'], 15, 120],
            'role with only a JWT value'               => [$enabled,['author'], 30, 1440],
            'role without a value'                     => [$enabled,['subscriber'], 60, 1440],
            'no role'                                  => [$enabled,[], 60, 1440],
            'longer role value'                        => [$enabled,['partner'], 600, 9000],
            'several roles: shortest wins'             => [$enabled,['author', 'editor'], 15, 120],
            'role without value counts as global'      => [$enabled,['partner', 'subscriber'], 60, 1440],
            // Saved as-is through the AI/API settings save, without the admin form clean-up.
            'stored blank values use global'           => [['enabled' => true, 'roles' => ['editor' => ['jwt_ttl' => '', 'refresh_ttl' => '']]], ['editor'], 60, 1440],
            'stored null values use global'            => [['enabled' => true, 'roles' => ['editor' => ['jwt_ttl' => null, 'refresh_ttl' => null]]], ['editor'], 60, 1440],
            'stored zero values use global'            => [['enabled' => true, 'roles' => ['editor' => ['jwt_ttl' => '0', 'refresh_ttl' => 0]]], ['editor'], 60, 1440],
            'stored blank JWT, refresh value kept'     => [['enabled' => true, 'roles' => ['editor' => ['jwt_ttl' => '', 'refresh_ttl' => '30']]], ['editor'], 60, 30],
            'stored string value'                      => [['enabled' => true, 'roles' => ['editor' => ['jwt_ttl' => '15']]], ['editor'], 15, 1440],
            'integer role key'                         => [['enabled' => true, 'roles' => [123 => ['jwt_ttl' => 15]]], [123], 15, 1440],
        ];
    }

    #[DataProvider('lifetimeForRolesProvider')]
    public function testLifetimeForRoles(array $tokenLifetime, array $userRoles, int $jwtMinutes, int $refreshMinutes): void
    {
        $settings = $this->buildWithSettings(['token_lifetime' => $tokenLifetime]);

        $this->assertSame($jwtMinutes, $settings->getJwtTtlForRoles($userRoles, 60));
        $this->assertSame($refreshMinutes, $settings->getRefreshTtlForRoles($userRoles, 1440));
    }

    // ─── Allowed IPs per role ────────────────────────────────────────────────

    public function testRoleIpsFromPostKeepOnlyRolesWithAList(): void
    {
        $settings = $this->buildFromPost(['permission_role_ips' => ['enabled' => '1', 'roles' => [
            'editor'     => ' 10.0.0.1, 10.0.*.* ',
            'subscriber' => '  ',
            'broken'     => ['x'],
        ]]]);

        $this->assertTrue($settings->isRoleIpsEnabled());
        $this->assertSame(['editor' => '10.0.0.1, 10.0.*.*'], $settings->getRoleIps());
        $this->assertSame(['10.0.0.1, 10.0.*.*'], $settings->getIpListsForRoles(['subscriber', 'editor']));

        $reloaded = $this->buildFromPost($settings->buildPostFromSettings());
        $this->assertSame($settings->getSettings(), $reloaded->getSettings(), 'Round-trip through the admin form keys.');

        $off = $this->buildWithSettings(['role_ips' => ['enabled' => false, 'roles' => ['editor' => '10.0.0.1']]]);
        $this->assertSame([], $off->getIpListsForRoles(['editor']), 'Off = no lists apply.');
    }

    public static function invalidIpListProvider(): array
    {
        $ipCode    = 24000 + SettingsErrors::ERR_PERMISSIONS_INVALID_IP_LIST;
        $rolesCode = 24000 + SettingsErrors::ERR_PERMISSIONS_INVALID_ROLES;

        return [
            'hostname'        => [['editor' => 'example.com'], $ipCode],
            'cidr'            => [['editor' => '10.0.0.0/8'], $ipCode],
            'too many parts'  => [['editor' => '10.0.0.1.5'], $ipCode],
            'not a string'    => [['editor' => ['10.0.0.1']], $ipCode],
            'html'            => [['editor' => '<b>'], $ipCode],
            'octet over 255'  => [['editor' => '999.0.0.1'], $ipCode],
            'wildcard, octet over 255' => [['editor' => '10.256.*.*'], $ipCode],
            'spaces around the role key' => [[' editor ' => '10.0.0.1'], $rolesCode],
            // "permission_role_ips[roles][a[b]]" reaches PHP as the key "a[b".
            'bracket in role' => [['a[b' => '10.0.0.1'], $rolesCode],
        ];
    }

    #[DataProvider('invalidIpListProvider')]
    public function testValidateSettingsRejectsInvalidIpLists(array $roles, int $expectedCode): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode($expectedCode);

        $this->validate(['permission_role_ips' => ['enabled' => '1', 'roles' => $roles]]);
    }

    public function testLongestJwtTtl(): void
    {
        $lifetimes = ['editor' => ['jwt_ttl' => 15], 'partner' => ['jwt_ttl' => 600], 'author' => ['refresh_ttl' => 9000]];

        $this->assertSame(60, $this->buildWithSettings([])->getLongestJwtTtl(60));
        $this->assertSame(60, $this->buildWithSettings(['token_lifetime' => ['roles' => $lifetimes]])->getLongestJwtTtl(60));
        $this->assertSame(
            600,
            $this->buildWithSettings(['token_lifetime' => ['enabled' => true, 'roles' => $lifetimes]])->getLongestJwtTtl(60)
        );
    }

    public function testWholeSectionRoundTrip(): void
    {
        $post = ['permission_token_lifetime' => ['enabled' => '1', 'roles' => ['editor' => ['jwt_ttl' => '5']]]];
        foreach (PermissionsSettings::actions() as $index => $action) {
            $post['permission_' . $action] = [
                'enabled'       => (string) ($index % 2),
                'mode'          => $index % 2 ? 'allow' : 'deny',
                'roles'         => ['role_' . $index],
                'block_no_role' => '1',
            ];
        }
        $post['permission_role_ips'] = ['enabled' => '0', 'roles' => ['editor' => '127.0.0.1']];

        $settings = $this->buildFromPost($post);
        $rebuilt  = $settings->buildPostFromSettings();
        $this->validate($rebuilt);
        $this->assertSame($settings->getSettings(), $this->buildFromPost($rebuilt)->getSettings());
    }

    // ─── Role names the site registered ──────────────────────────────────────

    /**
     * @return array<string, array{string}>
     */
    public static function unsupportedRegisteredRoleProvider(): array
    {
        return [
            'longer than 64 characters' => [str_repeat('r', 70)],
            'comma'                     => ['shop,manager'],
            'quote'                     => ['o\'brien'],
        ];
    }

    /**
     * The form posts an empty row for every registered role: one we can not store must not block saving.
     */
    #[DataProvider('unsupportedRegisteredRoleProvider')]
    public function testEmptyRowsOfUnsupportedRegisteredRolesDoNotBlockSaving(string $role): void
    {
        $this->expectNotToPerformAssertions();

        $this->validate([
            'permission_token_lifetime' => ['enabled' => '0', 'roles' => [$role => ['jwt_ttl' => '', 'refresh_ttl' => '']]],
            'permission_role_ips'       => ['enabled' => '0', 'roles' => [$role => '  ']],
        ]);
    }

    /**
     * @return array<string, array{array}>
     */
    public static function unsupportedRoleWithValueProvider(): array
    {
        $role = str_repeat('r', 70);

        return [
            'lifetime' => [['permission_token_lifetime' => ['roles' => [$role => ['jwt_ttl' => '10', 'refresh_ttl' => '']]]]],
            'IP list'  => [['permission_role_ips' => ['roles' => [$role => '10.0.0.1']]]],
            'lifetime, role does not exist' => [['permission_token_lifetime' => ['roles' => ['dummy-role' => ['jwt_ttl' => '10']]]]],
            'IP list, role does not exist'  => [['permission_role_ips' => ['roles' => ['dummy-role' => '10.0.0.1']]]],
        ];
    }

    #[DataProvider('unsupportedRoleWithValueProvider')]
    public function testAValueForAnUnsupportedRoleIsStillRefused(array $post): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode(24000 + SettingsErrors::ERR_PERMISSIONS_INVALID_ROLES);

        $this->validate($post);
    }

    /**
     * sanitize_text_field() removes %XX octets: the stored role must stay the validated slug, or it never matches.
     */
    public function testRoleNamesAreStoredAsValidatedNotSanitized(): void
    {
        $this->wordPressData = $this->createStub(WordPressDataInterface::class);
        $this->wordPressData->method('sanitizeTextField')->willReturnCallback(function ($value) {
            return trim((string) preg_replace('/%[a-f0-9]{2}/i', '', (string) $value));
        });
        $role = 'team%20a';

        $settings = $this->buildFromPost([
            'permission_get_jwt'        => ['enabled' => '1', 'roles' => [$role], 'other_roles' => ' crew%41 , ' . $role],
            'permission_token_lifetime' => ['enabled' => '1', 'roles' => [$role => ['jwt_ttl' => '5']]],
            'permission_role_ips'       => ['enabled' => '1', 'roles' => [' ' . $role . ' ' => '10.0.0.1']],
        ]);

        $this->assertSame([$role, 'crew%41'], $settings->getRoles(PermissionsSettings::ACTION_GET_JWT));
        $this->assertSame(5, $settings->getJwtTtlForRoles([$role], 60));
        $this->assertSame(['10.0.0.1'], $settings->getIpListsForRoles([$role]));
    }
}
