<?php

namespace SimpleJWTLogin\Modules\Settings;

use Exception;

class AuthenticationSettings extends BaseSettings implements SettingsInterface
{
    const JWT_PAYLOAD_PARAM_IAT = 'iat';
    const JWT_PAYLOAD_PARAM_EXP = 'exp';
    const JWT_PAYLOAD_PARAM_EMAIL = 'email';
    const JWT_PAYLOAD_PARAM_ID = 'id';
    const JWT_PAYLOAD_PARAM_SITE = 'site';
    const JWT_PAYLOAD_PARAM_USERNAME = 'username';
    const JWT_PAYLOAD_PARAM_ISS = 'iss';
    const JWT_PAYLOAD_PARAM_JTI = 'jti';

    const ROLE_RESTRICTION_MODE_ALLOW = 'allow';
    const ROLE_RESTRICTION_MODE_DENY = 'deny';
    const ROLE_MAX_LENGTH = 64;

    /**
     * @var string[]
     */
    public static $protectedPayloadKeys = array('iat', 'exp', 'email', 'id', 'site', 'username', 'iss', 'jti');

    /**
     * @var string[]
     */
    public static $protectedHeaderKeys  = array('typ', 'alg', 'kid');

    protected function getSectionKey()
    {
        return 'authorization';
    }

    protected function getFieldDefinitions()
    {
        return [
            [null, 'enabled',                null, 'allow_authentication',        self::SETTINGS_TYPE_STRING],
            [null, 'jwt_payload',            null, 'jwt_payload',                 self::SETTINGS_TYPE_ARRAY],
            [null, 'ttl',                    null, 'jwt_auth_ttl',                self::SETTINGS_TYPE_STRING],
            [null, 'refresh_ttl',            null, 'jwt_auth_refresh_ttl',        self::SETTINGS_TYPE_STRING],
            [null, 'ip_whitelist',           null, 'auth_ip',                     self::SETTINGS_TYPE_STRING],
            [null, 'auth_code',              null, 'auth_requires_auth_code',     self::SETTINGS_TYPE_BOL],
            [null, 'password_base64',        null, 'auth_password_base64',        self::SETTINGS_TYPE_BOL, false],
            [null, 'password_hash_enabled',  null, 'auth_password_hash_enabled',  self::SETTINGS_TYPE_BOL, false],
            [null, 'iss',                    null, 'jwt_auth_iss',                self::SETTINGS_TYPE_STRING],
            [null, 'aud',                    null, 'jwt_auth_aud',                self::SETTINGS_TYPE_STRING],
            [null, 'refresh_token_enabled',  null, 'allow_refresh_token',         self::SETTINGS_TYPE_STRING],
            [null, 'refresh_token_key',      null, 'refresh_token_key',           self::SETTINGS_TYPE_STRING],
            [null, 'validate_token_enabled', null, 'allow_validate_token',        self::SETTINGS_TYPE_STRING],
            [null, 'revoke_token_enabled',   null, 'allow_revoke_token',          self::SETTINGS_TYPE_STRING],
            [null, 'revoke_on_password_change', null, 'jwt_revoke_on_password_change', self::SETTINGS_TYPE_BOL],
            [null, 'refresh_auth_code',      null, 'refresh_requires_auth_code',  self::SETTINGS_TYPE_BOL],
            [null, 'validate_auth_code',     null, 'validate_requires_auth_code', self::SETTINGS_TYPE_BOL],
            [null, 'revoke_auth_code',       null, 'revoke_requires_auth_code',   self::SETTINGS_TYPE_BOL],
            ['custom_claims', 'payload', null, 'custom_claims_payload',           self::SETTINGS_TYPE_ARRAY],
            ['custom_claims', 'header',  null, 'custom_claims_header',            self::SETTINGS_TYPE_ARRAY],
            [null, 'role_restriction_enabled', null, 'auth_role_restriction_enabled', self::SETTINGS_TYPE_BOL],
            [null, 'role_restriction_mode',  null, 'auth_role_restriction_mode',  self::SETTINGS_TYPE_STRING],
            [null, 'roles',                  null, 'auth_roles',                  self::SETTINGS_TYPE_ARRAY],
            [null, 'block_no_role',          null, 'auth_block_no_role',          self::SETTINGS_TYPE_BOL],
        ];
    }

    /**
     * The checked roles and the "Other roles" text field are saved as one list.
     *
     * @return void
     */
    public function initSettingsFromPost()
    {
        parent::initSettingsFromPost();

        $otherRoles = isset($this->post['auth_other_roles']) && is_string($this->post['auth_other_roles'])
            ? explode(',', $this->wordPressData->sanitizeTextField($this->post['auth_other_roles']))
            : [];
        $this->settings['roles'] = self::normalizeRoles(array_merge((array) $this->settings['roles'], $otherRoles));
    }

