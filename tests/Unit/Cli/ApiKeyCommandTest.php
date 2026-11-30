<?php

namespace SimpleJwtLoginTests\Unit\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Cli\ApiKeyCommand;
use SimpleJWTLogin\Repositories\ApiKey\ApiKeyRepositoryInterface;
use SimpleJWTLogin\Services\ApiKeys\BaseApiKeyService;
use SimpleJWTLogin\Services\ApiKeys\DeleteApiKeyService;
use SimpleJWTLogin\Services\ApiKeys\UpdateApiKeyService;
use WP_CLI;

class ApiKeyCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WP_CLI::reset();
        RecordingAuditLog::$records = [];
    }

    public function testListShowsOnlyTheKeyPrefix(): void
    {
        $repository = $this->createStub(ApiKeyRepositoryInterface::class);
        $repository->method('findAll')->willReturn(['total' => 1, 'items' => [(object) [
            'id' => '3', 'user_id' => '1', 'name' => 'ci', 'key_prefix' => 'sjl_abcd', 'key_hash' => 'HASH',
            'permissions' => '["read"]', 'expires_at' => null, 'last_used_at' => null, 'revoked_at' => null,
        ]]]);

        $this->makeCommand($repository)->listKeys([], ['format' => 'json', 'fields' => 'id,key_prefix,permissions,key_hash']);

        $formatted = WP_CLI::$formatted;
        $item = $formatted[0]['items'][0];
        $this->assertSame('json', $formatted[0]['format']);
        $this->assertSame('sjl_abcd****', $item['key_prefix']);
        $this->assertSame(['read'], $item['permissions']);
        // Asking for it by --fields must not print the hash.
        $this->assertNull($item['key_hash']);
    }

    public function testRevokeUnknownKey(): void
    {
        $repository = $this->createMock(ApiKeyRepositoryInterface::class);
        $repository->method('findById')->willReturn(null);
        $repository->expects($this->never())->method('revokeById');

        $this->makeCommand($repository)->revoke(['9']);

        $this->assertSame(['API key not found.'], WP_CLI::$errors);
    }

    public function testRevokeKey(): void
    {
        $repository = $this->createMock(ApiKeyRepositoryInterface::class);
        $repository->method('findById')->willReturn((object) ['id' => 9]);
        $repository->expects($this->once())->method('revokeById')->with(9)->willReturn(true);

        $this->makeCommand($repository)->revoke(['9']);

        // Scripts written for 4.3.0 call it without --yes: no prompt.
        $this->assertSame([], WP_CLI::$lines);
        $this->assertSame(['API key revoked successfully.'], WP_CLI::$successes);
        $this->assertSame([['command' => 'api-key revoke', 'status' => 'success', 'details' => ['id' => 9]]], RecordingAuditLog::$records);
    }

    public function testGetShowsOneKeyWithoutItsHash(): void
    {
        $this->makeCommand($this->repositoryWithKey())->get(['3'], ['format' => 'json']);

        $this->assertSame([
            '{"id":"3","user_id":"7","name":"ci","key_prefix":"sjl_abcd****","permissions":["read"],'
            . '"expires_at":"2030-01-01 00:00:00","last_used_at":null,"revoked_at":null}',
        ], WP_CLI::$lines);
    }

    #[DataProvider('updateProvider')]
    public function testUpdateKeepsTheOptionsNotPassed(array $assocArgs, array $expected): void
    {
        $command = $this->makeCommand($this->repositoryWithKey());

        $command->update(['3'], $assocArgs);

        $this->assertSame([], WP_CLI::$errors);
        $this->assertSame([['api-key update', UpdateApiKeyService::class, 3, $expected]], $command->calls);
    }

    public static function updateProvider(): array
    {
        $current = ['id' => 3, 'name' => 'ci', 'permissions' => ['read'], 'expires_at' => '2030-01-01 00:00:00'];

        return [
            'permissions only' => [['permissions' => 'read, update'], array_replace($current, ['permissions' => ['read', 'update']])],
            'name only'        => [['name' => 'deploy'], array_replace($current, ['name' => 'deploy'])],
            'no expiration'    => [['expires-at' => 'never'], array_replace($current, ['expires_at' => null])],
        ];
    }

    public function testDeleteAsksFirst(): void
    {
        $command = $this->makeCommand($this->repositoryWithKey());

        $command->delete(['3'], ['yes' => true]);

        $this->assertSame(['confirm:Requests that send this API key will fail. Delete it?'], WP_CLI::$lines);
        $this->assertSame([['api-key delete', DeleteApiKeyService::class, 3, ['id' => 3]]], $command->calls);
    }

    #[DataProvider('unknownKeyProvider')]
    public function testUnknownKeyIsRejected(string $method, array $arguments): void
    {
        $repository = $this->createStub(ApiKeyRepositoryInterface::class);
        $repository->method('findById')->willReturn(null);
        $command = $this->makeCommand($repository);

        $command->{$method}(...$arguments);

        $this->assertSame(['API key not found.'], WP_CLI::$errors);
        $this->assertSame([], $command->calls);
    }

    public static function unknownKeyProvider(): array
    {
        return [
            'get'       => ['get', [['3'], []]],
            'update'    => ['update', [['3'], ['name' => 'x']]],
            'delete'    => ['delete', [['3'], ['yes' => true]]],
            'not an id' => ['delete', [['three'], ['yes' => true]]],
        ];
    }

    private function repositoryWithKey(): ApiKeyRepositoryInterface
    {
        $repository = $this->createStub(ApiKeyRepositoryInterface::class);
        $repository->method('findById')->willReturn((object) [
            'id' => '3', 'user_id' => '7', 'name' => 'ci', 'key_prefix' => 'sjl_abcd', 'key_hash' => 'HASH',
            'permissions' => '["read"]', 'expires_at' => '2030-01-01 00:00:00', 'last_used_at' => null, 'revoked_at' => null,
        ]);

        return $repository;
    }

    private function makeCommand(ApiKeyRepositoryInterface $repository): ApiKeyCommand
    {
        return new class ($repository) extends ApiKeyCommand {
            /** @var array Services run: [command, service class, key id, request] */
            public $calls = [];

            protected function runKeyService($command, BaseApiKeyService $service, $key, array $request)
            {
                $this->calls[] = [$command, get_class($service), (int) $key->id, $request];
            }

            protected function createAuditLog(): \SimpleJWTLogin\Cli\CliAuditLog
            {
                return new RecordingAuditLog();
            }

            /** @var mixed */
            private $repository;

            public function __construct($repository)
            {
                $this->repository = $repository;
            }

            protected function createApiKeyRepository(): ApiKeyRepositoryInterface
            {
                return $this->repository;
            }
        };
    }
}
