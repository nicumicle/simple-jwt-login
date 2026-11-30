<?php

namespace SimpleJWTLogin\Modules\Settings;

use InvalidArgumentException;
use SimpleJWTLogin\Modules\Settings\Oauth\AbstractOauthSettings;
use SimpleJWTLogin\Modules\Settings\Oauth\Auth0OauthSettings;
use SimpleJWTLogin\Modules\Settings\Oauth\FacebookOauthSettings;
use SimpleJWTLogin\Modules\Settings\Oauth\GithubOauthSettings;
use SimpleJWTLogin\Modules\Settings\Oauth\GoogleOauthSettings;
use SimpleJWTLogin\Modules\Settings\Oauth\OauthProviderRegistry;
use SimpleJWTLogin\Modules\Settings\ThirdParty\AbstractThirdPartySettings;
use SimpleJWTLogin\Modules\Settings\ThirdParty\ForceLoginSettings;
use SimpleJWTLogin\Modules\Settings\ThirdParty\AiAbilitiesSettings;
use SimpleJWTLogin\Modules\Settings\ThirdParty\TwoFactorSettings;
use SimpleJWTLogin\Modules\Settings\ThirdParty\WooCommerceSettings;
use SimpleJWTLogin\Modules\Settings\ThirdParty\WpGraphQLSettings;

/**
 * Registry for OAuth / OIDC providers and 3rd-party integrations.
 *
 * Storage layout (under $settings['integrations']):
 *   ['oauth']['google']                => Google OAuth settings
 *   ['oauth']['auth0']                 => Auth0 OAuth settings
 *   ['oauth']['login_button_layout']   => Login page button layout
 *   ['3rdparty']['wpgraphql']          => WPGraphQL integration settings
 *
 * Adding a new OAuth provider requires only:
 *  1. Create a subclass of AbstractProviderSettings.
 *  2. Add it to buildProviders() below.
 *  3. Optionally expose a typed convenience accessor (like google() / auth0()).
 *
 * Adding a new 3rd-party integration requires only:
 *  1. Create a subclass of AbstractThirdPartySettings.
 *  2. Add it to buildThirdPartyApps() below.
 *  3. Optionally expose a typed convenience accessor (like wpgraphql()).
 */
class IntegrationsSettings extends BaseSettings implements SettingsInterface
{
    const OAUTH_KEY = 'oauth';
    const THIRD_PARTY_KEY = '3rdparty';

    const LAYOUT_STACKED      = 'stacked';
    const LAYOUT_INLINE       = 'inline';
    const LAYOUT_ICON_STACKED = 'icon-stacked';
    const LAYOUT_ICON_INLINE  = 'icon-inline';

    /**
     * @var AbstractOauthSettings[]|null keyed by provider slug
     */
    private $providers;

    /**
     * @var AbstractThirdPartySettings[]|null keyed by integration slug
     */
    private $thirdPartyApps;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * @return AbstractOauthSettings[]
     */
    private function ensureProviders()
    {
        if ($this->providers === null) {
            $this->providers = $this->buildProviders();
        }
        return $this->providers;
    }

    /**
     * @return AbstractThirdPartySettings[]
     */
    private function ensureThirdPartyApps()
    {
        if ($this->thirdPartyApps === null) {
            $this->thirdPartyApps = $this->buildThirdPartyApps();
        }
        return $this->thirdPartyApps;
    }

    protected function getSectionKey()
    {
        return 'integrations';
    }

    // =========================================================================
    // Provider / integration registries - add new entries here
    // =========================================================================

    /**
     * @return AbstractOauthSettings[]
     */
    private function buildProviders()
    {
        $providers = [];
        foreach (OauthProviderRegistry::all() as $slug => $definition) {
            $providers[$slug] = $definition->createSettings();
        }

        return $providers;
    }

    /**
     * @return AbstractThirdPartySettings[]
     */
    private function buildThirdPartyApps()
    {
        return [
            'wpgraphql'   => new WpGraphQLSettings(),
            'two_factor'  => new TwoFactorSettings(),
            'force_login' => new ForceLoginSettings(),
            'woocommerce' => new WooCommerceSettings(),
            'ai_abilities' => new AiAbilitiesSettings(),
        ];
    }

    // =========================================================================
    // SettingsInterface implementation
    // =========================================================================

    public function initSettingsFromPost()
    {
        foreach ($this->ensureProviders() as $slug => $provider) {
            $this->settings[self::OAUTH_KEY][$slug] = $provider->processPost(
                $this->post,
                $this->wordPressData
            );
        }

        foreach ($this->ensureThirdPartyApps() as $slug => $app) {
            $this->settings[self::THIRD_PARTY_KEY][$slug] = $app->processPost(
                $this->post,
                $this->wordPressData
            );
        }

        $allowedLayouts = [
            self::LAYOUT_STACKED,
            self::LAYOUT_INLINE,
            self::LAYOUT_ICON_STACKED,
            self::LAYOUT_ICON_INLINE,
        ];
        $layout = isset($this->post['login_button_layout'])
            ? sanitize_text_field($this->post['login_button_layout'])
            : self::LAYOUT_STACKED;
        if (!in_array($layout, $allowedLayouts, true)) {
            $layout = self::LAYOUT_STACKED;
        }
        $this->settings[self::OAUTH_KEY]['login_button_layout'] = $layout;
    }

