<?php

namespace SimpleJwtLoginTests\Feature\Permissions;

use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJWTLogin\Modules\Settings\SettingsErrors;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * Security > Permissions saved through the real admin settings form (wp-admin, nonce, every section).
 */
class AdminFormPermissionsTest extends FeatureTestCase
{
    use PermissionFixtures;

    private const PAGE = '/wp-admin/admin.php?page=main-page-simple-jwt-login-plugin';

    private const ACTIONS = ['get_jwt', 'autologin', 'reset_password', 'delete_user', 'api_keys', 'oauth'];

    /**
     * @var CookieJar|null
     */
    private $jar = null;

    /**
     * Every rule case for every action card.
     *
     * @return array<string, array{string, array<string,mixed>, array<string,mixed>}>
     */
    public static function savedProvider(): array
    {
        $custom = self::$customRole;
        $cases  = [
            'checked roles and other roles are merged' => [
                [
                    'enabled'       => '1',
                    'mode'          => 'allow',
                    'roles][]'      => ['editor', 'subscriber'],
                    'other_roles'   => ' ' . $custom . ', author ,editor,, ',
                    'block_no_role' => '1',
                ],
                ['enabled' => true, 'mode' => 'allow', 'roles' => ['editor', 'subscriber', $custom, 'author'], 'block_no_role' => true],
            ],
            'other roles only' => [
                ['mode' => 'deny', 'other_roles' => $custom],
                ['enabled' => false, 'mode' => 'deny', 'roles' => [$custom], 'block_no_role' => false],
            ],
            'nothing selected stores an empty list' => [
                ['mode' => 'deny'],
                ['enabled' => false, 'mode' => 'deny', 'roles' => [], 'block_no_role' => false],
            ],
        ];
        $rows = [];
        foreach (self::ACTIONS as $action) {
            foreach ($cases as $name => [$fields, $expected]) {
                $rows[$action . ': ' . $name] = [$action, $fields, $expected];
            }
        }

        return $rows;
    }

    /**
     * @param array<string,mixed> $fields   card fields, without the "permission_<action>[" prefix
     * @param array<string,mixed> $expected
     */
    #[DataProvider('savedProvider')]
    #[TestDox('The admin form saves a rule card ($_dataName)')]
    public function testAdminFormSavesARuleCard(string $action, array $fields, array $expected): void
    {
        $posted = [];
        foreach ($fields as $key => $value) {
            $posted['permission_' . $action . '[' . $key . ']'] = $value;
        }

        $html = $this->postForm($this->openForm(SettingsErrors::PREFIX_PERMISSIONS), $posted);

        $this->assertStringContainsString('Settings successfully saved', $html);
        $this->assertSame($expected, $this->storedPermissions()[$action]);
        foreach (array_diff(self::ACTIONS, [$action]) as $otherAction) {
            $this->assertFalse($this->storedPermissions()[$otherAction]['enabled'], 'Cards are independent.');
        }
    }

    #[TestDox('The admin form saves the token lifetimes and allowed IPs per role')]
    public function testAdminFormSavesLifetimesAndIps(): void
    {
        $html = $this->postForm($this->openForm(SettingsErrors::PREFIX_PERMISSIONS), [
            'permission_token_lifetime[enabled]'                    => '1',
            'permission_token_lifetime[roles][editor][jwt_ttl]'     => '15',
            'permission_token_lifetime[roles][editor][refresh_ttl]' => '',
            'permission_token_lifetime[roles][author][refresh_ttl]' => '90',
            'permission_role_ips[enabled]'                          => '1',
            'permission_role_ips[roles][editor]'                    => '10.0.0.1, 10.0.*.*',
            'permission_role_ips[roles][author]'                    => ' ',
        ]);

        $this->assertStringContainsString('Settings successfully saved', $html);
        $stored = $this->storedPermissions();
        // Roles are stored in page order.
        ksort($stored['token_lifetime']['roles']);
        $this->assertSame(['enabled' => true, 'roles' => ['author' => ['refresh_ttl' => 90], 'editor' => ['jwt_ttl' => 15]]], $stored['token_lifetime']);
        $this->assertSame(['enabled' => true, 'roles' => ['editor' => '10.0.0.1, 10.0.*.*']], $stored['role_ips']);
    }

