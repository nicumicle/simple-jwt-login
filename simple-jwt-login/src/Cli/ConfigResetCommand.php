<?php

namespace SimpleJWTLogin\Cli;

use Exception;
use SimpleJWTLogin\Modules\Abilities\AbilitySettingsPolicy;

/**
 * Reset settings to their defaults.
 */
class ConfigResetCommand extends AbstractCommand
{
    /**
     * Kept with the signing key: the key only works with them.
     *
     * @var string[]
     */
    private static $keyPaths = array('general.jwt_algorithm', 'general.decryption_source', 'general.decryption_key_base64');

    /**
     * Reset settings sections to their defaults, like on a new install.
     *
     * Secrets are kept unless --include-secrets is passed: the signing key (with its algorithm), the
     * refresh token key, OAuth client secrets, auth codes and JWT Rules. Without them every issued
     * token stops working. Export the settings first to undo a reset: `wp jwt config export`.
     *
     * ## OPTIONS
     *
     * [<section>...]
     * : Sections to reset, for example cors or register (the first part of a `wp jwt config list` key).
     *
     * [--all]
     * : Reset every section. Needs --force, because it includes general.
     *
     * [--include-secrets]
     * : Also reset the secrets.
     *
     * [--force]
     * : Save without the admin form's validation. Needed for sections whose defaults the form would
     * not accept as they are, for example general (the route namespace is only filled in by the form).
     *
     * [--yes]
     * : Do not ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     wp jwt config reset cors register --yes
     *     wp jwt config reset --all --force --yes
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function __invoke(array $args, array $assocArgs)
    {
        $jwtSettings = $this->createSettings();
        $settings = $jwtSettings->getStoredSettings();
        $stored = array_values(array_diff(array_keys($settings), array(SettingsLayout::VERSION_KEY)));
        $sections = isset($assocArgs['all']) ? $stored : array_values(array_unique($args));
        if (empty($sections)) {
            \WP_CLI::error(__('Pass the sections to reset, or --all.', 'simple-jwt-login'));
            return;
        }
        $unknown = array_diff($sections, $stored);
        if (!empty($unknown)) {
            /* translators: %s is a list of section names */
            \WP_CLI::error(sprintf(__('Unknown sections, or sections already on their defaults: %s', 'simple-jwt-login'), implode(', ', $unknown)));
            return;
        }
        $includeSecrets = isset($assocArgs['include-secrets']);
        $this->confirmAction(sprintf(
            $includeSecrets
                /* translators: %s is a list of section names */
                ? __('Reset %s to the defaults, secrets included? Issued tokens may stop working.', 'simple-jwt-login')
                /* translators: %s is a list of section names */
                : __('Reset %s to the defaults? Secrets are kept.', 'simple-jwt-login'),
            implode(', ', $sections)
        ), $assocArgs);

        $force = isset($assocArgs['force']);
        try {
            $this->audited('config reset', function () use ($jwtSettings, $settings, $sections, $includeSecrets, $force) {
                $reset = $this->resetSections($settings, $sections, $includeSecrets);
                if ($force) {
                    $this->saveSettings($reset);
                    return;
                }
                $jwtSettings->saveSettingsArray($reset);
            }, array('sections' => $sections, 'include_secrets' => $includeSecrets, 'force' => $force));
        } catch (Exception $exception) {
            \WP_CLI::error(sprintf(
                /* translators: %s is the validation error */
                __('%s Pass --force to save the defaults anyway.', 'simple-jwt-login'),
                $exception->getMessage()
            ));
            return;
        }
        \WP_CLI::success(__('Settings reset.', 'simple-jwt-login'));
    }

    /**
     * @param array    $settings
     * @param string[] $sections
     * @param bool     $includeSecrets
     * @return array The settings without the sections (the plugin then reads the defaults), secrets kept.
     */
    protected function resetSections(array $settings, array $sections, $includeSecrets)
    {
        $policy = new AbilitySettingsPolicy();
        foreach ($sections as $section) {
            $kept = $includeSecrets || !is_array($settings[$section])
                ? array()
                : $this->keptValues($settings[$section], $section, $policy);
            unset($settings[$section]);
            if (!empty($kept)) {
                $settings[$section] = $kept;
            }
        }

        return $settings;
    }

    /**
     * The secrets (and what the signing key needs) of a settings branch, at their paths.
     *
     * @param array                 $values
     * @param string                $prefix
     * @param AbilitySettingsPolicy $policy
     * @return array
     */
    protected function keptValues(array $values, $prefix, AbilitySettingsPolicy $policy)
    {
        $kept = array();
        foreach ($values as $key => $value) {
            $path = $prefix . '.' . $key;
            if ($policy->isSecret($path) || $policy->isSecretList($path) || in_array($path, self::$keyPaths, true)) {
                $kept[$key] = $value;
                continue;
            }
            $nested = is_array($value) ? $this->keptValues($value, $path, $policy) : array();
            if (!empty($nested)) {
                $kept[$key] = $nested;
            }
        }

        return $kept;
    }
}
