<?php

namespace SimpleJWTLogin\Services;

use Exception;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Exceptions\ValidationException;
use SimpleJWTLogin\Helpers\Jwt\JwtAudience;
use SimpleJWTLogin\Helpers\Jwt\JwtKeyFactory;
use SimpleJWTLogin\Modules\AuditEvents;
use SimpleJWTLogin\Modules\Settings\AuthenticationSettings;
use SimpleJWTLogin\Modules\Settings\PermissionsSettings;
use SimpleJWTLogin\Modules\Settings\WebhooksSettings;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;
use SimpleJWTLogin\Services\Integrations\TwoFactor\TwoFactorBridge;
use WP_REST_Response;
use WP_User;

class AuthenticateService extends BaseService implements ServiceInterface
{
    const TFA_PENDING_CLAIM = 'tfa_pending';
    // Set on the interim JWT of an OAuth login: completing it also needs the oauth permission.
    const TFA_OAUTH_CLAIM = 'tfa_oauth';

    /**
     * @var TwoFactorBridge|null
     */
    protected $twoFactorBridge;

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
     * @return TwoFactorBridge
     */
    protected function getTwoFactorBridge()
    {
        if ($this->twoFactorBridge === null) {
            $this->twoFactorBridge = new TwoFactorBridge($this->wordPressData);
        }
        return $this->twoFactorBridge;
    }

    /**
     * @param array $payload
     * @param WordPressDataInterface $wordPressData
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param WP_User $user
     *
     * @return array
     */
    public static function generatePayload(
        $payload,
        $wordPressData,
        $jwtSettings,
        $user
    ) {
        $authSettings = $jwtSettings->getAuthenticationSettings();

        // Strip any attacker-supplied reserved identity claims (email, id, username, ...)
        // from the incoming payload. These must only ever be set below from the
        // authenticated $user, never from client input, otherwise a caller could
        // impersonate another account by injecting e.g. payload={"email":"admin@site"}.
        $reservedParameters = self::getReservedPayloadParameters($authSettings, $jwtSettings);

        foreach ($reservedParameters as $reservedParameter) {
            $payload = self::unsetPayloadParameter($payload, $reservedParameter);
        }

        // One clock reading: exp - iat is always the exact lifetime.
        $now = time();
        $payload[AuthenticationSettings::JWT_PAYLOAD_PARAM_IAT] = $now;

        foreach ($authSettings->getJwtPayloadParameters() as $parameter) {
            if ($parameter === AuthenticationSettings::JWT_PAYLOAD_PARAM_IAT
                || !$authSettings->isPayloadDataEnabled($parameter)
            ) {
                continue;
            }

            switch ($parameter) {
                case AuthenticationSettings::JWT_PAYLOAD_PARAM_EXP:
                    $ttl = $jwtSettings->getPermissionsSettings()->getJwtTtlForRoles(
                        (array) $wordPressData->getUserRoles($user),
                        (int) $authSettings->getAuthJwtTtl()
                    ) * 60;
                    $payload[$parameter] = $now + $ttl;
                    break;
                case AuthenticationSettings::JWT_PAYLOAD_PARAM_ID:
                    $payload[$parameter] = $wordPressData->getUserProperty($user, 'ID');
                    break;
                case AuthenticationSettings::JWT_PAYLOAD_PARAM_EMAIL:
                    $payload[$parameter] = $wordPressData->getUserProperty($user, 'user_email');
                    break;
                case AuthenticationSettings::JWT_PAYLOAD_PARAM_SITE:
                    $payload[$parameter] = $wordPressData->getSiteUrl();
                    break;
                case AuthenticationSettings::JWT_PAYLOAD_PARAM_USERNAME:
                    $payload[$parameter] = $wordPressData->getUserProperty($user, 'user_login');
                    break;
                case AuthenticationSettings::JWT_PAYLOAD_PARAM_ISS:
                    $payload[$parameter] = $authSettings->getAuthIss();
                    break;
                case AuthenticationSettings::JWT_PAYLOAD_PARAM_JTI:
                    $payload[$parameter] = self::generateJti();
                    break;
            }
        }
        
        $customClaims = $authSettings->getCustomPayloadClaims();
        foreach ($customClaims as $claimKey => $claimValue) {
            if (!in_array($claimKey, AuthenticationSettings::$protectedPayloadKeys, true)) {
                $payload[$claimKey] = $claimValue;
            }
        }
        $payload = JwtAudience::addToPayload($payload, $authSettings);

        // Allow developers to create their own payload values inside of the returned JWT
        if ($jwtSettings->getHooksSettings()->isHookEnabled(SimpleJWTLoginHooks::HOOK_GENERATE_PAYLOAD)) {
            $payload = $wordPressData->applyFilters(SimpleJWTLoginHooks::HOOK_GENERATE_PAYLOAD, $payload, $user);
        }

        return $payload;
    }