    /**
     * @return array<string, array{array<string,mixed>, string}>
     */
    public static function invalidProvider(): array
    {
        $rolesError    = 'Permissions must use role names of at most 64 characters';
        $lifetimeError = 'Token lifetimes per role must be whole numbers of minutes from 1 to 525600 (one year).';

        return [
            'unknown mode (24002)'                => [
                ['permission_autologin[mode]' => 'block'],
                'The permission mode must be &quot;allow&quot; or &quot;deny&quot;.',
            ],
            'comma inside a checked role (24001)' => [
                ['permission_get_jwt[roles][]' => ['editor,admin']],
                $rolesError,
            ],
            'quote in other roles (24001)'        => [
                ['permission_delete_user[other_roles]' => 'Shop "Manager"'],
                $rolesError,
            ],
            'role longer than 64 characters (24001)' => [
                ['permission_oauth[other_roles]' => str_repeat('r', 65)],
                $rolesError,
            ],
            'zero lifetime (24003)'               => [
                ['permission_token_lifetime[roles][editor][jwt_ttl]' => '0'],
                $lifetimeError,
            ],
            'text lifetime (24003)'               => [
                ['permission_token_lifetime[roles][author][refresh_ttl]' => 'soon'],
                $lifetimeError,
            ],
            'lifetime over one year (24003)'      => [
                ['permission_token_lifetime[roles][editor][refresh_ttl]' => '525601'],
                $lifetimeError,
            ],
            'bracket in an IP role name (24001)'  => [
                ['permission_role_ips[roles][a[b]]' => '10.0.0.1'],
                $rolesError,
            ],
            'unknown role picked (24001)'         => [
                ['permission_get_jwt[roles][]' => ['dummy-role']],
                'Role &quot;dummy-role&quot; does not exist in WordPress.',
            ],
            'unknown role next to a known one (24001)' => [
                ['permission_api_keys[roles][]' => ['editor', 'dummy-role']],
                'Role &quot;dummy-role&quot; does not exist in WordPress.',
            ],
            'role names are case-sensitive (24001)' => [
                ['permission_reset_password[roles][]' => ['Editor']],
                'Role &quot;Editor&quot; does not exist in WordPress.',
            ],
            'unknown role in other roles (24001)' => [
                ['permission_autologin[other_roles]' => 'Shop Manager'],
                'Role &quot;Shop Manager&quot; does not exist in WordPress.',
            ],
            'unknown role with a lifetime (24001)' => [
                ['permission_token_lifetime[roles][dummy-role][jwt_ttl]' => '15'],
                'Role &quot;dummy-role&quot; does not exist in WordPress.',
            ],
            'unknown role with allowed IPs (24001)' => [
                ['permission_role_ips[roles][dummy-role]' => '10.0.0.1'],
                'Role &quot;dummy-role&quot; does not exist in WordPress.',
            ],
            'host name as IP (24004)'             => [
                ['permission_role_ips[roles][editor]' => 'example.com'],
                'Allowed IPs per role must be IP addresses separated by commas',
            ],
        ];
    }

    /**
     * @param array<string,mixed> $fields
     */
    #[DataProvider('invalidProvider')]
    #[TestDox('The admin form refuses invalid permissions and saves nothing ($_dataName)')]
    public function testAdminFormRefusesInvalidPermissions(array $fields, string $message): void
    {
        $form   = $this->openForm(SettingsErrors::PREFIX_PERMISSIONS);
        $before = $this->getWpOptionValue('simple_jwt_login_settings');

        $html = $this->postForm($form, $fields);

        $this->assertStringContainsString($message, $html);
        // The error opens the Permissions page, where the fields are.
        $this->assertSame(1, $this->xpath($html)->query(
            '//a[@data-index="' . SettingsErrors::PREFIX_PERMISSIONS . '" and contains(@class, "active")]'
        )->length);
        $this->assertStringNotContainsString('Settings successfully saved', $html);
        $this->assertSame($before, $this->getWpOptionValue('simple_jwt_login_settings'));
    }

