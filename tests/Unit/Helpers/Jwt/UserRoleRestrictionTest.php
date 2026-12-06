<?php

namespace SimpleJwtLoginTests\Unit\Helpers\Jwt;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Helpers\Jwt\UserRoleRestriction;
use SimpleJWTLogin\Helpers\ServerHelper;
use SimpleJWTLogin\Modules\Settings\PermissionsSettings;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;
use stdClass;

class UserRoleRestrictionTest extends TestCase
{
    /**
     * An enabled rule, with optional overrides.
     *
     * @param string $mode
     * @param string[] $roles
     * @param array $overrides
     * @return array
     */
    private static function rule($mode, array $roles, array $overrides = []): array
    {
        return array_merge([
            'enabled'       => true,
            'mode'          => $mode,
            'roles'         => $roles,
            'block_no_role' => false,
        ], $overrides);
    }

    /**
     * [rule, user roles, filter result (null = hook off), allowed]
     */
    private static function rules(): array
    {
        $off        = ['enabled' => false];
        $noRole     = ['block_no_role' => true];
        $everything = self::rule('deny', ['disabled'], $off + $noRole);

        return [
            'defaults allow a user without role'      => [[], [], null, true],
            'defaults allow any role'                 => [[], ['subscriber'], null, true],
            'disabled ignores a denied role'          => [$everything, ['disabled'], null, true],
            'disabled ignores block no role'          => [$everything, [], null, true],
            'disabled ignores allow mode'             => [self::rule('allow', ['editor'], $off), ['author'], null, true],
            'deny: listed role'                       => [self::rule('deny', ['disabled']), ['disabled'], null, false],
            'deny: one of several roles listed'       => [self::rule('deny', ['disabled']), ['editor', 'disabled'], null, false],
            'deny: role not listed'                   => [self::rule('deny', ['disabled']), ['editor'], null, true],
            'deny: no role, flag off'                 => [self::rule('deny', ['disabled']), [], null, true],
            'deny: no role, flag on'                  => [self::rule('deny', ['disabled'], $noRole), [], null, false],
            'deny: empty list'                        => [self::rule('deny', []), ['editor'], null, true],
            'deny: match is case-sensitive'           => [self::rule('deny', ['Disabled']), ['disabled'], null, true],
            'allow: listed role'                      => [self::rule('allow', ['editor', 'author']), ['author'], null, true],
            'allow: role not listed'                  => [self::rule('allow', ['editor']), ['subscriber'], null, false],
            'allow: no role'                          => [self::rule('allow', ['editor']), [], null, false],
            'allow: empty list restricts nobody'      => [self::rule('allow', []), ['subscriber'], null, true],
            'allow: empty list, no role, flag on'     => [self::rule('allow', [], $noRole), [], null, false],
            'allow: role with spaces and capitals'    => [self::rule('allow', ['Shop Manager']), ['Shop Manager'], null, true],
            'unknown mode falls back to deny'         => [self::rule('other', ['editor']), ['editor'], null, false],
            'roles with non-sequential keys'          => [self::rule('allow', ['editor']), [3 => 'editor'], null, true],
            'deny: numeric role stored as an integer' => [self::rule('deny', ['123']), [123], null, false],
            'allow: numeric role stored as an integer' => [self::rule('allow', ['123']), [123], null, true],
            'deny: integer role does not match prefix' => [self::rule('deny', ['1234']), [123], null, true],
            'filter allows a denied role'             => [self::rule('deny', ['disabled']), ['disabled'], true, true],
            'filter denies an allowed role'           => [[], ['editor'], false, false],
            'filter runs when disabled, denies'       => [$everything, ['editor'], false, false],
            'filter non-true value is a deny'         => [[], ['editor'], 0, false],
            'filter truthy value is an allow'         => [self::rule('deny', [], $noRole), [], 1, true],
        ];
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    private static function actions(): array
    {
        return [
            PermissionsSettings::ACTION_GET_JWT        => [ErrorCodes::ERR_AUTHENTICATION_ROLE_NOT_ALLOWED, 'This user is not allowed to authenticate.'],
            PermissionsSettings::ACTION_AUTOLOGIN      => [ErrorCodes::ERR_AUTOLOGIN_ROLE_NOT_ALLOWED, 'This user is not allowed to auto-login.'],
            PermissionsSettings::ACTION_RESET_PASSWORD => [ErrorCodes::ERR_RESET_PASSWORD_ROLE_NOT_ALLOWED, 'This user is not allowed to change the password.'],
            PermissionsSettings::ACTION_DELETE_USER    => [ErrorCodes::ERR_DELETE_USER_ROLE_NOT_ALLOWED, 'This user can not be deleted.'],
            PermissionsSettings::ACTION_API_KEYS       => [ErrorCodes::ERR_API_KEYS_ROLE_NOT_ALLOWED, 'This user is not allowed to create API keys.'],
            PermissionsSettings::ACTION_OAUTH          => [ErrorCodes::ERR_OAUTH_ROLE_NOT_ALLOWED, 'This user is not allowed to log in with OAuth.'],
        ];
    }

    /**
     * Every rule scenario for every action.
     */
    public static function rulesProvider(): array
    {
        $data = [];
        foreach (self::actions() as $action => $error) {
            foreach (self::rules() as $name => $row) {
                $data[$action . ': ' . $name] = array_merge([$action], $row, $error);
            }
        }

        return $data;
    }

    /**
     * @param string $action
     * @param array  $rule
     * @param array  $userRoles
     * @param mixed  $filterResult null = hook not enabled
     * @param bool   $expectedAllowed
     * @param int    $expectedCode
     * @param string $expectedMessage
     */
    #[DataProvider('rulesProvider')]
    public function testRules(
        string $action,
        array $rule,
        array $userRoles,
        $filterResult,
        bool $expectedAllowed,
        int $expectedCode,
        string $expectedMessage
    ): void {
        $user = new stdClass();
        $wordPressData = $this->wordPressData([$action => $rule], $filterResult !== null, $userRoles);
        $wordPressData->method('applyFilters')->willReturnCallback(
            function ($hookName, $allowed, $filteredAction, $filteredUser) use ($filterResult, $user, $action) {
                $this->assertSame(SimpleJWTLoginHooks::HOOK_USER_CAN, $hookName);
                $this->assertIsBool($allowed);
                $this->assertSame($action, $filteredAction);
                $this->assertSame($user, $filteredUser);

                return $filterResult;
            }
        );
        $settings = new SimpleJWTLoginSettings($wordPressData);

        $this->assertSame($expectedAllowed, UserRoleRestriction::canPerform($settings, $wordPressData, $action, $user));

        $denied = null;
        try {
            UserRoleRestriction::assertCanPerform($settings, $wordPressData, $action, $user);
        } catch (Exception $exception) {
            $denied = $exception;
        }
        $this->assertSame($expectedAllowed, $denied === null);
        if ($denied !== null) {
            $this->assertSame($expectedCode, $denied->getCode());
            $this->assertSame($expectedMessage, $denied->getMessage());
        }
    }

    public function testOnlyTheRuleOfTheActionApplies(): void
    {
        $wordPressData = $this->wordPressData(
            [PermissionsSettings::ACTION_DELETE_USER => self::rule('deny', ['editor'])],
            false,
            ['editor']
        );
        $settings = new SimpleJWTLoginSettings($wordPressData);

        foreach (array_keys(self::actions()) as $action) {
            $this->assertSame(
                $action !== PermissionsSettings::ACTION_DELETE_USER,
                UserRoleRestriction::canPerform($settings, $wordPressData, $action, new stdClass()),
                $action
            );
        }
    }

    /**
     * @return array<string, array{array, array, bool}>
     */
    public static function filterVerdictProvider(): array
    {
        return [
            'disabled rule passes true'  => [self::rule('deny', ['disabled'], ['enabled' => false]), ['disabled'], true],
            'denied role passes false'   => [self::rule('deny', ['disabled']), ['disabled'], false],
            'allowed role passes true'   => [self::rule('allow', ['editor']), ['editor'], true],
        ];
    }

    #[DataProvider('filterVerdictProvider')]
    public function testFilterReceivesTheRoleVerdictAndTheAction(array $rule, array $userRoles, bool $verdict): void
    {
        $wordPressData = $this->wordPressDataMock([PermissionsSettings::ACTION_AUTOLOGIN => $rule], true, $userRoles);
        $wordPressData->expects($this->once())
            ->method('applyFilters')
            ->with(SimpleJWTLoginHooks::HOOK_USER_CAN, $verdict, PermissionsSettings::ACTION_AUTOLOGIN, $this->anything())
            ->willReturn(true);

        $this->assertTrue(UserRoleRestriction::canPerform(
            new SimpleJWTLoginSettings($wordPressData),
            $wordPressData,
            PermissionsSettings::ACTION_AUTOLOGIN,
            new stdClass()
        ));
    }

    /**
     * [rule, roles a new user would get, filter result, allowed]
     */
    public static function newUserProvider(): array
    {
        return [
            'defaults allow'              => [[], ['subscriber'], null, true],
            'role of the new user denied' => [self::rule('deny', ['subscriber']), ['subscriber'], null, false],
            'other role denied'           => [self::rule('deny', ['editor']), ['subscriber'], null, true],
            'filter refuses (null user)'  => [[], ['subscriber'], false, false],
        ];
    }

    #[DataProvider('newUserProvider')]
    public function testAssertRolesCanPerformForANewUser(array $rule, array $roles, $filterResult, bool $expectedAllowed): void
    {
        $wordPressData = $this->wordPressData([PermissionsSettings::ACTION_OAUTH => $rule], $filterResult !== null, []);
        $wordPressData->method('applyFilters')->willReturnCallback(function (...$args) use ($filterResult) {
            // [hook, allowed, action, user]
            $this->assertSame(PermissionsSettings::ACTION_OAUTH, $args[2]);
            $this->assertNull($args[3]);

            return $filterResult;
        });

        $denied = null;
        try {
            UserRoleRestriction::assertRolesCanPerform(
                new SimpleJWTLoginSettings($wordPressData),
                $wordPressData,
                PermissionsSettings::ACTION_OAUTH,
                $roles
            );
        } catch (Exception $exception) {
            $denied = $exception;
        }
        $this->assertSame($expectedAllowed, $denied === null);
        if ($denied !== null) {
            $this->assertSame(ErrorCodes::ERR_OAUTH_ROLE_NOT_ALLOWED, $denied->getCode());
        }
    }

    /**
     * [role_ips settings, user roles, client IP, allowed]
     */
    public static function ipProvider(): array
    {
        $lists = ['editor' => '10.0.0.1, 10.0.0.2', 'author' => '10.0.*.*', 'shop' => '192.168.1.1'];
        $enabled = ['enabled' => true, 'roles' => $lists];

        return [
            'defaults allow any IP'                 => [[], ['editor'], '8.8.8.8', true],
            'off ignores the lists'                 => [['enabled' => false, 'roles' => $lists], ['editor'], '8.8.8.8', true],
            'role without a list'                   => [$enabled,['subscriber'], '8.8.8.8', true],
            'no role'                               => [$enabled,[], '8.8.8.8', true],
            'IP in the list'                        => [$enabled,['editor'], '10.0.0.2', true],
            'IP not in the list'                    => [$enabled,['editor'], '10.0.0.3', false],
            'wildcard match'                        => [$enabled,['author'], '10.0.7.9', true],
            'wildcard no match'                     => [$enabled,['author'], '10.1.0.1', false],
            'every listed role must allow: both'    => [$enabled,['editor', 'author'], '10.0.0.1', true],
            'every listed role must allow: one'     => [$enabled,['editor', 'shop'], '10.0.0.1', false],
            'role without list does not loosen'     => [$enabled,['subscriber', 'shop'], '10.0.0.1', false],
            'unknown client IP is refused'          => [$enabled,['editor'], null, false],
        ];
    }

    #[DataProvider('ipProvider')]
    public function testAllowedIpsPerRole(array $roleIps, array $userRoles, ?string $clientIp, bool $expectedAllowed): void
    {
        $wordPressData = $this->wordPressData([PermissionsSettings::ROLE_IPS => $roleIps], false, $userRoles);
        $settings      = new SimpleJWTLoginSettings($wordPressData);
        $serverHelper  = new ServerHelper($clientIp === null ? [] : ['REMOTE_ADDR' => $clientIp]);

        $this->assertSame(
            $expectedAllowed,
            UserRoleRestriction::isIpAllowed($settings, $wordPressData, $serverHelper, new stdClass())
        );

        $denied = null;
        try {
            UserRoleRestriction::assertIpAllowed($settings, $wordPressData, $serverHelper, new stdClass());
        } catch (Exception $exception) {
            $denied = $exception;
        }
        $this->assertSame($expectedAllowed, $denied === null);
        if ($denied !== null) {
            $this->assertSame(ErrorCodes::ERR_ROLE_IP_NOT_ALLOWED, $denied->getCode());
        }
    }

    /**
     * @param array $permissions stored permissions section
     * @param bool $hookEnabled
     * @param array $userRoles
     * @return \PHPUnit\Framework\MockObject\Stub|WordPressDataInterface
     */
    private function wordPressData(array $permissions, bool $hookEnabled, array $userRoles)
    {
        return $this->configure($this->createStub(WordPressDataInterface::class), $permissions, $hookEnabled, $userRoles);
    }

    /**
     * wordPressData() as a mock, for tests that set expectations.
     *
     * @param array $permissions
     * @param bool $hookEnabled
     * @param array $userRoles
     * @return \PHPUnit\Framework\MockObject\MockObject|WordPressDataInterface
     */
    private function wordPressDataMock(array $permissions, bool $hookEnabled, array $userRoles)
    {
        return $this->configure($this->createMock(WordPressDataInterface::class), $permissions, $hookEnabled, $userRoles);
    }

    /**
     * @param \PHPUnit\Framework\MockObject\Stub $wordPressData
     * @param array $permissions
     * @param bool $hookEnabled
     * @param array $userRoles
     * @return mixed the same test double
     */
    private function configure($wordPressData, array $permissions, bool $hookEnabled, array $userRoles)
    {
        $wordPressData->method('getOptionFromDatabase')->willReturn(json_encode([
            '_schema_version' => 3,
            'permissions'     => $permissions,
            'hooks'           => ['enabled_hooks' => $hookEnabled ? [SimpleJWTLoginHooks::HOOK_USER_CAN] : []],
        ]));
        $wordPressData->method('getUserRoles')->willReturn($userRoles);

        return $wordPressData;
    }
}
