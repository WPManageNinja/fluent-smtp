<?php

use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\App\Services\Mailer\Providers\SendGrid\Handler as SendGridHandler;
use FluentMail\App\Services\SecretMasker;

/**
 * What happens to saved passwords when the keys in wp-config.php change.
 *
 * The settings option lives in a variable here: reads and writes are answered
 * by filters, so the real option is never touched. FLUENTMAIL_ENCRYPT_* cannot
 * be undefined again, so that case runs in a child process.
 */
return function () {
    /** The value as a site with these keys would have saved it. */
    $encrypt = function ($value, $key, $salt) {
        $iv = random_bytes(16);
        return base64_encode($iv . openssl_encrypt($value . $salt, 'aes-256-ctr', $key, 0, $iv));
    };
    $old = function ($value) use ($encrypt) {
        return $encrypt($value, 'old-key', 'old-salt');
    };

    $blob = function ($overrides = []) use ($old) {
        return [
            'connections'     => [
                'a' => ['title' => 'Other SMTP', 'provider_settings' => array_merge(['provider' => 'smtp', 'sender_email' => 'a@example.test', 'auth' => 'yes', 'key_store' => 'db', 'password' => $old('suite-password')], $overrides)],
                'b' => ['title' => 'SendGrid', 'provider_settings' => ['provider' => 'sendgrid', 'sender_email' => 'b@example.test', 'key_store' => 'db', 'api_key' => fluentMailEncryptDecrypt('suite-api-key')]],
            ],
            'mappings'        => ['a@example.test' => 'a', 'b@example.test' => 'b'],
            'misc'            => ['default_connection' => 'a', 'simulate_emails' => 'yes'],
            'use_encrypt'     => 'yes',
            'encrypt_version' => SecretMasker::ENCRYPT_VERSION,
            'test'            => $old('test'),
        ];
    };

    /** Run with this blob as the option. The callback gets it by reference, and sees every save. */
    $with = function ($stored, $callback) {
        $read = function () use (&$stored) {
            return $stored;
        };
        $write = function ($new, $previous) use (&$stored) {
            $stored = $new;
            return $previous;
        };
        add_filter('pre_option_fluentmail-settings', $read, PHP_INT_MAX);
        add_filter('pre_update_option_fluentmail-settings', $write, PHP_INT_MAX, 2);
        fluentMailGetSettings([], false);

        try {
            $callback($stored);
        } finally {
            remove_filter('pre_option_fluentmail-settings', $read, PHP_INT_MAX);
            remove_filter('pre_update_option_fluentmail-settings', $write, PHP_INT_MAX);
            fluentMailGetSettings([], false);
        }
    };

    /** The plugin's own warning, as text. */
    $notice = function () {
        $user = get_current_user_id();
        wp_set_current_user((int) get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0]);
        ob_start();
        try {
            foreach ($GLOBALS['wp_filter']['admin_notices']->callbacks as $callbacks) {
                foreach ($callbacks as $callback) {
                    if ($callback['function'] instanceof Closure && strpos((new ReflectionFunction($callback['function']))->getFileName(), 'includes/Core/Application.php')) {
                        $callback['function']();
                    }
                }
            }
        } finally {
            $html = ob_get_clean();
            wp_set_current_user($user);
        }
        return html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES);
    };

    FsmtpTest::case('saving something else does not wipe a password the changed keys made unreadable', function () use ($with, $blob, $notice, $encrypt) {
        $with($blob(), function (&$stored) use ($notice, $encrypt) {
            $saved = $stored['connections']['a']['provider_settings']['password'];
            $settings = fluentMailGetSettings();
            FsmtpTest::assertSame(false, $settings['connections']['a']['provider_settings']['password'], 'unreadable');
            FsmtpTest::assertSame('suite-api-key', $settings['connections']['b']['provider_settings']['api_key'], 'the other one is readable');

            // What a general setting, a refreshed token or another connection does. Twice, as each save starts from the last.
            foreach (['yes', 'no'] as $value) {
                $settings = fluentMailGetSettings([], false);
                $settings['misc']['log_emails'] = $value;
                fluentMailSetSettings($settings);
                FsmtpTest::assertSame($value, $stored['misc']['log_emails'], 'saved');
                FsmtpTest::assertSame($saved, $stored['connections']['a']['provider_settings']['password'], 'the encrypted password is kept');
                FsmtpTest::assertSame('yes', $stored['use_encrypt'], 'still marked as encrypted');
                FsmtpTest::assertSame('suite-api-key', fluentMailGetSettings([], false)['connections']['b']['provider_settings']['api_key'], 'the other one is still readable');
            }

            $text = $notice();
            FsmtpTest::assert(false !== strpos($text, 'Other SMTP (a@example.test),'), 'the warning names the connection: ' . $text);
            FsmtpTest::assertSame(false, strpos($text, 'b@example.test'), 'and only that one');
            if (!defined('FLUENTMAIL_ENCRYPT_KEY') || !defined('FLUENTMAIL_ENCRYPT_SALT')) {
                FsmtpTest::assertSame(1, preg_match("/define\\('FLUENTMAIL_ENCRYPT_KEY', '(\\w{64})'\\);\\ndefine\\('FLUENTMAIL_ENCRYPT_SALT', '(\\w{64})'\\);/", $text, $values), 'and gives the lines for wp-config.php: ' . $text);
                FsmtpTest::assert($values[1] !== $values[2], 'with two different values');
            }

            $settings = fluentMailGetSettings();
            $settings['connections']['a']['provider_settings']['password'] = 'typed-again';
            fluentMailSetSettings($settings);
            FsmtpTest::assertSame('typed-again', fluentMailGetSettings([], false)['connections']['a']['provider_settings']['password'], 'a new password is saved');
            FsmtpTest::assertSame('', $notice(), 'and the warning goes away');
        });
    });

    FsmtpTest::case('the form gets an empty field for an unreadable password, so saving it cannot store the word "false"', function () use ($with, $blob) {
        $with($blob(), function (&$stored) {
            $shown = SecretMasker::maskConnections(fluentMailGetSettings()['connections']);
            FsmtpTest::assertSame('', $shown['a']['provider_settings']['password'], 'the unreadable password');
            FsmtpTest::assertSame(SecretMasker::MASK, $shown['b']['provider_settings']['api_key'], 'a readable key');

            // What the browser sends back when only the name was changed, then what the save does with it.
            parse_str(http_build_query($shown['a']['provider_settings']), $posted);
            $connection = SecretMasker::resolve($posted, fluentMailGetSettings()['connections']['a']['provider_settings']);
            $errors = [];
            try {
                (new \FluentMail\App\Services\Mailer\Providers\Smtp\Handler())->validateProviderInformation(array_merge($connection, ['host' => 'smtp.example.test', 'port' => 587, 'username' => 'suite']));
            } catch (\FluentMail\Includes\Support\ValidationException $e) {
                $errors = $e->errors();
            }
            FsmtpTest::assertSame(['password'], array_keys($errors), 'the form asks for the password');
        });
    });

    FsmtpTest::case('unreadable Microsoft tokens give the warning also with the app credentials in wp-config.php', function () use ($with, $blob, $old, $notice) {
        $stored = $blob(['provider' => 'outlook', 'auth' => 'no', 'key_store' => 'wp_config', 'client_secret' => '', 'access_token' => $old('token'), 'refresh_token' => $old('token')]);
        $with($stored, function () use ($notice) {
            FsmtpTest::assert(false !== strpos($notice(), 'a@example.test'), 'warning: ' . $notice());
        });
    });

    FsmtpTest::case('clearing a saved password is not mistaken for an unreadable one', function () use ($with, $blob, $notice) {
        $with($blob(), function (&$stored) use ($notice) {
            $settings = fluentMailGetSettings();
            $settings['connections']['a']['provider_settings']['password'] = '';
            fluentMailSetSettings($settings);
            FsmtpTest::assertSame('', $stored['connections']['a']['provider_settings']['password'], 'cleared');
            FsmtpTest::assertSame('', $notice(), 'no warning');
        });
    });

    FsmtpTest::case('an unreadable password that is not in use gives no warning', function () use ($with, $blob, $notice) {
        foreach ([['auth' => 'no'], ['key_store' => 'wp_config']] as $overrides) {
            $with($blob($overrides), function () use ($notice, $overrides) {
                FsmtpTest::assertSame('', $notice(), wp_json_encode($overrides));
            });
        }
    });

    FsmtpTest::case('a send that fails because the key is unreadable says so', function () {
        FsmtpTest::requirePhpMailer();
        $send = function ($apiKey) {
            FsmtpTest::interceptHttp(function () {
                return ['headers' => [], 'cookies' => [], 'response' => ['code' => 401, 'message' => ''], 'body' => '{"errors":[{"message":"invalid key"}]}'];
            });
            // A failed send is always logged and always alerts, so the log goes to a table of its own and no channel is told.
            $table = FsmtpFactory::emailLogTable();
            $redirect = FsmtpFactory::productionLogTableRedirect($table);
            $noChannels = function () {
                return ['active_channel' => []];
            };
            $justAlerted = function () {
                return time();
            };
            add_filter('query', $redirect, PHP_INT_MAX);
            add_filter('pre_option__fluent_smtp_notify_settings', $noChannels, PHP_INT_MAX);
            add_filter('pre_option__fsmtp_last_notification_sent', $justAlerted, PHP_INT_MAX);
            $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mailer->setFrom('b@example.test', '', false);
            $mailer->addAddress('to@example.test');
            $mailer->Subject = 'suite';
            $mailer->Body = 'body';
            try {
                (new SendGridHandler())->setSettings(['provider' => 'sendgrid', 'sender_email' => 'b@example.test', 'key_store' => 'db', 'api_key' => $apiKey])->setPhpMailer($mailer)->send();
            } catch (\PHPMailer\PHPMailer\Exception $e) {
                return [$e->getMessage(), BaseHandler::lastHint()];
            } finally {
                remove_filter('query', $redirect, PHP_INT_MAX);
                remove_filter('pre_option__fluent_smtp_notify_settings', $noChannels, PHP_INT_MAX);
                remove_filter('pre_option__fsmtp_last_notification_sent', $justAlerted, PHP_INT_MAX);
                FsmtpFactory::dropTable($table);
                FsmtpTest::releaseHttpInterceptor();
            }
            return ['sent', ''];
        };

        list($message, $hint) = $send(false);
        FsmtpTest::assert(false !== strpos($message, 'invalid key'), 'the service\'s own words stay: ' . $message);
        FsmtpTest::assert(false !== strpos($hint, 'cannot be read'), 'hint: ' . $hint);
        FsmtpTest::assertSame('', $send('wrong')[1], 'a wrong key gets no such hint');
    });

    FsmtpTest::case('adding FLUENTMAIL_ENCRYPT_* to wp-config.php keeps saved passwords readable', function () use ($encrypt) {
        if (defined('FLUENTMAIL_ENCRYPT_KEY') || defined('FLUENTMAIL_ENCRYPT_SALT')) {
            FsmtpTest::skip('This site defines FLUENTMAIL_ENCRYPT_* itself.');
            return;
        }
        $code = "define('FLUENTMAIL_ENCRYPT_KEY', 'suite-key'); define('FLUENTMAIL_ENCRYPT_SALT', 'suite-salt');"
            . "echo wp_json_encode(['read' => array_map(function (\$v) { return fluentMailEncryptDecrypt(\$v, 'd'); }, " . var_export([
                'before' => fluentMailEncryptDecrypt('suite-password'),
                'after'  => $encrypt('suite-password', 'suite-key', 'suite-salt'),
                // Saved while only one of the two was there.
                'key'    => $encrypt('suite-password', 'suite-key', LOGGED_IN_SALT),
                'salt'   => $encrypt('suite-password', LOGGED_IN_KEY, 'suite-salt'),
                'other'  => $encrypt('suite-password', 'other-key', 'other-salt'),
            ], true) . "), 'new' => fluentMailEncryptDecrypt('suite-new')]);";
        $result = FsmtpTest::wpCli(['eval', $code], ['FSMTP_SUITE_SETTINGS_B64' => base64_encode(wp_json_encode(['misc' => ['simulate_emails' => 'yes']]))]);
        FsmtpTest::assertSame(1, preg_match('/^\{"read".*$/m', $result['stdout'], $line), 'child output: ' . $result['output']);
        $seen = json_decode($line[0], true);

        FsmtpTest::assertSame(['before' => 'suite-password', 'after' => 'suite-password', 'key' => 'suite-password', 'salt' => 'suite-password', 'other' => false], $seen['read'], 'what is readable');
        // Saved with the plugin's own keys only, so the next change of the WordPress keys does not matter.
        $raw = base64_decode($seen['new']);
        FsmtpTest::assertSame('suite-newsuite-salt', openssl_decrypt(substr($raw, 16), 'aes-256-ctr', 'suite-key', 0, substr($raw, 0, 16)), 'new values use the new keys');
    });
};