    #[TestDox('The Permissions page shows one card per rule, the lifetime and the IP cards, with unique ids')]
    public function testPermissionsPageCards(): void
    {
        $this->openForm(SettingsErrors::PREFIX_PERMISSIONS);
        $html  = (string) $this->client->request('GET', self::API_URL . self::PAGE, ['cookies' => $this->jar])->getBody();
        $xpath = $this->xpath($html);
        $pane  = '//div[@id="simple-jwt-login-tab-permissions"]';

        $this->assertSame(1, $xpath->query(
            '//ul[@id="simple-jwt-login-tabs"]//a[@data-index="' . SettingsErrors::PREFIX_PERMISSIONS . '"]'
            . '[@href="#simple-jwt-login-tab-permissions"][contains(normalize-space(.), "Permissions")]'
        )->length, 'Permissions menu entry');
        foreach (self::ACTIONS as $action) {
            $card = $pane . '//div[@id="sjl-permission-' . $action . '"]';
            $this->assertSame(1, $xpath->query($card)->length, $action);
            foreach (['enabled', 'mode', 'block_no_role'] as $field) {
                $this->assertGreaterThan(0, $xpath->query($card . '//*[@name="permission_' . $action . '[' . $field . ']"]')->length, $action . ' ' . $field);
            }
            // Nothing saved: no role is rendered, only the picker that adds them.
            $this->assertSame(0, $xpath->query($card . '//input[@name="permission_' . $action . '[roles][]"]')->length);
            $this->assertSame(1, $xpath->query(
                $card . '//div[@data-name="permission_' . $action . '[roles][]"]//input[@list="sjl-role-options"][not(@name)]'
            )->length, $action . ' role picker');
            $this->assertSame(
                ['deny' => 'Deny selected roles', 'allow' => 'Allow only selected roles'],
                $this->options($xpath, $card . '//select[@name="permission_' . $action . '[mode]"]')
            );
        }
        $this->assertSame(1, $xpath->query(
            $pane . '//div[@id="sjl-permission-get_jwt"]//a[@data-sjl-tab="' . SettingsErrors::PREFIX_PROTECT_ENDPOINTS . '"]'
        )->length, 'link to Protect Endpoints');
        $this->assertGreaterThan(3, $xpath->query($pane . '//datalist[@id="sjl-role-options"]/option')->length, 'role suggestions');
        $this->assertSame(1, $xpath->query($pane . '//datalist[@id="sjl-role-options"]/option[@value="editor"][@data-name="Editor"]')->length);
        foreach (['token-lifetime' => 'permission_token_lifetime', 'role-ips' => 'permission_role_ips'] as $cardId => $base) {
            $card = $pane . '//div[@id="sjl-permission-' . $cardId . '"]';
            $this->assertSame(0, $xpath->query($card . '//input[starts-with(@name, "' . $base . '[roles]")]')->length, $cardId . ' rows');
            $this->assertSame(1, $xpath->query($card . '//button[@data-base="' . $base . '"]')->length, $cardId . ' add button');
            $this->assertGreaterThan(0, $xpath->query($card . '//template//input[@data-field][@name=""]')->length, $cardId . ' row template');
        }
        $this->assertSame(0, $xpath->query('//div[@id="auth-tab-login"]//*[starts-with(@name, "permission_")]')->length);

        $ids = [];
        foreach ($xpath->query($pane . '//*[@id]') as $element) {
            $ids[] = $element->getAttribute('id');
        }
        $this->assertSame([], array_values(array_diff_assoc($ids, array_unique($ids))), 'Duplicate ids');
    }

