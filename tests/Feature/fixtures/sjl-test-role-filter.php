<?php

/**
 * Plugin Name: Simple JWT Login - test role filter
 * Description: Feature test fixture copied to mu-plugins by the Security > Permissions tests. Overrides the
 *              simple_jwt_login_user_can filter with the X-Sjl-Test-Role-Filter header: "allow" or "deny",
 *              optionally ":<action>" to apply to that action only (for example "deny:autologin").
 *              Inert without the header.
 */

add_filter('simple_jwt_login_user_can', function ($allowed, $action) {
    $header = isset($_SERVER['HTTP_X_SJL_TEST_ROLE_FILTER']) ? (string) $_SERVER['HTTP_X_SJL_TEST_ROLE_FILTER'] : '';
    $parts  = explode(':', $header, 2);
    if (isset($parts[1]) && $parts[1] !== $action) {
        return $allowed;
    }
    if ($parts[0] === 'allow') {
        return true;
    }
    if ($parts[0] === 'deny') {
        return false;
    }

    return $allowed;
}, 10, 2);
