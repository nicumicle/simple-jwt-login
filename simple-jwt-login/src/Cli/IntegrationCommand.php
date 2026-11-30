<?php

namespace SimpleJWTLogin\Cli;

use Exception;
use SimpleJWTLogin\Modules\Settings\IntegrationsSettings;
use SimpleJWTLogin\Modules\Settings\Oauth\OauthProviderRegistry;

/**
 * List, enable and disable integrations: OAuth providers and 3rd-party plugins.
 */
class IntegrationCommand extends AbstractCommand
{
    /**
     * Has an access level instead of on / off.
     */
    const AI_ABILITIES = 'ai_abilities';

    /**
     * List the integrations.
     *
     * ## OPTIONS
     *
     * [--fields=<fields>]
     * : Comma separated fields to show.
     *
     * [--format=<format>]
     * : table, csv, json, yaml or count. Default: table.
     *
     * ## EXAMPLES
     *
     *     wp jwt integration list
     *
     * @subcommand list
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function listIntegrations(array $args, array $assocArgs)
    {
        $this->rejectPositionalArgs($args);
        $integrations = $this->createSettings()->getIntegrationsSettings();
        $items = array();
        foreach (OauthProviderRegistry::all() as $slug => $provider) {
            $items[] = array(
                'slug'    => $slug,
                'name'    => $provider->getName(),
                'type'    => 'oauth',
                'enabled' => $integrations->getProvider($slug)->isEnabled(),
            );
        }
        foreach ($integrations->getThirdPartySlugs() as $slug) {
            $items[] = array(
                'slug'    => $slug,
                'name'    => $slug,
                'type'    => '3rd-party',
                'enabled' => $integrations->getThirdParty($slug)->isEnabled(),
            );
        }
        $this->outputItems($items, $assocArgs, array('slug', 'name', 'type', 'enabled'));
    }

    /**
     * Enable an integration. Its settings are validated like in wp-admin: an OAuth provider needs
     * its client ID and secret first (`wp jwt config set`).
     *
     * ## OPTIONS
     *
     * <slug>
     * : The integration (from `wp jwt integration list`).
     *
     * ## EXAMPLES
     *
     *     wp jwt integration enable google
     *
     * @param array $args
     * @return void
     */
    public function enable(array $args)
    {
        $this->setEnabled($args, true);
    }

    /**
     * Disable an integration.
     *
     * ## OPTIONS
     *
     * <slug>
     * : The integration (from `wp jwt integration list`).
     *
     * ## EXAMPLES
     *
     *     wp jwt integration disable wpgraphql
     *
     * @param array $args
     * @return void
     */
    public function disable(array $args)
    {
        $this->setEnabled($args, false);
    }

    /**
     * @param array $args
     * @param bool  $enabled
     * @return void
     */
    protected function setEnabled(array $args, $enabled)
    {
        $slug = isset($args[0]) ? (string) $args[0] : '';
        $jwtSettings = $this->createSettings();
        $group = $this->group($jwtSettings->getIntegrationsSettings(), $slug);
        if ($group === null) {
            \WP_CLI::error(__('Integration not found. See wp jwt integration list.', 'simple-jwt-login'));
            return;
        }
        if ($slug === self::AI_ABILITIES) {
            \WP_CLI::error(__('AI abilities have an access level: change it in wp-admin or with wp jwt config set.', 'simple-jwt-login'));
            return;
        }

        try {
            $this->audited($enabled ? 'integration enable' : 'integration disable', function () use ($jwtSettings, $group, $slug, $enabled) {
                $settings = $jwtSettings->getStoredSettings();
                $settings['integrations'][$group][$slug]['enabled'] = $enabled;
                $jwtSettings->saveSettingsArray($settings);
            }, array('integration' => $slug));
        } catch (Exception $exception) {
            \WP_CLI::error($exception->getMessage());
            return;
        }
        /* translators: %s is the integration slug */
        \WP_CLI::success(sprintf($enabled ? __('%s enabled.', 'simple-jwt-login') : __('%s disabled.', 'simple-jwt-login'), $slug));
    }

    /**
     * @param IntegrationsSettings $integrations
     * @param string               $slug
     * @return string|null The settings group of the slug, null when unknown.
     */
    protected function group(IntegrationsSettings $integrations, $slug)
    {
        if (OauthProviderRegistry::has($slug)) {
            return IntegrationsSettings::OAUTH_KEY;
        }

        return in_array($slug, $integrations->getThirdPartySlugs(), true) ? IntegrationsSettings::THIRD_PARTY_KEY : null;
    }
}
