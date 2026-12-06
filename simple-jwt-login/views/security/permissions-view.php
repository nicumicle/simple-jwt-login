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

// One suggestion list for every role picker. No user counts: count_users() takes seconds on large sites.
$roleOptions = [];
foreach ($roleNames as $roleSlug => $roleName) {
    $roleOptions[(string) $roleSlug] = translate_user_role($roleName);
}
natcasesort($roleOptions);
?>
<datalist id="sjl-role-options">
    <?php foreach ($roleOptions as $roleSlug => $roleLabel) { ?>
        <option value="<?php echo esc_attr((string) $roleSlug); ?>" data-name="<?php echo esc_attr($roleLabel); ?>"
            label="<?php echo esc_attr($roleLabel); ?>"
        ></option>
    <?php } ?>
</datalist>
<?php
foreach ($ruleCards as $ruleAction => $ruleCard) {
    include __DIR__ . '/permissions/role-rule-card.php';
}

$lifetimes    = $permissions->getTokenLifetimes();
$roleIps      = $permissions->getRoleIps();
$authSettings = $jwtSettings->getAuthenticationSettings();
?>
<div class="sjl-gen-card sjl-permission-card" id="sjl-permission-token-lifetime">
    <div class="sjl-gen-card-header">
        <span class="dashicons dashicons-clock"></span>
        <div>
            <h3 class="sjl-gen-card-title"><?php echo esc_html__('Token lifetime per role', 'simple-jwt-login'); ?></h3>
            <p class="sjl-gen-card-desc">
                <?php echo esc_html(sprintf(
                    /* translators: 1: global JWT lifetime in minutes, 2: global refresh token lifetime in minutes */
                    __('Minutes. Roles without a row, or an empty field, use the global lifetime (JWT: %1$d, refresh token: %2$d). A user with several roles gets the shortest lifetime of its roles. The JWT lifetime applies only to JWTs with the exp claim (Authentication > JWT Payload Configuration).', 'simple-jwt-login'),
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
            <div class="sjl-role-value-rows">
                <?php foreach ($lifetimes as $rowRole => $rowValue) {
                    $rowRole    = (string) $rowRole;
                    $rowLabel   = isset($roleNames[$rowRole]) ? translate_user_role($roleNames[$rowRole]) : $rowRole;
                    $rowSection = PermissionsSettings::TOKEN_LIFETIME;
                    include __DIR__ . '/permissions/role-value-row.php';
                } ?>
            </div>
            <div class="sjl-role-add">
                <input type="text" class="form-control sjl-role-add-input" autocomplete="off" list="sjl-role-options"
                    aria-label="<?php echo esc_attr__('Role to add', 'simple-jwt-login'); ?>"
                    placeholder="<?php echo esc_attr__('Search roles, or type a role name', 'simple-jwt-login'); ?>"
                />
                <button type="button" class="button sjl-role-add-button"
                    data-base="<?php echo esc_attr(PermissionsSettings::POST_PREFIX . PermissionsSettings::TOKEN_LIFETIME); ?>"
                ><span class="dashicons dashicons-plus-alt2"></span><?php echo esc_html__('Add role', 'simple-jwt-login'); ?></button>
            </div>
            <template class="sjl-role-value-template">
                <?php
                $rowRole    = null;
                $rowLabel   = '';
                $rowValue   = '';
                $rowSection = PermissionsSettings::TOKEN_LIFETIME;
                include __DIR__ . '/permissions/role-value-row.php';
                ?>
            </template>
        </div>
    </div>
</div>

<div class="sjl-gen-card sjl-permission-card" id="sjl-permission-role-ips">
    <div class="sjl-gen-card-header">
        <span class="dashicons dashicons-location"></span>
        <div>
            <h3 class="sjl-gen-card-title"><?php echo esc_html__('Allowed IPs per role', 'simple-jwt-login'); ?></h3>
            <p class="sjl-gen-card-desc">
                <?php echo esc_html__('Checked when getting a JWT and on auto-login, after the password. Same format as the other allowed IP fields: comma-separated, wildcards like 10.0.*.* allowed. Roles without a row have no limit. The client IP must be allowed by every role of the user that has a list; the global allowed IPs still apply.', 'simple-jwt-login'); ?>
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
            <div class="sjl-role-value-rows">
                <?php foreach ($roleIps as $rowRole => $rowValue) {
                    $rowRole    = (string) $rowRole;
                    $rowLabel   = isset($roleNames[$rowRole]) ? translate_user_role($roleNames[$rowRole]) : $rowRole;
                    $rowSection = PermissionsSettings::ROLE_IPS;
                    include __DIR__ . '/permissions/role-value-row.php';
                } ?>
            </div>
            <div class="sjl-role-add">
                <input type="text" class="form-control sjl-role-add-input" autocomplete="off" list="sjl-role-options"
                    aria-label="<?php echo esc_attr__('Role to add', 'simple-jwt-login'); ?>"
                    placeholder="<?php echo esc_attr__('Search roles, or type a role name', 'simple-jwt-login'); ?>"
                />
                <button type="button" class="button sjl-role-add-button"
                    data-base="<?php echo esc_attr(PermissionsSettings::POST_PREFIX . PermissionsSettings::ROLE_IPS); ?>"
                ><span class="dashicons dashicons-plus-alt2"></span><?php echo esc_html__('Add role', 'simple-jwt-login'); ?></button>
            </div>
            <template class="sjl-role-value-template">
                <?php
                $rowRole    = null;
                $rowLabel   = '';
                $rowValue   = '';
                $rowSection = PermissionsSettings::ROLE_IPS;
                include __DIR__ . '/permissions/role-value-row.php';
                ?>
            </template>
        </div>
    </div>
</div>
