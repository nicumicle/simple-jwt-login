<?php

namespace SimpleJwtLoginTests\Feature\Cli;

use SimpleJWTLogin\Libraries\JWT\JWT;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\AuditLog\AuditLogRepository;
use SimpleJWTLogin\Repositories\RefreshToken\RefreshTokenRepository;
use SimpleJwtLoginTests\Feature\TestBase;

/**
 * Runs the real `wp jwt` commands against the test site and checks what they stored and what the
 * site answers afterwards. Every test starts from the same settings.
 */
class CliCommandsTest extends TestBase
{
    private const SECRET = 'cli-feature-test-signing-key';
    private const ISSUER = 'https://issuer.cli-test.example';
    private const ISSUER_SECRET = 'cli-feature-test-issuer-secret';
    private const BASE_URL = self::API_URL . '/?rest_route=';

    /**
     * @var array<string,mixed>
     */
    private static $baseline = [];

    /**
     * @var integer
     */
    private static $adminId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::ensureApiKeyTable();
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../../Unit/Modules/Settings/fixtures/stored-settings.json'),
            true
        );
        self::$baseline = array_replace_recursive($fixture, [
            'general'   => [
                'decryption_key' => self::SECRET,
                'api_middleware' => ['enabled' => true],
                'cli'            => ['enabled' => true],
            ],
            'audit_log' => ['enabled' => false],
            'webhooks'  => ['enabled' => false],
        ]);
        self::updateSimpleJWTOption(self::$baseline);
        $login = 'cli_test_' . bin2hex(random_bytes(4));
        $created = self::runWp(['user', 'create', $login, $login . '@cli-test.example', '--role=administrator', '--porcelain']);
        self::$adminId = (int) $created['out'];
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$adminId > 0) {
            self::runWp(['user', 'delete', (string) self::$adminId, '--yes']);
        }
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->assertGreaterThan(0, self::$adminId, 'wp user create failed');
        self::updateSimpleJWTOption(self::$baseline);
    }

    public function testWebhookAddDisableEnableRemove(): void
    {
        $this->assertWp(['jwt', 'webhook', 'add', 'https://hooks.cli-test.example/a', '--events=login,register', '--method=put', '--disabled']);
        $item = $this->storedSettings()['webhooks']['items'][0];
        $this->assertSame(['https://hooks.cli-test.example/a', false, 'PUT', ['login', 'register']], [$item['url'], $item['enabled'], $item['method'], $item['events']]);

        $this->assertWp(['jwt', 'webhook', 'enable', '0']);
        $this->assertTrue($this->storedSettings()['webhooks']['items'][0]['enabled']);
        $listed = json_decode($this->assertWp(['jwt', 'webhook', 'list', '--format=json']), true);
        $this->assertSame([[
            'index' => 0, 'enabled' => true, 'method' => 'PUT', 'url' => 'https://hooks.cli-test.example/a', 'events' => ['login', 'register'],
        ]], $listed);

        $this->assertWp(['jwt', 'webhook', 'disable', '0']);
        $this->assertFalse($this->storedSettings()['webhooks']['items'][0]['enabled']);

        $this->assertWp(['jwt', 'webhook', 'remove', '0', '--yes']);
        $this->assertSame([], $this->storedSettings()['webhooks']['items']);
        $this->assertSame(1, self::runWp(['jwt', 'webhook', 'remove', '0', '--yes'])['code']);
    }

    public function testJwtRuleLetsAnotherIssuerCallTheApi(): void
    {
        $token = JWT::encode(['iss' => self::ISSUER, 'id' => self::$adminId, 'exp' => time() + 300], self::ISSUER_SECRET, 'HS256');
        // Not signed with the site key: refused before the rule exists.
        $this->assertSame(1, self::runWp(['jwt', 'call', 'GET', '/wp/v2/users/me', '--token=' . $token, '--base-url=' . self::BASE_URL])['code']);

        $this->assertWp(['jwt', 'rule', 'add', self::ISSUER, '--secret=' . self::ISSUER_SECRET, '--login-by=id', '--login-by-parameter=id']);
        $rule = $this->storedSettings()['jwt_rules']['rules'][0];
        $this->assertSame(['iss', 'iss', self::ISSUER, self::ISSUER, 1, 'id'], [
            $rule['condition_type'], $rule['condition_key'], $rule['condition_value'], $rule['iss'], $rule['login_by'], $rule['login_by_parameter'],
        ]);

        $answer = $this->callJson(['--token=' . $token]);
        $this->assertSame([200, self::$adminId], [$answer['status'], $answer['body']['id']]);

        $listed = $this->assertWp(['jwt', 'rule', 'list', '--format=json']);
        $this->assertSame(['iss equals ' . self::ISSUER], array_column(json_decode($listed, true), 'condition'));
        $this->assertStringNotContainsString(self::ISSUER_SECRET, $listed);

        $this->assertWp(['jwt', 'rule', 'remove', '0', '--yes']);
        $this->assertSame([], $this->storedSettings()['jwt_rules']['rules']);
        $this->assertSame(1, self::runWp(['jwt', 'call', 'GET', '/wp/v2/users/me', '--token=' . $token, '--base-url=' . self::BASE_URL])['code']);
    }

    public function testCallAsAUserAndAnonymously(): void
    {
        $answer = $this->callJson(['--as=' . self::$adminId]);
        $this->assertSame([200, self::$adminId], [$answer['status'], $answer['body']['id']]);

        $anonymous = self::runWp(['jwt', 'call', 'GET', '/wp/v2/users/me', '--base-url=' . self::BASE_URL, '--format=json']);
        $this->assertSame(1, $anonymous['code']);
        $this->assertSame(401, json_decode($anonymous['out'], true)['status']);
    }

    public function testApiKeyCreateUpdateRevokeDelete(): void
    {
        $created = json_decode($this->assertWp([
            'jwt', 'api-key', 'create', (string) self::$adminId, '--name=cli-test', '--permissions=read', '--expires-at=2030-01-01', '--format=json',
        ]), true);
        $keyId = (string) $created['id'];

        $this->assertWp(['jwt', 'api-key', 'update', $keyId, '--permissions=read,update']);
        $key = json_decode($this->assertWp(['jwt', 'api-key', 'get', $keyId, '--format=json']), true);
        // The options not passed are kept.
        $this->assertSame(['cli-test', ['read', 'update'], '2030-01-01 00:00:00'], [$key['name'], $key['permissions'], $key['expires_at']]);
        $this->assertArrayNotHasKey('key_hash', $key);
        $this->assertStringNotContainsString($created['key'], (string) json_encode($key));

        $this->assertWp(['jwt', 'api-key', 'update', $keyId, '--expires-at=never']);
        $this->assertNull(json_decode($this->assertWp(['jwt', 'api-key', 'get', $keyId, '--format=json']), true)['expires_at']);

        // Revoke kept its 4.3.0 behaviour: no prompt, so scripts without --yes still work.
        $this->assertWp(['jwt', 'api-key', 'revoke', $keyId]);
        $this->assertNotNull(json_decode($this->assertWp(['jwt', 'api-key', 'get', $keyId, '--format=json']), true)['revoked_at']);

        $this->assertWp(['jwt', 'api-key', 'delete', $keyId, '--yes']);
        $this->assertSame(1, self::runWp(['jwt', 'api-key', 'get', $keyId])['code']);
    }

    public function testIntegrationEnableAndDisable(): void
    {
        $this->assertWp(['jwt', 'integration', 'enable', 'wpgraphql']);
        $this->assertTrue($this->storedSettings()['integrations']['3rdparty']['wpgraphql']['enabled']);
        $listed = array_column(json_decode($this->assertWp(['jwt', 'integration', 'list', '--format=json']), true), 'enabled', 'slug');
        $this->assertTrue($listed['wpgraphql']);

        $this->assertWp(['jwt', 'integration', 'disable', 'wpgraphql']);
        $this->assertFalse($this->storedSettings()['integrations']['3rdparty']['wpgraphql']['enabled']);

        // The admin page validation applies: Google needs its credentials first.
        $google = self::runWp(['jwt', 'integration', 'enable', 'google']);
        $this->assertSame(1, $google['code']);
        $this->assertStringContainsString('Google', $google['err']);
        $this->assertEmpty($this->storedSettings()['integrations']['oauth']['google']['enabled']);
    }

    public function testRefreshTokenListShowsActiveTokensWithoutTheirValue(): void
    {
        $table = self::getTablePrefix() . RefreshTokenRepository::TABLE_SUFFIX;
        $userId = self::$adminId;
        self::$dbCon->query("INSERT INTO $table (user_id, refresh_token, expires_at, created_at) VALUES"
            . " ($userId, 'cli-test-active-token', UTC_TIMESTAMP() + INTERVAL 1 DAY, UTC_TIMESTAMP()),"
            . " ($userId, 'cli-test-expired-token', UTC_TIMESTAMP() - INTERVAL 1 DAY, UTC_TIMESTAMP() - INTERVAL 2 DAY)");
        try {
            $output = $this->assertWp(['jwt', 'refresh-token', 'list', (string) $userId, '--format=json']);
        } finally {
            self::$dbCon->query("DELETE FROM $table WHERE user_id = $userId");
        }

        $tokens = json_decode($output, true);
        $this->assertCount(1, $tokens);
        $this->assertSame(['id', 'created_at', 'expires_at'], array_keys($tokens[0]));
        $this->assertStringNotContainsString('cli-test-active-token', $output);
    }

    public function testKeyStatusShowsTheKeyKeptByARotation(): void
    {
        $status = json_decode($this->assertWp(['jwt', 'key', 'status', '--format=json']), true);
        $this->assertSame(['HS256', 'settings', true, []], [$status['algorithm'], $status['source'], $status['key_set'], $status['rotated_keys']]);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($status));
        $token = $this->assertWp(['jwt', 'generate', (string) self::$adminId, '--ttl=5']);

        $this->assertWp(['jwt', 'key', 'rotate', '--yes']);

        $status = json_decode($this->assertWp(['jwt', 'key', 'status', '--format=json']), true);
        $this->assertCount(1, $status['rotated_keys']);
        $this->assertSame('HS256', $status['rotated_keys'][0]['algorithm']);
        $this->assertGreaterThan(strtotime($status['rotated_keys'][0]['rotated_at'] . ' UTC'), strtotime($status['rotated_keys'][0]['kept_until'] . ' UTC'));
        // The token signed with the old key still works.
        $this->assertWp(['jwt', 'validate', strtok($token, "\n")]);
    }

    public function testConfigResetKeepsTheSecrets(): void
    {
        $token = $this->assertWp(['jwt', 'generate', (string) self::$adminId, '--ttl=5']);
        $this->assertWp(['jwt', 'config', 'reset', 'cors', '--yes']);
        $this->assertArrayNotHasKey('cors', $this->storedSettings());

        $refused = self::runWp(['jwt', 'config', 'reset', 'general', '--yes']);
        $this->assertSame(1, $refused['code']);
        $this->assertStringContainsString('--force', $refused['err']);
        $this->assertArrayHasKey('route_namespace', $this->storedSettings()['general']);

        $this->assertWp(['jwt', 'config', 'reset', 'general', '--force', '--yes']);
        $general = $this->storedSettings()['general'];
        $this->assertArrayNotHasKey('route_namespace', $general);
        $this->assertArrayNotHasKey('api_middleware', $general);
        $this->assertSame([self::SECRET, 'HS256'], [$general['decryption_key'], $general['jwt_algorithm']]);
        // The signing key was kept: issued tokens still work.
        $this->assertWp(['jwt', 'validate', strtok($token, "\n")]);
    }

    public function testLogListAllReadsEveryPage(): void
    {
        $table = self::getTablePrefix() . AuditLogRepository::TABLE_SUFFIX;
        if (self::$dbCon->query("SHOW TABLES LIKE '$table'")->num_rows === 0) {
            $this->markTestSkipped('The audit log table does not exist.');
        }
        $event = 'cli.test.' . bin2hex(random_bytes(4));
        $rows = implode(',', array_fill(0, 105, "('$event', 'failure', 'cli feature test')"));
        self::$dbCon->query("INSERT INTO $table (event_type, status, message) VALUES $rows");
        try {
            $all = $this->assertWp(['jwt', 'log', 'list', '--all', '--event-type=' . $event, '--format=count']);
            $page = $this->assertWp(['jwt', 'log', 'list', '--event-type=' . $event, '--format=count']);
        } finally {
            self::$dbCon->query("DELETE FROM $table WHERE event_type = '$event'");
        }

        $this->assertSame(['105', '20'], [$all, $page]);
    }

    public function testCompletionSuggestsThePluginCommands(): void
    {
        $this->assertSame('add', $this->assertWp(['jwt', 'completion', '--line=wp jwt webhook a']));
        $this->assertStringContainsString('--events=', $this->assertWp(['jwt', 'completion', '--line=wp jwt webhook add --ev']));
        $suggestions = preg_split('/\s+/', $this->assertWp(['jwt', 'completion', '--line=wp jwt ']));
        foreach (['rule', 'integration', 'refresh-token', 'call', 'completion', 'webhook'] as $command) {
            $this->assertContains($command, $suggestions);
        }
        $this->assertStringContainsString('complete -o nospace -F _wp_complete wp', $this->assertWp(['jwt', 'completion']));
    }

    /**
     * @param string[] $options
     * @return array{status: int, body: mixed}
     */
    private function callJson(array $options): array
    {
        $output = $this->assertWp(array_merge(['jwt', 'call', 'GET', '/wp/v2/users/me', '--base-url=' . self::BASE_URL, '--format=json'], $options));

        return json_decode($output, true);
    }

    /**
     * Run a wp command that must succeed.
     *
     * @param string[] $args
     * @return string Its output.
     */
    private function assertWp(array $args): string
    {
        $result = self::runWp($args);
        $this->assertSame(0, $result['code'], 'wp ' . implode(' ', $args) . "\n" . $result['out'] . "\n" . $result['err']);

        return $result['out'];
    }

    /**
     * @param string[] $args
     * @return array{code: int, out: string, err: string}
     */
    private static function runWp(array $args): array
    {
        $path = getenv('SJL_WP_PATH') ?: '/var/www/html';
        $root = function_exists('posix_geteuid') && posix_geteuid() === 0 ? ['--allow-root'] : [];
        // wp-cli's own deprecation notices (PHP 8.5) must not land in stdout, where tests parse ids and JSON.
        // WooCommerce (active in the test site) needs more than the default 128M to boot wp-cli.
        $wpCli = [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'memory_limit=512M', trim((string) shell_exec('command -v wp'))];
        $process = proc_open(array_merge($wpCli, ['--path=' . $path], $root, $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'out' => trim($out), 'err' => trim($err)];
    }

    /**
     * @return array<string,mixed>
     */
    private function storedSettings(): array
    {
        return json_decode((string) $this->getWpOptionValue(SimpleJWTLoginSettings::OPTIONS_KEY), true);
    }
}
