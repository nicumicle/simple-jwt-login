<?php

namespace SimpleJwtLoginTests\Unit\Plugin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Plugin\OAuthTwoFactorLoginHandler;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;
use SimpleJWTLogin\Services\Integrations\TwoFactor\TwoFactorBridge;

class OAuthTwoFactorLoginHandlerTest extends TestCase
{
    /** @var MockObject|WordPressDataInterface */
    private $wordPressData;

    public function setUp(): void
    {
        parent::setUp();
        $this->wordPressData = $this->createStub(WordPressDataInterface::class);
        $this->wordPressData->method('getOptionFromDatabase')->willReturn(json_encode([]));
        $this->wordPressData->method('getUserDetailsById')->willReturn('user');
        $this->wordPressData->method('isInstanceOfuser')->willReturn(true);
    }

    /**
     * @param TwoFactorBridge $bridge
     * @param array $postVars
     * @param array $serverVars
     * @return OAuthTwoFactorLoginHandler
     */
    private function makeHandler($bridge, array $postVars, array $serverVars = [])
    {
        $settings = new SimpleJWTLoginSettings($this->wordPressData);

        return new class (
            array_merge(['REQUEST_METHOD' => 'POST'], $serverVars),
            [],
            array_merge(['sjl_jwt' => 'interim.jwt', 'redirect_to' => '/dashboard'], $postVars),
            $settings,
            $bridge
        ) extends OAuthTwoFactorLoginHandler {
            /** @var TwoFactorBridge */
            private $testBridge;

            /** @var string|null */
            public $renderedError = null;

            /** @var string|null */
            public $abortMessage = null;

            public function __construct($serverVars, $getVars, $postVars, $settings, $bridge)
            {
                parent::__construct($serverVars, $getVars, $postVars, $settings);
                $this->testBridge = $bridge;
            }

            protected function getBridge()
            {
                return $this->testBridge;
            }

            protected function decodeAndValidate($jwt)
            {
                unset($jwt);
                return [
                    'tfa_user_id'  => 42,
                    'tfa_nonce'    => 'nonce',
                    'tfa_provider' => 'Two_Factor_Totp',
                ];
            }

            protected function renderForm($jwt, $redirectTo, $error)
            {
                unset($jwt, $redirectTo);
                $this->renderedError = $error;
            }

            protected function abortToLoginPage($message)
            {
                $this->abortMessage = $message;
            }
        };
    }

    /**
     * @param bool $codeIsValid
     * @return MockObject|TwoFactorBridge
     */
    private function makeBridge($codeIsValid)
    {
        $bridge = $this->createMock(TwoFactorBridge::class);
        $bridge->method('isRateLimited')->willReturn(false);
        $bridge->method('verifyNonce')->willReturn(true);
        $bridge->method('verifyCode')->willReturn($codeIsValid);
        return $bridge;
    }

    public function testInvalidCodeRecordsFailedAttempt(): void
    {
        $bridge = $this->makeBridge(false);
        $bridge->expects($this->once())->method('recordFailedAttempt')->with('user', 42)->willReturn(false);
        $bridge->expects($this->never())->method('resetFailedAttempts');
        $bridge->expects($this->never())->method('deleteNonce');

        $handler = $this->makeHandler($bridge, ['sjl_code' => '000000']);
        $handler->handleAction();

        $this->assertSame('Invalid two-factor code. Please try again.', $handler->renderedError);
    }

    public function testPasswordResetAfterTooManyFailuresEndsTheLogin(): void
    {
        $bridge = $this->makeBridge(false);
        $bridge->expects($this->once())->method('recordFailedAttempt')->with('user', 42)->willReturn(true);

        $handler = $this->makeHandler($bridge, ['sjl_code' => '000000']);
        $handler->handleAction();

        $this->assertNull($handler->renderedError);
        $this->assertSame(
            'Too many invalid two-factor codes. Your password was reset, check your email to set a new one.',
            $handler->abortMessage
        );
    }

    public function testValidCodeResetsFailedAttempts(): void
    {
        $bridge = $this->makeBridge(true);
        $bridge->expects($this->never())->method('recordFailedAttempt');
        $bridge->expects($this->once())->method('resetFailedAttempts')->with(42);
        $bridge->expects($this->once())->method('deleteNonce')->with(42);

        $handler = $this->makeHandler($bridge, ['sjl_code' => '123456']);
        $handler->handleAction();

        $this->assertNull($handler->renderedError);
        $this->assertNull($handler->abortMessage);
    }

