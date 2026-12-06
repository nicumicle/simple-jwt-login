<?php

namespace SimpleJwtLoginTests\Unit\Modules\Settings;

use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Modules\Settings\SettingsErrors;
use SimpleJWTLogin\Modules\Settings\SettingsTabRegistry;

class SettingsTabRegistryTest extends TestCase
{
    public function testEveryTabHasAUniqueIndexAndAnExistingView(): void
    {
        $indexes = array_column(SettingsTabRegistry::pages(), 'index');
        $this->assertSame(array_values(array_unique($indexes)), $indexes);

        $viewsDir = dirname(__DIR__, 4) . '/simple-jwt-login/views/';
        foreach (SettingsTabRegistry::views() as $view) {
            $this->assertFileExists($viewsDir . $view);
        }
    }

    public function testPermissionsTabIsListedInASidebarGroup(): void
    {
        $this->assertSame(
            'security/permissions-view.php',
            SettingsTabRegistry::views()[SettingsErrors::PREFIX_PERMISSIONS]
        );

        $groupIndexes = [];
        foreach (SettingsTabRegistry::sidebar() as $node) {
            if ($node['type'] === 'group') {
                $groupIndexes = array_merge($groupIndexes, array_column($node['items'], 'index'));
            }
        }
        $this->assertContains(SettingsErrors::PREFIX_PERMISSIONS, $groupIndexes);
    }
}