    /**
     * The reserved identity claims (email, id, username, ...) plus the custom
     * "Login by parameter" claim, if configured. These must only ever be set
     * from the authenticated $user, never from client- or hook-supplied input.
     *
     * @param AuthenticationSettings $authSettings
     * @param SimpleJWTLoginSettings $jwtSettings
     *
     * @return array
     */
    protected static function getReservedPayloadParameters($authSettings, $jwtSettings)
    {
        $reservedParameters = $authSettings->getJwtPayloadParameters();

        $jwtLoginByParameter = $jwtSettings->getLoginSettings()->getJwtLoginByParameter();
        if (!empty($jwtLoginByParameter)) {
            $reservedParameters[] = $jwtLoginByParameter;
        }
        if ($authSettings->getJwtAudience() !== '') {
            $reservedParameters[] = JwtAudience::CLAIM;
        }
        // A rule sharing the plugin's key would map its own claim to a user, so neither that claim
        // nor a payload claim that makes the rule match may come from the client.
        foreach ($jwtSettings->getJwtRulesSettings()->getRules() as $rule) {
            if (!empty($rule['login_by_parameter'])) {
                $reservedParameters[] = (string) $rule['login_by_parameter'];
            }
            if (isset($rule['condition_type'], $rule['condition_key'])
                && $rule['condition_type'] === 'payload'
                && trim((string) $rule['condition_key']) !== ''
            ) {
                $reservedParameters[] = trim((string) $rule['condition_key']);
            }
        }

        return array_values(array_unique($reservedParameters));
    }

    /**
     * Run the JWT payload hook, then put back the trusted reserved claims.
     *
     * The hook receives $this->request (attacker-controlled), so a malicious or
     * misconfigured hook could otherwise overwrite reserved identity claims
     * (email, id, a nested login-by parameter, ...) to impersonate another account.
     *
     * @param array $payload
     * @return array
     */
    protected function applyPayloadHook($payload)
    {
        if (!$this->jwtSettings->getHooksSettings()->isHookEnabled(SimpleJWTLoginHooks::JWT_PAYLOAD_ACTION_NAME)) {
            return $payload;
        }
        $trustedPayload = $payload;
        $payload = $this->wordPressData->applyFilters(
            SimpleJWTLoginHooks::JWT_PAYLOAD_ACTION_NAME,
            $payload,
            $this->request
        );

        $authSettings = $this->jwtSettings->getAuthenticationSettings();
        foreach (self::getReservedPayloadParameters($authSettings, $this->jwtSettings) as $reservedParameter) {
            if (array_key_exists($reservedParameter, $trustedPayload)) {
                $payload[$reservedParameter] = $trustedPayload[$reservedParameter];
                continue;
            }
            $payload = self::unsetPayloadParameter($payload, $reservedParameter);
        }

        return $payload;
    }

    /**
     * Remove a reserved parameter from the payload, supporting nested dot-notation
     * paths (e.g. "data.id"). A flat unset() cannot reach a nested claim, yet
     * /autologin resolves the login-by parameter by traversing the dotted path
     * (see BaseService::getUserParameterValueFromPayload). The strip must match
     * that traversal so an attacker cannot smuggle a nested claim into the JWT.
     *
     * @param array $payload
     * @param string $parameter
     *
     * @return array
     */
    protected static function unsetPayloadParameter($payload, $parameter)
    {
        if (strpos($parameter, '.') === false) {
            unset($payload[$parameter]);

            return $payload;
        }

        $keys = explode('.', $parameter);
        $leaf = array_pop($keys);

        $pointer = &$payload;
        foreach ($keys as $key) {
            if (!is_array($pointer) || !isset($pointer[$key]) || !is_array($pointer[$key])) {
                // The nested path does not exist in the payload; nothing to strip.
                return $payload;
            }
            $pointer = &$pointer[$key];
        }
        unset($pointer[$leaf]);
        unset($pointer);

        return $payload;
    }

