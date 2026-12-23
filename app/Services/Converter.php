<?php

namespace FluentMail\App\Services;

use FluentMail\Includes\Support\Arr;

class Converter
{
    /**
     * The suggested settings if they are for the given provider, else an empty array.
     *
     * The other source a masked credential can be restored from on save. The
     * dashboard's import offer leaves the server with its credentials masked like
     * every other credential (see AdminMenuHandler), so when the admin accepts it
     * and saves, SettingsController::store() has to put the real values back from
     * the place they were derived from. Restricting it to the same provider means a
     * mask in an unrelated new connection resolves to nothing, as it should.
     *
     * @param string|null $provider
     * @return array
     */
    public function suggestedSettingsFor($provider, $source = null)
    {
        if (!$provider) {
            return [];
        }

        $suggestion = $this->getSuggestedConnection();

        // The offer can change between page and save, when another plugin is switched on or off in between.
        if ($source !== null && (!is_array($suggestion) || Arr::get($suggestion, 'source') !== $source)) {
            return [];
        }
        $settings = is_array($suggestion) ? Arr::get($suggestion, 'settings', []) : [];

        return Arr::get($settings, 'provider') === $provider ? $settings : [];
    }

    /*
     * Easy WP SMTP 2 is WP Mail SMTP's code under other names: the same option
     * layout, encryption and wp-config rules. Each constant is the plugin's prefix
     * plus the suffix here; the rule says when the plugin lets it override the
     * stored value: `value` when it is truthy, `defined` whatever it holds, `true`
     * only when it is true or 'true'.
     */
    private static $constants = [
        'mail.from_name'           => ['MAIL_FROM_NAME', 'value'],
        'mail.from_email'          => ['MAIL_FROM', 'value'],
        'mail.mailer'              => ['MAILER', 'value'],
        'mail.return_path'         => ['SET_RETURN_PATH', 'true'],
        'mail.from_name_force'     => ['MAIL_FROM_NAME_FORCE', 'true'],
        'mail.from_email_force'    => ['MAIL_FROM_FORCE', 'true'],
        'general.do_not_send'      => ['DO_NOT_SEND', 'value'],
        'smtp.host'                => ['SMTP_HOST', 'value'],
        'smtp.port'                => ['SMTP_PORT', 'value'],
        'smtp.encryption'          => ['SSL', 'defined'],
        'smtp.auth'                => ['SMTP_AUTH', 'defined'],
        'smtp.autotls'             => ['SMTP_AUTOTLS', 'defined'],
        'smtp.user'                => ['SMTP_USER', 'value'],
        'smtp.pass'                => ['SMTP_PASS', 'value'],
        'amazonses.client_id'      => ['AMAZONSES_CLIENT_ID', 'value'],
        'amazonses.client_secret'  => ['AMAZONSES_CLIENT_SECRET', 'value'],
        'amazonses.region'         => ['AMAZONSES_REGION', 'value'],
        'mailgun.api_key'          => ['MAILGUN_API_KEY', 'value'],
        'mailgun.domain'           => ['MAILGUN_DOMAIN', 'value'],
        'mailgun.region'           => ['MAILGUN_REGION', 'value'],
        'sendgrid.api_key'         => ['SENDGRID_API_KEY', 'value'],
        'sendinblue.api_key'       => ['SENDINBLUE_API_KEY', 'value'],
        'smtp2go.api_key'          => ['SMTP2GO_API_KEY', 'value'],
        'pepipostapi.api_key'      => ['PEPIPOST_API_KEY', 'value'],
    ];

