<?php

namespace SimpleJWTLogin\Cli;

use Exception;
use SimpleJWTLogin\Modules\Settings\JwtRulesSettings;

/**
 * Manage JWT Rules: the key, algorithm and login-by setting used for the tokens that match a condition.
 */
class JwtRuleCommand extends AbstractCommand
{
    /**
     * @var string[]
     */
    private static $conditionTypes = array('iss', 'payload', 'header');

    /**
     * @var string[]
     */
    private static $operators = array('equals', 'contains', 'less_than');

    /**
     * The LoginSettings::JWT_LOGIN_BY_* values.
     *
     * @var array<string, int>
     */
    private static $loginBy = array('email' => 0, 'id' => 1, 'login' => 2);

    /**
     * List the JWT Rules. Keys are never shown.
     *
     * Rules marked as rotation keep a signing key replaced by `wp jwt key rotate` for the tokens issued before.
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
     *     wp jwt rule list
     *
     * @subcommand list
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function listRules(array $args, array $assocArgs)
    {
        $this->rejectPositionalArgs($args);
        $items = array();
        foreach ($this->storedRules() as $index => $rule) {
            $rule = (array) $rule;
            $items[] = array(
                'index'              => $index,
                'condition'          => $this->describeCondition($rule),
                'algorithm'          => isset($rule['algorithm']) ? $rule['algorithm'] : '',
                'login_by'           => array_search(isset($rule['login_by']) ? (int) $rule['login_by'] : 0, self::$loginBy, true),
                'login_by_parameter' => isset($rule['login_by_parameter']) ? $rule['login_by_parameter'] : '',
                'audience'           => isset($rule['audience']) ? $rule['audience'] : '',
                'rotation'           => JwtRulesSettings::isKeyRotationRule($rule),
            );
        }
        $this->outputItems($items, $assocArgs, array('index', 'condition', 'algorithm', 'login_by', 'login_by_parameter', 'rotation'));
    }

    /**
     * Add a JWT Rule. Without a key, a random one is generated (see --show).
     *
     * ## OPTIONS
     *
     * <value>
     * : The value the condition compares, for example the issuer.
     *
     * [--type=<type>]
     * : What is compared: iss (the issuer), payload (a payload claim) or header (a JWT header).
     * ---
     * default: iss
     * options:
     *   - iss
     *   - payload
     *   - header
     * ---
     *
     * [--key=<key>]
     * : Claim or header name, for --type=payload and --type=header.
     *
     * [--operator=<operator>]
     * : equals, contains or less_than (whole numbers).
     * ---
     * default: equals
     * options:
     *   - equals
     *   - contains
     *   - less_than
     * ---
     *
     * [--algorithm=<algorithm>]
     * : HS256, HS384, HS512, RS256, RS384 or RS512. Default: HS256.
     *
     * [--secret=<secret>]
     * : HS* signing key. Default: a random one.
     *
     * [--public-key-file=<path>]
     * : RS* public key (PEM). Default: a new key pair.
     *
     * [--private-key-file=<path>]
     * : RS* private key (PEM). Default: a new key pair.
     *
     * [--login-by=<field>]
     * : Which user field the JWT claim holds: email, id or login. Default: email.
     *
     * [--login-by-parameter=<claim>]
     * : The JWT claim that holds it. Default: email.
     *
     * [--audience=<audience>]
     * : Expected `aud` claim. Default: none.
     *
     * [--show]
     * : Print a generated key.
     *
     * ## EXAMPLES
     *
     *     wp jwt rule add https://issuer.example.com --secret="$SECRET" --login-by-parameter=email
     *     wp jwt rule add mobile --type=payload --key=client --algorithm=RS256 --show
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function add(array $args, array $assocArgs)
    {
        try {
            $rule = $this->buildRule($args, $assocArgs);
            $keys = $this->ruleKeys($rule['algorithm'], $assocArgs);
        } catch (Exception $exception) {
            \WP_CLI::error($exception->getMessage());
            return;
        }
        $rule = array_merge($rule, $this->storedKeys($rule['algorithm'], $keys));

        $this->saveRules('rule add', function (array $rules) use ($rule) {
            $rules[] = $rule;
            return $rules;
        }, array('condition' => $this->describeCondition($rule), 'algorithm' => $rule['algorithm']));

        if (isset($assocArgs['show']) && $this->isGenerated($assocArgs)) {
            \WP_CLI::line(implode("\n", $keys));
        }
        \WP_CLI::success(__('JWT Rule added.', 'simple-jwt-login'));
    }

    /**
     * Remove a JWT Rule. Tokens that only its key could verify stop working.
     *
     * ## OPTIONS
     *
     * <index>
     * : The index (from `wp jwt rule list`).
     *
     * [--yes]
     * : Do not ask for confirmation.
     *
     * ## EXAMPLES
     *
     *     wp jwt rule remove 0 --yes
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function remove(array $args, array $assocArgs)
    {
        $rules = $this->storedRules();
        $index = isset($args[0]) && ctype_digit((string) $args[0]) ? (int) $args[0] : -1;
        if (!isset($rules[$index])) {
            \WP_CLI::error(__('JWT Rule not found. See wp jwt rule list.', 'simple-jwt-login'));
            return;
        }
        $this->confirmAction(JwtRulesSettings::isKeyRotationRule((array) $rules[$index])
            ? __('This rule keeps a rotated signing key: tokens issued before the rotation stop working. Remove it?', 'simple-jwt-login')
            : __('Tokens that match this rule stop working. Remove it?', 'simple-jwt-login'), $assocArgs);

        $this->saveRules('rule remove', function (array $rules) use ($index) {
            unset($rules[$index]);
            return array_values($rules);
        }, array('index' => $index));
        \WP_CLI::success(__('JWT Rule removed.', 'simple-jwt-login'));
    }

    /**
     * The rule without its keys, normalised like the admin form does.
     *
     * @param array $args
     * @param array $assocArgs
     * @return array
     * @throws Exception
     */
    protected function buildRule(array $args, array $assocArgs)
    {
        $wordPressData = $this->createWordPressData();
        $option = function ($name, $default) use ($assocArgs, $wordPressData) {
            return isset($assocArgs[$name]) ? trim((string) $wordPressData->sanitizeTextField((string) $assocArgs[$name])) : $default;
        };
        $type = $option('type', 'iss');
        $operator = $option('operator', JwtRulesSettings::OPERATOR_EQUALS);
        $loginBy = $option('login-by', 'email');
        if (!in_array($type, self::$conditionTypes, true) || !in_array($operator, self::$operators, true) || !isset(self::$loginBy[$loginBy])) {
            throw new Exception(esc_html__('Invalid --type, --operator or --login-by. See wp help jwt rule add.', 'simple-jwt-login'));
        }
        $value = isset($args[0]) ? trim((string) $wordPressData->sanitizeTextField((string) $args[0])) : '';
        $rule = array(
            'condition_type'     => $type,
            'condition_key'      => $type === 'iss' ? 'iss' : $option('key', ''),
            'condition_operator' => $operator,
            'condition_value'    => $value,
            'algorithm'          => strtoupper($option('algorithm', 'HS256')),
            'login_by'           => self::$loginBy[$loginBy],
            'login_by_parameter' => $option('login-by-parameter', 'email'),
            'audience'           => $option('audience', ''),
        );
        if ($type === 'iss') {
            $rule['iss'] = $value;
        }
        if (!in_array($rule['algorithm'], SigningKeys::algorithms(), true)) {
            /* translators: %s is the algorithm */
            throw new Exception(sprintf(esc_html__('Unsupported algorithm: %s', 'simple-jwt-login'), esc_html($rule['algorithm'])));
        }

        return $rule;
    }

