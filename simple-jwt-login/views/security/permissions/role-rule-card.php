<?php

use SimpleJWTLogin\Modules\Settings\PermissionsSettings;
use SimpleJWTLogin\Modules\Settings\SettingsErrors;

if (! defined('ABSPATH')) {
    /** @phpstan-ignore-next-line  */
    exit;
} // Exit if accessed directly
/**
 * One Security > Permissions rule card, rendered once per action by permissions-view.php.
 *
 * @var PermissionsSettings $permissions
 * @var array<string, string> $roleNames registered roles (slug => name)
 * @var string $ruleAction PermissionsSettings::ACTION_*
 * @var array{title: string, help: string, icon: string, protectLink?: bool} $ruleCard
 */

$ruleId    = 'permission_' . $ruleAction;
$ruleRoles = $permissions->getRoles($ruleAction);
$ruleModes = [
    PermissionsSettings::MODE_DENY  => __('Deny selected roles', 'simple-jwt-login'),
    PermissionsSettings::MODE_ALLOW => __('Allow only selected roles', 'simple-jwt-login'),
];
?>
<div class="sjl-gen-card sjl-permission-card" id="sjl-permission-<?php echo esc_attr($ruleAction); ?>">
    <div class="sjl-gen-card-header">
        <span class="dashicons <?php echo esc_attr($ruleCard['icon']); ?>"></span>
        <div>
            <h3 class="sjl-gen-card-title"><?php echo esc_html($ruleCard['title']); ?></h3>
            <p class="sjl-gen-card-desc">
                <?php echo esc_html($ruleCard['help']); ?>
                <?php if (!empty($ruleCard['protectLink'])) { ?>
                    <a href="#simple-jwt-login-tab-protect-endpoints"
                       data-sjl-tab="<?php echo esc_attr((string) SettingsErrors::PREFIX_PROTECT_ENDPOINTS); ?>"
                    ><?php echo esc_html__('Open Protect Endpoints', 'simple-jwt-login'); ?></a>
                <?php } ?>
            </p>
        </div>
    </div>
    <div class="sjl-gen-card-body">
        <div class="sjl-gen-feature-toggle">
            <div class="sjl-gen-feature-toggle-check">
                <input type="hidden" name="<?php echo esc_attr($ruleId); ?>[enabled]" value="0" />
                <input type="checkbox" class="sjl-permission-toggle" value="1"
                    name="<?php echo esc_attr($ruleId); ?>[enabled]"
                    id="<?php echo esc_attr($ruleId); ?>_enabled"
                    <?php echo $permissions->isRuleEnabled($ruleAction) ? esc_html('checked="checked"') : ''; ?>
                />
            </div>
            <div class="sjl-gen-feature-toggle-text">
                <label for="<?php echo esc_attr($ruleId); ?>_enabled" class="sjl-gen-feature-label">
                    <?php echo esc_html__('Enable this rule', 'simple-jwt-login'); ?>
                </label>
                <p class="sjl-gen-feature-desc">
                    <?php echo esc_html__('When off, the settings below are ignored.', 'simple-jwt-login'); ?>
                </p>
            </div>
        </div>

        <div class="sjl-role-restriction-fields sjl-permission-fields">
            <div class="sjl-role-restriction">
                <label class="sjl-gen-feature-label" for="<?php echo esc_attr($ruleId); ?>_mode">
                    <?php echo esc_html__('Mode', 'simple-jwt-login'); ?>
                </label>
                <select class="form-control sjl-role-mode-select"
                    name="<?php echo esc_attr($ruleId); ?>[mode]"
                    id="<?php echo esc_attr($ruleId); ?>_mode"
                >
                    <?php foreach ($ruleModes as $modeValue => $modeLabel) { ?>
                        <option value="<?php echo esc_attr($modeValue); ?>"
                            <?php echo $permissions->getMode($ruleAction) === $modeValue ? 'selected' : ''; ?>
                        ><?php echo esc_html($modeLabel); ?></option>
                    <?php } ?>
                </select>
                <p class="sjl-gen-feature-desc">
                    <?php echo esc_html__('With no role selected, nobody is restricted, in both modes.', 'simple-jwt-login'); ?>
                </p>
            </div>

            <div class="sjl-role-restriction">
                <label class="sjl-gen-feature-label" for="<?php echo esc_attr($ruleId); ?>_role_search">
                    <?php echo esc_html__('Roles', 'simple-jwt-login'); ?>
                </label>
                <div class="sjl-role-picker" data-name="<?php echo esc_attr($ruleId); ?>[roles][]"
                    data-remove-label="<?php
                        /* translators: %s: role name */
                        echo esc_attr__('Remove %s', 'simple-jwt-login');
                    ?>"
                >
                    <div class="sjl-role-chips">
                        <?php foreach ($ruleRoles as $roleSlug) {
                            $roleSlug = (string) $roleSlug;
                            $chipName = isset($roleNames[$roleSlug]) ? translate_user_role($roleNames[$roleSlug]) : $roleSlug;
                            ?>
                            <span class="sjl-role-chip<?php echo isset($roleNames[$roleSlug]) ? '' : ' is-unregistered'; ?>" title="<?php echo esc_attr($roleSlug); ?>">
                                <span class="sjl-role-chip-name"><?php echo esc_html($chipName); ?></span>
                                <input type="hidden" name="<?php echo esc_attr($ruleId); ?>[roles][]" value="<?php echo esc_attr($roleSlug); ?>" />
                                <button type="button" class="sjl-role-chip-remove"
                                    aria-label="<?php echo esc_attr(sprintf(
                                        /* translators: %s: role name */
                                        __('Remove %s', 'simple-jwt-login'),
                                        $chipName
                                    )); ?>"
                                ><span class="dashicons dashicons-no-alt"></span></button>
                            </span>
                        <?php } ?>
                    </div>
                    <input type="text" class="form-control sjl-role-picker-input" autocomplete="off"
                        id="<?php echo esc_attr($ruleId); ?>_role_search" list="sjl-role-options"
                        placeholder="<?php echo esc_attr__('Search roles, or type a role name and press Enter', 'simple-jwt-login'); ?>"
                    />
                </div>
                <p class="sjl-gen-feature-desc">
                    <?php echo esc_html__('Roles not registered on this site can be typed too. Names are matched exactly (case-sensitive).', 'simple-jwt-login'); ?>
                </p>
            </div>

            <div class="sjl-gen-feature-toggle">
                <div class="sjl-gen-feature-toggle-check">
                    <input type="hidden" name="<?php echo esc_attr($ruleId); ?>[block_no_role]" value="0" />
                    <input type="checkbox" value="1"
                        name="<?php echo esc_attr($ruleId); ?>[block_no_role]"
                        id="<?php echo esc_attr($ruleId); ?>_block_no_role"
                        <?php echo $permissions->isNoRoleBlocked($ruleAction) ? esc_html('checked="checked"') : ''; ?>
                    />
                </div>
                <div class="sjl-gen-feature-toggle-text">
                    <label for="<?php echo esc_attr($ruleId); ?>_block_no_role" class="sjl-gen-feature-label">
                        <?php echo esc_html__('Block users with no role', 'simple-jwt-login'); ?>
                    </label>
                    <p class="sjl-gen-feature-desc">
                        <?php echo esc_html__('Users with "No role for this site" are always refused. On multisite this means no role on this site, even with roles on other sites.', 'simple-jwt-login'); ?>
                    </p>
                </div>
            </div>
        </div>
    </div>
</div>
