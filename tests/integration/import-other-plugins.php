<?php

use FluentMail\App\Services\Converter;

/*
 * Fixtures have the shape the real plugins stored: WP Mail SMTP 4.11.0 and Easy WP SMTP 2.16.0
 * (option written by Options::set(), form values slashed, SMTP password a base64 nonce plus
 * secretbox), Easy WP SMTP 1.5.3 (swpsmtp_options written by its settings form).
 */
return function () {
    $offerWith = function (array $options) {
        $names = ['wp_mail_smtp', 'wp_mail_smtp_mail_key', 'easy_wp_smtp', 'easy_wp_smtp_mail_key', 'swpsmtp_options', 'swpsmtp_pass_encrypted'];
        $filters = [];
        foreach ($names as $name) {
            $value = isset($options[$name]) ? $options[$name] : '';
            $filters[$name] = function () use ($value) {
                return $value;
            };
            add_filter('pre_option_' . $name, $filters[$name], PHP_INT_MAX);
        }

        try {
            $offer = (new Converter())->getSuggestedConnection();
        } finally {
            foreach ($filters as $name => $filter) {
                remove_filter('pre_option_' . $name, $filter, PHP_INT_MAX);
            }
        }

        return $offer;
    };

    $childOffer = function (array $constants, array $options) {
        $options += array_fill_keys(['wp_mail_smtp', 'wp_mail_smtp_mail_key', 'easy_wp_smtp', 'easy_wp_smtp_mail_key', 'swpsmtp_options', 'swpsmtp_pass_encrypted'], '');
        // The parent's error handler does not reach a child; without this a notice there would pass unseen.
        $code = 'set_error_handler(function ($level, $message) { echo "DIAGNOSTIC:" . $message . "\n"; return true; });';
        foreach ($constants as $name => $value) {
            $code .= 'define(' . var_export($name, true) . ', ' . var_export($value, true) . ');';
        }
        foreach ($options as $name => $value) {
            $code .= 'add_filter(' . var_export('pre_option_' . $name, true) . ', function () { return ' . var_export($value, true) . '; }, PHP_INT_MAX);';
        }
        $code .= 'echo "OFFER:" . wp_json_encode((new \FluentMail\App\Services\Converter())->getSuggestedConnection());';

        $suite = ['connections' => [], 'mappings' => [], 'misc' => ['simulate_emails' => 'yes', 'log_emails' => 'no', 'default_connection' => '']];
        $result = FsmtpTest::wpCli(['eval', $code], ['FSMTP_SUITE_SETTINGS_B64' => base64_encode(wp_json_encode($suite))]);
        FsmtpTest::assertSame(0, $result['code'], 'child exit code; output: ' . $result['output']);
        $at = strpos($result['stdout'], 'OFFER:');
        FsmtpTest::assert(false !== $at, 'child printed no offer; output: ' . $result['output']);
        FsmtpTest::assert(false === strpos($result['stdout'], 'DIAGNOSTIC:'), 'PHP diagnostics in the child: ' . $result['stdout']);
        $offer = json_decode(substr($result['stdout'], $at + 6), true);

        return $offer;
    };

    $field = function ($offer, $name) {
        return is_array($offer) && isset($offer['settings'][$name]) ? $offer['settings'][$name] : null;
    };

    /*
     * Both plugins encrypt the SMTP password with sodium, and the importer reads it back with sodium and
     * mbstring. Where either is missing, a password is stored here as typed, which the importer passes
     * through, and the cases about the encryption itself are skipped.
     */
    $canDecrypt = function_exists('sodium_crypto_secretbox') && function_exists('sodium_crypto_secretbox_open') && function_exists('mb_strlen') && function_exists('mb_substr');
    $key = $canDecrypt ? str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES) : '';
    $encrypt = function ($plain) use ($key, $canDecrypt) {
        if (!$canDecrypt) {
            return $plain;
        }

        $nonce = str_repeat('n', SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    };

    $mail = ['from_name' => 'Probe Sender', 'from_email' => 'sender@example.test', 'mailer' => 'smtp', 'return_path' => false, 'from_name_force' => false, 'from_email_force' => false];
    $smtp = ['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'none', 'autotls' => true, 'auth' => false, 'user' => '', 'pass' => ''];
    $legacy = [
        'from_name_field'  => 'Legacy Sender',
        'from_email_field' => 'legacy@example.test',
        'smtp_settings'    => ['host' => 'old.example.test', 'type_encryption' => 'ssl', 'autentication' => 'yes', 'username' => 'legacy-user', 'password' => 'bGVnYWN5LXBhc3M=', 'port' => '465'],
    ];

    FsmtpTest::case('WP Mail SMTP: Auto TLS is imported as stored', function () use ($field, $offerWith, $mail, $smtp) {
        $on = $offerWith(['wp_mail_smtp' => ['mail' => $mail, 'smtp' => $smtp]]);
        FsmtpTest::assertSame('yes', $field($on, 'auto_tls'), 'Auto TLS stored on');

        $off = $offerWith(['wp_mail_smtp' => ['mail' => $mail, 'smtp' => ['autotls' => false] + $smtp]]);
        FsmtpTest::assertSame('no', $field($off, 'auto_tls'), 'Auto TLS stored off');
    });

    FsmtpTest::case('WP Mail SMTP: values stored with slashes are imported as typed', function () use ($field, $offerWith, $mail, $smtp, $key, $encrypt) {
        $offer = $offerWith([
            'wp_mail_smtp'          => [
                'mail' => ['from_name' => 'O\\\'Brien \\"Co\\"'] + $mail,
                'smtp' => ['auth' => true, 'user' => 'dom\\\\user', 'pass' => $encrypt('Fo\\\\rm \\"pa\\\'ss')] + $smtp,
            ],
            'wp_mail_smtp_mail_key' => base64_encode($key),
        ]);

        FsmtpTest::assertSame('Import data from your current plugin (WP Mail SMTP)', $offer['title'], 'title');
        FsmtpTest::assertSame('Import From WP Mail SMTP', $offer['button_text'], 'button');
        FsmtpTest::assertSame('O\'Brien "Co"', $field($offer, 'sender_name'), 'From name');
        FsmtpTest::assertSame('dom\\user', $field($offer, 'username'), 'username');
        FsmtpTest::assertSame('Fo\\rm "pa\'ss', $field($offer, 'password'), 'password');
    });

    FsmtpTest::case('Easy WP SMTP 2: the current option is imported', function () use ($field, $offerWith, $mail, $smtp, $key, $encrypt) {
        $offer = $offerWith([
            'easy_wp_smtp'          => [
                'mail' => ['from_email_force' => true] + $mail,
                'smtp' => ['encryption' => 'tls', 'auth' => true, 'user' => 'probe-user', 'pass' => $encrypt('probe-pass')] + $smtp,
            ],
            'easy_wp_smtp_mail_key' => base64_encode($key),
        ]);

        FsmtpTest::assert(is_array($offer), 'no offer for an Easy WP SMTP 2 install');
        FsmtpTest::assertSame('Import From Easy WP SMTP', (is_array($offer) ? $offer['button_text'] : null), 'button');
        FsmtpTest::assertSame(
            [
                'host' => 'smtp.example.test', 'port' => 587, 'auth' => 'yes', 'username' => 'probe-user', 'password' => 'probe-pass',
                'auto_tls' => 'yes', 'encryption' => 'tls', 'key_store' => 'db', 'provider' => 'smtp',
                'sender_name' => 'Probe Sender', 'sender_email' => 'sender@example.test',
                'force_from_name' => 'no', 'force_from_email' => 'yes', 'return_path' => 'no',
            ],
            is_array($offer) ? $offer['settings'] : null,
            'imported settings'
        );
    });

    FsmtpTest::case('WP Mail SMTP: PHP mail is offered with the sender settings only', function () use ($offerWith, $mail) {
        $offer = $offerWith(['wp_mail_smtp' => ['mail' => ['mailer' => 'mail'] + $mail]]);
        $settings = is_array($offer) ? $offer['settings'] : [];
        ksort($settings);

        FsmtpTest::assertSame(
            ['force_from_email' => 'no', 'force_from_name' => 'no', 'provider' => 'default', 'return_path' => 'no', 'sender_email' => 'sender@example.test', 'sender_name' => 'Probe Sender'],
            $settings,
            'settings'
        );
    });

    FsmtpTest::case('Easy WP SMTP 2: Mailgun without a stored region imports as the US region', function () use ($field, $offerWith, $mail) {
        $offer = $offerWith(['easy_wp_smtp' => ['mail' => ['mailer' => 'mailgun'] + $mail, 'mailgun' => ['api_key' => 'key-probe-0000', 'domain' => 'mg.example.test']]]);

        FsmtpTest::assertSame('mailgun', $field($offer, 'provider'), 'provider');
        FsmtpTest::assertSame('us', $field($offer, 'region'), 'region');

        $offer = $offerWith(['easy_wp_smtp' => ['mail' => ['mailer' => 'mailgun'] + $mail, 'mailgun' => ['api_key' => 'key-probe-0000', 'domain' => 'mg.example.test', 'region' => null]]]);
        FsmtpTest::assertSame('us', $field($offer, 'region'), 'region stored as null');
    });

    FsmtpTest::case('Easy WP SMTP 2: settings left behind by version 1 are not offered', function () use ($field, $offerWith, $mail, $smtp, $legacy) {
        $current = $offerWith(['easy_wp_smtp' => ['mail' => $mail, 'smtp' => $smtp], 'swpsmtp_options' => $legacy]);
        FsmtpTest::assertSame('smtp.example.test', $field($current, 'host'), 'host comes from the current option');

        $unsupported = $offerWith(['easy_wp_smtp' => ['mail' => ['mailer' => 'postmark'] + $mail], 'swpsmtp_options' => $legacy]);
        FsmtpTest::assertSame(false, $unsupported, 'offer for a mailer that cannot be imported');
    });

    FsmtpTest::case('Easy WP SMTP 1: authentication and Auto TLS', function () use ($field, $offerWith, $legacy) {
        $yes = $offerWith(['swpsmtp_options' => $legacy]);
        FsmtpTest::assertSame('yes', $field($yes, 'auth'), 'authentication on');
        FsmtpTest::assertSame('legacy-pass', $field($yes, 'password'), 'password');
        FsmtpTest::assertSame('Import data from your current plugin (Easy WP SMTP)', $yes['title'], 'title');
        FsmtpTest::assertSame('Import From Easy WP SMTP', $yes['button_text'], 'button');

        $noAuth = $legacy;
        $noAuth['smtp_settings']['autentication'] = 'no';
        $no = $offerWith(['swpsmtp_options' => $noAuth]);
        FsmtpTest::assertSame('no', $field($no, 'auth'), 'authentication off');

        // Base64 of a password whose first letter is Armenian: starts "1a", which PHP 7.4 compares equal to 1.
        $numeric = $legacy;
        $numeric['smtp_settings']['password'] = '1aEtcGFzcw==';
        $offer = $offerWith(['swpsmtp_options' => $numeric]);
        FsmtpTest::assertSame('no', $field($offer, 'auto_tls'), 'Auto TLS, which version 1 does not have');
    });

    FsmtpTest::case('WP Mail SMTP: the stored password is left out when authentication is off', function () use ($field, $offerWith, $mail, $smtp, $key, $encrypt) {
        $offer = $offerWith(['wp_mail_smtp' => ['mail' => $mail, 'smtp' => ['pass' => $encrypt('probe-pass')] + $smtp], 'wp_mail_smtp_mail_key' => base64_encode($key)]);

        FsmtpTest::assertSame('no', $field($offer, 'auth'), 'authentication');
        FsmtpTest::assertSame(null, $field($offer, 'password') ?: null, 'password');
    });

    FsmtpTest::case('each plugin\'s own filters for its encryption key are honoured', function () use ($field, $offerWith, $mail, $smtp, $key, $encrypt, $canDecrypt) {
        if (!$canDecrypt) {
            FsmtpTest::skip('sodium and mbstring are needed to encrypt a password and read it back');
            return;
        }

        foreach (['wp_mail_smtp', 'easy_wp_smtp'] as $option) {
            $stored = [$option => ['mail' => $mail, 'smtp' => ['auth' => true, 'pass' => $encrypt('probe-pass')] + $smtp]];

            $giveKey = function () use ($key) {
                return base64_encode($key);
            };
            add_filter($option . '_helpers_crypto_get_secret_key', $giveKey);
            try {
                FsmtpTest::assertSame('probe-pass', $field($offerWith($stored), 'password'), $option . ' key from its filter');

                add_filter($option . '_helpers_crypto_stop', '__return_true');
                try {
                    FsmtpTest::assertSame($encrypt('probe-pass'), $field($offerWith($stored), 'password'), $option . ' decryption switched off by its filter');
                } finally {
                    remove_filter($option . '_helpers_crypto_stop', '__return_true');
                }
            } finally {
                remove_filter($option . '_helpers_crypto_get_secret_key', $giveKey);
            }
        }
    });

    FsmtpTest::case('Easy WP SMTP 1: settings the plugin itself does not use yet are not offered', function () use ($offerWith, $field, $legacy) {
        // What version 1.5.3 stores when it is activated in wp-admin, before anyone opens its settings.
        $placeholder = [
            'from_email_field' => '', 'from_name_field' => '', 'force_from_name_replace' => 0, 'sub_mode' => 0,
            'smtp_settings'    => ['host' => 'smtp.example.com', 'type_encryption' => 'none', 'port' => 25, 'autentication' => 'yes', 'username' => '', 'password' => ''],
        ];
        FsmtpTest::assertSame(false, $offerWith(['swpsmtp_options' => $placeholder]), 'the activation placeholder');

        // The plugin sends through its SMTP settings only once both a From email and a From name are set.
        FsmtpTest::assertSame(false, $offerWith(['swpsmtp_options' => ['from_name_field' => ''] + $legacy]), 'no From name');
        FsmtpTest::assertSame(false, $offerWith(['swpsmtp_options' => ['from_email_field' => ''] + $legacy]), 'no From email');
        FsmtpTest::assertSame('old.example.test', $field($offerWith(['swpsmtp_options' => $legacy]), 'host'), 'both set');
    });

    FsmtpTest::case('settings from more than one plugin: the order they are tried in', function () use ($field, $offerWith, $mail, $smtp, $legacy) {
        $fallback = $offerWith(['wp_mail_smtp' => ['mail' => ['mailer' => 'postmark'] + $mail], 'swpsmtp_options' => $legacy]);
        FsmtpTest::assertSame('old.example.test', $field($fallback, 'host'), 'Easy WP SMTP 1 beside a WP Mail SMTP setup that cannot be imported');

        $both = $offerWith([
            'wp_mail_smtp' => ['mail' => $mail, 'smtp' => $smtp],
            'easy_wp_smtp' => ['mail' => $mail, 'smtp' => ['host' => 'easy.example.test'] + $smtp],
        ]);
        FsmtpTest::assertSame('smtp.example.test', $field($both, 'host'), 'host when both can be imported');
        FsmtpTest::assertSame('Import From WP Mail SMTP', is_array($both) ? $both['button_text'] : null, 'button when both can be imported');
    });

    FsmtpTest::case('settings from more than one plugin: the plugin that is running is tried first', function () use ($field, $childOffer, $mail, $smtp, $legacy) {
        $wpms = ['mail' => $mail, 'smtp' => $smtp];
        $easy = ['mail' => $mail, 'smtp' => ['host' => 'easy.example.test'] + $smtp];

        $offer = $childOffer(['EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'], ['wp_mail_smtp' => $wpms, 'easy_wp_smtp' => $easy]);
        FsmtpTest::assertSame('easy.example.test', $field($offer, 'host'), 'Easy WP SMTP 2 running, WP Mail SMTP left behind');

        $offer = $childOffer(['WPMS_PLUGIN_VER' => '4.11.0', 'EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'], ['wp_mail_smtp' => $wpms, 'easy_wp_smtp' => $easy]);
        FsmtpTest::assertSame('smtp.example.test', $field($offer, 'host'), 'both running');

        $offer = $childOffer(['EasyWPSMTP_PLUGIN_VERSION' => '1.5.3'], ['wp_mail_smtp' => $wpms, 'swpsmtp_options' => $legacy]);
        FsmtpTest::assertSame('old.example.test', $field($offer, 'host'), 'Easy WP SMTP 1 running, WP Mail SMTP left behind');

        // Both versions of Easy WP SMTP define the same constant: only its value says which one is running.
        $offer = $childOffer(['EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'], ['wp_mail_smtp' => $wpms, 'swpsmtp_options' => $legacy]);
        FsmtpTest::assertSame('smtp.example.test', $field($offer, 'host'), 'Easy WP SMTP 2 running without settings, version 1 and WP Mail SMTP left behind');

        $offer = $childOffer(['EasyWPSMTP_PLUGIN_VERSION' => '1.5.3'], ['wp_mail_smtp' => $wpms, 'easy_wp_smtp' => $easy]);
        FsmtpTest::assertSame('smtp.example.test', $field($offer, 'host'), 'Easy WP SMTP 1 running without settings, version 2 and WP Mail SMTP left behind');

        // A site that went back from version 2 to version 1 keeps both options; the running version's is the one in use.
        $offer = $childOffer(['EasyWPSMTP_PLUGIN_VERSION' => '1.5.3'], ['easy_wp_smtp' => $easy, 'swpsmtp_options' => $legacy]);
        FsmtpTest::assertSame('old.example.test', $field($offer, 'host'), 'Easy WP SMTP 1 running, version 2 settings left behind');

        $offer = $childOffer(['EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'], ['easy_wp_smtp' => $easy, 'swpsmtp_options' => $legacy]);
        FsmtpTest::assertSame('easy.example.test', $field($offer, 'host'), 'Easy WP SMTP 2 running, version 1 settings left behind');

        // WP Mail SMTP and Easy WP SMTP 2 store the PHP mail mailer as soon as they are activated, before anyone sets them up.
        $unconfigured = ['mail' => ['mailer' => 'mail'] + $mail];

        $offer = $childOffer(['EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'], ['wp_mail_smtp' => $wpms, 'easy_wp_smtp' => $unconfigured]);
        FsmtpTest::assertSame('smtp.example.test', $field($offer, 'host'), 'running on PHP mail, later in the list: the settings left behind are offered');

        $offer = $childOffer(['WPMS_PLUGIN_VER' => '4.11.0'], ['wp_mail_smtp' => $unconfigured, 'easy_wp_smtp' => $easy]);
        FsmtpTest::assertSame('easy.example.test', $field($offer, 'host'), 'running on PHP mail, earlier in the list: the settings left behind are offered');

        $offer = $childOffer(['WPMS_PLUGIN_VER' => '4.11.0', 'EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'], ['wp_mail_smtp' => $unconfigured, 'easy_wp_smtp' => $easy]);
        FsmtpTest::assertSame('easy.example.test', $field($offer, 'host'), 'both running, the first on PHP mail');

        $offer = $childOffer([], ['wp_mail_smtp' => $unconfigured, 'easy_wp_smtp' => $easy]);
        FsmtpTest::assertSame('easy.example.test', $field($offer, 'host'), 'neither running, the first on PHP mail');

        $offer = $childOffer(['EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'], ['easy_wp_smtp' => $unconfigured]);
        FsmtpTest::assertSame('default', $field($offer, 'provider'), 'PHP mail is offered when nothing else is');
        FsmtpTest::assertSame('Import From Easy WP SMTP', is_array($offer) ? $offer['button_text'] : null, 'and it is that plugin\'s offer');

        $offer = $childOffer(['EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'], ['wp_mail_smtp' => $unconfigured, 'easy_wp_smtp' => $unconfigured]);
        FsmtpTest::assertSame('Import From WP Mail SMTP', is_array($offer) ? $offer['button_text'] : null, 'both on PHP mail: the first in the list');
    });

    FsmtpTest::case('a running plugin whose mailer cannot be imported is named', function () use ($field, $childOffer, $mail, $smtp, $legacy) {
        $postmark = ['mail' => ['mailer' => 'postmark'] + $mail];
        $note = 'WP Mail SMTP is set up with a mailer FluentSMTP cannot import (postmark). Set that connection up by hand.';

        $answer = $childOffer(['WPMS_PLUGIN_VER' => '4.11.0'], ['wp_mail_smtp' => $postmark]);
        FsmtpTest::assertSame(['notes' => [$note]], $answer, 'WP Mail SMTP running on Postmark');

        $answer = $childOffer([], ['wp_mail_smtp' => $postmark]);
        FsmtpTest::assertSame(false, $answer, 'the same settings left behind by a plugin that is not running');

        $answer = $childOffer(['EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'], ['easy_wp_smtp' => $postmark]);
        FsmtpTest::assertSame(
            ['notes' => ['Easy WP SMTP is set up with a mailer FluentSMTP cannot import (postmark). Set that connection up by hand.']],
            $answer,
            'Easy WP SMTP 2 running on Postmark'
        );

        $answer = $childOffer(['WPMS_PLUGIN_VER' => '4.11.0'], ['wp_mail_smtp' => $postmark, 'swpsmtp_options' => $legacy]);
        FsmtpTest::assertSame('old.example.test', $field($answer, 'host'), 'settings another plugin left behind are still offered');
        FsmtpTest::assertSame([$note], is_array($answer) && isset($answer['notes']) ? $answer['notes'] : null, 'and the running plugin is named beside them');

        $answer = $childOffer(
            ['WPMS_PLUGIN_VER' => '4.11.0', 'EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'],
            ['wp_mail_smtp' => ['mail' => $mail, 'smtp' => $smtp], 'easy_wp_smtp' => $postmark]
        );
        FsmtpTest::assertSame('smtp.example.test', $field($answer, 'host'), 'two running plugins: the first is offered');
        FsmtpTest::assertSame(
            ['Easy WP SMTP is set up with a mailer FluentSMTP cannot import (postmark). Set that connection up by hand.'],
            is_array($answer) && isset($answer['notes']) ? $answer['notes'] : null,
            'two running plugins: the second is named'
        );

        $answer = $childOffer(['WPMS_PLUGIN_VER' => '4.11.0'], ['wp_mail_smtp' => ['mail' => $mail, 'smtp' => $smtp], 'easy_wp_smtp' => $postmark]);
        FsmtpTest::assertSame('smtp.example.test', $field($answer, 'host'), 'one running plugin: it is offered');
        FsmtpTest::assertSame(false, is_array($answer) && isset($answer['notes']), 'a plugin that is not running is not named beside an offer');

        foreach (['an empty mailer' => '', 'a mailer that is not text' => ['postmark']] as $label => $mailer) {
            $answer = $childOffer(['WPMS_PLUGIN_VER' => '4.11.0'], ['wp_mail_smtp' => ['mail' => ['mailer' => $mailer] + $mail]]);
            FsmtpTest::assertSame(false, $answer, $label);
        }
    });

    FsmtpTest::case('WP Mail SMTP: a password that is not encrypted loses its slashes once', function () use ($field, $offerWith, $mail, $smtp) {
        $offer = $offerWith(['wp_mail_smtp' => ['mail' => $mail, 'smtp' => ['auth' => true, 'pass' => 'pa\\\\ss'] + $smtp]]);

        FsmtpTest::assertSame('pa\\ss', $field($offer, 'password'), 'password');
    });

    $sources = [
        'WP Mail SMTP'   => ['wp_mail_smtp', 'WPMS_'],
        'Easy WP SMTP 2' => ['easy_wp_smtp', 'EASY_WP_SMTP_'],
    ];

    foreach ($sources as $label => $source) {
        list($option, $prefix) = $source;
        $stored = [
            'mail' => ['return_path' => true] + $mail,
            'smtp' => ['encryption' => 'tls', 'auth' => true, 'user' => 'probe-user', 'pass' => ''] + $smtp,
        ];
        $overrides = [
            $prefix . 'SMTP_AUTH'            => false,
            $prefix . 'SMTP_AUTOTLS'         => false,
            $prefix . 'SSL'                  => $prefix === 'WPMS_' ? '' : false,
            $prefix . 'SMTP_USER'            => '',
            $prefix . 'MAIL_FROM_NAME_FORCE' => 'true',
            $prefix . 'MAIL_FROM_FORCE'      => 1,
            $prefix . 'SET_RETURN_PATH'      => false,
        ];

        FsmtpTest::case($label . ': Do Not Send marks the offer, as the plugin itself reads the setting', function () use ($childOffer, $option, $prefix, $label, $mail, $smtp) {
            $name = $label === 'WP Mail SMTP' ? 'WP Mail SMTP' : 'Easy WP SMTP';
            $warning = $name . ' is set not to send emails. Importing switches Email Simulation on: nothing is sent, test emails included, until you switch it off in Settings.';
            $with = function ($value) use ($mail, $smtp) {
                return ['mail' => $mail, 'smtp' => $smtp] + ($value === null ? [] : ['general' => ['do_not_send' => $value]]);
            };
            // Each row: constants, stored value, what the real plugin read (measured on WP Mail SMTP 4.11.0 and Easy WP SMTP 2.16.0).
            $cells = [
                'nothing stored'                          => [[], null, false],
                'stored on'                               => [[], true, true],
                'constant false, stored on'               => [[$prefix . 'ON' => true, $prefix . 'DO_NOT_SEND' => false], true, true],
                'constant true, stored off'               => [[$prefix . 'ON' => true, $prefix . 'DO_NOT_SEND' => true], false, true],
                'constant true but constants switched off' => [[$prefix . 'ON' => false, $prefix . 'DO_NOT_SEND' => true], false, false],
                'constant true without the main constant' => [[$prefix . 'DO_NOT_SEND' => true], false, false],
            ];

            foreach ($cells as $cell => $row) {
                list($constants, $stored, $notSending) = $row;
                $offer = $childOffer($constants, [$option => $with($stored)]);

                FsmtpTest::assertSame('smtp.example.test', is_array($offer) ? $offer['settings']['host'] : null, $cell . ': offered');
                FsmtpTest::assertSame($notSending ? true : null, isset($offer['simulate']) ? $offer['simulate'] : null, $cell . ': simulate');
                FsmtpTest::assertSame($notSending ? $warning : null, isset($offer['warning']) ? $offer['warning'] : null, $cell . ': warning');
                FsmtpTest::assertSame([], is_array($offer) ? array_values(array_intersect(['simulate', 'warning', 'do_not_send'], array_keys($offer['settings']))) : ['no offer'], $cell . ': the connection settings stay clean');
            }

            $mailgun = $childOffer([], [$option => ['mail' => ['mailer' => 'mailgun'] + $mail, 'mailgun' => ['api_key' => 'key-probe-0000', 'domain' => 'mg.example.test'], 'general' => ['do_not_send' => true]]]);
            FsmtpTest::assertSame(true, isset($mailgun['simulate']) ? $mailgun['simulate'] : null, 'a Mailgun setup is marked too');

            $marker = $prefix === 'WPMS_' ? ['WPMS_PLUGIN_VER' => '4.11.0'] : ['EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'];
            $postmark = $childOffer($marker, [$option => ['mail' => ['mailer' => 'postmark'] + $mail, 'general' => ['do_not_send' => true]]]);
            FsmtpTest::assertSame(['notes'], is_array($postmark) ? array_keys($postmark) : null, 'a setup that cannot be imported is only named');
        });

        FsmtpTest::case($label . ': set not to send while it runs, it marks an offer made from another plugin\'s settings', function () use ($childOffer, $option, $prefix, $label, $mail, $smtp) {
            $isWpms = $label === 'WP Mail SMTP';
            $name = $isWpms ? 'WP Mail SMTP' : 'Easy WP SMTP';
            $otherName = $isWpms ? 'Easy WP SMTP' : 'WP Mail SMTP';
            $other = $isWpms ? 'easy_wp_smtp' : 'wp_mail_smtp';
            $wpmsRuns = ['WPMS_PLUGIN_VER' => '4.11.0'];
            $easyRuns = ['EasyWPSMTP_PLUGIN_VERSION' => '2.16.0'];
            $runs = $isWpms ? $wpmsRuns : $easyRuns;
            $constants = [$prefix . 'ON' => true, $prefix . 'DO_NOT_SEND' => true];

            $silent = ['general' => ['do_not_send' => true]];
            $left = ['mail' => $mail, 'smtp' => ['host' => 'other.example.test'] + $smtp];
            $on = function ($mailer) use ($mail) {
                return ['mail' => ['mailer' => $mailer] + $mail];
            };

            // Each row: constants, this plugin's option, the other plugin's option, the plugin the warning names (null: not marked).
            // With Do Not Send on, nothing left the real plugins on Postmark, PHP mail or SMTP (4.11.0 and 2.16.0).
            $cells = [
                'running on a mailer that cannot be imported' => [$runs, $on('postmark') + $silent, $left, $name],
                'running on PHP mail'                         => [$runs, $on('mail') + $silent, $left, $name],
                'running with no mailer stored'               => [$runs, $on('') + $silent, $left, $name],
                'running, only wp-config constants'           => [$runs + $constants, '', $left, $name],
                'running and sending'                         => [$runs, $on('postmark'), $left, null],
                'not running'                                 => [[], $on('postmark') + $silent, $left, null],
                'not running, constants left behind'          => [$constants, '', $left, null],
                'both running'                                => [$wpmsRuns + $easyRuns, $on('mail') + $silent, $left, $name],
                'both set not to send'                        => [$runs, $on('postmark') + $silent, $left + $silent, $otherName],
            ];

            foreach ($cells as $cell => $row) {
                list($defined, $stored, $beside, $named) = $row;
                $offer = $childOffer($defined, [$option => $stored, $other => $beside]);

                FsmtpTest::assertSame('other.example.test', is_array($offer) && isset($offer['settings']) ? $offer['settings']['host'] : null, $cell . ': the other plugin is offered');
                FsmtpTest::assertSame($named ? true : null, isset($offer['simulate']) ? $offer['simulate'] : null, $cell . ': simulate');
                FsmtpTest::assertSame(
                    $named ? $named . ' is set not to send emails. Importing switches Email Simulation on: nothing is sent, test emails included, until you switch it off in Settings.' : null,
                    isset($offer['warning']) ? $offer['warning'] : null,
                    $cell . ': warning'
                );

                if ($cell === 'running on a mailer that cannot be imported') {
                    FsmtpTest::assertSame(1, isset($offer['notes']) ? count($offer['notes']) : 0, 'the running plugin is named beside the marked offer');
                }
            }
        });

        FsmtpTest::case($label . ': wp-config constants that switch settings off or on', function () use ($field, $childOffer, $option, $prefix, $stored, $overrides) {
            $offer = $childOffer([$prefix . 'ON' => true] + $overrides, [$option => $stored]);

            FsmtpTest::assertSame('no', $field($offer, 'auth'), 'authentication');
            FsmtpTest::assertSame('no', $field($offer, 'auto_tls'), 'Auto TLS');
            FsmtpTest::assertSame('none', $field($offer, 'encryption'), 'encryption');
            FsmtpTest::assertSame('probe-user', $field($offer, 'username'), 'username with an empty constant');
            FsmtpTest::assertSame('yes', $field($offer, 'force_from_name'), 'force From name from the string true');
            FsmtpTest::assertSame('yes', $field($offer, 'return_path'), 'return path with the constant false');
            FsmtpTest::assertSame('no', $field($offer, 'force_from_email'), 'force From email with the constant 1, which the plugins do not accept');
        });

        FsmtpTest::case($label . ': the encryption key can come from wp-config', function () use ($field, $childOffer, $option, $prefix, $mail, $smtp, $key, $encrypt, $canDecrypt) {
            if (!$canDecrypt) {
                FsmtpTest::skip('sodium and mbstring are needed to encrypt a password and read it back');
                return;
            }

            $offer = $childOffer(
                [$prefix . 'CRYPTO_KEY' => $key],
                [$option => ['mail' => $mail, 'smtp' => ['auth' => true, 'pass' => $encrypt('probe-pass')] + $smtp]]
            );

            FsmtpTest::assertSame('probe-pass', $field($offer, 'password'), 'password');
        });

        FsmtpTest::case($label . ': an SMTP setup given entirely in wp-config', function () use ($field, $childOffer, $option, $prefix, $mail) {
            $offer = $childOffer(
                [
                    $prefix . 'ON' => true, $prefix . 'MAILER' => 'smtp', $prefix . 'SMTP_HOST' => 'const.example.test', $prefix . 'SMTP_PORT' => 2525,
                    $prefix . 'SSL' => 'ssl', $prefix . 'SMTP_AUTH' => 'yes', $prefix . 'SMTP_AUTOTLS' => 'yes',
                    $prefix . 'SMTP_USER' => 'const-user', $prefix . 'SMTP_PASS' => 'const\\pass',
                    $prefix . 'MAIL_FROM' => 'const@example.test', $prefix . 'MAIL_FROM_NAME' => 'Const Sender',
                    $prefix . 'MAIL_FROM_FORCE' => true, $prefix . 'SET_RETURN_PATH' => true,
                ],
                [$option => ['mail' => ['mailer' => 'mail'] + $mail]]
            );

            FsmtpTest::assertSame(
                [
                    'host' => 'const.example.test', 'port' => 2525, 'auth' => 'yes', 'username' => 'const-user', 'password' => 'const\\pass',
                    'auto_tls' => 'yes', 'encryption' => 'ssl', 'key_store' => 'db', 'provider' => 'smtp',
                    'sender_name' => 'Const Sender', 'sender_email' => 'const@example.test',
                    'force_from_name' => 'no', 'force_from_email' => 'yes', 'return_path' => 'yes',
                ],
                is_array($offer) ? $offer['settings'] : null,
                'imported settings'
            );
        });

        $apiMailers = [
            'mailgun'    => [['MAILGUN_API_KEY' => 'key-const-1111', 'MAILGUN_DOMAIN' => 'const.example.test', 'MAILGUN_REGION' => 'EU'], ['provider' => 'mailgun', 'api_key' => 'key-const-1111', 'domain_name' => 'const.example.test', 'region' => 'eu']],
            'amazonses'  => [['AMAZONSES_CLIENT_ID' => 'AKIACONST1111', 'AMAZONSES_CLIENT_SECRET' => 'secret-const-1111', 'AMAZONSES_REGION' => 'eu-west-1'], ['provider' => 'ses', 'access_key' => 'AKIACONST1111', 'secret_key' => 'secret-const-1111', 'region' => 'eu-west-1']],
            'sendgrid'   => [['SENDGRID_API_KEY' => 'SG.const-1111'], ['provider' => 'sendgrid', 'api_key' => 'SG.const-1111']],
            'sendinblue' => [['SENDINBLUE_API_KEY' => 'xkeysib-const-1111'], ['provider' => 'sendinblue', 'api_key' => 'xkeysib-const-1111']],
            'smtp2go'    => [['SMTP2GO_API_KEY' => 'api-const-1111'], ['provider' => 'smtp2go', 'api_key' => 'api-const-1111']],
        ];
        if ($prefix === 'WPMS_') {
            // Easy WP SMTP has no Pepipost mailer.
            $apiMailers['pepipostapi'] = [['PEPIPOST_API_KEY' => 'pepi-const-1111'], ['provider' => 'pepipost', 'api_key' => 'pepi-const-1111']];
        }

        FsmtpTest::case($label . ': the mailer and its credentials can come from wp-config', function () use ($field, $childOffer, $option, $prefix, $mail, $apiMailers) {
            foreach ($apiMailers as $mailer => $case) {
                $constants = [$prefix . 'ON' => true, $prefix . 'MAILER' => $mailer];
                foreach ($case[0] as $suffix => $value) {
                    $constants[$prefix . $suffix] = $value;
                }
                $offer = $childOffer($constants, [$option => ['mail' => ['mailer' => 'mail'] + $mail, $mailer => ['api_key' => 'stored-0000']]]);

                foreach ($case[1] as $name => $expected) {
                    FsmtpTest::assertSame($expected, $field($offer, $name), $mailer . ' ' . $name);
                }
                FsmtpTest::assertSame($mailer === 'amazonses', array_key_exists('force_from_email', $offer['settings']), $mailer . ' is offered Force From Email only where FluentSMTP has it');
            }
        });

        FsmtpTest::case($label . ': constants are ignored unless the switch is the boolean true', function () use ($field, $childOffer, $option, $prefix, $stored, $overrides) {
            $offer = $childOffer([$prefix . 'ON' => 'true'] + $overrides, [$option => $stored]);

            FsmtpTest::assertSame('yes', $field($offer, 'auth'), 'authentication');
            FsmtpTest::assertSame('tls', $field($offer, 'encryption'), 'encryption');
            FsmtpTest::assertSame('no', $field($offer, 'force_from_name'), 'force From name');
        });
    }
};
