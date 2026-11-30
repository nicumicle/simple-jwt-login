<?php

namespace SimpleJWTLogin\Cli;

use Exception;
use SimpleJWTLogin\Modules\Abilities\AbilitySettingsPolicy;
use SimpleJWTLogin\Modules\Abilities\SettingsRedactor;

/**
 * Call a REST endpoint over HTTP, as a user.
 */
class CallCommand extends AbstractCommand
{
    /**
     * @var string[]
     */
    private static $methods = array('GET', 'POST', 'PUT', 'PATCH', 'DELETE');

    /**
     * Call a REST endpoint of this site over HTTP, with a JWT in the Authorization header.
     *
     * The request goes through the web server, so the plugin checks (protected endpoints, CORS,
     * JWT Rules, API keys) apply like for any client. Exits with 1 when the answer is not 2xx.
     *
     * ## OPTIONS
     *
     * <method>
     * : GET, POST, PUT, PATCH or DELETE.
     *
     * <route>
     * : The REST route, for example /wp/v2/users/me.
     *
     * [--as=<user>]
     * : Send a new 5 minute JWT of this user (ID, login or email). No refresh token is stored.
     *
     * [--token=<jwt>]
     * : Send this JWT.
     *
     * [--body=<json>]
     * : JSON request body.
     *
     * [--headers=<json>]
     * : Extra headers as a JSON object, for example '{"X-API-Key":"sjl_..."}'.
     *
     * [--base-url=<url>]
     * : REST base URL. Default: the site's REST URL. In docker, use the address the web server answers on inside the container.
     *
     * [--insecure]
     * : Do not verify the TLS certificate.
     *
     * [--format=<format>]
     * : Output format. Accepts 'text' (status and body) or 'json'. Default: 'text'.
     *
     * ## EXAMPLES
     *
     *     wp jwt call GET /wp/v2/users/me --as=admin
     *     wp jwt call POST /wp/v2/posts --as=editor --body='{"title":"Hi","status":"draft"}'
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function __invoke(array $args, array $assocArgs)
    {
        $format = $this->getFormat($assocArgs);
        try {
            $request = $this->buildRequest($args, $assocArgs);
            $response = $this->audited('call', function () use ($request, $assocArgs) {
                return $this->sendRequest($request['url'], $this->withToken($request['args'], $assocArgs));
            }, array('method' => $request['args']['method'], 'route' => (new SettingsRedactor(new AbilitySettingsPolicy()))->maskUrlQuery($request['route']),'as' => isset($assocArgs['as']) ? $assocArgs['as'] : ''));
        } catch (Exception $exception) {
            \WP_CLI::error($exception->getMessage());
            return;
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);
        if ($format === self::FORMAT_JSON) {
            \WP_CLI::line((string) json_encode(array('status' => $status, 'body' => $decoded === null ? $body : $decoded)));
        }
        if ($format === self::FORMAT_TEXT) {
            \WP_CLI::line('HTTP ' . $status);
            \WP_CLI::line($decoded === null ? $body : (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
        if ($status < 200 || $status >= 300) {
            $this->halt(1);
        }
    }

    /**
     * @param array $args
     * @param array $assocArgs
     * @return array{url: string, route: string, args: array}
     * @throws Exception
     */
    protected function buildRequest(array $args, array $assocArgs)
    {
        $method = strtoupper(isset($args[0]) ? (string) $args[0] : '');
        $route = '/' . ltrim(isset($args[1]) ? (string) $args[1] : '', '/');
        if (!in_array($method, self::$methods, true) || $route === '/') {
            throw new Exception(esc_html__('Usage: wp jwt call <method> <route>, for example wp jwt call GET /wp/v2/users/me', 'simple-jwt-login'));
        }
        if (isset($assocArgs['as'], $assocArgs['token'])) {
            throw new Exception(esc_html__('Pass --as or --token, not both.', 'simple-jwt-login'));
        }
        $headers = isset($assocArgs['headers']) ? json_decode((string) $assocArgs['headers'], true) : array();
        if (!is_array($headers) || ($headers !== array() && array_keys($headers) === range(0, count($headers) - 1))) {
            throw new Exception(esc_html__('--headers must be a JSON object, for example \'{"X-A":"1","X-B":"2"}\'.', 'simple-jwt-login'));
        }
        $hasContentType = in_array('content-type', array_map('strtolower', array_keys($headers)), true);
        $requestArgs = array(
            'method'    => $method,
            'headers'   => $headers,
            'timeout'   => 30,
            'sslverify' => !isset($assocArgs['insecure']),
        );
        if (isset($assocArgs['body'])) {
            if (json_decode((string) $assocArgs['body']) === null) {
                throw new Exception(esc_html__('--body must be JSON.', 'simple-jwt-login'));
            }
            $requestArgs['body'] = (string) $assocArgs['body'];
        }
        if (isset($assocArgs['body']) && !$hasContentType) {
            $requestArgs['headers']['Content-Type'] = 'application/json';
        }
        $baseUrl = isset($assocArgs['base-url']) ? (string) $assocArgs['base-url'] : $this->restUrl();

        return array('url' => rtrim($baseUrl, '/') . $route, 'route' => $route, 'args' => $requestArgs);
    }

    /**
     * The request arguments with the Authorization header of --as or --token.
     *
     * @param array $requestArgs
     * @param array $assocArgs
     * @return array
     * @throws Exception
     */
    protected function withToken(array $requestArgs, array $assocArgs)
    {
        $jwt = isset($assocArgs['token']) ? (string) $assocArgs['token'] : '';
        if (isset($assocArgs['as'])) {
            $jwt = $this->createTokenService()->issueJwt($this->findUser($assocArgs['as']), 5);
        }
        if ($jwt !== '') {
            $requestArgs['headers']['Authorization'] = 'Bearer ' . $jwt;
        }

        return $requestArgs;
    }

    /**
     * @param string $url
     * @param array  $requestArgs
     * @return array
     * @throws Exception
     */
    protected function sendRequest($url, array $requestArgs)
    {
        /** @var array|\WP_Error $response */
        $response = wp_remote_request($url, $requestArgs);
        if (is_wp_error($response)) {
            throw new Exception(esc_html(sprintf(
                // translators: 1: the HTTP error, 2: the URL called.
                __('%1$s. Could not call %2$s: when the site URL is not reachable from here (for example inside docker), pass --base-url with the REST URL the web server answers on from here.', 'simple-jwt-login'),
                rtrim($response->get_error_message(), '.'),
                $url
            )));
        }

        return $response;
    }

    /**
     * @return string
     */
    protected function restUrl()
    {
        return rest_url();
    }
}