    #[TestDox('The Permissions page renders only the saved roles: chips in the rule cards, rows in the lifetime and IP cards')]
    public function testPermissionsPageRendersOnlyTheSavedRoles(): void
    {
        $this->openForm(SettingsErrors::PREFIX_PERMISSIONS, [
            'get_jwt'        => ['enabled' => true, 'mode' => 'deny', 'roles' => ['editor', 'Not Registered']],
            'token_lifetime' => ['enabled' => true, 'roles' => ['author' => ['jwt_ttl' => 15]]],
            'role_ips'       => ['enabled' => true, 'roles' => ['Not Registered' => '10.0.0.1']],
        ]);
        $xpath = $this->xpath((string) $this->client->request('GET', self::API_URL . self::PAGE, ['cookies' => $this->jar])->getBody());
        $pane  = '//div[@id="simple-jwt-login-tab-permissions"]';

        $chips = [];
        foreach ($xpath->query($pane . '//div[@id="sjl-permission-get_jwt"]//span[@class="sjl-role-chip" or @class="sjl-role-chip is-unregistered"]') as $chip) {
            $chips[] = [trim($chip->textContent), $chip->getAttribute('class')];
        }
        $this->assertSame([['Editor', 'sjl-role-chip'], ['Not Registered', 'sjl-role-chip is-unregistered']], $chips);
        $this->assertSame(0, $xpath->query($pane . '//div[@id="sjl-permission-autologin"]//span[contains(@class, "sjl-role-chip")]')->length);
        $this->assertSame(
            ['permission_token_lifetime[roles][author][jwt_ttl]', 'permission_token_lifetime[roles][author][refresh_ttl]'],
            $this->names($xpath, $pane . '//div[@id="sjl-permission-token-lifetime"]//input[starts-with(@name, "permission_token_lifetime[roles]")]')
        );
        $this->assertSame(
            ['permission_role_ips[roles][Not Registered]'],
            $this->names($xpath, $pane . '//div[@id="sjl-permission-role-ips"]//input[starts-with(@name, "permission_role_ips[roles]")]')
        );
    }

    #[TestDox('A form cut short by PHP max_input_vars is refused and changes nothing')]
    public function testCutOffFormIsRefused(): void
    {
        $form = $this->openForm(SettingsErrors::PREFIX_PERMISSIONS);
        $this->assertSame('1', $form['sjl_form_complete'], 'The marker is in the form.');
        $before = $this->getWpOptionValue('simple_jwt_login_settings');
        unset($form['sjl_form_complete']);

        $html = $this->postForm($form, ['permission_get_jwt[enabled]' => '1']);

        $this->assertStringContainsString('The settings were not saved: the form has more fields than PHP accepts (max_input_vars = ', $html);
        $this->assertStringNotContainsString('Settings successfully saved', $html);
        $this->assertSame($before, $this->getWpOptionValue('simple_jwt_login_settings'));
    }

    #[TestDox('Saving the Authentication page keeps every permission')]
    public function testSavingTheAuthenticationPageKeepsThePermissions(): void
    {
        $permissions = [
            'get_jwt'        => ['enabled' => true, 'mode' => 'allow', 'roles' => ['editor', self::$customRole], 'block_no_role' => true],
            'autologin'      => ['enabled' => true, 'mode' => 'deny', 'roles' => ['subscriber'], 'block_no_role' => false],
            'reset_password' => ['enabled' => false, 'mode' => 'allow', 'roles' => [], 'block_no_role' => true],
            'delete_user'    => ['enabled' => true, 'mode' => 'deny', 'roles' => ['administrator'], 'block_no_role' => false],
            'api_keys'       => ['enabled' => true, 'mode' => 'allow', 'roles' => ['editor'], 'block_no_role' => false],
            'oauth'          => ['enabled' => false, 'mode' => 'deny', 'roles' => ['author'], 'block_no_role' => false],
            'token_lifetime' => ['enabled' => true, 'roles' => ['editor' => ['jwt_ttl' => 15], 'author' => ['refresh_ttl' => 30]]],
            'role_ips'       => ['enabled' => true, 'roles' => ['author' => '10.0.0.1', 'editor' => '10.0.*.*']],
        ];
        $form = $this->openForm(SettingsErrors::PREFIX_AUTHENTICATION, $permissions);

        $html = $this->postForm($form, ['jwt_auth_ttl' => '77']);

        $this->assertStringContainsString('Settings successfully saved', $html);
        $settings = json_decode((string) $this->getWpOptionValue('simple_jwt_login_settings'), true);
        $this->assertSame('77', $settings['authorization']['ttl']);
        $this->assertSamePermissions($permissions, $this->storedPermissions());
    }

