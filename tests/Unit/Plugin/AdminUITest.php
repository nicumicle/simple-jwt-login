<?php

namespace SimpleJwtLoginTests\Unit\Plugin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Plugin\AdminUI;
use SimpleJWTLogin\Repositories\ApiKey\ApiKeyRepository;
use SimpleJWTLogin\Repositories\AuditLog\AuditLogRepository;
use SimpleJWTLogin\Repositories\RevokedToken\RevokedTokenRepository;
use SimpleJWTLogin\Repositories\WebhookLog\WebhookLogRepository;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;

class AdminUITest extends TestCase
{
    /**
     * [POST, expected status message (null = contains max_input_vars), status bar shown]
     */
    public static function formSubmissionProvider(): array
    {
        return [
            'no submission'  => [[], 'Settings successfully saved', false],
            'cut-off form'   => [['_wpnonce' => 'nonce'], null, true],
            // Reaches the save, which then refuses the (stubbed) invalid nonce.
            'complete form'  => [
                ['_wpnonce' => 'nonce', 'sjl_form_complete' => '1'],
                'Something is wrong. We can not save the settings.',
                true,
            ],
        ];
    }

    /**
     * PHP drops the fields after max_input_vars: a form without its last field must never be saved.
     */
    #[DataProvider('formSubmissionProvider')]
    public function testCutOffFormIsNotSaved(array $post, ?string $expectedMessage, bool $showStatusBar): void
    {
        $wordPressData = $this->createStub(WordPressDataInterface::class);
        $wordPressData->method('getOptionFromDatabase')->willReturn(json_encode([]));
        $wordPressData->method('checkNonce')->willReturn(false);

        $adminUI = new class (
            [],
            $post,
            new SimpleJWTLoginSettings($wordPressData),
            $this->createStub(AuditLogRepository::class),
            $this->createStub(WebhookLogRepository::class),
            $this->createStub(ApiKeyRepository::class),
            $this->createStub(RevokedTokenRepository::class)
        ) extends AdminUI {
            public function viewData()
            {
                return $this->buildViewData();
            }
        };

        $viewData = $adminUI->viewData();

        $this->assertFalse($viewData['saved']);
        $this->assertSame($showStatusBar, $viewData['showStatusBar']);
        if ($expectedMessage === null) {
            $this->assertStringContainsString('max_input_vars', $viewData['message']);
            return;
        }
        $this->assertSame($expectedMessage, $viewData['message']);
    }
}
