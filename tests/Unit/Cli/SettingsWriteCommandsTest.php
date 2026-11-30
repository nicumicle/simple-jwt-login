<?php

namespace SimpleJwtLoginTests\Unit\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use SimpleJWTLogin\Cli\ConfigResetCommand;
use SimpleJWTLogin\Cli\IntegrationCommand;
use SimpleJWTLogin\Cli\JwtRuleCommand;
use SimpleJWTLogin\Cli\WebhookCommand;
use SimpleJwtLoginTests\Unit\Modules\Abilities\AbilityTestCase;
use WP_CLI;

/**
 * Commands that save settings through SimpleJWTLoginSettings::saveSettingsArray(), with the real
 * settings classes (nested layout): webhook, rule, integration, config reset.
 */
#[RunTestsInSeparateProcesses]
class SettingsWriteCommandsTest extends AbilityTestCase
{
    /** @var array<int, array> Settings passed to updateOption() or the raw save of --force */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        WP_CLI::reset();
        RecordingAuditLog::$records = [];
        $this->saved = [];
    }

    // -------------------------------------------------------------------------
    // wp jwt webhook
    // -------------------------------------------------------------------------

    public function testWebhookAddSavesTheWebhookAndAuditsAMaskedUrl(): void
    {
        $command = $this->makeWebhookCommand($this->storedSettings());

        $command->add(['https://hooks.example.com/a?token=secret'], [
            'events'  => 'login, register',
            'method'  => 'put',
            'headers' => '[{"key":"X-Token","value":"abc"}]',
            'timeout' => '5',
        ]);

        $this->assertSame([], WP_CLI::$errors);
        $this->assertSame(['Webhook 0 added.'], WP_CLI::$successes);
        $item = $this->saved[0]['webhooks']['items'][0];
        $this->assertSame(['login', 'register'], $item['events']);
        $this->assertSame('PUT', $item['method']);
        $this->assertSame([['key' => 'X-Token', 'value' => 'abc']], $item['headers']);
        $this->assertSame(5, $item['timeout']);
        $this->assertTrue($item['enabled']);
        $this->assertSame(['webhook add'], array_column(RecordingAuditLog::$records, 'command'));
        $this->assertStringNotContainsString('secret', (string) json_encode(RecordingAuditLog::$records));
    }

    #[DataProvider('invalidWebhookProvider')]
    public function testWebhookAddRejectsInvalidInput(array $args, array $assocArgs): void
    {
        $this->makeWebhookCommand($this->storedSettings())->add($args, $assocArgs);

        $this->assertCount(1, WP_CLI::$errors);
        $this->assertSame([], $this->saved);
    }

    public static function invalidWebhookProvider(): array
    {
        return [
            'headers not json' => [['https://hooks.example.com'], ['events' => 'login', 'headers' => 'X-Token: abc']],
            'no valid event'   => [['https://hooks.example.com'], ['events' => 'nope']],
        ];
    }

    #[DataProvider('toggleProvider')]
    public function testWebhookToggleOnlyChangesTheFlag(string $method, bool $enabled): void
    {
        $command = $this->makeWebhookCommand($this->settingsWithWebhook(!$enabled));

        $command->{$method}(['0']);

        $this->assertSame([], WP_CLI::$errors);
        // The payload template stays base64 encoded once, the other fields as they were.
        $this->assertSame($this->settingsWithWebhook($enabled)['webhooks']['items'][0], $this->saved[0]['webhooks']['items'][0]);
        $this->assertSame([['command' => 'webhook ' . $method, 'status' => 'success', 'details' => ['index' => 0]]], RecordingAuditLog::$records);
    }

    public static function toggleProvider(): array
    {
        return [
            'enable'  => ['enable', true],
            'disable' => ['disable', false],
        ];
    }

    public function testWebhookRemoveAsksAndRemovesTheWebhook(): void
    {
        $this->makeWebhookCommand($this->settingsWithWebhook(true))->remove(['0'], ['yes' => true]);

        $this->assertSame(['confirm:Remove the webhook of https://hooks.example.com/a?'], WP_CLI::$lines);
        $this->assertSame([], $this->saved[0]['webhooks']['items']);
        $this->assertSame(['Webhook removed.'], WP_CLI::$successes);
    }

    #[DataProvider('webhookIndexProvider')]
    public function testWebhookWritesRejectAnUnknownIndex(string $method, array $arguments): void
    {
        $this->makeWebhookCommand($this->settingsWithWebhook(true))->{$method}(...$arguments);

        $this->assertSame(['Webhook not found. See wp jwt webhook list.'], WP_CLI::$errors);
        $this->assertSame([], $this->saved);
    }

    public static function webhookIndexProvider(): array
    {
        return [
            'remove'      => ['remove', [['1'], ['yes' => true]]],
            'enable'      => ['enable', [['1']]],
            'not a index' => ['disable', [['first']]],
        ];
    }

    // -------------------------------------------------------------------------
    // wp jwt rule
    // -------------------------------------------------------------------------

    #[DataProvider('ruleProvider')]
    public function testRuleAddNormalisesTheRuleLikeTheAdminForm(array $args, array $assocArgs, array $expected): void
    {
        $this->makeRuleCommand($this->storedSettings())->add($args, $assocArgs);

        $this->assertSame([], WP_CLI::$errors);
        $rule = $this->saved[0]['jwt_rules']['rules'][0];
        $this->assertSame($expected, array_intersect_key($rule, $expected));
        $this->assertSame(['JWT Rule added.'], WP_CLI::$successes);
    }

    public static function ruleProvider(): array
    {
        return [
            'issuer with a secret' => [
                ['https://issuer.example.com'],
                ['secret' => 'issuer-secret', 'login-by' => 'login', 'login-by-parameter' => 'username'],
                [
                    'condition_type' => 'iss', 'condition_key' => 'iss', 'condition_operator' => 'equals',
                    'condition_value' => 'https://issuer.example.com', 'algorithm' => 'HS256', 'login_by' => 2,
                    'login_by_parameter' => 'username', 'iss' => 'https://issuer.example.com',
                    'decryption_key' => 'issuer-secret', 'decryption_key_base64' => false,
                ],
            ],
            'payload claim' => [
                ['mobile'],
                ['type' => 'payload', 'key' => 'client', 'operator' => 'contains', 'secret' => 'k', 'algorithm' => 'hs512'],
                ['condition_type' => 'payload', 'condition_key' => 'client', 'condition_operator' => 'contains', 'algorithm' => 'HS512'],
            ],
        ];
    }

    public function testRuleAddGeneratesBase64RsKeysAndShowsThemOnRequest(): void
    {
        $this->makeRuleCommand($this->storedSettings())->add(['mobile'], ['type' => 'header', 'key' => 'kid', 'algorithm' => 'RS256', 'show' => true]);

        $rule = $this->saved[0]['jwt_rules']['rules'][0];
        $public = (string) base64_decode($rule['decryption_key_public'], true);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $public);
        $this->assertStringContainsString('BEGIN PRIVATE KEY', (string) base64_decode($rule['decryption_key_private'], true));
        $this->assertStringContainsString($public, implode("\n", WP_CLI::$lines));
    }

    #[DataProvider('invalidRuleProvider')]
    public function testRuleAddRejectsInvalidRules(array $args, array $assocArgs): void
    {
        $this->makeRuleCommand($this->storedSettings())->add($args, $assocArgs);

        $this->assertCount(1, WP_CLI::$errors);
        $this->assertSame([], $this->saved);
    }

    public static function invalidRuleProvider(): array
    {
        return [
            'unknown type'       => [['x'], ['type' => 'body', 'secret' => 'k']],
            'unknown algorithm'  => [['x'], ['algorithm' => 'ES256', 'secret' => 'k']],
            'empty value'        => [[''], ['secret' => 'k']],
            'payload without key' => [['x'], ['type' => 'payload', 'secret' => 'k']],
            'missing key file'   => [['x'], ['algorithm' => 'RS256', 'public-key-file' => '/nope.pem']],
        ];
    }

    public function testRuleListNeverShowsKeys(): void
    {
        $settings = $this->storedSettings(['jwt_rules' => ['rules' => [
            $this->rule('https://issuer.example.com'),
            ['condition_type' => 'payload', 'condition_key' => 'iat', 'condition_operator' => 'less_than', 'condition_value' => '1700000000',
                'algorithm' => 'HS256', 'decryption_key' => 'rotated-secret', 'login_by' => 0, 'login_by_parameter' => 'email'],
        ]]]);

        $this->makeRuleCommand($settings)->listRules([], ['format' => 'json']);

        $formatted = WP_CLI::$formatted;
        $items = $formatted[0]['items'];
        $this->assertSame(['iss equals https://issuer.example.com', 'payload.iat less_than 1700000000'], array_column($items, 'condition'));
        $this->assertSame([false, true], array_column($items, 'rotation'));
        $this->assertStringNotContainsString('secret', (string) json_encode(WP_CLI::$formatted));
    }

    #[DataProvider('removeRuleProvider')]
    public function testRuleRemoveWarnsAboutRotationRules(array $rule, string $question): void
    {
        $this->makeRuleCommand($this->storedSettings(['jwt_rules' => ['rules' => [$rule]]]))->remove(['0'], ['yes' => true]);

        $this->assertSame(['confirm:' . $question], WP_CLI::$lines);
        $this->assertSame([], $this->saved[0]['jwt_rules']['rules']);
    }

    public static function removeRuleProvider(): array
    {
        return [
            'issuer rule'   => [
                ['condition_type' => 'iss', 'condition_key' => 'iss', 'condition_value' => 'i'],
                'Tokens that match this rule stop working. Remove it?',
            ],
            'rotation rule' => [
                ['condition_type' => 'payload', 'condition_key' => 'iat', 'condition_operator' => 'less_than', 'condition_value' => '1'],
                'This rule keeps a rotated signing key: tokens issued before the rotation stop working. Remove it?',
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // wp jwt integration
    // -------------------------------------------------------------------------

    public function testIntegrationListShowsProvidersAndThirdPartyIntegrations(): void
    {
        $settings = $this->storedSettings(['integrations' => ['3rdparty' => ['wpgraphql' => ['enabled' => true]]]]);

        $this->makeIntegrationCommand($settings)->listIntegrations([], ['format' => 'json']);

        $formatted = WP_CLI::$formatted;
        $items = array_column($formatted[0]['items'], null, 'slug');
        $this->assertSame(['slug' => 'google', 'name' => 'Google', 'type' => 'oauth', 'enabled' => false], $items['google']);
        $this->assertSame(['slug' => 'wpgraphql', 'name' => 'wpgraphql', 'type' => '3rd-party', 'enabled' => true], $items['wpgraphql']);
    }

    #[DataProvider('integrationProvider')]
    public function testIntegrationToggleSavesTheFlag(string $method, string $slug, string $group, bool $enabled): void
    {
        $this->makeIntegrationCommand($this->storedSettings())->{$method}([$slug]);

        $this->assertSame([], WP_CLI::$errors);
        $this->assertSame($enabled, $this->saved[0]['integrations'][$group][$slug]['enabled']);
        $this->assertSame([['command' => 'integration ' . $method, 'status' => 'success', 'details' => ['integration' => $slug]]], RecordingAuditLog::$records);
    }

    public static function integrationProvider(): array
    {
        return [
            'enable a 3rd-party integration' => ['enable', 'wpgraphql', '3rdparty', true],
            'disable an OAuth provider'      => ['disable', 'github', 'oauth', false],
        ];
    }

    #[DataProvider('refusedIntegrationProvider')]
    public function testIntegrationToggleRefuses(string $slug, string $error): void
    {
        $this->makeIntegrationCommand($this->storedSettings())->enable([$slug]);

        $this->assertSame([$error], WP_CLI::$errors);
        $this->assertSame([], $this->saved);
    }

    public static function refusedIntegrationProvider(): array
    {
        return [
            'unknown'           => ['nope', 'Integration not found. See wp jwt integration list.'],
            'AI access level'   => ['ai_abilities', 'AI abilities have an access level: change it in wp-admin or with wp jwt config set.'],
            'invalid provider'  => ['google', 'You need to enable at least one Google option in order to enable the Google App.'],
        ];
    }

    // -------------------------------------------------------------------------
    // wp jwt config reset
    // -------------------------------------------------------------------------

    public function testResetKeepsSecretsUnlessAsked(): void
    {
        $settings = $this->storedSettings([
            'auth_codes' => ['enabled' => true, 'codes' => [['code' => 'CODE', 'role' => '', 'expiration_date' => '']]],
            'cors'       => ['enabled' => true],
        ]);

        $this->makeResetCommand($settings)->__invoke(['cors', 'auth_codes', 'general'], ['yes' => true, 'force' => true]);

        $saved = $this->saved[0];
        $this->assertArrayNotHasKey('cors', $saved);
        $this->assertSame(['codes' => $settings['auth_codes']['codes']], $saved['auth_codes']);
        $this->assertSame('fixture-secret', $saved['general']['decryption_key']);
        $this->assertArrayNotHasKey('route_namespace', $saved['general']);
        $this->assertSame($settings['_schema_version'], $saved['_schema_version']);
        $this->assertSame(['confirm:Reset cors, auth_codes, general to the defaults? Secrets are kept.'], WP_CLI::$lines);
    }

    public function testResetAllWithSecretsKeepsOnlyTheSchemaVersion(): void
    {
        $settings = $this->storedSettings();

        $this->makeResetCommand($settings)->__invoke([], ['all' => true, 'include-secrets' => true, 'yes' => true, 'force' => true]);

        $this->assertSame(['_schema_version' => $settings['_schema_version']], $this->saved[0]);
    }

    public function testResetValidatesUnlessForced(): void
    {
        $this->makeResetCommand($this->storedSettings())->__invoke(['general'], ['yes' => true]);

        $this->assertSame(['Route namespace could not be empty. Pass --force to save the defaults anyway.'], WP_CLI::$errors);
        $this->assertSame([], $this->saved);
        $this->assertSame(['failure'], array_column(RecordingAuditLog::$records, 'status'));
    }

    #[DataProvider('invalidResetProvider')]
    public function testResetRejectsUnknownSections(array $args, array $assocArgs, string $error): void
    {
        $this->makeResetCommand($this->storedSettings())->__invoke($args, $assocArgs);

        $this->assertSame([$error], WP_CLI::$errors);
        $this->assertSame([], $this->saved);
    }

    public static function invalidResetProvider(): array
    {
        return [
            'nothing to reset' => [[], ['yes' => true], 'Pass the sections to reset, or --all.'],
            'unknown section'  => [['nope'], ['yes' => true], 'Unknown sections, or sections already on their defaults: nope'],
            'schema version'   => [['_schema_version'], ['yes' => true], 'Unknown sections, or sections already on their defaults: _schema_version'],
        ];
    }

    // -------------------------------------------------------------------------
    // helpers
    // -------------------------------------------------------------------------

    private function settingsWithWebhook(bool $enabled): array
    {
        return $this->storedSettings(['webhooks' => ['enabled' => true, 'items' => [[
            'url'              => 'https://hooks.example.com/a',
            'enabled'          => $enabled,
            'method'           => 'POST',
            'events'           => ['login'],
            'headers'          => [],
            'payload_template' => base64_encode('{"user":"{{email}}"}'),
            'timeout'          => 5,
        ]]]]);
    }

    private function rule(string $issuer): array
    {
        return [
            'condition_type' => 'iss', 'condition_key' => 'iss', 'condition_operator' => 'equals', 'condition_value' => $issuer,
            'iss' => $issuer, 'algorithm' => 'HS256', 'decryption_key' => 'issuer-secret', 'login_by' => 0, 'login_by_parameter' => 'email',
        ];
    }

    /**
     * @return array{0: \SimpleJWTLogin\Modules\SimpleJWTLoginSettings, 1: \SimpleJWTLogin\Repositories\Wordpress\Repository}
     */
    private function dependencies(array $stored): array
    {
        $wordPressData = $this->makeWordPressDataStub($stored);
        $wordPressData->method('updateOption')->willReturnCallback(function ($key, $value) {
            $this->assertSame('simple_jwt_login_settings', $key);
            $this->saved[] = json_decode((string) $value, true);
            return true;
        });

        return [$this->makeSettings($wordPressData), $wordPressData];
    }

    private function makeWebhookCommand(array $stored): WebhookCommand
    {
        return new class (...$this->dependencies($stored)) extends WebhookCommand {
            /** @var mixed */
            private $jwtSettings;
            /** @var mixed */
            private $wordPressData;

            public function __construct($jwtSettings, $wordPressData)
            {
                $this->jwtSettings = $jwtSettings;
                $this->wordPressData = $wordPressData;
            }

            protected function createSettings(): \SimpleJWTLogin\Modules\SimpleJWTLoginSettings
            {
                return $this->jwtSettings;
            }

            protected function createWordPressData()
            {
                return $this->wordPressData;
            }

            protected function createAuditLog(): \SimpleJWTLogin\Cli\CliAuditLog
            {
                return new RecordingAuditLog();
            }
        };
    }

    private function makeRuleCommand(array $stored): JwtRuleCommand
    {
        return new class (...$this->dependencies($stored)) extends JwtRuleCommand {
            /** @var mixed */
            private $jwtSettings;
            /** @var mixed */
            private $wordPressData;

            public function __construct($jwtSettings, $wordPressData)
            {
                $this->jwtSettings = $jwtSettings;
                $this->wordPressData = $wordPressData;
            }

            protected function createSettings(): \SimpleJWTLogin\Modules\SimpleJWTLoginSettings
            {
                return $this->jwtSettings;
            }

            protected function createWordPressData()
            {
                return $this->wordPressData;
            }

            protected function createAuditLog(): \SimpleJWTLogin\Cli\CliAuditLog
            {
                return new RecordingAuditLog();
            }
        };
    }

    private function makeIntegrationCommand(array $stored): IntegrationCommand
    {
        return new class (...$this->dependencies($stored)) extends IntegrationCommand {
            /** @var mixed */
            private $jwtSettings;
            /** @var mixed */
            private $wordPressData;

            public function __construct($jwtSettings, $wordPressData)
            {
                $this->jwtSettings = $jwtSettings;
                $this->wordPressData = $wordPressData;
            }

            protected function createSettings(): \SimpleJWTLogin\Modules\SimpleJWTLoginSettings
            {
                return $this->jwtSettings;
            }

            protected function createWordPressData()
            {
                return $this->wordPressData;
            }

            protected function createAuditLog(): \SimpleJWTLogin\Cli\CliAuditLog
            {
                return new RecordingAuditLog();
            }
        };
    }

    private function makeResetCommand(array $stored): ConfigResetCommand
    {
        return new class (...$this->dependencies($stored)) extends ConfigResetCommand {
            /** @var mixed */
            private $jwtSettings;
            /** @var mixed */
            private $wordPressData;

            public function __construct($jwtSettings, $wordPressData)
            {
                $this->jwtSettings = $jwtSettings;
                $this->wordPressData = $wordPressData;
            }

            protected function createSettings(): \SimpleJWTLogin\Modules\SimpleJWTLoginSettings
            {
                return $this->jwtSettings;
            }

            protected function createWordPressData()
            {
                return $this->wordPressData;
            }

            protected function createAuditLog(): \SimpleJWTLogin\Cli\CliAuditLog
            {
                return new RecordingAuditLog();
            }
        };
    }
}