    /**
     * Trimmed, non-empty, unique role strings.
     *
     * @param array $roles
     * @return string[]
     */
    private static function normalizeRoles(array $roles)
    {
        $result = [];
        foreach ($roles as $role) {
            if (!is_string($role) || trim($role) === '') {
                continue;
            }
            $result[] = trim($role);
        }

        return array_values(array_unique($result));
    }

    /**
     * WordPress accepts almost any role name (add_role), so only what breaks the
     * comma-separated "Other roles" field or HTML is refused.
     *
     * @param mixed $role
     * @return bool
     */
    private static function isValidRole($role)
    {
        if (!is_string($role)) {
            return false;
        }
        $role = trim($role);

        return $role !== ''
            && strlen($role) <= self::ROLE_MAX_LENGTH
            && preg_match('/[\x00-\x1F\x7F,<>"\']/', $role) !== 1;
    }

    /**
     * @throws Exception
     */
    public function validateSettings()
    {
        $this->validateCustomClaimKeys(
            'custom_claims_payload',
            self::$protectedPayloadKeys,
            SettingsErrors::ERR_AUTHENTICATION_CUSTOM_CLAIM_PROTECTED_PAYLOAD
        );
        $this->validateCustomClaimKeys(
            'custom_claims_header',
            self::$protectedHeaderKeys,
            SettingsErrors::ERR_AUTHENTICATION_CUSTOM_CLAIM_PROTECTED_HEADER
        );
        $this->validateRoleRestrictions();

        if (!isset($this->post['allow_authentication'])) {
            return;
        }

        if (empty($this->post['jwt_auth_iss'])) {
            throw new Exception(
                esc_html__(
                    'Authentication iss can not be empty.',
                    'simple-jwt-login'
                ),
                absint($this->settingsErrors->generateCode(
                    SettingsErrors::PREFIX_AUTHENTICATION,
                    SettingsErrors::ERR_AUTHENTICATION_EMPTY_ISS
                ))
            );
        }
        if ((int)$this->post['allow_authentication'] === 1
            && empty($this->post['jwt_payload'])
        ) {
            throw new Exception(
                esc_html__(
                    'Authentication payload data can not be empty. Please choose the ones you want to be added in the JWT.',
                    'simple-jwt-login'
                ),
                absint($this->settingsErrors->generateCode(
                    SettingsErrors::PREFIX_AUTHENTICATION,
                    SettingsErrors::ERR_AUTHENTICATION_EMPTY_PAYLOAD
                ))
            );
        }

        if (!isset($this->post['jwt_auth_ttl'])
            || empty((int)$this->post['jwt_auth_ttl'])
            || (int)$this->post['jwt_auth_ttl'] < 0
        ) {
            throw new Exception(
                esc_html__(
                    'Authentication JWT time to live should be greater than zero.',
                    'simple-jwt-login'
                ),
                absint($this->settingsErrors->generateCode(
                    SettingsErrors::PREFIX_AUTHENTICATION,
                    SettingsErrors::ERR_AUTHENTICATION_TTL
                ))
            );
        }

        if (isset($this->post['allow_refresh_token'])
            && (int)$this->post['allow_refresh_token'] === 1
        ) {
            if (!isset($this->post['jwt_auth_refresh_ttl'])
                || empty((int)$this->post['jwt_auth_refresh_ttl'])
                || (int)$this->post['jwt_auth_refresh_ttl'] < 0
            ) {
                throw new Exception(
                    esc_html__(
                        'JWT Refresh Window should be greater than zero.',
                        'simple-jwt-login'
                    ),
                    absint($this->settingsErrors->generateCode(
                        SettingsErrors::PREFIX_REFRESH_TOKEN,
                        SettingsErrors::ERR_AUTHENTICATION_REFRESH_TTL_ZERO
                    ))
                );
            }

            if (!isset($this->post['refresh_token_key'])
                || empty(trim($this->post['refresh_token_key']))
            ) {
                throw new Exception(
                    esc_html__('Refresh Token Secret Key is required.', 'simple-jwt-login'),
                    absint($this->settingsErrors->generateCode(
                        SettingsErrors::PREFIX_REFRESH_TOKEN,
                        SettingsErrors::ERR_AUTHENTICATION_REFRESH_TOKEN_KEY_REQUIRED
                    ))
                );
            }
        }
    }

