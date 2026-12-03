<?php

namespace SimpleJWTLogin\Services\ApiKeys;

use Exception;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Modules\Settings\PermissionsSettings;

class CreateApiKeyService extends BaseApiKeyService
{
    /**
     * @return mixed
     * @throws Exception
     */
    public function makeAction()
    {
        $this->requireLoggedIn();
        // Security > Permissions: keys are always created for the current user, so its role decides.
        $this->validateUserCan(
            PermissionsSettings::ACTION_API_KEYS,
            $this->wordPressData->getUserDetailsById($this->wordPressData->getCurrentUserId())
        );
        $name = $this->requireName();

        $permissions = $this->normalizeAndValidatePermissions(
            isset($this->request['permissions']) ? $this->request['permissions'] : []
        );
        $this->requireCapabilityForPermissions($permissions);

        $expiresAt = $this->requireValidExpiry();

        $rawKey    = 'sjl_' . bin2hex(openssl_random_pseudo_bytes(16));
        $keyHash   = hash('sha256', $rawKey);
        $keyPrefix = substr($rawKey, 0, 8);
        $createdAt = gmdate('Y-m-d H:i:s');
        $userId    = $this->wordPressData->getCurrentUserId();

        $keyId = $this->apiKeyRepository->insert(
            $userId,
            $name,
            $keyHash,
            $keyPrefix,
            (string) json_encode($permissions),
            $expiresAt,
            $createdAt
        );

        if ($keyId === false) {
            throw new Exception(
                esc_html(__('Failed to create API key.', 'simple-jwt-login')),
                absint(ErrorCodes::ERR_API_KEY_CREATE_FAILED)
            );
        }

        return $this->wordPressData->createResponse([
            'success' => true,
            'data'    => [
                'id'          => $keyId,
                'key'         => $rawKey,
                'name'        => $name,
                'key_prefix'  => $keyPrefix,
                'permissions' => $permissions,
                'expires_at'  => $expiresAt,
            ],
        ]);
    }
}
