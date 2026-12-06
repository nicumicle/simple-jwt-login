<?php

namespace SimpleJWTLogin\Modules\Settings;

use Exception;

/**
 * Security > Permissions: what users can do, by role.
 *
 * - One rule per action: {enabled, mode: allow|deny, roles, block_no_role}.
 * - token_lifetime: JWT and refresh token lifetime per role (minutes).
 * - role_ips: allowed client IPs per role.
 */
class PermissionsSettings extends BaseSettings implements SettingsInterface
{
    const ACTION_GET_JWT        = 'get_jwt';
    const ACTION_AUTOLOGIN      = 'autologin';
    const ACTION_RESET_PASSWORD = 'reset_password';
    const ACTION_DELETE_USER    = 'delete_user';
    const ACTION_API_KEYS       = 'api_keys';
    const ACTION_OAUTH          = 'oauth';

    const MODE_ALLOW = 'allow';
    const MODE_DENY  = 'deny';

    const TOKEN_LIFETIME = 'token_lifetime';
    const ROLE_IPS       = 'role_ips';

    const ROLE_MAX_LENGTH = 64;

    /**
     * Longest per-role JWT or refresh token lifetime: one year.
     */
    const MAX_LIFETIME_MINUTES = 525600;

    /**
     * Form fields of a section are posted as permission_<section>[...].
     */
    const POST_PREFIX = 'permission_';

    protected function getSectionKey()
    {
        return 'permissions';
    }

    /**
     * @return string[]
     */
    public static function actions()
    {
        return [
            self::ACTION_GET_JWT,
            self::ACTION_AUTOLOGIN,
            self::ACTION_RESET_PASSWORD,
            self::ACTION_DELETE_USER,
            self::ACTION_API_KEYS,
            self::ACTION_OAUTH,
        ];
    }

    protected function getFieldDefinitions()
    {
        $fields = [];
        foreach (self::actions() as $action) {
            $postKey  = self::POST_PREFIX . $action;
            $fields[] = [$action, 'enabled', $postKey, 'enabled', self::SETTINGS_TYPE_BOL];
            $fields[] = [$action, 'mode', $postKey, 'mode', self::SETTINGS_TYPE_STRING, self::MODE_DENY];
            $fields[] = [$action, 'roles', $postKey, 'roles', self::SETTINGS_TYPE_ARRAY];
            $fields[] = [$action, 'block_no_role', $postKey, 'block_no_role', self::SETTINGS_TYPE_BOL];
        }
        $fields[] = [self::TOKEN_LIFETIME, 'enabled', self::POST_PREFIX . self::TOKEN_LIFETIME, 'enabled', self::SETTINGS_TYPE_BOL];
        $fields[] = [self::ROLE_IPS, 'enabled', self::POST_PREFIX . self::ROLE_IPS, 'enabled', self::SETTINGS_TYPE_BOL];

        return $fields;
    }

    /**
     * The checked roles and the "Other roles" field are saved as one list; the per-role
     * lifetimes and IP lists keep only the roles that have a value.
     *
     * @return void
     */
    public function initSettingsFromPost()
    {
        parent::initSettingsFromPost();

        // Role names are stored as validated (isValidRole), not sanitized: sanitize_text_field
        // can change a valid slug (e.g. "team%20a"), and the rule would then never match the role.
        foreach (self::actions() as $action) {
            $post       = $this->postSection($action);
            $checked    = isset($post['roles']) && is_array($post['roles']) ? $post['roles'] : [];
            $otherRoles = isset($post['other_roles']) && is_string($post['other_roles'])
                ? explode(',', $post['other_roles'])
                : [];
            $this->settings[$action]['roles'] = self::normalizeRoles(array_merge($checked, $otherRoles));
        }

        $lifetimes = [];
        foreach ($this->postRoles(self::TOKEN_LIFETIME) as $role => $values) {
            $lifetime = $this->lifetimeFromPost(is_array($values) ? $values : []);
            if (!empty($lifetime)) {
                $lifetimes[trim((string) $role)] = $lifetime;
            }
        }
        $this->settings[self::TOKEN_LIFETIME]['roles'] = $lifetimes;

        $roleIps = [];
        foreach ($this->postRoles(self::ROLE_IPS) as $role => $ipList) {
            $ipList = is_string($ipList) ? trim($this->wordPressData->sanitizeTextField($ipList)) : '';
            if ($ipList !== '') {
                $roleIps[trim((string) $role)] = $ipList;
            }
        }
        $this->settings[self::ROLE_IPS]['roles'] = $roleIps;
    }

