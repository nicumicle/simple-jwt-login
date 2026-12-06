<?php

use SimpleJWTLogin\Modules\Settings\PermissionsSettings;

if (! defined('ABSPATH')) {
    /** @phpstan-ignore-next-line  */
    exit;
} // Exit if accessed directly
/**
 * One role row of "Token lifetime per role" or "Allowed IPs per role", rendered by permissions-view.php.
 * With $rowRole === null it is the <template> row: no names, scripts.js fills them in for the added role.
 *
 * @var string $rowSection PermissionsSettings::TOKEN_LIFETIME or PermissionsSettings::ROLE_IPS
 * @var string|null $rowRole role slug
 * @var string $rowLabel role display name
 * @var array<string, mixed>|string $rowValue saved lifetimes, or the saved IP list
 */

$rowBase = PermissionsSettings::POST_PREFIX . $rowSection . '[roles][' . (string) $rowRole . ']';
?>
<div class="sjl-role-value-row" title="<?php echo esc_attr((string) $rowRole); ?>">
    <span class="sjl-role-value-name"><?php echo esc_html($rowLabel); ?></span>
    <?php if ($rowSection === PermissionsSettings::TOKEN_LIFETIME) {
        foreach (['jwt_ttl' => __('JWT', 'simple-jwt-login'), 'refresh_ttl' => __('Refresh', 'simple-jwt-login')] as $ttlKey => $ttlLabel) { ?>
            <label class="sjl-role-value-field">
                <span><?php echo esc_html($ttlLabel); ?></span>
                <input type="number" min="1" max="<?php echo esc_attr((string) PermissionsSettings::MAX_LIFETIME_MINUTES); ?>" step="1"
                    class="form-control" data-field="[<?php echo esc_attr($ttlKey); ?>]"
                    name="<?php echo $rowRole === null ? '' : esc_attr($rowBase . '[' . $ttlKey . ']'); ?>"
                    value="<?php echo is_array($rowValue) && isset($rowValue[$ttlKey]) ? esc_attr((string) $rowValue[$ttlKey]) : ''; ?>"
                />
            </label>
        <?php }
    }
    if ($rowSection === PermissionsSettings::ROLE_IPS) { ?>
        <input type="text" class="form-control sjl-role-value-ips" data-field=""
            name="<?php echo $rowRole === null ? '' : esc_attr($rowBase); ?>"
            aria-label="<?php echo esc_attr__('Allowed IPs', 'simple-jwt-login'); ?>"
            value="<?php echo is_string($rowValue) ? esc_attr($rowValue) : ''; ?>"
            placeholder="<?php echo esc_attr__('for example: 10.0.0.1, 192.168.*.*', 'simple-jwt-login'); ?>"
        />
    <?php } ?>
    <button type="button" class="sjl-endpoint-remove" onclick="sjlRemoveRoleValueRow(this)"
        title="<?php echo esc_attr__('Remove', 'simple-jwt-login'); ?>"
    ><span class="dashicons dashicons-trash"></span></button>
</div>