    /**
     * OAuth validators read the provider slice from POST[group]; the stored
     * provider array uses the same field names.
     *
     * @return array
     */
    public function buildPostFromSettings()
    {
        $post = parent::buildPostFromSettings();
        foreach ($this->ensureProviders() as $slug => $provider) {
            if (isset($this->settings[self::OAUTH_KEY][$slug]) && is_array($this->settings[self::OAUTH_KEY][$slug])) {
                $post[$provider->getGroup()] = $this->settings[self::OAUTH_KEY][$slug];
            }
        }

        return $post;
    }

    public function validateSettings()
    {
        foreach ($this->ensureProviders() as $provider) {
            $provider->validate($this->post);
        }
    }

    /**
     * @return string One of the LAYOUT_* constants.
     */
    public function getLoginButtonLayout()
    {
        $stored = isset($this->settings[self::OAUTH_KEY]['login_button_layout'])
            ? $this->settings[self::OAUTH_KEY]['login_button_layout']
            : self::LAYOUT_STACKED;
        // Migrate legacy value stored before the stacked/inline split was added.
        if ($stored === 'icon-only') {
            return self::LAYOUT_ICON_STACKED;
        }
        return $stored;
    }

    // =========================================================================
    // OAuth provider access
    // =========================================================================

    /**
     * Return a hydrated settings object for the given OAuth provider slug.
     * The returned object is a clone so callers cannot accidentally share state.
     *
     * @param string $slug
     * @return AbstractOauthSettings
     * @throws \InvalidArgumentException
     */
    public function getProvider($slug)
    {
        $providers = $this->ensureProviders();
        if (!isset($providers[$slug])) {
            throw new InvalidArgumentException(esc_html("Unknown OAuth provider: {$slug}"));
        }

        $stored = isset($this->settings[self::OAUTH_KEY][$slug])
            ? $this->settings[self::OAUTH_KEY][$slug]
            : [];

        $clone = clone $providers[$slug];
        return $clone->withSettings($stored);
    }

    /**
     * @return GoogleOauthSettings
     */
    public function google()
    {
        /** @var GoogleOauthSettings */
        return $this->getProvider('google');
    }

    /**
     * @return Auth0OauthSettings
     */
    public function auth0()
    {
        /** @var Auth0OauthSettings */
        return $this->getProvider('auth0');
    }

    /**
     * @return FacebookOauthSettings
     */
    public function facebook()
    {
        /** @var FacebookOauthSettings */
        return $this->getProvider('facebook');
    }

    /**
     * @return GithubOauthSettings
     */
    public function github()
    {
        /** @var GithubOauthSettings */
        return $this->getProvider('github');
    }

    // =========================================================================
    // 3rd-party integration access
    // =========================================================================

    /**
     * Return a hydrated settings object for the given 3rd-party integration slug.
     * The returned object is a clone so callers cannot accidentally share state.
     *
     * @param string $slug
     * @return AbstractThirdPartySettings
     * @throws \InvalidArgumentException
     */
    public function getThirdParty($slug)
    {
        $thirdPartyApps = $this->ensureThirdPartyApps();
        if (!isset($thirdPartyApps[$slug])) {
            throw new InvalidArgumentException(esc_html("Unknown 3rd-party integration: {$slug}"));
        }

        $stored = isset($this->settings[self::THIRD_PARTY_KEY][$slug])
            ? $this->settings[self::THIRD_PARTY_KEY][$slug]
            : [];

        $thirdPartyApp = clone $thirdPartyApps[$slug];
        return $thirdPartyApp->withSettings($stored);
    }

    /**
     * @return string[] Slugs of the 3rd-party integrations, for getThirdParty().
     */
    public function getThirdPartySlugs()
    {
        return array_keys($this->ensureThirdPartyApps());
    }

    /**
     * @return WpGraphQLSettings
     */
    public function wpgraphql()
    {
        /** @var WpGraphQLSettings */
        return $this->getThirdParty('wpgraphql');
    }

    /**
     * @return TwoFactorSettings
     */
    public function twoFactor()
    {
        /** @var TwoFactorSettings */
        return $this->getThirdParty('two_factor');
    }

    /**
     * @return ForceLoginSettings
     */
    public function forceLogin()
    {
        /** @var ForceLoginSettings */
        return $this->getThirdParty('force_login');
    }

    /**
     * @return WooCommerceSettings
     */
    public function woocommerce()
    {
        /** @var WooCommerceSettings */
        return $this->getThirdParty('woocommerce');
    }

    /**
     * @return AiAbilitiesSettings
     */
    public function aiAbilities()
    {
        /** @var AiAbilitiesSettings */
        return $this->getThirdParty('ai_abilities');
    }
}