    #[DataProvider('rejectedBeforeCodeCheckProvider')]
    public function testRequestsRejectedBeforeTheCodeCheckDoNotTouchTheCounter(
        bool $rateLimited,
        bool $nonceIsValid,
        array $postVars
    ): void {
        $bridge = $this->createMock(TwoFactorBridge::class);
        $bridge->method('isRateLimited')->willReturn($rateLimited);
        $bridge->method('verifyNonce')->willReturn($nonceIsValid);
        $bridge->expects($this->never())->method('verifyCode');
        $bridge->expects($this->never())->method('recordFailedAttempt');
        $bridge->expects($this->never())->method('resetFailedAttempts');

        $handler = $this->makeHandler($bridge, $postVars);
        $handler->handleAction();

        $this->assertTrue($handler->renderedError !== null || $handler->abortMessage !== null);
    }

    /**
     * @return array[]
     */
    public static function rejectedBeforeCodeCheckProvider(): array
    {
        return [
            'rate limited' => [true, true, ['sjl_code' => '000000']],
            'invalid nonce' => [false, false, ['sjl_code' => '000000']],
            'missing code' => [false, true, []],
        ];
    }

    public function testUnknownUserAbortsWithoutTouchingTheCounter(): void
    {
        $this->wordPressData = $this->createStub(WordPressDataInterface::class);
        $this->wordPressData->method('getOptionFromDatabase')->willReturn(json_encode([]));
        $this->wordPressData->method('getUserDetailsById')->willReturn(false);
        $this->wordPressData->method('isInstanceOfuser')->willReturn(false);

        $bridge = $this->createMock(TwoFactorBridge::class);
        $bridge->expects($this->never())->method('recordFailedAttempt');

        $handler = $this->makeHandler($bridge, ['sjl_code' => '000000']);
        $handler->handleAction();

        $this->assertSame('User not found.', $handler->abortMessage);
    }

    /**
     * @return array<string, array{0: array, 1: string, 2: string|null, 3?: array}>
     */
    public static function permissionsAfterTheCodeProvider(): array
    {
        return [
            'restrictions off'    => [[], '127.0.0.1', null],
            'oauth role allowed'  => [['oauth' => ['enabled' => true, 'roles' => ['editor']]], '127.0.0.1', null],
            'oauth role denied'   => [
                ['oauth' => ['enabled' => true, 'roles' => ['subscriber']]],
                '127.0.0.1',
                'This user is not allowed to log in with OAuth.',
            ],
            'IP allowed for role' => [['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '127.0.0.1']]], '127.0.0.1', null],
            'IP refused for role' => [
                ['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '127.0.0.1']]],
                '10.0.0.9',
                'This user is not allowed to sign in from this IP address.',
            ],
            'IP refused behind a trusted proxy' => [
                ['role_ips' => ['enabled' => true, 'roles' => ['subscriber' => '127.0.0.1']]],
                '127.0.0.1',
                'This user is not allowed to sign in from this IP address.',
                ['trust_ip_headers' => true],
            ],
        ];
    }

    /**
     * The role or the client IP may have changed since the OAuth check: a refused user gets no session.
     */
    #[DataProvider('permissionsAfterTheCodeProvider')]
    public function testValidCodeChecksThePermissionsAgainBeforeTheSession(
        array $permissions,
        string $clientIp,
        ?string $expectedError,
        array $security = []
    ): void {
        $this->wordPressData = $this->createMock(WordPressDataInterface::class);
        $this->wordPressData->method('getOptionFromDatabase')->willReturn(json_encode([
            '_schema_version' => 3,
            'general'         => ['security' => $security],
            'permissions'     => $permissions,
        ]));
        $this->wordPressData->method('getUserDetailsById')->willReturn('user');
        $this->wordPressData->method('isInstanceOfuser')->willReturn(true);
        $this->wordPressData->method('getUserRoles')->willReturn(['subscriber']);
        $this->wordPressData->expects($expectedError === null ? $this->once() : $this->never())->method('loginUser');

        $bridge = $this->makeBridge(true);
        // Used up before the check: a refused user can not replay the code.
        $bridge->expects($this->once())->method('deleteNonce')->with(42);

        // With trusted proxy headers the forwarded client IP is checked, not the proxy address.
        $handler = $this->makeHandler(
            $bridge,
            ['sjl_code' => '123456'],
            ['REMOTE_ADDR' => $clientIp, 'HTTP_X_FORWARDED_FOR' => '10.0.0.9']
        );
        $handler->handleAction();

        $this->assertSame($expectedError, $handler->abortMessage);
    }
}
