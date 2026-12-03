<?php

use SimpleJWTLogin\Modules\Settings\PermissionsSettings;
use SimpleJWTLogin\Modules\Settings\SettingsErrors;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;

if (! defined('ABSPATH')) {
    /** @phpstan-ignore-next-line  */
    exit;
} // Exit if accessed directly
/**
 * Security > Permissions: what users can do, by role (stored in the permissions settings).
 *
 * @var SettingsErrors $settingsErrors
 * @var SimpleJWTLoginSettings $jwtSettings
 */

$permissions = $jwtSettings->getPermissionsSettings();
$roleNames   = $jwtSettings->getWordPressData()->getRoleNames();
$ruleCards   = [
    PermissionsSettings::ACTION_GET_JWT => [
        'title'       => __('Who can get a JWT', 'simple-jwt-login'),
        'icon'        => 'dashicons-groups',
        'help'        => __('Applies to /auth, /auth/refresh, two-factor verify and OAuth; registration still works, without a JWT. JWTs issued earlier keep working. To limit which endpoints a JWT can reach, use Protect Endpoints.', 'simple-jwt-login'),
        'protectLink' => true,
    ],
    PermissionsSettings::ACTION_AUTOLOGIN => [
        'title' => __('Who can use auto-login', 'simple-jwt-login'),
        'icon'  => 'dashicons-admin-users',
        'help'  => __('Refuses the WordPress session that /autologin starts from a JWT.', 'simple-jwt-login'),
    ],
    PermissionsSettings::ACTION_RESET_PASSWORD => [
        'title' => __('Whose password can be reset by API', 'simple-jwt-login'),
        'icon'  => 'dashicons-lock',
        'help'  => __('Checks the account being reset: sending a code answers like an unknown email, changing the password is refused.', 'simple-jwt-login'),
    ],
    PermissionsSettings::ACTION_DELETE_USER => [
        'title' => __('Who can be deleted by API', 'simple-jwt-login'),
        'icon'  => 'dashicons-trash',
        'help'  => __('A refused user is never deleted by the delete user endpoint.', 'simple-jwt-login'),
    ],
    PermissionsSettings::ACTION_API_KEYS => [
        'title' => __('Who can create personal API keys', 'simple-jwt-login'),
        'icon'  => 'dashicons-admin-network',
        'help'  => __('Hides the create form on the My API Keys page and refuses new keys. Existing keys keep working.', 'simple-jwt-login'),
    ],
    PermissionsSettings::ACTION_OAUTH => [
        'title' => __('Who can log in with OAuth', 'simple-jwt-login'),
        'icon'  => 'dashicons-share',
        'help'  => __('Applies to the login button and the OAuth token endpoint. A new user whose role would be refused is not created.', 'simple-jwt-login'),
    ],
];

foreach ($ruleCards as $ruleAction => $ruleCard) {
    include __DIR__ . '/permissions/role-rule-card.php';
}

