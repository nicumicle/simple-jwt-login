<?php

namespace SimpleJwtLoginTests\Unit\Cli;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Cli\TokenService;
use SimpleJWTLogin\ErrorCodes;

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

    private static function jwt(array $payload): string
    {
        $encode = static function (array $data): string {
            return rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');
        };

        return $encode(['alg' => 'HS256', 'typ' => 'JWT']) . '.' . $encode($payload) . '.c2lnbmF0dXJl';
    }
}