    #[TestDox('A saved role that is no longer registered blocks saving, until it is removed')]
    public function testASavedRoleThatIsNoLongerRegisteredBlocksSaving(): void
    {
        $form   = $this->openForm(SettingsErrors::PREFIX_AUTHENTICATION, [
            'get_jwt' => ['enabled' => true, 'mode' => 'deny', 'roles' => ['editor', 'Not Registered'], 'block_no_role' => false],
        ]);
        $before = $this->getWpOptionValue('simple_jwt_login_settings');

        $html = $this->postForm($form, ['jwt_auth_ttl' => '77']);

        $this->assertStringContainsString('Role &quot;Not Registered&quot; does not exist in WordPress.', $html);
        $this->assertStringNotContainsString('Settings successfully saved', $html);
        $this->assertSame($before, $this->getWpOptionValue('simple_jwt_login_settings'));

        $html = $this->postForm($form, ['permission_get_jwt[roles][]' => ['editor']]);

        $this->assertStringContainsString('Settings successfully saved', $html);
        $this->assertSame(['editor'], $this->storedPermissions()['get_jwt']['roles']);
    }

    #[TestDox('Saving the Permissions page keeps the authentication settings')]
    public function testSavingThePermissionsPageKeepsTheAuthenticationSettings(): void
    {
        $form   = $this->openForm(SettingsErrors::PREFIX_PERMISSIONS, null, [
            'authorization' => ['ttl' => '91', 'iss' => 'permissions-page-test', 'aud' => 'permissions-aud'],
        ]);
        $before = $this->authorization();

        $html = $this->postForm($form, [
            'permission_get_jwt[enabled]' => '1',
            'permission_get_jwt[mode]'    => 'deny',
            'permission_get_jwt[roles][]' => ['subscriber'],
        ]);

        $this->assertStringContainsString('Settings successfully saved', $html);
        $this->assertSame(['subscriber'], $this->storedPermissions()['get_jwt']['roles']);
        $this->assertTrue($this->storedPermissions()['get_jwt']['enabled']);
        $this->assertSame($before, $this->authorization());
    }

    /**
     * The stored authorization settings. The form posts the JWT payload checkboxes in page order,
     * so that list is compared as a set.
     *
     * @return array<string,mixed>
     */
    private function authorization(): array
    {
        $authorization = (array) json_decode((string) $this->getWpOptionValue('simple_jwt_login_settings'), true)['authorization'];
        sort($authorization['jwt_payload']);

        return $authorization;
    }

    /**
     * @return list<string> the name attributes of the matched elements, in page order
     */
    private function names(DOMXPath $xpath, string $query): array
    {
        $names = [];
        foreach ($xpath->query($query) as $element) {
            $names[] = $element->getAttribute('name');
        }

        return $names;
    }

    /**
     * @param DOMXPath $xpath
     * @param string   $select
     * @return array<string,string>
     */
    private function options(DOMXPath $xpath, string $select): array
    {
        $options = [];
        foreach ($xpath->query($select . '/option') as $option) {
            $options[$option->getAttribute('value')] = trim($option->textContent);
        }

        return $options;
    }

