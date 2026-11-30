<?php

namespace SimpleJWTLogin\Cli;

use Exception;
use SimpleJWTLogin\Modules\Abilities\AbilitySettingsPolicy;
use SimpleJWTLogin\Modules\Abilities\SettingsRedactor;
use SimpleJWTLogin\Modules\Abilities\Webhooks\AddWebhookAbility;
use SimpleJWTLogin\Modules\Abilities\Webhooks\GetWebhookLogsAbility;
use SimpleJWTLogin\Modules\Abilities\Webhooks\ListWebhooksAbility;
use SimpleJWTLogin\Modules\Abilities\Webhooks\RemoveWebhookAbility;
use SimpleJWTLogin\Modules\SimpleJWTLoginSettings;
use SimpleJWTLogin\Repositories\WebhookLog\WebhookLogRepository;
use SimpleJWTLogin\Services\WebhooksService;

/**
 * Manage webhooks: list, add, remove, enable, disable, test and read their logs.
 */
class WebhookCommand extends AbstractCommand
{
    /**
     * List the webhooks. Header values are hidden.
     *
     * ## OPTIONS
     *
     * [--event=<event>]
     * : Only webhooks of this event, for example login.
     *
     * [--fields=<fields>]
     * : Comma separated fields to show.
     *
     * [--format=<format>]
     * : table, csv, json, yaml or count. Default: table.
     *
     * ## EXAMPLES
     *
     *     wp jwt webhook list
     *
     * @subcommand list
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function listWebhooks(array $args, array $assocArgs)
    {
        $this->rejectPositionalArgs($args);
        $input = isset($assocArgs['event']) ? array('event' => $assocArgs['event']) : array();
        $result = $this->runAbility(new ListWebhooksAbility($this->createSettings()), $input);
        if (!$result['enabled']) {
            \WP_CLI::warning(__('Webhooks are disabled.', 'simple-jwt-login'));
        }
        $this->outputItems($result['items'], $assocArgs, array('index', 'enabled', 'method', 'url', 'events'));
    }

    /**
     * Add a webhook.
     *
     * Webhooks are only called while webhooks are enabled (`wp jwt config set webhooks.enabled 1`).
     *
     * ## OPTIONS
     *
     * <url>
     * : The URL to call.
     *
     * --events=<events>
     * : Comma separated: login, register, auth, delete_user, reset_password_request, reset_password.
     *
     * [--method=<method>]
     * : GET, POST, PUT, PATCH or DELETE. Default: POST.
     *
     * [--headers=<json>]
     * : Headers as a JSON list, for example '[{"key":"X-Token","value":"abc"}]'.
     *
     * [--payload-template=<template>]
     * : Body template. Default: the event data as JSON.
     *
     * [--timeout=<seconds>]
     * : Timeout of the call, 1 to 30 seconds. Default: 30.
     *
     * [--disabled]
     * : Add the webhook disabled.
     *
     * ## EXAMPLES
     *
     *     wp jwt webhook add https://example.com/hook --events=login,register
     *     wp jwt webhook add https://example.com/hook --events=auth --headers='[{"key":"X-Token","value":"abc"}]'
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function add(array $args, array $assocArgs)
    {
        try {
            $input = $this->webhookInput($args, $assocArgs);
        } catch (Exception $exception) {
            \WP_CLI::error($exception->getMessage());
            return;
        }
        $jwtSettings = $this->createSettings();
        try {
            $webhook = $this->audited('webhook add', function () use ($jwtSettings, $input) {
                return $this->runAbility(new AddWebhookAbility($jwtSettings), $input);
            }, array('url' => $this->maskedUrl($input['url'])));
        } catch (Exception $exception) {
            \WP_CLI::error($exception->getMessage());
            return;
        }
        /* translators: %d is the webhook index */
        \WP_CLI::success(sprintf(__('Webhook %d added.', 'simple-jwt-login'), (int) $webhook['index']));
    }

    /**
     * Remove a webhook. The indexes of the following webhooks shift down by one.
     *
     * ## OPTIONS
     *
     * <index>
     * : The webhook index (from `wp jwt webhook list`).
     *
     * [--yes]
     * : Do not ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     wp jwt webhook remove 0 --yes
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function remove(array $args, array $assocArgs)
    {
        $jwtSettings = $this->createSettings();
        $index = $this->webhookIndex($args, $jwtSettings);
        if ($index === null) {
            return;
        }
        $webhooks = $jwtSettings->getWebhooksSettings()->getWebhooks();
        $url = isset($webhooks[$index]['url']) ? (string) $webhooks[$index]['url'] : '';
        /* translators: %s is the webhook URL */
        $this->confirmAction(sprintf(__('Remove the webhook of %s?', 'simple-jwt-login'), $this->maskedUrl($url)), $assocArgs);

        try {
            $this->audited('webhook remove', function () use ($jwtSettings, $index, $url) {
                $this->runAbility(new RemoveWebhookAbility($jwtSettings), array('index' => $index, 'url' => $url));
            }, array('index' => $index, 'url' => $this->maskedUrl($url)));
        } catch (Exception $exception) {
            \WP_CLI::error($exception->getMessage());
            return;
        }
        \WP_CLI::success(__('Webhook removed.', 'simple-jwt-login'));
    }

    /**
     * Enable a webhook.
     *
     * ## OPTIONS
     *
     * <index>
     * : The webhook index (from `wp jwt webhook list`).
     *
     * ## EXAMPLES
     *
     *     wp jwt webhook enable 0
     *
     * @param array $args
     * @return void
     */
    public function enable(array $args)
    {
        $this->setEnabled($args, true);
    }

    /**
     * Disable a webhook. It stays in the list.
     *
     * ## OPTIONS
     *
     * <index>
     * : The webhook index (from `wp jwt webhook list`).
     *
     * ## EXAMPLES
     *
     *     wp jwt webhook disable 0
     *
     * @param array $args
     * @return void
     */
    public function disable(array $args)
    {
        $this->setEnabled($args, false);
    }

    /**
     * Call a webhook now with a test payload and show the response.
     *
     * The webhook is called even when it or webhooks are disabled. The call is logged when webhook
     * logs are enabled.
     *
     * ## OPTIONS
     *
     * <index>
     * : The webhook index (from `wp jwt webhook list`).
     *
     * [--event=<event>]
     * : Event to send. Default: the first event of the webhook.
     *
     * ## EXAMPLES
     *
     *     wp jwt webhook test 0
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function test(array $args, array $assocArgs)
    {
        $jwtSettings = $this->createSettings();
        $webhooks = $jwtSettings->getWebhooksSettings()->getWebhooks();
        $index = isset($args[0]) && ctype_digit((string) $args[0]) ? (int) $args[0] : -1;
        if (!isset($webhooks[$index])) {
            \WP_CLI::error(__('Webhook not found. See wp jwt webhook list.', 'simple-jwt-login'));
            return;
        }
        $webhook = (array) $webhooks[$index];
        $events = isset($webhook['events']) ? (array) $webhook['events'] : array();
        $event = isset($assocArgs['event']) ? $assocArgs['event'] : (string) reset($events);

        try {
            $status = $this->audited('webhook test', function () use ($jwtSettings, $webhook, $event) {
                return $this->checkResponse($this->sendWebhook($jwtSettings, $webhook, $event));
            }, array('index' => $index, 'event' => $event));
        } catch (Exception $exception) {
            \WP_CLI::error($exception->getMessage());
            return;
        }
        /* translators: %d is the HTTP status code */
        \WP_CLI::success(sprintf(__('The webhook answered with HTTP %d.', 'simple-jwt-login'), $status));
    }

    /**
     * List webhook call results, newest first (when webhook logs are enabled).
     *
     * ## OPTIONS
     *
     * [--event=<event>]
     * : Only calls of this event.
     *
     * [--page=<page>]
     * : Page number. Default: 1.
     *
     * [--per-page=<count>]
     * : Entries per page. Default: 20.
     *
     * [--fields=<fields>]
     * : Comma separated fields to show.
     *
     * [--format=<format>]
     * : table, csv, json, yaml or count. Default: table.
     *
     * ## EXAMPLES
     *
     *     wp jwt webhook logs --event=login
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function logs(array $args, array $assocArgs)
    {
        global $wpdb;

        $this->rejectPositionalArgs($args);
        $input = array();
        foreach (array('event', 'page', 'per-page') as $option) {
            if (isset($assocArgs[$option])) {
                $input[str_replace('-', '_', $option)] = $assocArgs[$option];
            }
        }
        $result = $this->runAbility(
            new GetWebhookLogsAbility($this->createSettings(), new WebhookLogRepository($wpdb)),
            $input
        );
        if (!$result['logs_enabled']) {
            \WP_CLI::warning(__('Webhook logs are disabled.', 'simple-jwt-login'));
        }
        $this->outputItems($result['items'], $assocArgs, array('id', 'created_at', 'event', 'method', 'url', 'status_code'));
    }

    /**
     * @param array $args
     * @param bool  $enabled
     * @return void
     */
    protected function setEnabled(array $args, $enabled)
    {
        $jwtSettings = $this->createSettings();
        $index = $this->webhookIndex($args, $jwtSettings);
        if ($index === null) {
            return;
        }
        try {
            $this->audited($enabled ? 'webhook enable' : 'webhook disable', function () use ($jwtSettings, $index, $enabled) {
                // Only the flag changes: the other fields (base64 payload template) are stored as they are.
                $settings = $jwtSettings->getStoredSettings();
                $settings['webhooks']['items'][$index]['enabled'] = $enabled;
                $jwtSettings->saveSettingsArray($settings);
            }, array('index' => $index));
        } catch (Exception $exception) {
            \WP_CLI::error($exception->getMessage());
            return;
        }
        \WP_CLI::success($enabled ? __('Webhook enabled.', 'simple-jwt-login') : __('Webhook disabled.', 'simple-jwt-login'));
    }

    /**
     * The index of a stored webhook, or null after an error.
     *
     * @param array                  $args
     * @param SimpleJWTLoginSettings $jwtSettings
     * @return int|null
     */
    protected function webhookIndex(array $args, SimpleJWTLoginSettings $jwtSettings)
    {
        $stored = $jwtSettings->getStoredSettings();
        $index = isset($args[0]) && ctype_digit((string) $args[0]) ? (int) $args[0] : -1;
        if (!isset($stored['webhooks']['items'][$index])) {
            \WP_CLI::error(__('Webhook not found. See wp jwt webhook list.', 'simple-jwt-login'));
            return null;
        }

        return $index;
    }

    /**
     * The add-webhook ability input from the command line.
     *
     * @param array $args
     * @param array $assocArgs
     * @return array
     * @throws Exception
     */
    protected function webhookInput(array $args, array $assocArgs)
    {
        $input = array(
            'url'     => isset($args[0]) ? (string) $args[0] : '',
            'events'  => $this->splitList(isset($assocArgs['events']) ? $assocArgs['events'] : ''),
            'enabled' => !isset($assocArgs['disabled']),
        );
        if (isset($assocArgs['method'])) {
            $input['method'] = strtoupper((string) $assocArgs['method']);
        }
        if (isset($assocArgs['payload-template'])) {
            $input['payload_template'] = (string) $assocArgs['payload-template'];
        }
        if (isset($assocArgs['timeout'])) {
            $input['timeout'] = (int) $assocArgs['timeout'];
        }
        if (isset($assocArgs['headers'])) {
            $headers = json_decode((string) $assocArgs['headers'], true);
            if (!is_array($headers)) {
                throw new Exception(esc_html__('--headers must be a JSON list of {"key": ..., "value": ...} objects.', 'simple-jwt-login'));
            }
            $input['headers'] = $headers;
        }

        return $input;
    }

    /**
     * The URL with its query values hidden, as in `wp jwt webhook list`.
     *
     * @param string $url
     * @return string
     */
    protected function maskedUrl($url)
    {
        return (new SettingsRedactor(new AbilitySettingsPolicy()))->maskUrlQuery((string) $url);
    }

    /**
     * Print the answer; an error or a non-2xx status throws.
     *
     * @param array|\WP_Error|null $response
     * @return int The HTTP status.
     * @throws Exception
     */
    protected function checkResponse($response)
    {
        if (is_wp_error($response)) {
            throw new Exception(esc_html($response->get_error_message()));
        }
        if ($response === null) {
            throw new Exception(esc_html__('The webhook has no URL.', 'simple-jwt-login'));
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        \WP_CLI::line((string) wp_remote_retrieve_body($response));
        if ($status < 200 || $status >= 300) {
            throw new Exception(sprintf(
                /* translators: %d is the HTTP status code */
                esc_html__('The webhook answered with HTTP %d.', 'simple-jwt-login'),
                absint($status)
            ));
        }

        return $status;
    }

    /**
     * @param SimpleJWTLoginSettings $jwtSettings
     * @param array                  $webhook
     * @param string                 $event
     * @return array|\WP_Error|null
     */
    protected function sendWebhook(SimpleJWTLoginSettings $jwtSettings, array $webhook, $event)
    {
        global $wpdb;

        $logRepository = $jwtSettings->getWebhooksSettings()->isWebhookLogsEnabled() ? new WebhookLogRepository($wpdb) : null;
        $service = new WebhooksService($jwtSettings, $logRepository);

        return $service->sendNow($webhook, $event, array('user_id' => 0, 'user_email' => '', 'test' => true));
    }
}
