<?php

namespace SimpleJwtLoginTests\Unit\Cli;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Cli\TokenService;
use SimpleJWTLogin\ErrorCodes;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\RefreshToken\Repository as RefreshTokenRepository;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;

/**
 * wp jwt validate: the error shown when the token can not be validated.
 */
class TokenServiceTest extends TestCase
{
    #[DataProvider('validateErrorProvider')]
    public function testValidateTokenError(array $payload, Exception $decodeError, string $expectedMessage): void
    {
        $jwt = self::jwt($payload);
        $service = new class ($decodeError) extends TokenService {
            /** @var Exception */
            private $decodeError;
            /** @var string */
            public $checkedJwt = '';

            public function __construct(Exception $decodeError)
            {
                $this->decodeError = $decodeError;
            }

            protected function getUserId($jwt)
            {
                $this->checkedJwt = $jwt;
                throw $this->decodeError;
            }
        };

        try {
            $service->validateToken($jwt);
            $this->fail('validateToken() must throw');
        } catch (Exception $exception) {
            $this->assertSame($jwt, $service->checkedJwt);
            $this->assertSame($expectedMessage, $exception->getMessage());
            // Same error code as the decoder: scripts and the audit log see the same failure.
            $this->assertSame($decodeError->getCode(), $exception->getCode());
        }
    }

    public static function validateErrorProvider(): array
    {
        $signatureFailure = new Exception('Signature verification failed', ErrorCodes::ERR_SIGNATURE_VERIFICATION_FAILED);
        $expired = time() - 3600;

        return [
            'expired, signed with an old key' => [
                ['id' => 1, 'exp' => $expired],
                $signatureFailure,
                'Expired token (expired ' . gmdate('Y-m-d H:i:s', $expired) . ' UTC). Its signature does not match the current'
                    . ' signing key either: it was probably signed with a key that has been rotated or changed since.',
            ],
            'not expired, bad signature' => [
                ['id' => 1, 'exp' => time() + 3600],
                $signatureFailure,
                'Signature verification failed',
            ],
            'expired less than the leeway ago, bad signature' => [
                ['id' => 1, 'exp' => time() - 10],
                $signatureFailure,
                'Signature verification failed',
            ],
            'no exp, bad signature' => [
                ['id' => 1],
                $signatureFailure,
                'Signature verification failed',
            ],
            'non numeric exp, bad signature' => [
                ['id' => 1, 'exp' => 'tomorrow'],
                $signatureFailure,
                'Signature verification failed',
            ],
            'expired, other error' => [
                ['id' => 1, 'exp' => $expired],
                new Exception('User not found.'),
                'User not found.',
            ],
        ];
    }

    public static function refreshTtlProvider(): array
    {
        return [
            'global lifetime'       => [[], 1440],
            'shorter role lifetime' => [
                ['token_lifetime' => ['enabled' => true, 'roles' => ['editor' => ['refresh_ttl' => 45]]]],
                45,
            ],
        ];
    }

    /**
     * wp jwt token: the refresh token follows the refresh lifetime of the user's role (Security > Permissions).
     */
    #[DataProvider('refreshTtlProvider')]
    public function testIssueTokenStoresRefreshTokenWithRoleLifetime(array $permissions, int $refreshMinutes): void
    {
        $wordPressData = $this->createStub(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(json_encode([
            '_schema_version' => 3,
            'general'         => ['decryption_key' => 'test-secret'],
            'authorization'   => [
                'enabled'               => 1,
                'refresh_token_enabled' => 1,
                'refresh_token_key'     => 'refresh-key',
                'refresh_ttl'           => 1440,
            ],
            'permissions'     => $permissions,
        ]));
        $wordPressData->method('getUserProperty')->willReturn(7);
        $wordPressData->method('getUserRoles')->willReturn(['editor']);
        $wordPressData->method('applyFilters')->willReturnArgument(1);

        $tokenRepo = $this->createMock(RefreshTokenRepository::class);
        $tokenRepo->expects($this->once())
            ->method('insert')
            ->with(7, $this->isString(), $this->callback(function ($expiresAt) use ($refreshMinutes) {
                return abs($expiresAt - (time() + $refreshMinutes * 60)) <= 2;
            }))
            ->willReturn(true);

        $result = (new TokenService())
            ->withSettings(new SimpleJWTLoginSettings($wordPressData))
            ->withRefreshTokenRepository($tokenRepo)
            ->issueToken('user');

        $this->assertArrayHasKey('refresh_token', $result);
    }

    private static function jwt(array $payload): string
    {
        $encode = static function (array $data): string {
            return rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');
        };

        return $encode(['alg' => 'HS256', 'typ' => 'JWT']) . '.' . $encode($payload) . '.c2lnbmF0dXJl';
    }
}
