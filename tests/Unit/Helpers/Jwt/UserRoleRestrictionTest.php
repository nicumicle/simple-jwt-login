<?php

namespace SimpleJwtLoginTests\Unit\Helpers\Jwt;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Helpers\Jwt\UserRoleRestriction;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;
use stdClass;

class UserRoleRestrictionTest extends TestCase
{
    /**
     * Enabled restriction settings, with optional overrides.
     *
     * @param string $mode
     * @param string[] $roles
     * @param array $overrides
     * @return array
     */
    private static function restriction($mode, array $roles, array $overrides = []): array
    {
        return array_merge([
            'role_restriction_enabled' => true,
            'role_restriction_mode'    => $mode,
            'roles'                    => $roles,
            'block_no_role'            => false,
        ], $overrides);
    }

    /**
     * [settings, user roles, filter result (null = hook off), allowed]
     */
    public static function rulesProvider(): array
    {
        $off        = ['role_restriction_enabled' => false];
        $noRole     = ['block_no_role' => true];
        $everything = self::restriction('deny', ['disabled'], $off + $noRole);

        return [
            'defaults allow a user without role'      => [[], [], null, true],
            'defaults allow any role'                 => [[], ['subscriber'], null, true],
            'disabled ignores a denied role'          => [$everything, ['disabled'], null, true],
            'disabled ignores block no role'          => [$everything, [], null, true],
            'disabled ignores allow mode'             => [self::restriction('allow', ['editor'], $off), ['author'], null, true],
            'deny: listed role'                       => [self::restriction('deny', ['disabled']), ['disabled'], null, false],
            'deny: one of several roles listed'       => [self::restriction('deny', ['disabled']), ['editor', 'disabled'], null, false],
            'deny: role not listed'                   => [self::restriction('deny', ['disabled']), ['editor'], null, true],
            'deny: no role, flag off'                 => [self::restriction('deny', ['disabled']), [], null, true],
            'deny: no role, flag on'                  => [self::restriction('deny', ['disabled'], $noRole), [], null, false],
            'deny: empty list'                        => [self::restriction('deny', []), ['editor'], null, true],
            'deny: match is case-sensitive'           => [self::restriction('deny', ['Disabled']), ['disabled'], null, true],
            'allow: listed role'                      => [self::restriction('allow', ['editor', 'author']), ['author'], null, true],
            'allow: role not listed'                  => [self::restriction('allow', ['editor']), ['subscriber'], null, false],
            'allow: no role'                          => [self::restriction('allow', ['editor']), [], null, false],
            'allow: empty list restricts nobody'      => [self::restriction('allow', []), ['subscriber'], null, true],
            'allow: empty list, no role, flag on'     => [self::restriction('allow', [], $noRole), [], null, false],
            'allow: role with spaces and capitals'    => [self::restriction('allow', ['Shop Manager']), ['Shop Manager'], null, true],
            'unknown mode falls back to deny'         => [self::restriction('other', ['editor']), ['editor'], null, false],
            'roles with non-sequential keys'          => [self::restriction('allow', ['editor']), [3 => 'editor'], null, true],
            'filter allows a denied role'             => [self::restriction('deny', ['disabled']), ['disabled'], true, true],
            'filter denies an allowed role'           => [[], ['editor'], false, false],
            'filter runs when disabled, denies'       => [$everything, ['editor'], false, false],
            'filter non-true value is a deny'         => [[], ['editor'], 0, false],
            'filter truthy value is an allow'         => [self::restriction('deny', [], $noRole), [], 1, true],
        ];
    }

    /**
     * @param array $authSettings
     * @param array $userRoles
     * @param mixed $filterResult null = hook not enabled
     * @param bool  $expectedAllowed
     */
    #[DataProvider('rulesProvider')]
    public function testRules(array $authSettings, array $userRoles, $filterResult, bool $expectedAllowed): void
    {
        $user = new stdClass();
        $wordPressData = $this->createStub(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(json_encode([
            '_schema_version' => 2,
            'authorization'   => $authSettings,
            'hooks'           => [
                'enabled_hooks' => $filterResult === null ? [] : [SimpleJWTLoginHooks::HOOK_USER_CAN_AUTHENTICATE],
            ],
        ]));
        $wordPressData->method('getUserRoles')->willReturn($userRoles);
        $wordPressData->method('applyFilters')->willReturnCallback(
            function ($hookName, $allowed, $filteredUser) use ($filterResult, $user) {
                $this->assertSame(SimpleJWTLoginHooks::HOOK_USER_CAN_AUTHENTICATE, $hookName);
                $this->assertIsBool($allowed);
                $this->assertSame($user, $filteredUser);

                return $filterResult;
            }
        );
        $settings = new SimpleJWTLoginSettings($wordPressData);

        $this->assertSame($expectedAllowed, UserRoleRestriction::canAuthenticate($settings, $wordPressData, $user));

        $denied = null;
        try {
            UserRoleRestriction::assertCanAuthenticate($settings, $wordPressData, $user);
        } catch (Exception $exception) {
            $denied = $exception;
        }
        $this->assertSame($expectedAllowed, $denied === null);
        if ($denied !== null) {
            $this->assertSame(ErrorCodes::ERR_AUTHENTICATION_ROLE_NOT_ALLOWED, $denied->getCode());
            $this->assertSame('This user is not allowed to authenticate.', $denied->getMessage());
        }
    }

    /**
     * @return array<string, array{array, array, bool}>
     */
    public static function filterVerdictProvider(): array
    {
        return [
            'disabled restrictions pass true'  => [
                self::restriction('deny', ['disabled'], ['role_restriction_enabled' => false]),
                ['disabled'],
                true,
            ],
            'denied role passes false'         => [self::restriction('deny', ['disabled']), ['disabled'], false],
            'allowed role passes true'         => [self::restriction('allow', ['editor']), ['editor'], true],
        ];
    }

    #[DataProvider('filterVerdictProvider')]
    public function testFilterReceivesTheRoleVerdict(array $authSettings, array $userRoles, bool $verdict): void
    {
        $wordPressData = $this->createMock(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(json_encode([
            '_schema_version' => 2,
            'authorization'   => $authSettings,
            'hooks'           => ['enabled_hooks' => [SimpleJWTLoginHooks::HOOK_USER_CAN_AUTHENTICATE]],
        ]));
        $wordPressData->method('getUserRoles')->willReturn($userRoles);
        $wordPressData->expects($this->once())
            ->method('applyFilters')
            ->with(SimpleJWTLoginHooks::HOOK_USER_CAN_AUTHENTICATE, $verdict, $this->anything())
            ->willReturn(true);

        $this->assertTrue(
            UserRoleRestriction::canAuthenticate(new SimpleJWTLoginSettings($wordPressData), $wordPressData, new stdClass())
        );
    }
}
