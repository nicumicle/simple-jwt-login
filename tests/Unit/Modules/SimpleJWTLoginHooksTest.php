<?php

namespace SimpleJwtLoginTests\Unit\Modules;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Modules\SimpleJWTLoginHooks;

class SimpleJWTLoginHooksTest extends TestCase
{
    #[DataProvider('hooksProvider')]
    public function testHookHasRequiredFields(array $hook): void
    {
        $this->assertArrayHasKey('name', $hook);
        $this->assertArrayHasKey('type', $hook);
        $this->assertArrayHasKey('parameters', $hook);
        $this->assertArrayHasKey('description', $hook);
    }

    public function testUserCanFilterIsListed(): void
    {
        $hooks = array_column(SimpleJWTLoginHooks::getHooksDetails(), null, 'name');

        $this->assertArrayHasKey(SimpleJWTLoginHooks::HOOK_USER_CAN, $hooks);
        $hook = $hooks[SimpleJWTLoginHooks::HOOK_USER_CAN];
        $this->assertSame('simple_jwt_login_user_can', $hook['name']);
        $this->assertSame('filter', $hook['type']);
        $this->assertSame(['bool $allowed', 'string $action', 'WP_User|null $user'], $hook['parameters']);
        $this->assertSame('bool $allowed', $hook['return']);
        $this->assertArrayNotHasKey('simple_jwt_login_user_can_authenticate', $hooks, 'Replaced before release.');
    }

    /**
     * @return array<string, array{array}>
     */
    public static function hooksProvider(): array
    {
        $cases = [];
        foreach (SimpleJWTLoginHooks::getHooksDetails() as $hook) {
            $cases[$hook['name']] = [$hook];
        }
        return $cases;
    }
}
