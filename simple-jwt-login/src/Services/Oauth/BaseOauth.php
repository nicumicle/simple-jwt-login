<?php

namespace SimpleJWTLogin\Services\Oauth;

use SimpleJWTLogin\Helpers\ServerHelper;
use SimpleJWTLogin\Modules\Jwt\JwtInterface;
use SimpleJWTLogin\Modules\Jwt\JwtWrapper;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;
use SimpleJWTLogin\Services\Integrations\TwoFactor\TwoFactorBridge;

class BaseOauth
{
    /**
     * @var string
     */
    protected $requestMethod;

    /**
     * @var array
     */
    protected $request = [];

    /**
     * @var array
     */
    protected $cookies = [];

    /**
     * @var WordPressDataInterface
     */
    protected $wordPressData;

    /**
     * @var SimpleJWTLoginSettings
     */
    protected $settings;

    /**
     * @var JwtInterface|null
     */
    protected $jwtWrapper;

    /**
     * @var TwoFactorBridge|null
     */
    protected $twoFactorBridge;

    /**
     * @var ServerHelper|null
     */
    protected $serverHelper;

    /**
     * @return JwtInterface
     */
    protected function getJwtWrapper()
    {
        if ($this->jwtWrapper === null) {
            $this->jwtWrapper = new JwtWrapper();
        }

        return $this->jwtWrapper;
    }

    /**
     * @param TwoFactorBridge $bridge
     * @return $this
     */
    public function withTwoFactorBridge(TwoFactorBridge $bridge)
    {
        $this->twoFactorBridge = $bridge;
        return $this;
    }

    /**
     * @param array|null $cookies
     * @return $this
     */
    public function withCookies($cookies)
    {
        $this->cookies = is_array($cookies) ? $cookies : [];
        return $this;
    }

    /**
     * @param ServerHelper $serverHelper
     * @return $this
     */
    public function withServerHelper(ServerHelper $serverHelper)
    {
        $this->serverHelper = $serverHelper;
        return $this;
    }

    /**
     * Without the request's server data the client IP is unknown, so allowed IPs per role refuse it.
     *
     * @return ServerHelper
     */
    protected function getServerHelper()
    {
        if ($this->serverHelper === null) {
            $this->serverHelper = new ServerHelper([]);
        }

        return $this->serverHelper;
    }

    /**
     * @return TwoFactorBridge
     */
    protected function getTwoFactorBridge()
    {
        if ($this->twoFactorBridge === null) {
            $this->twoFactorBridge = new TwoFactorBridge();
        }
        return $this->twoFactorBridge;
    }

    /**
     * @param array $request
     * @param string $requestMethod
     * @param SimpleJWTLoginSettings $settings
     * @param WordPressDataInterface $wordPressData
     */
    public function __construct(
        $request,
        $requestMethod,
        SimpleJWTLoginSettings $settings,
        WordPressDataInterface $wordPressData
    ) {
        $this->request = $request;
        $this->wordPressData = $wordPressData;
        $this->settings = $settings;
        $this->requestMethod = $requestMethod;
    }

    /**
     * @param string $email
     * @return \WP_User
     * @throws \Exception
     */
    protected function createUser($email)
    {
        $username = 'user_' . $this->randomString(6);
        $password = $this->wordPressData->generatePassword(
            $this->settings->getRegisterSettings()->getRandomPasswordLength()
        );
        $user = $this->wordPressData->createUser(
            $username,
            $email,
            $password,
            $this->settings->getRegisterSettings()->getNewUserRoles(),
            []
        );

        return $user;
    }

    /**
     * @param int $length
     * @return string
     */
    private function randomString($length = 8)
    {
        $chars = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $charLength = strlen($chars);
        $result = '';
        for ($i = 0; $i < $length; $i++) {
            $result .= $chars[random_int(0, $charLength - 1)];
        }

        return $result;
    }
}