    /**
     * The `payload` request parameter can arrive either as a JSON-encoded string
     * (the typical form-encoded/query-string case) or already decoded into an
     * array (e.g. when the client sends a native JSON body). Handle both.
     *
     * @param mixed $rawPayload
     * @return array
     */
    protected function resolveRequestPayload($rawPayload)
    {
        if (is_array($rawPayload)) {
            return $this->wordPressData->sanitizeArray($rawPayload);
        }

        $decodedPayload = json_decode(
            stripslashes($this->wordPressData->sanitizeTextField($rawPayload)),
            true
        );

        return is_array($decodedPayload) ? $this->wordPressData->sanitizeArray($decodedPayload) : [];
    }

    /**
     * @return WP_REST_Response
     * @throws Exception
     */
    public function makeAction()
    {
        $this->checkAuthenticationEnabled();
        $this->checkAllowedIPAddress();
        $this->validateAuthenticationAuthKey();

        return $this->authenticateUser();
    }

    /**
     * @return WP_REST_Response
     * @throws Exception
     */
    public function authenticateUser()
    {
        if (empty($this->request['email']) && empty($this->request['username']) && empty($this->request['login'])) {
            throw new ValidationException(
                esc_html(__('The email, username, or login parameter is missing from the request.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_AUTHENTICATION_MISSING_EMAIL)
            );
        }
        if (empty($this->request['password']) && empty($this->request['password_hash'])) {
            throw new ValidationException(
                esc_html(__('The password or password_hash parameter is missing from request.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_AUTHENTICATION_MISSING_PASSWORD)
            );
        }

        $authSettings     = $this->jwtSettings->getAuthenticationSettings();
        $auditLogSettings = $this->jwtSettings->getAuditLogSettings();
        $hooksSettings    = $this->jwtSettings->getHooksSettings();
        if (!empty($this->request['password_hash']) && !$authSettings->isAuthPasswordHashAllowed()) {
            throw new ValidationException(
                esc_html(__('Authentication with password_hash is not enabled.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_AUTHENTICATION_PASSWORD_HASH_NOT_ALLOWED)
            );
        }

        $user = null;
        switch (true) {
            case isset($this->request['username']):
                // login by username
                $user = $this->wordPressData->getUserByUserLogin(
                    $this->wordPressData->sanitizeTextField($this->request['username'])
                );
                break;
            case isset($this->request['email']):
                // login by email
                $user = $this->wordPressData->getUserDetailsByEmail(
                    $this->wordPressData->sanitizeTextField($this->request['email'])
                );
                break;
            case isset($this->request['login']):
                // login by username or email
                $loginParameter = $this->wordPressData->sanitizeTextField($this->request['login']);
                $user = $this->wordPressData->getUserByUserLogin($loginParameter);
                if (!$user && strpos($loginParameter, '@') !== false) {
                    $user = $this->wordPressData->getUserDetailsByEmail($loginParameter);
                }
                break;
        }

        if (empty($user)) {
            $attemptedEmail = isset($this->request['email'])
                ? $this->request['email']
                : (isset($this->request['username']) ? $this->request['username'] : null);
            if (isset($this->request['password'])) {
                // Spend the time of a real password check, so response times do not reveal unknown logins.
                $this->wordPressData->simulatePasswordCheck($this->request['password']);
            }
            // Unknown logins count too, or brute-force plugins never see username guessing.
            $this->wordPressData->loginFailed(
                $this->wordPressData->sanitizeTextField(
                    $attemptedEmail !== null ? $attemptedEmail : $this->request['login']
                )
            );
            if ($auditLogSettings->isAuditEventEnabled(AuditEvents::AUTH_LOGIN_FAILED)) {
                $this->wordPressData->doAction(
                    SimpleJWTLoginHooks::AUDIT_AUTH_LOGIN_FAILED,
                    null,
                    $attemptedEmail,
                    __('Wrong user credentials.', 'simple-jwt-login')
                );
            }
            throw new Exception(
                esc_html(__('Wrong user credentials.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_AUTHENTICATION_WRONG_CREDENTIALS)
            );
        }

        $userId    = (int) $this->wordPressData->getUserProperty($user, 'ID');
        $userEmail = (string) $this->wordPressData->getUserProperty($user, 'user_email');

        $password = isset($this->request['password']) ? (string) $this->request['password'] : null;
        $passwordHash = isset($this->request['password_hash'])
            ? $this->request['password_hash']
            : null;

        if ($authSettings->isAuthPasswordBase64Encoded()) {
            // Invalid base64 becomes null, so it fails as wrong credentials below.
            $password = $this->decodeBase64OrNull($password);
            $passwordHash = $this->decodeBase64OrNull($passwordHash);
            if ($password === null && $passwordHash === null && isset($this->request['password'])) {
                // checkPassword() fails without hashing: spend the time an unknown user costs.
                $this->wordPressData->simulatePasswordCheck($this->request['password']);
            }
        }
        // Slash the decoded password, the same as WordPress' own login forms do.
        if ($password !== null) {
            $password = $this->wordPressData->wpSlash($password);
        }

        // The Two Factor plugin blocks API logins of its users. /auth follows this plugin's Two-Factor
        // integration instead: when it is on, the 2FA challenge runs right after this check; when it is off,
        // 2FA is skipped.
        $passwordMatch = $this->wordPressData->checkPassword(
            $password,
            $passwordHash,
            $user,
            array('two_factor_user_api_login_enable' => '__return_true')
        );

        if (!$passwordMatch) {
            if ($auditLogSettings->isAuditEventEnabled(AuditEvents::AUTH_LOGIN_FAILED)) {
                $this->wordPressData->doAction(
                    SimpleJWTLoginHooks::AUDIT_AUTH_LOGIN_FAILED,
                    $userId,
                    $userEmail,
                    __('Wrong user credentials.', 'simple-jwt-login')
                );
            }
            throw new Exception(
                esc_html(__('Wrong user credentials.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_AUTHENTICATION_WRONG_CREDENTIALS)
            );
        }

        // After the password check (no account enumeration), before any 2FA challenge.
        try {
            $this->validateUserCan(PermissionsSettings::ACTION_GET_JWT, $user);
            $this->validateUserIp($user);
        } catch (Exception $exception) {
            if ($auditLogSettings->isAuditEventEnabled(AuditEvents::AUTH_LOGIN_FAILED)) {
                $this->wordPressData->doAction(
                    SimpleJWTLoginHooks::AUDIT_AUTH_LOGIN_FAILED,
                    $userId,
                    $userEmail,
                    $exception->getMessage()
                );
            }
            throw $exception;
        }

        $challengeResponse = $this->handleTwoFactorChallenge($user);
        if ($challengeResponse !== null) {
            return $challengeResponse;
        }

        $requestPayload = [];
        if (!empty($this->request['payload'])) {
            $requestPayload = $this->resolveRequestPayload($this->request['payload']);
        }

        $payload = self::generatePayload(
            $requestPayload,
            $this->wordPressData,
            $this->jwtSettings,
            $user
        );

        $payload = $this->applyPayloadHook($payload);

        $customHeaderClaims = $authSettings->getCustomHeaderClaims();
        $jwt = $this->getJwtWrapper()->encode(
            $payload,
            JwtKeyFactory::getFactory($this->jwtSettings)->getPrivateKey(),
            $this->jwtSettings->getGeneralSettings()->getJWTDecryptAlgorithm(),
            empty($customHeaderClaims) ? null : $customHeaderClaims
        );

        $responseData = ['jwt' => $jwt];

        if ($authSettings->isRefreshTokenEnabled()) {
            $refreshToken = $this->generateRefreshToken();
            $this->storeRefreshToken($userId, $refreshToken, $user);

            $responseData['refresh_token'] = $refreshToken;
        }

        $response = [
            'success' => true,
            'data'    => $responseData,
        ];
        if ($hooksSettings->isHookEnabled(SimpleJWTLoginHooks::HOOK_RESPONSE_AUTH_USER)) {
            $response = $this->wordPressData->applyFilters(
                SimpleJWTLoginHooks::HOOK_RESPONSE_AUTH_USER,
                $response,
                $user
            );
        }

        if ($auditLogSettings->isAuditEventEnabled(AuditEvents::AUTH_LOGIN_SUCCESS)) {
            $this->wordPressData->doAction(
                SimpleJWTLoginHooks::AUDIT_AUTH_LOGIN_SUCCESS,
                $userId,
                $userEmail
            );
        }

        if ($this->jwtSettings->getWebhooksSettings()->isEnabled()) {
            (new WebhooksService($this->jwtSettings, $this->webhookLogRepository))->dispatch(
                WebhooksSettings::EVENT_AUTH,
                [
                    'user_id'    => $userId,
                    'user_email' => $userEmail,
                ]
            );
        }

        return $this->wordPressData->createResponse($response);
    }

    /**
     * Check if the user has 2FA enabled and issue a challenge if so.
     * Returns null when 2FA is not active or the user does not have 2FA configured,
     * letting the normal JWT issuance flow continue.
     *
     * @param \WP_User $user
     * @return \WP_REST_Response|null
     * @throws Exception
     */
    protected function handleTwoFactorChallenge($user)
    {
        $tfaSettings = $this->jwtSettings->getIntegrationsSettings()->twoFactor();
        if (!$tfaSettings->isEnabled()) {
            return null;
        }

        $bridge = $this->getTwoFactorBridge();
        if (!$bridge->isAvailable()) {
            return null;
        }

        if (!$bridge->isUserUsing2FA($user)) {
            return null;
        }

        // Respect the two_factor_user_api_login_enable filter: when it returns true
        // the admin has explicitly opted the user out of the 2FA challenge for API logins.
        $apiLoginEnabled = $this->wordPressData->applyFilters(
            'two_factor_user_api_login_enable',
            false,
            $user
        );
        if ($apiLoginEnabled === true) {
            return null;
        }

        $userId = (int) $this->wordPressData->getUserProperty($user, 'ID');

        $nonce = $bridge->createNonce($userId);
        if ($nonce === false) {
            throw new Exception(
                esc_html(__('Unable to create two-factor nonce.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_TWO_FACTOR_NONCE_CREATE_FAILED)
            );
        }

        $provider      = $bridge->getPrimaryProvider($user);
        $providerClass = $provider !== null ? get_class($provider) : '';

        $ttlSeconds = $tfaSettings->getInterimTtl() * 60;
        $interimPayload = [
            'iat'                    => time(),
            'exp'                    => time() + $ttlSeconds,
            self::TFA_PENDING_CLAIM  => 1,
            'tfa_user_id'            => $userId,
            'tfa_nonce'              => $nonce['key'],
            'tfa_provider'           => $providerClass,
        ];

        $interimJwt = $this->getJwtWrapper()->encode(
            $interimPayload,
            JwtKeyFactory::getFactory($this->jwtSettings)->getPrivateKey(),
            $this->jwtSettings->getGeneralSettings()->getJWTDecryptAlgorithm()
        );

        if ($provider !== null
            && strpos($providerClass, 'Two_Factor_Email') !== false
            && method_exists($provider, 'generate_and_email_token')
        ) {
            $provider->generate_and_email_token($user);
        }

        $response = [
            'success' => true,
            'data'    => [
                'jwt'                 => $interimJwt,
                'two_factor_required' => true,
                'provider'            => $providerClass,
            ],
        ];

        if ($this->jwtSettings->getHooksSettings()->isHookEnabled(SimpleJWTLoginHooks::HOOK_RESPONSE_2FA_CHALLENGE)) {
            $response = $this->wordPressData->applyFilters(
                SimpleJWTLoginHooks::HOOK_RESPONSE_2FA_CHALLENGE,
                $response,
                $user
            );
        }

        if ($this->jwtSettings->getAuditLogSettings()->isAuditEventEnabled(AuditEvents::AUTH_2FA_CHALLENGE_ISSUED)) {
            $this->wordPressData->doAction(
                SimpleJWTLoginHooks::AUDIT_2FA_CHALLENGE_ISSUED,
                $userId,
                $this->wordPressData->getUserProperty($user, 'user_email')
            );
        }

        return $this->wordPressData->createResponse($response);
    }

    /**
     * @param string|null $value
     * @return string|null
     */
    protected function decodeBase64OrNull($value)
    {
        if ($value === null) {
            return null;
        }
        $decoded = base64_decode((string) $value, true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * Unique, random JWT ID: two tokens issued in the same second for the same user still differ.
     *
     * @return string
     */
    public static function generateJti()
    {
        // openssl_random_pseudo_bytes() exists since PHP 5.3 (random_bytes() needs 7.0), but the
        // OpenSSL extension can be missing: a jti needs to be unique, not secret, so fall back.
        if (function_exists('openssl_random_pseudo_bytes')) {
            $bytes = openssl_random_pseudo_bytes(16);
            if ($bytes !== false) {
                return bin2hex($bytes);
            }
        }

        return md5(uniqid((string) wp_rand(), true));
    }

    /**
     * Generate a cryptographically secure random refresh token
     * @return string
     */
    protected function generateRefreshToken()
    {
        return bin2hex(openssl_random_pseudo_bytes(32));
    }

    /**
     * Save a new refresh token. A token that was not saved can never be used, so it is never returned.
     *
     * @param int $userId
     * @param string $refreshToken
     * @param WP_User $user its roles may shorten the refresh token lifetime
     * @return void
     * @throws Exception
     */
    protected function storeRefreshToken($userId, $refreshToken, $user)
    {
        $expiresAt = time() + ($this->refreshTtlMinutes($user) * 60);
        if (!$this->tokenRepository->insert($userId, $this->encryptRefreshToken($refreshToken), $expiresAt)) {
            throw new Exception(
                esc_html(__('Unable to save the refresh token.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_REFRESH_TOKEN_STORE_FAILED)
            );
        }
    }

    /**
     * Refresh token lifetime of the user: the global one, or a shorter one of its roles (Security > Permissions).
     *
     * @param WP_User $user
     * @return int
     */
    protected function refreshTtlMinutes($user)
    {
        return $this->jwtSettings->getPermissionsSettings()->getRefreshTtlForRoles(
            (array) $this->wordPressData->getUserRoles($user),
            (int) $this->jwtSettings->getAuthenticationSettings()->getAuthJwtRefreshTtl()
        );
    }

    /**
     * Encrypt refresh token using HMAC-SHA256 with the configured key
     * Falls back to JWT decryption key for backward compatibility
     * @param string $refreshToken
     * @return string
     */
    protected function encryptRefreshToken($refreshToken)
    {
        $key = $this->jwtSettings->getAuthenticationSettings()->getRefreshTokenKey();
        if (empty($key)) {
            $key = $this->jwtSettings->getGeneralSettings()->getDecryptionKey();
        }

        return hash_hmac('sha256', $refreshToken, $key);
    }

    /**
     * @throws Exception
     */
    protected function checkAllowedIPAddress()
    {
        $allowedIpsString = trim($this->jwtSettings->getAuthenticationSettings()->getAllowedIps());
        if (!empty($allowedIpsString) && !$this->serverHelper->isClientIpInList($allowedIpsString)) {
            throw new Exception(
                esc_html(
                    sprintf(
                        /* translators: %s: client IP address */
                        __('You are not allowed to Authenticate from this IP: %s', 'simple-jwt-login'),
                        $this->serverHelper->getClientIP()
                    )
                ),
                absint(ErrorCodes::ERR_DELETE_INVALID_CLIENT_IP)
            );
        }
    }

    /**
     * @throws Exception
     */
    protected function checkAuthenticationEnabled()
    {
        if (!$this->jwtSettings->getAuthenticationSettings()->isAuthenticationEnabled()) {
            throw new Exception(
                esc_html(__('Authentication is not enabled.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_AUTHENTICATION_IS_NOT_ENABLED)
            );
        }
    }

    /**
     * @param bool|null $isRequired
     *
     * @throws Exception
     */
    protected function validateAuthenticationAuthKey($isRequired = null)
    {
        $required = $isRequired !== null
            ? $isRequired
            : $this->jwtSettings->getAuthenticationSettings()->isAuthKeyRequired();
        if ($required) {
            $this->validateAuthKey();
        }
    }
}