    /**
     * The plain keys: given by options or generated.
     *
     * @param string $algorithm
     * @param array  $assocArgs
     * @return array<string, string>
     * @throws Exception
     */
    protected function ruleKeys($algorithm, array $assocArgs)
    {
        if ($this->isGenerated($assocArgs)) {
            return $this->createSigningKeys()->generate($algorithm);
        }
        if (strpos($algorithm, 'HS') === 0) {
            return array('decryption_key' => (string) $assocArgs['secret']);
        }
        $keys = array();
        foreach (array('decryption_key_public' => 'public-key-file', 'decryption_key_private' => 'private-key-file') as $field => $option) {
            $contents = isset($assocArgs[$option]) ? $this->readFile((string) $assocArgs[$option]) : false;
            if ($contents === false) {
                /* translators: %s is the option name */
                throw new Exception(sprintf(esc_html__('Cannot read the file of --%s.', 'simple-jwt-login'), esc_html($option)));
            }
            $keys[$field] = $contents;
        }

        return $keys;
    }

    /**
     * @param array $assocArgs
     * @return bool
     */
    protected function isGenerated(array $assocArgs)
    {
        return !isset($assocArgs['secret']) && !isset($assocArgs['public-key-file']) && !isset($assocArgs['private-key-file']);
    }