    public function buildPostFromSettings()
    {
        $post = parent::buildPostFromSettings();
        foreach ([self::TOKEN_LIFETIME, self::ROLE_IPS] as $section) {
            $roles = isset($this->settings[$section]['roles']) && is_array($this->settings[$section]['roles'])
                ? $this->settings[$section]['roles']
                : [];
            $post[self::POST_PREFIX . $section]['roles'] = $roles;
        }

        return $post;
    }

    /**
     * @throws Exception
     */
    public function validateSettings()
    {
        foreach (self::actions() as $action) {
            $this->validateRule($this->postSection($action));
        }
        // The form posts a row for every registered role: only rows with a value are checked (and saved),
        // so a role name another plugin registered can never block saving the settings.
        // Numeric role names become integer array keys.
        foreach ($this->postRoles(self::TOKEN_LIFETIME) as $role => $values) {
            if (is_array($values) && self::isEmptyRow($values)) {
                continue;
            }
            $this->assertValidRoleKey($role);
            $this->validateLifetime(is_array($values) ? $values : [null]);
        }
        foreach ($this->postRoles(self::ROLE_IPS) as $role => $ipList) {
            if (is_string($ipList) && trim($ipList) === '') {
                continue;
            }
            $this->assertValidRoleKey($role);
            $this->validateIpList($ipList);
        }
    }

    /**
     * @param string $action
     * @return bool
     */
    public function isRuleEnabled($action)
    {
        return !empty($this->settings[$action]['enabled']);
    }

    /**
     * "allow" = only the listed roles may, "deny" (default) = the listed roles may not.
     *
     * @param string $action
     * @return string
     */
    public function getMode($action)
    {
        return isset($this->settings[$action]['mode']) && $this->settings[$action]['mode'] === self::MODE_ALLOW
            ? self::MODE_ALLOW
            : self::MODE_DENY;
    }

    /**
     * @param string $action
     * @return string[] exact, case-sensitive role names
     */
    public function getRoles($action)
    {
        return isset($this->settings[$action]['roles']) && is_array($this->settings[$action]['roles'])
            ? self::normalizeRoles($this->settings[$action]['roles'])
            : [];
    }

    /**
     * @param string $action
     * @return bool
     */
    public function isNoRoleBlocked($action)
    {
        return !empty($this->settings[$action]['block_no_role']);
    }

    /**
     * @return bool
     */
    public function isTokenLifetimeEnabled()
    {
        return !empty($this->settings[self::TOKEN_LIFETIME]['enabled']);
    }

    /**
     * @return array<string, array{jwt_ttl?: int, refresh_ttl?: int}>
     */
    public function getTokenLifetimes()
    {
        return $this->rolesMap(self::TOKEN_LIFETIME);
    }

    /**
     * JWT lifetime of a user: the shortest of its roles, a role without a value counts as the global one.
     *
     * @param string[] $userRoles
     * @param int      $globalMinutes
     * @return int minutes
     */
    public function getJwtTtlForRoles(array $userRoles, $globalMinutes)
    {
        return $this->lifetimeForRoles($userRoles, 'jwt_ttl', $globalMinutes);
    }

    /**
     * @param string[] $userRoles
     * @param int      $globalMinutes
     * @return int minutes
     */
    public function getRefreshTtlForRoles(array $userRoles, $globalMinutes)
    {
        return $this->lifetimeForRoles($userRoles, 'refresh_ttl', $globalMinutes);
    }

    /**
     * The longest JWT lifetime any user can get (a rotated signing key is kept that long).
     *
     * @param int $globalMinutes
     * @return int minutes
     */
    public function getLongestJwtTtl($globalMinutes)
    {
        $longest = (int) $globalMinutes;
        if (!$this->isTokenLifetimeEnabled()) {
            return $longest;
        }
        foreach ($this->getTokenLifetimes() as $lifetime) {
            if (isset($lifetime['jwt_ttl'])) {
                $longest = max($longest, (int) $lifetime['jwt_ttl']);
            }
        }

        return $longest;
    }