    public function getSuggestedConnection()
    {
        $offer = false;
        $real = false;
        $first = false;
        $notes = [];
        $silent = [];
        $silentRunning = false;

        foreach ($this->sources() as $source) {
            $answer = $this->{$source['reader']}($source);

            if (!empty($source['not_sending'])) {
                $silent[$source['option']] = $source['name'];

                if ($source['loaded']) {
                    $silentRunning = $silentRunning ?: $source['name'];
                }
            }

            if (isset($answer['settings'])) {
                $first = $first ?: $answer;

                // These plugins store the PHP mail mailer on activation, so it does not show that one was set up.
                if ($answer['settings']['provider'] !== 'default') {
                    $real = $real ?: $answer;

                    if (!$offer && $source['loaded']) {
                        $offer = $answer;
                    }
                }
            } elseif ($source['loaded'] && isset($answer['unsupported'])) {
                /* translators: 1: plugin name, 2: the mailer set up in that plugin */
                $notes[] = sprintf(__('%1$s is set up with a mailer FluentSMTP cannot import (%2$s). Set that connection up by hand.', 'fluent-smtp'), $source['name'], $answer['unsupported']);
            }
        }

        // A running plugin's mailer first, then one left behind, then PHP mail.
        $offer = $offer ?: ($real ?: $first);

        // Accepting the offer must not start sending on a site that is set not to send, whichever plugin's settings are offered.
        if ($offer) {
            $name = isset($silent[$offer['source']]) ? $silent[$offer['source']] : $silentRunning;

            if ($name) {
                $offer['simulate'] = true;
                /* translators: %s: plugin name */
                $offer['warning'] = sprintf(__('%s is set not to send emails. Importing switches Email Simulation on: nothing is sent, test emails included, until you switch it off in Settings.', 'fluent-smtp'), $name);
            }
        }

        if ($notes) {
            $offer = ($offer ?: []) + ['notes' => $notes];
        }

        return $offer;
    }

    // The plugins settings are imported from. The order decides between two that are equally placed.
    private function sources()
    {
        // Both versions of Easy WP SMTP define this constant.
        $easy = defined('EasyWPSMTP_PLUGIN_VERSION') ? EasyWPSMTP_PLUGIN_VERSION : false;

        $easyLabels = [
            'title'       => __('Import data from your current plugin (Easy WP SMTP)', 'fluent-smtp'),
            'button_text' => __('Import From Easy WP SMTP', 'fluent-smtp')
        ];

        return [
            [
                'reader'      => 'maybeWPMailSmtp',
                'name'        => 'WP Mail SMTP',
                'loaded'      => defined('WPMS_PLUGIN_VER'),
                'option'      => 'wp_mail_smtp',
                'constants'   => 'WPMS_',
                'title'       => __('Import data from your current plugin (WP Mail SMTP)', 'fluent-smtp'),
                'button_text' => __('Import From WP Mail SMTP', 'fluent-smtp')
            ],
            [
                'reader'      => 'maybeWPMailSmtp',
                'name'        => 'Easy WP SMTP',
                'loaded'      => $easy && version_compare($easy, '2', '>='),
                'option'      => 'easy_wp_smtp',
                'constants'   => 'EASY_WP_SMTP_'
            ] + $easyLabels,
            [
                'reader'      => 'maybeEasySmtp',
                'name'        => 'Easy WP SMTP',
                'option'      => 'swpsmtp_options',
                'loaded'      => $easy && version_compare($easy, '2', '<')
            ] + $easyLabels
        ];
    }

    // By reference: the caller needs `not_sending` even when there is nothing to offer.
    private function maybeWPMailSmtp(&$source)
    {
        $stored = get_option($source['option']);

        // Before the return below: the wp-config constants count without a stored option.
        $source['not_sending'] = (bool) $this->sourceValue($source, $stored, 'general', 'do_not_send');

        if (!$stored) {
            return false;
        }

        $storedPassword = (string) Arr::get($stored, 'smtp.pass');

        // Both plugins store form values with WordPress's slashes and remove them when reading.
        $stored = wp_unslash($stored);

        $commonSettings = [
            'sender_name'      => $this->sourceValue($source, $stored, 'mail', 'from_name'),
            'sender_email'     => $this->sourceValue($source, $stored, 'mail', 'from_email'),
            'force_from_name'  => $this->sourceValue($source, $stored, 'mail', 'from_name_force') == 1 ? 'yes' : 'no',
            'force_from_email' => $this->sourceValue($source, $stored, 'mail', 'from_email_force') == 1 ? 'yes' : 'no',
            'return_path'      => $this->sourceValue($source, $stored, 'mail', 'return_path') == 1 ? 'yes' : 'no'
        ];

        // Let's try the SMTP First
        $mailer = $this->sourceValue($source, $stored, 'mail', 'mailer');

        if ($mailer == 'smtp') {
            $auth = $this->sourceValue($source, $stored, 'smtp', 'auth') == 1 ? 'yes' : 'no';

            $password = $this->fromConstant($source, 'smtp', 'pass');

            if ($auth == 'yes' && !$password) {
                $password = wp_unslash($this->wpMailPassDecode($storedPassword, $source));
            }

            return $this->offer($source, $commonSettings, 'smtp', [
                'host'       => $this->sourceValue($source, $stored, 'smtp', 'host'),
                'port'       => $this->sourceValue($source, $stored, 'smtp', 'port'),
                'auth'       => $auth,
                'username'   => $this->sourceValue($source, $stored, 'smtp', 'user'),
                'password'   => (string) $password,
                'auto_tls'   => $this->sourceValue($source, $stored, 'smtp', 'autotls') == 1 ? 'yes' : 'no',
                'encryption' => $this->sourceValue($source, $stored, 'smtp', 'encryption', 'none')
            ]);
        }

        if ($mailer == 'mailgun') {
            return $this->offer($source, $commonSettings, 'mailgun', [
                'api_key'     => $this->sourceValue($source, $stored, 'mailgun', 'api_key'),
                'domain_name' => $this->sourceValue($source, $stored, 'mailgun', 'domain'),
                'region'      => strtolower($this->sourceValue($source, $stored, 'mailgun', 'region') ?: 'US')
            ]);
        }

        if ($mailer == 'sendinblue' || $mailer == 'sendgrid' || $mailer == 'pepipostapi' || $mailer == 'smtp2go') {
            return $this->offer($source, $commonSettings, ($mailer == 'pepipostapi') ? 'pepipost' : $mailer, [
                'api_key' => $this->sourceValue($source, $stored, $mailer, 'api_key')
            ]);
        }

        if ($mailer == 'amazonses') {
            return $this->offer($source, $commonSettings, 'ses', [
                'access_key' => $this->sourceValue($source, $stored, 'amazonses', 'client_id'),
                'secret_key' => $this->sourceValue($source, $stored, 'amazonses', 'client_secret'),
                'region'     => $this->sourceValue($source, $stored, 'amazonses', 'region')
            ]);
        }

        if ($mailer == 'mail') {
            return $this->offer($source, $commonSettings, 'default');
        }

        return is_string($mailer) && $mailer !== '' ? ['unsupported' => $mailer] : false;
    }