    /**
     * @param string $postKey
     * @param array  $protectedKeys
     * @param int    $errorCode
     * @throws Exception
     */
    private function validateCustomClaimKeys($postKey, $protectedKeys, $errorCode)
    {
        if (!isset($this->post[$postKey]['key'])) {
            return;
        }
        foreach ($this->post[$postKey]['key'] as $claimKey) {
            if (empty(trim($claimKey))) {
                throw new Exception(
                    esc_html__('Custom claim key cannot be empty.', 'simple-jwt-login'),
                    absint($this->settingsErrors->generateCode(
                        SettingsErrors::PREFIX_AUTHENTICATION,
                        SettingsErrors::ERR_AUTHENTICATION_CUSTOM_CLAIM_EMPTY_KEY
                    ))
                );
            }
            if (in_array($claimKey, $protectedKeys, true)) {
                throw new Exception(
                    esc_html(
                        sprintf(
                            /* translators: %s: JWT claim key name */
                            __(
                                'Custom claim key "%s" is a reserved JWT claim and cannot be overwritten.',
                                'simple-jwt-login'
                            ),
                            $claimKey
                        )
                    ),
                    absint($this->settingsErrors->generateCode(
                        SettingsErrors::PREFIX_AUTHENTICATION,
                        $errorCode
                    ))
                );
            }
        }
    }

    /**
     * @throws Exception
     */
    private function validateRoleRestrictions()
    {
        if (isset($this->post['auth_role_restriction_mode'])
            && !in_array(
                $this->post['auth_role_restriction_mode'],
                [self::ROLE_RESTRICTION_MODE_ALLOW, self::ROLE_RESTRICTION_MODE_DENY],
                true
            )
        ) {
            throw new Exception(
                esc_html__('The role restriction mode must be "allow" or "deny".', 'simple-jwt-login'),
                absint($this->settingsErrors->generateCode(
                    SettingsErrors::PREFIX_AUTHENTICATION,
                    SettingsErrors::ERR_AUTHENTICATION_INVALID_ROLE_MODE
                ))
            );
        }

        $roles = isset($this->post['auth_roles']) ? $this->post['auth_roles'] : [];
        $roles = is_array($roles) ? $roles : [null];
        if (isset($this->post['auth_other_roles'])) {
            $otherRoles = $this->post['auth_other_roles'];
            $otherRoles = is_string($otherRoles) ? explode(',', $otherRoles) : [null];
            // Empty entries of the comma-separated field ("a, ,b") are just dropped.
            $roles = array_merge($roles, array_filter($otherRoles, function ($role) {
                return !is_string($role) || trim($role) !== '';
            }));
        }
        foreach ($roles as $role) {
            if (self::isValidRole($role)) {
                continue;
            }
            throw new Exception(
                esc_html(sprintf(
                    /* translators: %d: maximum length of a role name */
                    __('Role restrictions must be role names of at most %d characters, without commas, quotes or < >.', 'simple-jwt-login'),
                    self::ROLE_MAX_LENGTH
                )),
                absint($this->settingsErrors->generateCode(
                    SettingsErrors::PREFIX_AUTHENTICATION,
                    SettingsErrors::ERR_AUTHENTICATION_INVALID_ROLES
                ))
            );
        }
    }

    /**
     * Master switch: when off, every other role restriction setting is ignored.
     *
     * @return bool
     */
    public function isRoleRestrictionEnabled()
    {
        return !empty($this->settings['role_restriction_enabled']);
    }

    /**
     * "allow" = only the listed roles get a JWT, "deny" (default) = the listed roles do not.
     *
     * @return string
     */
    public function getRoleRestrictionMode()
    {
        return isset($this->settings['role_restriction_mode'])
            && $this->settings['role_restriction_mode'] === self::ROLE_RESTRICTION_MODE_ALLOW
            ? self::ROLE_RESTRICTION_MODE_ALLOW
            : self::ROLE_RESTRICTION_MODE_DENY;
    }

    /**
     * The roles the mode applies to (exact, case-sensitive role names).
     *
     * @return string[]
     */
    public function getRestrictedRoles()
    {
        return isset($this->settings['roles']) && is_array($this->settings['roles'])
            ? self::normalizeRoles($this->settings['roles'])
            : [];
    }

    /**
     * Whether users without a role on this site are refused a JWT.
     *
     * @return bool
     */
    public function isNoRoleBlocked()
    {
        return !empty($this->settings['block_no_role']);
    }

    /**
     * @return bool
     */
    public function isAuthenticationEnabled()
    {
        return !empty($this->settings['enabled']);
    }

    /**
     * @param string $name
     * @return bool
     */
    public function isPayloadDataEnabled($name)
    {
        // jti is on by default: only a saved payload list (admin form, or the v3 migration) can leave it out.
        if (!isset($this->settings['jwt_payload']) && $name === self::JWT_PAYLOAD_PARAM_JTI) {
            return true;
        }

        return !empty($this->settings['jwt_payload'])
            && in_array($name, $this->settings['jwt_payload'], true);
    }

