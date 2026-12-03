<?php

namespace SimpleJwtLoginTests\Feature\RoleRestrictions;

use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SimpleJwtLoginTests\Feature\FeatureTestCase;

/**
 * The role restriction fields saved through the real admin settings form (wp-admin, nonce, every section).
 */
class AdminFormRoleRestrictionsTest extends FeatureTestCase
{
    use RoleRestrictionFixtures;

    private const PAGE = '/wp-admin/admin.php?page=main-page-simple-jwt-login-plugin';

    /**
     * @var CookieJar|null
     */
    private $jar = null;

    /**
     * @return array<string, array{array<string,mixed>, array<string,mixed>}>
     */
    public static function savedProvider(): array
    {
        $custom = self::$customRole;

        return [
            'checked roles and other roles are merged'    => [
                [
                    'auth_role_restriction_enabled' => '1',
                    'auth_role_restriction_mode'    => 'allow',
                    'auth_roles'                    => ['editor', 'subscriber'],
                    'auth_other_roles'              => ' ' . $custom . ', Shop Manager ,editor,, ',
                    'auth_block_no_role'            => '1',
                ],
                [
                    'role_restriction_enabled' => true,
                    'role_restriction_mode'    => 'allow',
                    'roles'                    => ['editor', 'subscriber', $custom, 'Shop Manager'],
                    'block_no_role'            => true,
                ],
            ],
            'other roles only'                            => [
                ['auth_role_restriction_mode' => 'deny', 'auth_other_roles' => $custom],
                ['role_restriction_enabled' => false, 'role_restriction_mode' => 'deny', 'roles' => [$custom], 'block_no_role' => false],
            ],
            'nothing selected stores an empty list'       => [
                ['auth_role_restriction_mode' => 'deny'],
                ['role_restriction_enabled' => false, 'role_restriction_mode' => 'deny', 'roles' => [], 'block_no_role' => false],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $expected
     */
    #[DataProvider('savedProvider')]
    #[TestDox('The admin form saves the role restrictions ($_dataName)')]
    public function testAdminFormSavesTheRoleRestrictions(array $fields, array $expected): void
    {
        $html = $this->postForm($this->openForm(), $fields);

        $this->assertStringContainsString('Settings successfully saved', $html);
        $stored = $this->storedAuthorization();
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $stored[$key], $key);
        }
    }

    /**
     * @return array<string, array{array<string,mixed>, string}>
     */
    public static function invalidProvider(): array
    {
        $rolesError = 'Role restrictions must be role names of at most 64 characters';

        return [
            'unknown mode (error 6010)'             => [
                ['auth_role_restriction_mode' => 'block'],
                'The role restriction mode must be &quot;allow&quot; or &quot;deny&quot;.',
            ],
            'comma inside a checked role (6009)'    => [['auth_roles' => ['editor,admin']], $rolesError],
            'quote in other roles (6009)'           => [['auth_other_roles' => 'Shop "Manager"'], $rolesError],
            'angle bracket in other roles (6009)'   => [['auth_other_roles' => '<b>role</b>'], $rolesError],
            'role longer than 64 characters (6009)' => [['auth_other_roles' => str_repeat('r', 65)], $rolesError],
        ];
    }

    /**
     * @param array<string,mixed> $fields
     */
    #[DataProvider('invalidProvider')]
    #[TestDox('The admin form refuses invalid role restrictions and saves nothing ($_dataName)')]
    public function testAdminFormRefusesInvalidRoleRestrictions(array $fields, string $message): void
    {
        $form   = $this->openForm();
        $before = $this->getWpOptionValue('simple_jwt_login_settings');

        $html = $this->postForm($form, $fields + ['auth_role_restriction_enabled' => '1']);

        $this->assertStringContainsString($message, $html);
        $this->assertStringNotContainsString('Settings successfully saved', $html);
        $this->assertSame($before, $this->getWpOptionValue('simple_jwt_login_settings'));
    }

    /**
     * Log in as an administrator and read the settings form as a browser would submit it,
     * without the role restriction fields.
     *
     * @return array<string, string|string[]>
     */
    private function openForm(): array
    {
        $this->applySettings(null);
        [$email, $password, $userId] = $this->createUserWithRoles(null);
        $this->promoteToAdmin($userId);
        $this->jar = $this->loginJar($email, $password);

        $page = $this->client->request('GET', self::API_URL . self::PAGE, [
            'http_errors'     => false,
            'allow_redirects' => false,
            'cookies'         => $this->jar,
        ]);
        $this->assertSame(200, $page->getStatusCode(), 'The settings page did not load');
        $form = $this->formValues((string) $page->getBody());
        $this->assertArrayHasKey('_wpnonce', $form);
        foreach (['auth_roles[]', 'auth_other_roles', 'auth_role_restriction_enabled', 'auth_block_no_role'] as $field) {
            unset($form[$field]);
        }

        return $form;
    }

    /**
     * Post the whole form back with the role restriction fields.
     *
     * @param array<string, string|string[]> $form
     * @param array<string,mixed>            $fields
     * @return string HTML of the response page
     */
    private function postForm(array $form, array $fields): string
    {
        $response = $this->client->request('POST', self::API_URL . self::PAGE, [
            'http_errors'     => false,
            'allow_redirects' => false,
            'cookies'         => $this->jar,
            'body'            => $this->encode($form) . '&' . http_build_query($fields),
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
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        $xpath = new DOMXPath($dom);

        $values = [];
        /** @var DOMElement $field */
        foreach ($xpath->query('//form[@method="post"]//*[self::input or self::select or self::textarea][@name]') as $field) {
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
