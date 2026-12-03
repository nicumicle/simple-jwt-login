<?php

namespace SimpleJWTLogin\Services;

use Exception;
use SimpleJWTLogin\Exceptions\ValidationException;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Modules\AuditEvents;
use SimpleJWTLogin\Modules\Settings\PermissionsSettings;
use SimpleJWTLogin\Modules\Settings\WebhooksSettings;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;

class DeleteUserService extends BaseService implements ServiceInterface
{
    /**
     * [user id, email] while the permission check runs, for the audit row of a refusal.
     *
     * @var array
     */
    private $refusedUser = [null, null];

    /**
     * @return mixed|\WP_REST_Response
     * @throws Exception
     * @throws \Throwable
     */
    public function makeAction()
    {
        try {
            return $this->deleteUser();
        } catch (\Throwable $exception) {
            if ($this->jwtSettings->getAuditLogSettings()->isAuditEventEnabled(AuditEvents::AUTH_DELETE_USER_FAILED)) {
                $this->wordPressData->doAction(
                    SimpleJWTLoginHooks::AUDIT_AUTH_DELETE_USER_FAILED,
                    $this->refusedUser[0],
                    $this->refusedUser[1],
                    $exception->getMessage()
                );
            }
            throw $exception;
        }
    }

    /**
     * Main Function for Delete user route
     * @throws Exception
     */
    public function deleteUser()
    {
        if (!$this->jwtSettings->getDeleteUserSettings()->isDeleteAllowed()) {
            throw new Exception(
                esc_html(__('Delete is not enabled.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_DELETE_IS_NOT_ENABLED)
            );
        }

        $this->jwt = $this->getJwtFromRequestHeaderOrCookie();
        if (empty($this->jwt)) {
            throw new ValidationException(
                esc_html(__('The `jwt` parameter is missing.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_DELETE_MISSING_JWT)
            );
        }

        if ($this->jwtSettings->getDeleteUserSettings()->isAuthKeyRequiredOnDelete()) {
            $this->validateAuthKey();
        }

        $allowedIpsString = trim($this->jwtSettings->getDeleteUserSettings()->getAllowedDeleteIps());
        if (!empty($allowedIpsString) && !$this->serverHelper->isClientIpInList($allowedIpsString)) {
            throw new Exception(
                esc_html(
                    sprintf(
                        /* translators: %s: client IP address */
                        __('You are not allowed to delete users from this IP: %s', 'simple-jwt-login'),
                        $this->serverHelper->getClientIP()
                    )
                ),
                absint(ErrorCodes::ERR_DELETE_INVALID_CLIENT_IP)
            );
        }

        $user = $this->getUserFromCurrentJwt();
        if ($user === null) {
            throw new Exception(
                esc_html(__('User not found.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_DO_LOGIN_USER_NOT_FOUND)
            );
        }

        $userId    = $this->wordPressData->getUserProperty($user, 'ID');
        $userEmail = (string) $this->wordPressData->getUserProperty($user, 'user_email');

        $this->validateJwtRevoked($userId, $this->jwt);
        // Security > Permissions: the refusal is audited with the user, the other failures stay anonymous.
        $this->refusedUser = [$userId, $userEmail];
        $this->validateUserCan(PermissionsSettings::ACTION_DELETE_USER, $user);
        $this->refusedUser = [null, null];

        $this->tokenRepository->deleteByUserId($userId);
        $this->revokedTokenRepo->deleteByUserId($userId);

        $result = $this->wordPressData->deleteUser($user);

        if ($result === false) {
            throw new Exception(
                esc_html(__('User not found.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_DO_LOGIN_USER_NOT_FOUND)
            );
        }

        if ($this->jwtSettings->getAuditLogSettings()->isAuditEventEnabled(AuditEvents::AUTH_DELETE_USER_SUCCESS)) {
            $this->wordPressData->doAction(
                SimpleJWTLoginHooks::AUDIT_AUTH_DELETE_USER_SUCCESS,
                $userId,
                $userEmail
            );
        }

        if ($this->jwtSettings->getWebhooksSettings()->isEnabled()) {
            (new WebhooksService($this->jwtSettings, $this->webhookLogRepository))->dispatch(
                WebhooksSettings::EVENT_DELETE_USER,
                [
                    'user_id'    => $userId,
                    'user_email' => $userEmail,
                ]
            );
        }

        if ($this->jwtSettings->getHooksSettings()->isHookEnabled(SimpleJWTLoginHooks::DELETE_USER_ACTION_NAME)) {
            $this->wordPressData->doAction(SimpleJWTLoginHooks::DELETE_USER_ACTION_NAME, $user);
        }

        $response = [
            'success' => true,
            'data'    => [
                'message' => __('User was successfully deleted.', 'simple-jwt-login'),
            ],
        ];
        if ($this->jwtSettings->getHooksSettings()
            ->isHookEnabled(SimpleJWTLoginHooks::HOOK_RESPONSE_DELETE_USER)
        ) {
            $response = $this->wordPressData
                ->applyFilters(
                    SimpleJWTLoginHooks::HOOK_RESPONSE_DELETE_USER,
                    $response,
                    $user
                );
        }

        return $this->wordPressData->createResponse($response);
    }
}
