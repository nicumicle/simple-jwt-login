<?php

namespace SimpleJwtLoginTests\Unit\Helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleJWTLogin\Helpers\ServerHelper;

class ServerHelperTest extends TestCase
{
    #[DataProvider('ipProvider')]
    /**
     * @param array $server
     * @param bool $useProxyHeaders
     * @param mixed $expectedResult
     */
    public function testGetClientIP($server, $useProxyHeaders, $expectedResult)
    {
        $serverHelper = $useProxyHeaders
            ? ServerHelper::withTrustedProxyHeaders($server)
            : new ServerHelper($server);
        $this->assertSame($expectedResult, $serverHelper->getClientIP());
    }

    /**
     * @return array[]
     */
    public static function ipProvider()
    {
        return [
            'empty server' => [
                'server' => [],
                'useProxyHeaders' => false,
                'expectedResult' => null,
            ],
            'client-ip header is ignored by default' => [
                'server' => [
                    'HTTP_CLIENT_IP' => '10.0.0.1',
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
                'useProxyHeaders' => false,
                'expectedResult' => '127.0.0.1',
            ],
            'x-forwarded-for header is ignored by default' => [
                'server' => [
                    'HTTP_X_FORWARDED_FOR' => '10.0.0.1',
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
                'useProxyHeaders' => false,
                'expectedResult' => '127.0.0.1',
            ],
            'spoofed headers without remote addr return null' => [
                'server' => [
                    'HTTP_CLIENT_IP' => '10.0.0.1',
                    'HTTP_X_FORWARDED_FOR' => '10.0.0.2',
                ],
                'useProxyHeaders' => false,
                'expectedResult' => null,
            ],
            'remote addr' => [
                'server' => [
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
                'useProxyHeaders' => false,
                'expectedResult' => '127.0.0.1',
            ],
            'client-ip header is ignored even when proxy headers are trusted' => [
                'server' => [
                    'HTTP_CLIENT_IP' => '10.0.0.1',
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
                'useProxyHeaders' => true,
                'expectedResult' => '127.0.0.1',
            ],
            'client-ip header does not win over x-forwarded-for' => [
                'server' => [
                    'HTTP_CLIENT_IP' => '10.0.0.1',
                    'HTTP_X_FORWARDED_FOR' => '10.0.0.2',
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
                'useProxyHeaders' => true,
                'expectedResult' => '10.0.0.2',
            ],
            'x-forwarded-for hop that is not an IP falls back to remote addr' => [
                'server' => [
                    'HTTP_X_FORWARDED_FOR' => '10.0.0.1, not-an-ip',
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
                'useProxyHeaders' => true,
                'expectedResult' => '127.0.0.1',
            ],
            'x-forwarded-for ipv6 hop' => [
                'server' => [
                    'HTTP_X_FORWARDED_FOR' => '10.0.0.1, 2001:db8::1',
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
                'useProxyHeaders' => true,
                'expectedResult' => '2001:db8::1',
            ],
            'x-forwarded-for used when proxy headers are trusted' => [
                'server' => [
                    'HTTP_X_FORWARDED_FOR' => '10.0.0.1',
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
                'useProxyHeaders' => true,
                'expectedResult' => '10.0.0.1',
            ],
            'x-forwarded-for takes the right-most hop' => [
                'server' => [
                    'HTTP_X_FORWARDED_FOR' => '10.0.0.1, 10.0.0.2, 10.0.0.3',
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
                'useProxyHeaders' => true,
                'expectedResult' => '10.0.0.3',
            ],
            'empty proxy headers fall back to remote addr' => [
                'server' => [
                    'HTTP_CLIENT_IP' => '',
                    'HTTP_X_FORWARDED_FOR' => '',
                    'REMOTE_ADDR' => '127.0.0.1',
                ],
                'useProxyHeaders' => true,
                'expectedResult' => '127.0.0.1',
            ],
        ];
    }

    #[DataProvider('isClientInListProvider')]
    /**
     * @param mixed $list
     * @param bool $result
     */
    public function testIsClientIpInList($list, $result)
    {
        $serberHelper = new ServerHelper(['REMOTE_ADDR' => '127.0.0.1']);
        $this->assertSame($result, $serberHelper->isClientIpInList($list));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function ipv6NotationProvider()
    {
        return [
            'upper case in the list'        => ['2001:db8::1', '2001:DB8::1', true],
            'expanded form in the list'     => ['2001:db8::1', '2001:0db8:0000:0000:0000:0000:0000:0001', true],
            'compressed form in the list'   => ['2001:db8:0:0:0:0:0:1', '10.0.0.1, 2001:db8::1', true],
            'other address'                 => ['2001:db8::1', '2001:db8::2', false],
            'ipv4 client, ipv6 list'        => ['127.0.0.1', '::1', false],
            'invalid entry is not matched'  => ['2001:db8::1', '2001:db8::zz', false],
        ];
    }

    #[DataProvider('ipv6NotationProvider')]
    public function testIsClientIpInListMatchesIpv6InAnyNotation(string $clientIp, string $list, bool $expected)
    {
        $serverHelper = new ServerHelper(['REMOTE_ADDR' => $clientIp]);
        $this->assertSame($expected, $serverHelper->isClientIpInList($list));
    }

    /**
     * @return array[]
     */
    public static function isClientInListProvider()
    {
        return [
            [
                'list' => '',
                'result' => false,
            ],
            [
                'list' => '127.0.0.1',
                'result' => true,
            ],
            [
                'list' => '1, 127.0.0.1',
                'result' => true,
            ],
            [
                'list' => '127.0.0,127.0.0.1',
                'result' => true,
            ],
            [
                'list' => '127. 0 .0 1',
                'result' => false
            ],
            [
                'list' => ' 127.0.0.1  ',
                'result' => true,
            ],
            [
                'list' => '127.0.0.0, 127.0.0.2',
                'result' => false
            ]
        ];
    }

    #[DataProvider('getHeadersProvider')]
    /**
     * @param array $server
     * @param array $expectedResult
     */
    public function testGetHeaders($server, $expectedResult)
    {
        $serverHelper = new ServerHelper($server);
        $this->assertSame(
            $expectedResult,
            $serverHelper->getHeaders()
        );
    }

    /**
     * @return array
     */
    public static function getHeadersProvider()
    {
        return [
            [
                'server' => [],
                'expectedResult' => []
            ],
            [
                'server' => [
                    'HTTP_CUSTOM_HEADER' => 1
                ],
                'expectedResult' => [
                    'Custom-Header' => 1
                ],
            ],
            [
                'server' => [
                    'HTTP_Authorization' => 'Bearer 123',
                ],
                'expectedResult' => [
                    'Authorization' => 'Bearer 123'
                ]
            ]
        ];
    }

    #[DataProvider('providerWildIps')]
    public function testIsClientIpInListWildCard($ipList, $expectedResult)
    {
        $serverHelper = new ServerHelper(['REMOTE_ADDR' => '127.0.0.1']);
        $this->assertSame($expectedResult, $serverHelper->isClientIpInList($ipList));
    }

    /**
     * @return array[]
     */
    public static function providerWildIps()
    {
        return [
            [
                '127.0.0.1',
                true,
            ],
            [
                '127.0.0.2',
                false,
            ],
            [
                '127.0.0.*',
                true
            ],
            [
                '127.0.*.*',
                true
            ],
            [
                '127.*.*.*',
                true
            ],
            [
                '127.*.*.1',
                true
            ],
            [
                '*.*.*.*',
                true
            ],
            [
                '127.*.*.2',
                false
            ],
            [
                '127.*.1.*',
                false
            ],
            [
                '127.2.*.*',
                false
            ],
            [
                '*.*.*.2',
                false
            ],
            [
                '127.*.*.2, 127.2.*.*',
                false
            ],
            [
                // Regression: non-matching wildcard must not short-circuit the loop.
                // 127.*.*.2 does not match 127.0.0.1, but 127.0.0.* does.
                '127.*.*.2, 127.0.0.*',
                true
            ],
            [
                '127.0.0.1',
                true
            ]
        ];
    }

    public function testGetRequestMethod()
    {
        $serverHelper = new ServerHelper([
            'REQUEST_METHOD' => 'POST',
        ]);
        $this->assertSame('POST', $serverHelper->getRequestMethod());
    }

    public function testGetRequestMethodReturnsNullWhenMissing()
    {
        $serverHelper = new ServerHelper([]);
        $this->assertNull($serverHelper->getRequestMethod());
    }

    #[DataProvider('restRequestMethodProvider')]
    /**
     * @param array $server
     * @param string|null $expectedResult
     */
    public function testGetRestRequestMethod($server, $expectedResult)
    {
        $serverHelper = new ServerHelper($server);
        $this->assertSame($expectedResult, $serverHelper->getRestRequestMethod());
    }

    public static function restRequestMethodProvider()
    {
        return [
            'no override' => [
                ['REQUEST_METHOD' => 'GET', 'QUERY_STRING' => 'rest_route=/wp/v2/posts'],
                'GET',
            ],
            'query override on GET' => [
                ['REQUEST_METHOD' => 'GET', 'QUERY_STRING' => 'rest_route=/wp/v2/posts/1&_method=delete'],
                'DELETE',
            ],
            'header override on POST' => [
                ['REQUEST_METHOD' => 'POST', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'put'],
                'PUT',
            ],
            'query override wins over the header' => [
                [
                    'REQUEST_METHOD'              => 'POST',
                    'QUERY_STRING'                => '_method=PATCH',
                    'HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE',
                ],
                'PATCH',
            ],
            'array query override is not a method' => [
                ['REQUEST_METHOD' => 'GET', 'QUERY_STRING' => '_method[]=DELETE'],
                '',
            ],
            'missing request method' => [
                [],
                null,
            ],
        ];
    }

    #[DataProvider('getHeaderProvider')]
    /**
     * @param array $server
     * @param string $name
     * @param mixed $expectedResult
     */
    public function testGetHeader($server, $name, $expectedResult)
    {
        $serverHelper = new ServerHelper($server);
        $this->assertSame($expectedResult, $serverHelper->getHeader($name));
    }

    /**
     * @return array[]
     */
    public static function getHeaderProvider()
    {
        return [
            'missing header returns null' => [
                'server' => [],
                'name' => 'Authorization',
                'expectedResult' => null,
            ],
            'header found case-insensitively' => [
                'server' => [
                    'HTTP_AUTHORIZATION' => 'Bearer 123',
                ],
                'name' => 'authorization',
                'expectedResult' => 'Bearer 123',
            ],
            'custom header with dashes mapped to underscores' => [
                'server' => [
                    'HTTP_X_CUSTOM_HEADER' => 'value',
                ],
                'name' => 'X-Custom-Header',
                'expectedResult' => 'value',
            ],
        ];
    }

    #[DataProvider('getCurrentURLProvider')]
    /**
     * @param array $server
     * @param string $expectedResult
     */
    public function testGetCurrentURL($server, $expectedResult)
    {
        $serverHelper = new ServerHelper($server);
        $this->assertSame($expectedResult, $serverHelper->getCurrentURL());
    }

    /**
     * @return array[]
     */
    public static function getCurrentURLProvider()
    {
        return [
            'http when https is not set' => [
                'server' => [
                    'HTTP_HOST' => 'example.com',
                    'REQUEST_URI' => '/path',
                ],
                'expectedResult' => 'http://example.com/path',
            ],
            'https when https is on' => [
                'server' => [
                    'HTTPS' => 'on',
                    'HTTP_HOST' => 'example.com',
                    'REQUEST_URI' => '/secure',
                ],
                'expectedResult' => 'https://example.com/secure',
            ],
            'http when https is off' => [
                'server' => [
                    'HTTPS' => 'off',
                    'HTTP_HOST' => 'example.com',
                    'REQUEST_URI' => '/path',
                ],
                'expectedResult' => 'http://example.com/path',
            ],
        ];
    }
}
