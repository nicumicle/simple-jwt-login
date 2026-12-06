<?php

namespace SimpleJWTLogin\Helpers\Jwt;

use Exception;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Helpers\ServerHelper;
use SimpleJWTLogin\Modules\Settings\PermissionsSettings;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository;
use WP_User;

/**
 * Security > Permissions: which roles may do an action, and from which IPs.
 * Checked when the action happens; JWTs issued earlier keep working.
 */
class UserRoleRestriction
{
    /**
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param Repository $wordPressData
     * @param string $action PermissionsSettings::ACTION_*
     * @param WP_User $user
     * @return void
     * @throws Exception When the user may not do the action.
     */
    public static function assertCanPerform(SimpleJWTLoginSettings $jwtSettings, Repository $wordPressData, $action, $user)
    {
        if (self::canPerform($jwtSettings, $wordPressData, $action, $user)) {
            return;
        }

        self::refuse($action);
    }

    /**
     * For a user that does not exist yet (OAuth sign-up): the roles it would get.
     *
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param Repository $wordPressData
     * @param string $action
     * @param string[] $roles
     * @return void
     * @throws Exception
     */
    public static function assertRolesCanPerform(SimpleJWTLoginSettings $jwtSettings, Repository $wordPressData, $action, array $roles)
    {
        if (self::applyFilter($jwtSettings, $wordPressData, $action, self::isAllowedByRoles($jwtSettings, $action, $roles), null)) {
            return;
        }

        self::refuse($action);
    }

    /**
     * The action's rule, then the simple_jwt_login_user_can filter (when enabled).
     *
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param Repository $wordPressData
     * @param string $action
     * @param WP_User $user
     * @return bool
     */
    public static function canPerform(SimpleJWTLoginSettings $jwtSettings, Repository $wordPressData, $action, $user)
    {
        $allowed = self::isAllowedByRoles($jwtSettings, $action, (array) $wordPressData->getUserRoles($user));

        return self::applyFilter($jwtSettings, $wordPressData, $action, $allowed, $user);
    }

    /**
     * Allowed IPs per role: the client IP must be in the list of every role of the user that has one.
     *
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param Repository $wordPressData
     * @param ServerHelper $serverHelper
     * @param WP_User $user
     * @return void
     * @throws Exception
     */
    public static function assertIpAllowed(
        SimpleJWTLoginSettings $jwtSettings,
        Repository $wordPressData,
        ServerHelper $serverHelper,
        $user
    ) {
        self::assertRolesIpAllowed($jwtSettings, $serverHelper, (array) $wordPressData->getUserRoles($user));
    }

    /**
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param ServerHelper $serverHelper
     * @param string[] $roles
     * @return void
     * @throws Exception
     */
    public static function assertRolesIpAllowed(SimpleJWTLoginSettings $jwtSettings, ServerHelper $serverHelper, array $roles)
    {
        if (self::isIpAllowedForRoles($jwtSettings, $serverHelper, $roles)) {
            return;
        }

        throw new Exception(
            esc_html(__('This user is not allowed to sign in from this IP address.', 'simple-jwt-login')),
            absint(ErrorCodes::ERR_ROLE_IP_NOT_ALLOWED)
        );
    }

    /**
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param Repository $wordPressData
     * @param ServerHelper $serverHelper
     * @param WP_User $user
     * @return bool
     */
    public static function isIpAllowed(
        SimpleJWTLoginSettings $jwtSettings,
        Repository $wordPressData,
        ServerHelper $serverHelper,
        $user
    ) {
        return self::isIpAllowedForRoles($jwtSettings, $serverHelper, (array) $wordPressData->getUserRoles($user));
    }

    /**
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param ServerHelper $serverHelper
     * @param string[] $roles
     * @return bool
     */
    private static function isIpAllowedForRoles(SimpleJWTLoginSettings $jwtSettings, ServerHelper $serverHelper, array $roles)
    {
        foreach ($jwtSettings->getPermissionsSettings()->getIpListsForRoles($roles) as $ipList) {
            if (!$serverHelper->isClientIpInList($ipList)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string $action
     * @return void
     * @throws Exception
     */
    private static function refuse($action)
    {
        list($message, $code) = self::errorFor($action);

        throw new Exception(esc_html($message), absint($code));
    }

    /**
     * @param string $action
     * @return array{0: string, 1: int}
     */
    private static function errorFor($action)
    {
        switch ($action) {
            case PermissionsSettings::ACTION_AUTOLOGIN:
                return [__('This user is not allowed to auto-login.', 'simple-jwt-login'), ErrorCodes::ERR_AUTOLOGIN_ROLE_NOT_ALLOWED];
            case PermissionsSettings::ACTION_RESET_PASSWORD:
                return [__('This user is not allowed to change the password.', 'simple-jwt-login'), ErrorCodes::ERR_RESET_PASSWORD_ROLE_NOT_ALLOWED];
            case PermissionsSettings::ACTION_DELETE_USER:
                return [__('This user can not be deleted.', 'simple-jwt-login'), ErrorCodes::ERR_DELETE_USER_ROLE_NOT_ALLOWED];
            case PermissionsSettings::ACTION_API_KEYS:
                return [__('This user is not allowed to create API keys.', 'simple-jwt-login'), ErrorCodes::ERR_API_KEYS_ROLE_NOT_ALLOWED];
            case PermissionsSettings::ACTION_OAUTH:
                return [__('This user is not allowed to log in with OAuth.', 'simple-jwt-login'), ErrorCodes::ERR_OAUTH_ROLE_NOT_ALLOWED];
            default:
                return [__('This user is not allowed to authenticate.', 'simple-jwt-login'), ErrorCodes::ERR_AUTHENTICATION_ROLE_NOT_ALLOWED];
        }
    }

    /**
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param Repository $wordPressData
     * @param string $action
     * @param bool $allowed
     * @param WP_User|null $user
     * @return bool
     */
    private static function applyFilter(SimpleJWTLoginSettings $jwtSettings, Repository $wordPressData, $action, $allowed, $user)
    {
        if (!$jwtSettings->getHooksSettings()->isHookEnabled(SimpleJWTLoginHooks::HOOK_USER_CAN)) {
            return $allowed;
        }

        return (bool) $wordPressData->applyFilters(SimpleJWTLoginHooks::HOOK_USER_CAN, $allowed, $action, $user);
    }

    /**
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param string $action
     * @param string[] $userRoles
     * @return bool
     */
    private static function isAllowedByRoles(SimpleJWTLoginSettings $jwtSettings, $action, array $userRoles)
    {
        $permissions = $jwtSettings->getPermissionsSettings();
        if (!$permissions->isRuleEnabled($action)) {
            return true;
        }
        if (empty($userRoles) && $permissions->isNoRoleBlocked($action)) {
            return false;
        }
        $roles = $permissions->getRoles($action);
        if (empty($roles)) {
            // An empty list restricts nobody, in both modes.
            return true;
        }
        $isListed = self::hasAnyRole($userRoles, $roles);

        return $permissions->getMode($action) === PermissionsSettings::MODE_ALLOW ? $isListed : !$isListed;
    }

    /**
     * Exact, case-sensitive match, as WordPress compares role names.
     *
     * @param array    $userRoles
     * @param string[] $roles
     * @return bool
     */
    private static function hasAnyRole(array $userRoles, array $roles)
    {
        foreach ($userRoles as $userRole) {
            // WordPress turns a numeric role name ("123") into an integer key.
            if (in_array((string) $userRole, $roles, true)) {
                return true;
            }
        }

        return false;
    }
}
