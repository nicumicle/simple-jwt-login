<?php

namespace SimpleJwtLoginTests\Unit\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Cli\CallCommand;
use SimpleJWTLogin\Cli\CompletionCommand;
use SimpleJWTLogin\Cli\LogCommand;
use SimpleJWTLogin\Cli\RefreshTokenCommand;
use SimpleJWTLogin\Cli\TokenService;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\AuditLog\AuditLogRepository;
use SimpleJWTLogin\Repositories\RefreshToken\Repository as RefreshTokenRepository;
use SimpleJWTLogin\Repositories\Wordpress\Repository as WordPressDataInterface;
use WP_CLI;

/**
 * wp jwt refresh-token, log list --all, call and completion.
 */
class ToolCommandsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WP_CLI::reset();
        RecordingAuditLog::$records = [];
        \WP_CLI\Completions::$lines = [];
    }

    // -------------------------------------------------------------------------
    // wp jwt refresh-token list
    // -------------------------------------------------------------------------

    public function testRefreshTokenListNeverShowsTheToken(): void
    {
        $repository = $this->createMock(RefreshTokenRepository::class);
        $repository->expects($this->once())->method('findActiveByUserId')->with(7)->willReturn([
            (object) ['id' => '2', 'created_at' => '2026-01-02 00:00:00', 'expires_at' => '2026-01-16 00:00:00', 'refresh_token' => 'HASH'],
        ]);

        $this->makeRefreshTokenCommand($repository, (object) ['ID' => 7])->listTokens(['7'], ['format' => 'json', 'fields' => 'id,refresh_token']);

        $formatted = WP_CLI::$formatted;
        $this->assertSame([['id' => '2', 'refresh_token' => null]], $formatted[0]['items']);
    }

    public function testRefreshTokenListOfAnUnknownUser(): void
    {
        $repository = $this->createMock(RefreshTokenRepository::class);
        $repository->expects($this->never())->method('findActiveByUserId');

        $this->makeRefreshTokenCommand($repository, null)->listTokens(['nobody'], []);

        $this->assertSame(['User not found: nobody'], WP_CLI::$errors);
    }

    // -------------------------------------------------------------------------
    // wp jwt log list --all
    // -------------------------------------------------------------------------

    public function testLogListAllReadsEveryPage(): void
    {
        $repository = $this->createMock(AuditLogRepository::class);
        $repository->expects($this->exactly(3))->method('findPaginated')->willReturnCallback(function ($filters, $page, $perPage) {
            $this->assertSame(['status' => 'failure'], $filters);
            $this->assertSame(100, $perPage);
            $count = $page < 3 ? 100 : 5;
            return ['total' => 205, 'items' => array_fill(0, $count, (object) ['id' => $page])];
        });

        $this->makeLogCommand($repository)->listEntries([], ['all' => true, 'status' => 'failure', 'page' => '2', 'format' => 'count']);

        $formatted = WP_CLI::$formatted;
        $this->assertCount(205, $formatted[0]['items']);
    }

    // -------------------------------------------------------------------------
    // wp jwt call
    // -------------------------------------------------------------------------

    public function testCallSendsAShortLivedJwtOfTheUser(): void
    {
        $command = $this->makeCallCommand(['response' => ['code' => 200], 'body' => '{"id":7}']);

        $command->__invoke(['get', 'wp/v2/users/me'], ['as' => 'editor', 'body' => '{"a":1}', 'headers' => '{"X-A":"b"}']);

        $this->assertSame([], WP_CLI::$errors);
        $this->assertSame('https://site.test/wp-json/wp/v2/users/me', $command->sent[0][0]);
        $this->assertSame([
            'method'    => 'GET',
            'headers'   => ['X-A' => 'b', 'Content-Type' => 'application/json', 'Authorization' => 'Bearer JWT-editor'],
            'timeout'   => 30,
            'sslverify' => true,
            'body'      => '{"a":1}',
        ], $command->sent[0][1]);
        // 5 minutes, without a refresh token.
        $this->assertSame([['editor', 5]], $command->issued);
        $this->assertSame(['HTTP 200', "{\n    \"id\": 7\n}"], WP_CLI::$lines);
        $this->assertNull(WP_CLI::$exitCode);
        $this->assertStringNotContainsString('JWT-editor', (string) json_encode(RecordingAuditLog::$records));
    }

    public function testCallMasksTheRouteQueryInTheAuditLogOnly(): void
    {
        $command = $this->makeCallCommand(['response' => ['code' => 200], 'body' => '{}']);

        $command->__invoke(['GET', '/wp/v2/users/me?JWT=route-token&x'], ['token' => 'T', 'base-url' => 'http://localhost/wp-json']);

        $this->assertSame('http://localhost/wp-json/wp/v2/users/me?JWT=route-token&x', $command->sent[0][0]);
        $this->assertSame(['/wp/v2/users/me?JWT=********&x'], array_column(array_column(RecordingAuditLog::$records, 'details'), 'route'));
    }

    public function testCallExitsWithOneOnAnError(): void
    {
        $command = $this->makeCallCommand(['response' => ['code' => 401], 'body' => 'nope']);

        $command->__invoke(['DELETE', '/wp/v2/posts/1'], ['token' => 'T', 'base-url' => 'http://localhost/wp-json/', 'insecure' => true, 'format' => 'json']);

        $this->assertSame('http://localhost/wp-json/wp/v2/posts/1', $command->sent[0][0]);
        $this->assertSame(['Authorization' => 'Bearer T'], $command->sent[0][1]['headers']);
        $this->assertFalse($command->sent[0][1]['sslverify']);
        $this->assertSame(['{"status":401,"body":"nope"}'], WP_CLI::$lines);
        $this->assertSame(1, WP_CLI::$exitCode);
    }

    #[DataProvider('invalidCallProvider')]
    public function testCallRejectsInvalidRequests(array $args, array $assocArgs): void
    {
        $command = $this->makeCallCommand(['response' => ['code' => 200], 'body' => '']);

        $command->__invoke($args, $assocArgs);

        $this->assertCount(1, WP_CLI::$errors);
        $this->assertSame([], $command->sent);
    }

    public static function invalidCallProvider(): array
    {
        return [
            'unknown method'   => [['FETCH', '/wp/v2/posts'], []],
            'no route'         => [['GET'], []],
            'as and token'     => [['GET', '/wp/v2/posts'], ['as' => 'admin', 'token' => 'T']],
            'body not json'    => [['POST', '/wp/v2/posts'], ['body' => 'title=x']],
            'headers not json' => [['GET', '/wp/v2/posts'], ['headers' => 'X-A: b']],
            'headers a list'   => [['GET', '/wp/v2/posts'], ['headers' => '["X-A: b"]']],
        ];
    }

    public function testCallSendsEveryHeaderAndKeepsTheirContentType(): void
    {
        $command = $this->makeCallCommand(['response' => ['code' => 200], 'body' => '']);

        $command->__invoke(['POST', '/x'], ['token' => 'T', 'body' => '{}', 'headers' => '{"X-A":"1","X-B":"2","content-type":"application/merge-patch+json"}']);

        $this->assertSame(
            ['X-A' => '1', 'X-B' => '2', 'content-type' => 'application/merge-patch+json', 'Authorization' => 'Bearer T'],
            $command->sent[0][1]['headers']
        );
    }

    // -------------------------------------------------------------------------
    // wp jwt completion
    // -------------------------------------------------------------------------

    #[DataProvider('completionLineProvider')]
    public function testCompletionCompletesTheLineUpToTheCursor(array $assocArgs, string $expected): void
    {
        (new CompletionCommand())->__invoke([], $assocArgs);

        $this->assertSame([$expected], \WP_CLI\Completions::$lines);
        $this->assertSame([], WP_CLI::$lines);
    }

    public static function completionLineProvider(): array
    {
        return [
            'whole line'   => [['line' => 'wp jwt key r'], 'wp jwt key r'],
            'cursor point' => [['line' => 'wp jwt key rotate', 'point' => '9'], 'wp jwt ke'],
        ];
    }

    #[DataProvider('completionScriptProvider')]
    public function testCompletionPrintsTheShellScript(array $assocArgs, array $expected): void
    {
        (new CompletionCommand())->__invoke([], $assocArgs);

        $this->assertSame($expected, WP_CLI::$lines);
    }

    public static function completionScriptProvider(): array
    {
        return [
            'bash' => [[], [CompletionCommand::BASH_SCRIPT]],
            'zsh'  => [['shell' => 'zsh'], ['autoload -U +X bashcompinit && bashcompinit', CompletionCommand::BASH_SCRIPT]],
        ];
    }

    public function testCompletionScriptAsksThePluginForWpJwtLinesOnly(): void
    {
        $this->assertStringContainsString('wp jwt completion --line="$COMP_LINE"', CompletionCommand::BASH_SCRIPT);
        $this->assertStringContainsString('wp cli completions --line="$COMP_LINE"', CompletionCommand::BASH_SCRIPT);
        $this->assertStringContainsString('complete -o nospace -F _wp_complete wp', CompletionCommand::BASH_SCRIPT);
    }

    // -------------------------------------------------------------------------
    // helpers
    // -------------------------------------------------------------------------

    private function makeWordPressData(?object $user): WordPressDataInterface
    {
        $wordPressData = $this->createStub(WordPressDataInterface::class);
        $wordPressData->method('getUserDetailsById')->willReturn($user);
        $wordPressData->method('isInstanceOfuser')->willReturnCallback(function ($user) {
            return is_object($user);
        });
        $wordPressData->method('getUserProperty')->willReturnCallback(function ($user, $property) {
            return $user->{$property};
        });

        return $wordPressData;
    }

    private function makeRefreshTokenCommand(RefreshTokenRepository $repository, ?object $user): RefreshTokenCommand
    {
        return new class ($repository, $this->makeWordPressData($user)) extends RefreshTokenCommand {
            /** @var mixed */
            private $repository;
            /** @var mixed */
            private $wordPressData;

            public function __construct($repository, $wordPressData)
            {
                $this->repository = $repository;
                $this->wordPressData = $wordPressData;
            }

            protected function createRefreshTokenRepository(): RefreshTokenRepository
            {
                return $this->repository;
            }

            protected function createWordPressData()
            {
                return $this->wordPressData;
            }
        };
    }

    private function makeLogCommand(AuditLogRepository $repository): LogCommand
    {
        return new class ($repository, $this->createStub(SimpleJWTLoginSettings::class)) extends LogCommand {
            /** @var mixed */
            private $repository;
            /** @var mixed */
            private $jwtSettings;

            public function __construct($repository, $jwtSettings)
            {
                $this->repository = $repository;
                $this->jwtSettings = $jwtSettings;
            }

            protected function createAuditLogRepository(): AuditLogRepository
            {
                return $this->repository;
            }

            protected function createSettings(): SimpleJWTLoginSettings
            {
                return $this->jwtSettings;
            }
        };
    }

    private function makeCallCommand(array $response): CallCommand
    {
        $tokenService = $this->createStub(TokenService::class);

        return new class ($response, $tokenService) extends CallCommand {
            /** @var array Requests sent: [url, args] */
            public $sent = [];
            /** @var array JWTs issued: [user, ttl] */
            public $issued = [];
            /** @var array */
            private $response;
            /** @var mixed */
            private $tokenService;

            public function __construct(array $response, $tokenService)
            {
                $this->response = $response;
                $this->tokenService = $tokenService;
                $this->tokenService->method('issueJwt')->willReturnCallback(function ($user, $ttl) {
                    $this->issued[] = [$user, $ttl];
                    return 'JWT-' . $user;
                });
            }

            protected function findUser($identifier)
            {
                return $identifier;
            }

            protected function createTokenService(): TokenService
            {
                return $this->tokenService;
            }

            protected function createAuditLog(): \SimpleJWTLogin\Cli\CliAuditLog
            {
                return new RecordingAuditLog();
            }

            protected function sendRequest($url, array $requestArgs)
            {
                $this->sent[] = [$url, $requestArgs];
                return $this->response;
            }

            protected function restUrl(): string
            {
                return 'https://site.test/wp-json/';
            }
        };
    }
}