    /**
     * @return bool
     */
    public function isRoleIpsEnabled()
    {
        return !empty($this->settings[self::ROLE_IPS]['enabled']);
    }

    /**
     * @return array<string, string>
     */
    public function getRoleIps()
    {
        return $this->rolesMap(self::ROLE_IPS);
    }

    /**
     * The IP lists that apply to a user: one per role of the user that has a list.
     *
     * @param string[] $userRoles
     * @return string[]
     */
    public function getIpListsForRoles(array $userRoles)
    {
        if (!$this->isRoleIpsEnabled()) {
            return [];
        }
        $roleIps = $this->getRoleIps();
        $lists   = [];
        foreach ($userRoles as $role) {
            if (isset($roleIps[$role]) && trim($roleIps[$role]) !== '') {
                $lists[] = $roleIps[$role];
            }
        }

        return $lists;
    }

    /**
     * @param string[] $userRoles
     * @param string   $key jwt_ttl | refresh_ttl
     * @param int      $globalMinutes
     * @return int
     */
    private function lifetimeForRoles(array $userRoles, $key, $globalMinutes)
    {
        $globalMinutes = (int) $globalMinutes;
        if (!$this->isTokenLifetimeEnabled() || empty($userRoles)) {
            return $globalMinutes;
        }
        $lifetimes = $this->getTokenLifetimes();
        $shortest  = null;
        foreach ($userRoles as $role) {
            // A blank or zero override (stored as-is by an AI/API save) means "use the global lifetime".
            $minutes  = isset($lifetimes[$role][$key]) && (int) $lifetimes[$role][$key] > 0
                ? (int) $lifetimes[$role][$key]
                : $globalMinutes;
            $shortest = $shortest === null ? $minutes : min($shortest, $minutes);
        }

        return (int) $shortest;
    }

    /**
     * @param string $section
     * @return array
     */
    private function rolesMap($section)
    {
        return isset($this->settings[$section]['roles']) && is_array($this->settings[$section]['roles'])
            ? $this->settings[$section]['roles']
            : [];
    }

    /**
     * @param string $section
     * @return array
     */
    private function postSection($section)
    {
        $key = self::POST_PREFIX . $section;

        return isset($this->post[$key]) && is_array($this->post[$key]) ? $this->post[$key] : [];
    }

    /**
     * @param string $section
     * @return array
     */
    private function postRoles($section)
    {
        $post = $this->postSection($section);

        return isset($post['roles']) && is_array($post['roles']) ? $post['roles'] : [];
    }

    /**
     * @param array $values posted jwt_ttl / refresh_ttl, empty = global
     * @return array<string, int>
     */
    private function lifetimeFromPost(array $values)
    {
        $lifetime = [];
        foreach (['jwt_ttl', 'refresh_ttl'] as $key) {
            if (isset($values[$key]) && trim((string) $values[$key]) !== '') {
                $lifetime[$key] = (int) $values[$key];
            }
        }

        return $lifetime;
    }

    /**
     * @param array $post one action's posted rule
     * @throws Exception
     */
    private function validateRule(array $post)
    {
        if (isset($post['mode']) && !in_array($post['mode'], [self::MODE_ALLOW, self::MODE_DENY], true)) {
            throw new Exception(
                esc_html__('The permission mode must be "allow" or "deny".', 'simple-jwt-login'),
                absint($this->settingsErrors->generateCode(
                    SettingsErrors::PREFIX_PERMISSIONS,
                    SettingsErrors::ERR_PERMISSIONS_INVALID_ROLE_MODE
                ))
            );
        }

        $roles = isset($post['roles']) ? $post['roles'] : [];
        $roles = is_array($roles) ? $roles : [null];
        if (isset($post['other_roles'])) {
            $otherRoles = is_string($post['other_roles']) ? explode(',', $post['other_roles']) : [null];
            // Empty entries of the comma-separated field ("a, ,b") are just dropped.
            $roles = array_merge($roles, array_filter($otherRoles, function ($role) {
                return !is_string($role) || trim($role) !== '';
            }));
        }
        foreach ($roles as $role) {
            $this->assertValidRole($role);
        }
    }

    /**
     * A key of the lifetime or IP map is read as-is, so " editor " would never match the editor role.
     *
     * @param int|string $role
     * @throws Exception
     */
    private function assertValidRoleKey($role)
    {
        $role = (string) $role;
        if ($role !== trim($role)) {
            $this->assertValidRole(null);
        }
        $this->assertValidRole($role);
    }

