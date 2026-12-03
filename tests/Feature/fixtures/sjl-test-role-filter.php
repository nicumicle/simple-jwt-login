<?php

/**
 * Plugin Name: Simple JWT Login - test role filter
 * Description: Feature test fixture copied to mu-plugins by the role restriction tests. Overrides the
 *              simple_jwt_login_user_can_authenticate filter with the X-Sjl-Test-Role-Filter header
 *              ("allow" or "deny"). Inert without the header.
 */

add_filter('simple_jwt_login_user_can_authenticate', function ($allowed) {
    $verdict = isset($_SERVER['HTTP_X_SJL_TEST_ROLE_FILTER']) ? $_SERVER['HTTP_X_SJL_TEST_ROLE_FILTER'] : '';
    if ($verdict === 'allow') {
        return true;
    }
    if ($verdict === 'deny') {
        return false;
    }

    return $allowed;
});