    /**
     * Log in as an administrator and read the settings form, on the given page, as a browser would submit it.
     *
     * @param int                       $tab         SettingsErrors::PREFIX_* of the page that is saved
     * @param array<string,mixed>|null  $permissions permissions stored first
     * @param array<string,mixed>       $overrides   other settings stored first
     * @return array<string, string|string[]>
     */
    private function openForm(int $tab, ?array $permissions = null, array $overrides = []): array
    {
        $this->applySettings($permissions, null, $overrides);
        [$email, $password, $userId] = $this->createUserWithRoles(null);
        $this->promoteToAdmin($userId);
        $this->jar = $this->loginJar($email, $password);

        $page = $this->client->request('GET', self::API_URL . self::PAGE . '&active_tab=' . $tab, [
            'http_errors'     => false,
            'allow_redirects' => false,
            'cookies'         => $this->jar,
        ]);
        $this->assertSame(200, $page->getStatusCode(), 'The settings page did not load');
        $form = $this->formValues((string) $page->getBody());
        $this->assertArrayHasKey('_wpnonce', $form);
        $this->assertSame((string) $tab, $form['active_tab']);

        return $form;
    }

    /**
     * Post the whole form back, with the given fields changed (exact field names, "[]" for lists).
     *
     * @param array<string, string|string[]> $form
     * @param array<string, string|string[]> $fields
     * @return string HTML of the response page
     */
    private function postForm(array $form, array $fields): string
    {
        foreach (array_keys($fields) as $name) {
            unset($form[$name]);
        }
        $response = $this->client->request('POST', self::API_URL . self::PAGE, [
            'http_errors'     => false,
            'allow_redirects' => false,
            'cookies'         => $this->jar,
            'body'            => $this->encode($form) . '&' . $this->encode($fields),
            'headers'         => ['Content-Type' => 'application/x-www-form-urlencoded'],
        ]);
        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    /**
     * What a browser would submit: the form's inputs (checked boxes only), selects and textareas.
     *
     * @param string $html
     * @return array<string, string|string[]>
     */
    private function formValues(string $html): array
    {
        $xpath = $this->xpath($html);

        $values = [];
        /** @var DOMElement $field */
        foreach ($xpath->query('//form[@method="post"]//*[self::input or self::select or self::textarea][@name!=""]') as $field) {
            $value = $this->fieldValue($xpath, $field);
            if ($value === null) {
                continue;
            }
            $name = $field->getAttribute('name');
            if (substr($name, -2) === '[]') {
                $values[$name][] = $value;
                continue;
            }
            $values[$name] = $value;
        }

        return $values;
    }

    /**
     * @param string $html
     * @return DOMXPath
     */
    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    /**
     * @param DOMXPath   $xpath
     * @param DOMElement $field
     * @return string|null null = not submitted
     */
    private function fieldValue(DOMXPath $xpath, DOMElement $field): ?string
    {
        $type = strtolower($field->getAttribute('type'));
        if ($field->hasAttribute('disabled') || in_array($type, ['submit', 'button', 'file'], true)) {
            return null;
        }
        if ($field->tagName === 'textarea') {
            return $field->textContent;
        }
        if ($field->tagName === 'select') {
            $options = $xpath->query('.//option[@selected]', $field);
            $options = $options->length > 0 ? $options : $xpath->query('.//option', $field);

            return $options->length > 0 ? $options->item(0)->getAttribute('value') : '';
        }
        if (in_array($type, ['checkbox', 'radio'], true) && !$field->hasAttribute('checked')) {
            return null;
        }
        if (in_array($type, ['checkbox', 'radio'], true) && !$field->hasAttribute('value')) {
            return 'on';
        }

        return $field->getAttribute('value');
    }

    /**
     * Form encoding that keeps repeated "name[]" fields and the field order.
     *
     * @param array<string, string|string[]> $form
     * @return string
     */
    private function encode(array $form): string
    {
        $pairs = [];
        foreach ($form as $name => $value) {
            foreach ((array) $value as $one) {
                $pairs[] = rawurlencode($name) . '=' . rawurlencode($one);
            }
        }

        return implode('&', $pairs);
    }
}