    /**
     * @param mixed $role
     * @throws Exception
     */
    private function assertValidRole($role)
    {
        if (self::isValidRole($role) && $this->wordPressData->roleExists(trim($role))) {
            return;
        }
        if (self::isValidRole($role)) {
            throw new Exception(
                sprintf(
                    /* translators: %s: WordPress role name/slug that was not found. */
                    esc_html__('Role "%s" does not exist in WordPress.', 'simple-jwt-login'),
                    esc_html(trim($role))
                ),
                absint($this->settingsErrors->generateCode(
                    SettingsErrors::PREFIX_PERMISSIONS,
                    SettingsErrors::ERR_PERMISSIONS_INVALID_ROLES
                ))
            );
        }

        throw new Exception(
            esc_html(sprintf(
                /* translators: %d: maximum length of a role name */
                __('Permissions must use role names of at most %d characters, without leading or trailing spaces, commas, quotes, < > or [ ].', 'simple-jwt-login'),
                self::ROLE_MAX_LENGTH
            )),
            absint($this->settingsErrors->generateCode(
                SettingsErrors::PREFIX_PERMISSIONS,
                SettingsErrors::ERR_PERMISSIONS_INVALID_ROLES
            ))
        );
    }

    /**
     * @param array $values posted jwt_ttl / refresh_ttl of one role
     * @return bool true when every field is left empty
     */
    private static function isEmptyRow(array $values)
    {
        foreach ($values as $value) {
            if ($value !== null && (!is_scalar($value) || trim((string) $value) !== '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array $values
     * @throws Exception
     */
    private function validateLifetime(array $values)
    {
        foreach ($values as $key => $minutes) {
            $isEmpty = $minutes === null || (is_scalar($minutes) && trim((string) $minutes) === '');
            if (in_array($key, ['jwt_ttl', 'refresh_ttl'], true) && $isEmpty) {
                continue;
            }
            // Length check first: a long digit string would overflow (int).
            $digits = is_scalar($minutes) ? ltrim(trim((string) $minutes), '0') : '';
            if (in_array($key, ['jwt_ttl', 'refresh_ttl'], true)
                && ctype_digit($digits)
                && strlen($digits) <= strlen((string) self::MAX_LIFETIME_MINUTES)
                && (int) $digits <= self::MAX_LIFETIME_MINUTES
            ) {
                continue;
            }

            throw new Exception(
                esc_html(sprintf(
                    /* translators: %d: maximum lifetime in minutes */
                    __('Token lifetimes per role must be whole numbers of minutes from 1 to %d (one year).', 'simple-jwt-login'),
                    self::MAX_LIFETIME_MINUTES
                )),
                absint($this->settingsErrors->generateCode(
                    SettingsErrors::PREFIX_PERMISSIONS,
                    SettingsErrors::ERR_PERMISSIONS_INVALID_LIFETIME
                ))
            );
        }
    }

    /**
     * Same format as the other allowed IP fields: IP addresses, IPv4 with * wildcards, comma-separated.
     *
     * @param mixed $ipList
     * @throws Exception
     */
    private function validateIpList($ipList)
    {
        $entries = is_string($ipList) ? explode(',', $ipList) : [null];
        foreach ($entries as $entry) {
            if (is_string($entry) && (trim($entry) === '' || self::isValidIpEntry(trim($entry)))) {
                continue;
            }

            throw new Exception(
                esc_html__('Allowed IPs per role must be IP addresses separated by commas (wildcards like 10.0.*.* are allowed).', 'simple-jwt-login'),
                absint($this->settingsErrors->generateCode(
                    SettingsErrors::PREFIX_PERMISSIONS,
                    SettingsErrors::ERR_PERMISSIONS_INVALID_IP_LIST
                ))
            );
        }
    }

    /**
     * @param string $entry
     * @return bool
     */
    private static function isValidIpEntry($entry)
    {
        if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        $octet = '(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d|\*)';

        return preg_match('/^' . $octet . '(\.' . $octet . '){3}$/', $entry) === 1;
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
            // [ ] would break the bracketed field names of the lifetime and IP cards.
            && preg_match('/[\x00-\x1F\x7F,<>"\'\[\]]/', $role) !== 1;
    }
}
