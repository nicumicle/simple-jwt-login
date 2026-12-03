<?php

namespace SimpleJWTLogin\Helpers\Jwt;

use Exception;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Modules\Settings\AuthenticationSettings;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository;
use WP_User;

/**
 * Role restrictions of the Authentication settings: which users may get a new JWT.
 * Only checked when a JWT is issued; JWTs issued earlier keep working.
 */
class UserRoleRestriction
{
    /**
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param Repository $wordPressData
     * @param WP_User $user
     * @return void
     * @throws Exception When the user may not get a JWT.
     */
    public static function assertCanAuthenticate(SimpleJWTLoginSettings $jwtSettings, Repository $wordPressData, $user)
    {
        if (self::canAuthenticate($jwtSettings, $wordPressData, $user)) {
            return;
        }

        throw new Exception(
            esc_html(__('This user is not allowed to authenticate.', 'simple-jwt-login')),
            absint(ErrorCodes::ERR_AUTHENTICATION_ROLE_NOT_ALLOWED)
        );
    }

    /**
     * Role restrictions, then the simple_jwt_login_user_can_authenticate filter (when enabled).
     *
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param Repository $wordPressData
     * @param WP_User $user
     * @return bool
     */
    public static function canAuthenticate(SimpleJWTLoginSettings $jwtSettings, Repository $wordPressData, $user)
    {
        $allowed = self::isAllowedByRoles($jwtSettings, (array) $wordPressData->getUserRoles($user));
        if (!$jwtSettings->getHooksSettings()->isHookEnabled(SimpleJWTLoginHooks::HOOK_USER_CAN_AUTHENTICATE)) {
            return $allowed;
        }

        return (bool) $wordPressData->applyFilters(SimpleJWTLoginHooks::HOOK_USER_CAN_AUTHENTICATE, $allowed, $user);
    }

    /**
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param string[] $userRoles
     * @return bool
     */
    private static function isAllowedByRoles(SimpleJWTLoginSettings $jwtSettings, array $userRoles)
    {
        $authSettings = $jwtSettings->getAuthenticationSettings();
        if (!$authSettings->isRoleRestrictionEnabled()) {
            return true;
        }
        if (empty($userRoles) && $authSettings->isNoRoleBlocked()) {
            return false;
        }
        $roles = $authSettings->getRestrictedRoles();
        if (empty($roles)) {
            // An empty list restricts nobody, in both modes.
            return true;
        }
        $isListed = self::hasAnyRole($userRoles, $roles);

        return $authSettings->getRoleRestrictionMode() === AuthenticationSettings::ROLE_RESTRICTION_MODE_ALLOW
            ? $isListed
            : !$isListed;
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
            if (in_array($userRole, $roles, true)) {
                return true;
            }
        }

        return false;
    }
}