    /**
     * @return string[]
     */
    public function getJwtPayloadParameters()
    {
        return [
            self::JWT_PAYLOAD_PARAM_IAT,
            self::JWT_PAYLOAD_PARAM_EXP,
            self::JWT_PAYLOAD_PARAM_EMAIL,
            self::JWT_PAYLOAD_PARAM_ID,
            self::JWT_PAYLOAD_PARAM_SITE,
            self::JWT_PAYLOAD_PARAM_USERNAME,
            self::JWT_PAYLOAD_PARAM_ISS,
            self::JWT_PAYLOAD_PARAM_JTI,
        ];
    }

    /**
     * @return int
     */
    public function getAuthJwtTtl()
    {
        return isset($this->settings['ttl'])
            ? (int)$this->settings['ttl']
            : 60;
    }

    /**
     * @return int
     */
    public function getAuthJwtRefreshTtl()
    {
        return isset($this->settings['refresh_ttl'])
            ? (int)$this->settings['refresh_ttl']
            : 20160;
    }

    /**
     * @return string
     */
    public function getAuthIss()
    {
        return isset($this->settings['iss'])
            ? (string)$this->settings['iss']
            : $this->wordPressData->getSiteUrl();
    }

    /**
     * Expected "aud" of the plugin's own JWTs; empty = no audience is issued or checked.
     *
     * @return string
     */
    public function getJwtAudience()
    {
        return isset($this->settings['aud']) ? trim((string) $this->settings['aud']) : '';
    }

    /**
     * Whether a password change deletes the user's refresh tokens and rejects the JWTs issued before it.
     * Off by default: it also rejects JWTs without an "iat" claim once the password changed.
     *
     * @return bool
     */
    public function isRevokeOnPasswordChangeEnabled()
    {
        return !empty($this->settings['revoke_on_password_change']);
    }

    /**
     * @return string
     */
    public function getAllowedIps()
    {
        return isset($this->settings['ip_whitelist'])
            ? (string) $this->settings['ip_whitelist']
            : '';
    }

    /**
     * @return bool
     */
    public function isAuthKeyRequired()
    {
        return isset($this->settings['auth_code'])
            ? (bool) $this->settings['auth_code']
            : false;
    }

    /**
     * @return bool
     */
    public function isAuthPasswordBase64Encoded()
    {
        return isset($this->settings['password_base64'])
            ? (bool) $this->settings['password_base64']
            : false;
    }

    /**
     * @return bool
     */
    public function isAuthPasswordHashAllowed()
    {
        return isset($this->settings['password_hash_enabled'])
            ? (bool) $this->settings['password_hash_enabled']
            : false;
    }

    /**
     * @return bool
     */
    public function isRefreshAuthKeyRequired()
    {
        return isset($this->settings['refresh_auth_code'])
            ? (bool) $this->settings['refresh_auth_code']
            : false;
    }

    /**
     * @return bool
     */
    public function isValidateAuthKeyRequired()
    {
        return isset($this->settings['validate_auth_code'])
            ? (bool) $this->settings['validate_auth_code']
            : false;
    }

    /**
     * @return bool
     */
    public function isRevokeAuthKeyRequired()
    {
        return isset($this->settings['revoke_auth_code'])
            ? (bool) $this->settings['revoke_auth_code']
            : false;
    }

    /**
     * @return bool
     */
    public function isRefreshTokenEnabled()
    {
        return !empty($this->settings['refresh_token_enabled']);
    }

    /**
     * @return string
     */
    public function getRefreshTokenKey()
    {
        return isset($this->settings['refresh_token_key'])
            ? $this->settings['refresh_token_key']
            : '';
    }

    /**
     * @return bool
     */
    public function isValidateTokenEnabled()
    {
        return !empty($this->settings['validate_token_enabled']);
    }

    /**
     * @return bool
     */
    public function isRevokeTokenEnabled()
    {
        return !empty($this->settings['revoke_token_enabled']);
    }

    /**
     * @return array
     */
    public function getCustomPayloadClaims()
    {
        return $this->extractCustomClaims('payload');
    }

    /**
     * @return array
     */
    public function getCustomHeaderClaims()
    {
        return $this->extractCustomClaims('header');
    }

    /**
     * @param string $type
     * @return array
     */
    private function extractCustomClaims($type)
    {
        $keys   = isset($this->settings['custom_claims'][$type]['key'])
            ? $this->settings['custom_claims'][$type]['key']
            : array();
        $values = isset($this->settings['custom_claims'][$type]['value'])
            ? $this->settings['custom_claims'][$type]['value']
            : array();

        $result = array();
        foreach ($keys as $i => $claimKey) {
            if (!empty(trim($claimKey))) {
                $result[$claimKey] = isset($values[$i]) ? $values[$i] : '';
            }
        }
        return $result;
    }
}