    private function offer($source, $sender, $provider, $settings = [])
    {
        $settings = array_merge($settings, $provider == 'default' ? [] : ['key_store' => 'db'], ['provider' => $provider], $sender);

        if (!in_array($provider, ['smtp', 'ses', 'default'], true)) {
            unset($settings['force_from_email']);
        }

        return [
            'source'      => $source['option'],
            'title'       => $source['title'],
            'subtitle'    => __('We have detected other SMTP plugin\'s settings available on your site. Click bellow to pre-populate the values', 'fluent-smtp'),
            'settings'    => $settings,
            'button_text' => $source['button_text']
        ];
    }

    private function sourceValue($source, $stored, $group, $key, $default = null)
    {
        $constant = $this->fromConstant($source, $group, $key);

        return $constant === null ? Arr::get($stored, $group . '.' . $key, $default) : $constant;
    }

    private function fromConstant($source, $group, $key)
    {
        $prefix = $source['constants'];

        if (!defined($prefix . 'ON') || constant($prefix . 'ON') !== true || !isset(self::$constants[$group . '.' . $key])) {
            return null;
        }

        list($suffix, $rule) = self::$constants[$group . '.' . $key];

        if (!defined($prefix . $suffix)) {
            return null;
        }

        $value = constant($prefix . $suffix);

        if ($rule == 'defined') {
            if ($key == 'encryption') {
                return $value ? $value : 'none';
            }

            return (bool) $value;
        }

        if ($rule == 'true') {
            return ($value === true || $value === 'true') ? true : null;
        }

        return $value ? $value : null;
    }