$lifetimes    = $permissions->getTokenLifetimes();
$roleIps      = $permissions->getRoleIps();
$authSettings = $jwtSettings->getAuthenticationSettings();
// Saved values of roles that are not registered (any more) keep a row, so a save does not drop them.
$lifetimeRoles = $roleNames;
foreach (array_keys($lifetimes) as $savedRole) {
    $lifetimeRoles += [(string) $savedRole => (string) $savedRole];
}
$ipRoles = $roleNames;
foreach (array_keys($roleIps) as $savedRole) {
    $ipRoles += [(string) $savedRole => (string) $savedRole];
}
?>
<div class="sjl-gen-card sjl-permission-card" id="sjl-permission-token-lifetime">
    <div class="sjl-gen-card-header">
        <span class="dashicons dashicons-clock"></span>
        <div>
            <h3 class="sjl-gen-card-title"><?php echo esc_html__('Token lifetime per role', 'simple-jwt-login'); ?></h3>
            <p class="sjl-gen-card-desc">
                <?php echo esc_html(sprintf(
                    /* translators: 1: global JWT lifetime in minutes, 2: global refresh token lifetime in minutes */
                    __('Minutes. Empty uses the global lifetime (JWT: %1$d, refresh token: %2$d). A user with several roles gets the shortest lifetime of its roles.', 'simple-jwt-login'),
                    (int) $authSettings->getAuthJwtTtl(),
                    (int) $authSettings->getAuthJwtRefreshTtl()
                )); ?>
            </p>
        </div>
    </div>
    <div class="sjl-gen-card-body">
        <div class="sjl-gen-feature-toggle">
            <div class="sjl-gen-feature-toggle-check">
                <input type="hidden" name="permission_token_lifetime[enabled]" value="0" />
                <input type="checkbox" class="sjl-permission-toggle" value="1"
                    name="permission_token_lifetime[enabled]" id="permission_token_lifetime_enabled"
                    <?php echo $permissions->isTokenLifetimeEnabled() ? esc_html('checked="checked"') : ''; ?>
                />
            </div>
            <div class="sjl-gen-feature-toggle-text">
                <label for="permission_token_lifetime_enabled" class="sjl-gen-feature-label">
                    <?php echo esc_html__('Enable lifetimes per role', 'simple-jwt-login'); ?>
                </label>
                <p class="sjl-gen-feature-desc">
                    <?php echo esc_html__('When off, every user gets the global lifetimes.', 'simple-jwt-login'); ?>
                </p>
            </div>
        </div>
        <div class="sjl-role-restriction-fields sjl-permission-fields">
            <?php foreach ($lifetimeRoles as $roleSlug => $roleName) {
                $roleSlug  = (string) $roleSlug;
                $fieldName = 'permission_token_lifetime[roles][' . $roleSlug . ']';
                // Role names may hold spaces or dots: a hash keeps the ids unique and valid.
                $fieldId   = 'permission_token_lifetime_' . substr(md5($roleSlug), 0, 10);
                ?>
                <div class="sjl-role-value-row">
                    <span class="sjl-role-value-name" title="<?php echo esc_attr($roleSlug); ?>">
                        <?php echo esc_html(translate_user_role($roleName)); ?>
                    </span>
                    <label class="sjl-role-value-field" for="<?php echo esc_attr($fieldId); ?>_jwt">
                        <span><?php echo esc_html__('JWT', 'simple-jwt-login'); ?></span>
                        <input type="number" min="1" max="<?php echo esc_attr((string) PermissionsSettings::MAX_LIFETIME_MINUTES); ?>" step="1" class="form-control"
                            name="<?php echo esc_attr($fieldName); ?>[jwt_ttl]" id="<?php echo esc_attr($fieldId); ?>_jwt"
                            value="<?php echo isset($lifetimes[$roleSlug]['jwt_ttl']) ? esc_attr((string) $lifetimes[$roleSlug]['jwt_ttl']) : ''; ?>"
                        />
                    </label>
                    <label class="sjl-role-value-field" for="<?php echo esc_attr($fieldId); ?>_refresh">
                        <span><?php echo esc_html__('Refresh', 'simple-jwt-login'); ?></span>
                        <input type="number" min="1" max="<?php echo esc_attr((string) PermissionsSettings::MAX_LIFETIME_MINUTES); ?>" step="1" class="form-control"
                            name="<?php echo esc_attr($fieldName); ?>[refresh_ttl]" id="<?php echo esc_attr($fieldId); ?>_refresh"
                            value="<?php echo isset($lifetimes[$roleSlug]['refresh_ttl']) ? esc_attr((string) $lifetimes[$roleSlug]['refresh_ttl']) : ''; ?>"
                        />
                    </label>
                </div>
            <?php } ?>
        </div>
    </div>
</div>

<div class="sjl-gen-card sjl-permission-card" id="sjl-permission-role-ips">
    <div class="sjl-gen-card-header">
        <span class="dashicons dashicons-location"></span>
        <div>
            <h3 class="sjl-gen-card-title"><?php echo esc_html__('Allowed IPs per role', 'simple-jwt-login'); ?></h3>
            <p class="sjl-gen-card-desc">
                <?php echo esc_html__('Checked when getting a JWT and on auto-login, after the password. Same format as the other allowed IP fields: comma-separated, wildcards like 10.0.*.* allowed. Empty = no limit. The client IP must be allowed by every role of the user that has a list; the global allowed IPs still apply.', 'simple-jwt-login'); ?>
            </p>
        </div>
    </div>
    <div class="sjl-gen-card-body">
        <div class="sjl-gen-feature-toggle">
            <div class="sjl-gen-feature-toggle-check">
                <input type="hidden" name="permission_role_ips[enabled]" value="0" />
                <input type="checkbox" class="sjl-permission-toggle" value="1"
                    name="permission_role_ips[enabled]" id="permission_role_ips_enabled"
                    <?php echo $permissions->isRoleIpsEnabled() ? esc_html('checked="checked"') : ''; ?>
                />
            </div>
            <div class="sjl-gen-feature-toggle-text">
                <label for="permission_role_ips_enabled" class="sjl-gen-feature-label">
                    <?php echo esc_html__('Enable allowed IPs per role', 'simple-jwt-login'); ?>
                </label>
                <p class="sjl-gen-feature-desc">
                    <?php echo esc_html__('When off, the lists below are ignored.', 'simple-jwt-login'); ?>
                </p>
            </div>
        </div>
        <div class="sjl-role-restriction-fields sjl-permission-fields">
            <?php foreach ($ipRoles as $roleSlug => $roleName) {
                $roleSlug = (string) $roleSlug;
                $fieldId  = 'permission_role_ips_' . substr(md5($roleSlug), 0, 10);
                ?>
                <div class="sjl-role-value-row">
                    <label class="sjl-role-value-name" for="<?php echo esc_attr($fieldId); ?>" title="<?php echo esc_attr($roleSlug); ?>">
                        <?php echo esc_html(translate_user_role($roleName)); ?>
                    </label>
                    <input type="text" class="form-control sjl-role-value-ips"
                        name="<?php echo esc_attr('permission_role_ips[roles][' . $roleSlug . ']'); ?>"
                        id="<?php echo esc_attr($fieldId); ?>"
                        value="<?php echo isset($roleIps[$roleSlug]) ? esc_attr($roleIps[$roleSlug]) : ''; ?>"
                        placeholder="<?php echo esc_attr__('for example: 10.0.0.1, 192.168.*.*', 'simple-jwt-login'); ?>"
                    />
                </div>
            <?php } ?>
        </div>
    </div>
</div>
