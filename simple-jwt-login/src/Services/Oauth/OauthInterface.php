<?php

namespace SimpleJWTLogin\Services\Oauth;

use SimpleJWTLogin\Helpers\ServerHelper;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;

interface OauthInterface
{
    /**
     * @param array $request
     * @param string $requestMethod
     * @param SimpleJWTLoginSettings $settings
     * @param WordPressDataInterface $wordPressData
     */
    public function __construct($request, $requestMethod, SimpleJWTLoginSettings $settings, WordPressDataInterface $wordPressData);

    /**
     * Request cookies (the browser flow reads its OAuth state cookie from them).
     *
     * @param array|null $cookies
     * @return $this
     */
    public function withCookies($cookies);

    /**
     * The request's server data (client IP for the allowed IPs per role).
     *
     * @param ServerHelper $serverHelper
     * @return $this
     */
    public function withServerHelper(ServerHelper $serverHelper);

    public function validate();
    /**
     * @return array
     */
    public function call();
}