    private function wpMailPassDecode($encrypted, $source)
    {
        if (apply_filters($source['option'] . '_helpers_crypto_stop', false)) {
            return $encrypted;
        }

        if (!function_exists('\mb_strlen') || !function_exists('\mb_substr') || !function_exists('\sodium_crypto_secretbox_open')) {
            return $encrypted;
        }

        // Unpack base64 message.
        $decoded = base64_decode($encrypted); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

        if (false === $decoded) {
            return $encrypted;
        }

        if (mb_strlen($decoded, '8bit') < (SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES)) { // phpcs:ignore
            return $encrypted;
        }

        // Pull nonce and ciphertext out of unpacked message.
        $nonce = mb_substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, '8bit'); // phpcs:ignore
        $ciphertext = mb_substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, null, '8bit'); // phpcs:ignore

        $secret_key = $this->getWPMailSecretKey($source);

        if (empty($secret_key)) {
            return $encrypted;
        }

        // Decrypt it.
        $message = sodium_crypto_secretbox_open( // phpcs:ignore
            $ciphertext,
            $nonce,
            $secret_key
        );

        // Check for decryption failures.
        if (false === $message) {
            return $encrypted;
        }

        return $message;
    }

    private function getWPMailSecretKey($source)
    {
        if (defined($source['constants'] . 'CRYPTO_KEY')) {
            return constant($source['constants'] . 'CRYPTO_KEY');
        }

        $secret_key = get_option($source['option'] . '_mail_key');
        $secret_key = apply_filters($source['option'] . '_helpers_crypto_get_secret_key', $secret_key);

        // If we already have the secret, send it back.
        if (false !== $secret_key) {
            $secret_key = base64_decode($secret_key); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
        }

        return $secret_key;
    }

    /*
     * For EasySMTP
     */
    private function maybeEasySmtp($source)
    {
        // Version 2 keeps version 1's option after upgrading from it, with settings it no longer uses.
        if (get_option('easy_wp_smtp') && !$source['loaded']) {
            return false;
        }

        $settings = get_option('swpsmtp_options');

        if (!$settings || !is_array($settings)) {
            return false;
        }

        // Version 1 stores placeholder settings on activation and sends through them only once both of these are set.
        if (empty($settings['from_email_field']) || empty($settings['from_name_field'])) {
            return false;
        }

        $auth = Arr::get($settings, 'smtp_settings.autentication') === 'yes' ? 'yes' : 'no';

        $sender = [
            'sender_name'      => Arr::get($settings, 'from_name_field'),
            'sender_email'     => Arr::get($settings, 'from_email_field'),
            'force_from_name'  => Arr::get($settings, 'force_from_name_replace') == 1 ? 'yes' : 'no',
            'force_from_email' => 'yes',
            'return_path'      => 'yes'
        ];

        return $this->offer($source, $sender, 'smtp', [
            'host'       => Arr::get($settings, 'smtp_settings.host'),
            'port'       => Arr::get($settings, 'smtp_settings.port'),
            'auth'       => $auth,
            'username'   => Arr::get($settings, 'smtp_settings.username'),
            'password'   => $this->decryptEasySMTPPass(Arr::get($settings, 'smtp_settings.password')),
            'auto_tls'   => 'no',
            'encryption' => Arr::get($settings, 'smtp_settings.type_encryption')
        ]);
    }

    private function decryptEasySMTPPass($temp_password)
    {
        if (!$temp_password) {
            return $temp_password;
        }

        try {
            if (get_option('swpsmtp_pass_encrypted')) {
                $key = get_option('swpsmtp_enc_key', false);
                if (empty($key)) {
                    $key = wp_salt();
                }
                return $this->decryptEasypassword($temp_password, $key);
            }
        } catch (\Exception $e) {
            return $temp_password;
        }

        $password = '';
        $decoded_pass = base64_decode($temp_password); //phpcs:ignore
        /* no additional checks for servers that aren't configured with mbstring enabled */
        if (!function_exists('mb_detect_encoding')) {
            return $decoded_pass;
        }
        /* end of mbstring check */
        if (base64_encode($decoded_pass) === $temp_password) { //phpcs:ignore
            //it might be encoded
            if (false === mb_detect_encoding($decoded_pass)) {  //could not find character encoding.
                $password = $temp_password;
            } else {
                $password = base64_decode($temp_password); //phpcs:ignore
            }
        } else { //not encoded
            $password = $temp_password;
        }
        return stripslashes($password);

    }

    private function decryptEasyPassword($in, $key, $fmt = 1)
    {

        if (!function_exists('\openssl_cipher_iv_length') || !function_exists('\openssl_decrypt') || !function_exists('\openssl_digest')) {
            return $in;
        }

        $raw = base64_decode($in);

        $iv_num_bytes = openssl_cipher_iv_length('aes-256-ctr');

        // and do an integrity check on the size.
        if (strlen($raw) < $iv_num_bytes) {
            return $in;
        }

        // Extract the initialisation vector and encrypted data
        $iv = substr($raw, 0, $iv_num_bytes);
        $raw = substr($raw, $iv_num_bytes);

        $hasAlgo = 'sha256';
        // Hash the key
        $keyhash = openssl_digest($key, $hasAlgo, true);

        // and decrypt.
        $opts = 1;
        $res = openssl_decrypt($raw, 'aes-256-ctr', $keyhash, $opts, $iv);

        if ($res === false) {
            return $in;
        }

        return $res;

    }

}