    /**
     * Keys as stored: RS keys base64 encoded, like the admin form saves them.
     *
     * @param string $algorithm
     * @param array  $keys
     * @return array
     */
    protected function storedKeys($algorithm, array $keys)
    {
        if (strpos($algorithm, 'RS') === 0) {
            return array(
                'decryption_key_public'  => base64_encode(isset($keys['decryption_key_public']) ? $keys['decryption_key_public'] : ''),
                'decryption_key_private' => base64_encode(isset($keys['decryption_key_private']) ? $keys['decryption_key_private'] : ''),
            );
        }

        return array(
            'decryption_key'        => isset($keys['decryption_key']) ? $keys['decryption_key'] : '',
            'decryption_key_base64' => false,
        );
    }

    /**
     * @param array $rule
     * @return string For example "iss equals https://issuer".
     */
    protected function describeCondition(array $rule)
    {
        $type = isset($rule['condition_type']) ? (string) $rule['condition_type'] : 'iss';
        $key = isset($rule['condition_key']) ? (string) $rule['condition_key'] : '';
        $subject = $type === 'iss' ? 'iss' : $type . '.' . $key;

        return sprintf(
            '%s %s %s',
            $subject,
            isset($rule['condition_operator']) ? $rule['condition_operator'] : JwtRulesSettings::OPERATOR_EQUALS,
            isset($rule['condition_value']) ? $rule['condition_value'] : (isset($rule['iss']) ? $rule['iss'] : '')
        );
    }

    /**
     * @return array
     */
    protected function storedRules()
    {
        $settings = $this->createSettings()->getStoredSettings();

        return isset($settings['jwt_rules']['rules']) && is_array($settings['jwt_rules']['rules'])
            ? array_values($settings['jwt_rules']['rules'])
            : array();
    }

    /**
     * Save the changed list, with the admin form's validation. Stops on error.
     *
     * @param string   $command
     * @param callable $change  Takes and returns the list of rules.
     * @param array    $details
     * @return void
     */
    protected function saveRules($command, $change, array $details)
    {
        $jwtSettings = $this->createSettings();
        try {
            $this->audited($command, function () use ($jwtSettings, $change) {
                $settings = $jwtSettings->getStoredSettings();
                $current = isset($settings['jwt_rules']['rules']) ? array_values((array) $settings['jwt_rules']['rules']) : array();
                $settings['jwt_rules']['rules'] = call_user_func($change, $current);
                $jwtSettings->saveSettingsArray($settings);
            }, $details);
        } catch (Exception $exception) {
            \WP_CLI::error($exception->getMessage());
        }
    }

    /**
     * @return SigningKeys
     */
    protected function createSigningKeys()
    {
        return new SigningKeys();
    }
}
