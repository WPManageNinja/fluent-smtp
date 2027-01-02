<?php

use FluentMail\App\Models\Settings;

/*
 * Accepting an import offer whose source plugin was set not to send asks the save to switch
 * Email Simulation on. The offer exists only while no connection is stored.
 *
 * Saves go through the real admin-AJAX route inside a rolled-back transaction.
 */
return function () {
    $misc = [
        'log_emails'              => 'no',
        'log_saved_interval_days' => '30',
        'disable_fluentcrm_logs'  => 'yes',
        'simulate_emails'         => 'no',
        'send_as_text'            => 'yes',
        'auto_retry'              => 'yes',
        'default_connection'      => '',
        'fallback_connection'     => '',
    ];

    $smtp = function ($sender) {
        return [
            'provider' => 'smtp', 'sender_name' => 'Suite', 'sender_email' => $sender,
            'force_from_name' => 'no', 'force_from_email' => 'yes', 'return_path' => 'yes',
            'host' => 'smtp.example.test', 'port' => '587', 'auth' => 'yes', 'username' => 'suite-user', 'password' => 'typed-secret',
            'auto_tls' => 'yes', 'encryption' => 'tls', 'key_store' => 'db',
        ];
    };

    /** Seed the stored settings, run $callback, then roll every write back. */
    $withSettings = function (array $connections, callable $callback) use ($misc) {
        global $wpdb;

        $fingerprint = function () use ($wpdb) {
            $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'fluentmail-settings'));
            return $value === null ? null : hash('sha256', $value);
        };

        $before = $fingerprint();
        $wpdb->query('START TRANSACTION');

        try {
            $mappings = [];
            foreach ($connections as $key => $connection) {
                $mappings[$connection['provider_settings']['sender_email']] = $key;
            }
            (new Settings())->saveGlobalSettings(['connections' => $connections, 'mappings' => $mappings, 'misc' => $misc]);

            $seeded = fluentMailGetSettings([], false);
            FsmtpTest::assertSame('no', $seeded['misc']['simulate_emails'], 'seed: Email Simulation is off');
            FsmtpTest::assertSame(count($connections), count($seeded['connections']), 'seed: stored connections');

            return $callback();
        } finally {
            $wpdb->query('ROLLBACK');
            wp_cache_delete('fluentmail-settings', 'options');
            wp_cache_delete('alloptions', 'options');
            fluentMailGetSettings([], false);
            FsmtpTest::assertSame($before, $fingerprint(), 'settings option restored');
        }
    };

    FsmtpTest::case('saving an accepted import switches Email Simulation on when asked to', function () use ($withSettings, $smtp, $misc) {
        // 'false' is what the dashboard form posts as the key of a new connection; Add Connection posts ''.
        foreach (['false', ''] as $key) {
            $withSettings([], function () use ($smtp, $misc, $key) {
                $sender = FsmtpTest::uniq('import-simulate') . '@example.test';
                $result = FsmtpTest::ajax('POST', '/settings', ['connection' => $smtp($sender), 'connection_key' => $key, 'simulate_emails' => 'yes']);
                $stored = fluentMailGetSettings([], false);
                $label = 'key ' . var_export($key, true) . ': ';

                FsmtpTest::assertSame(200, $result['status'], $label . 'HTTP status');
                FsmtpTest::assertSame('Settings saved. Email Simulation is on.', $result['data']['data']['message'], $label . 'message');
                FsmtpTest::assertSame('yes', $result['data']['data']['misc']['simulate_emails'], $label . 'the response carries the switch');
                FsmtpTest::assertSame('yes', $stored['misc']['simulate_emails'], $label . 'stored switch');
                FsmtpTest::assertSame(1, count($stored['connections']), $label . 'the connection is stored');

                $others = array_diff_key($stored['misc'], ['simulate_emails' => 1, 'default_connection' => 1]);
                FsmtpTest::assertSame(array_diff_key($misc, ['simulate_emails' => 1, 'default_connection' => 1]), $others, $label . 'the other general settings are kept');
                FsmtpTest::assertSame(key($stored['connections']), $stored['misc']['default_connection'], $label . 'default connection');
            });
        }
    });

    FsmtpTest::case('the connection is never stored without the Email Simulation it was accepted with', function () use ($withSettings, $smtp) {
        foreach (['settings stored before' => false, 'the first save of a site' => true] as $label => $isFirst) {
            $withSettings([], function () use ($smtp, $label, $isFirst) {
                if ($isFirst) {
                    delete_option('fluentmail-settings');
                    fluentMailGetSettings([], false);
                }

                $writes = [];
                // The new settings are the second argument of both hooks.
                $record = function ($optionOrOld, $new) use (&$writes) {
                    $writes[] = [current_action(), count($new['connections']), isset($new['misc']['simulate_emails']) ? $new['misc']['simulate_emails'] : null];
                };
                add_action('add_option_fluentmail-settings', $record, 10, 2);
                add_action('update_option_fluentmail-settings', $record, 10, 2);

                try {
                    $result = FsmtpTest::ajax('POST', '/settings', ['connection' => $smtp(FsmtpTest::uniq('import-simulate') . '@example.test'), 'connection_key' => 'false', 'simulate_emails' => 'yes']);
                } finally {
                    remove_action('add_option_fluentmail-settings', $record, 10);
                    remove_action('update_option_fluentmail-settings', $record, 10);
                }

                FsmtpTest::assertSame(200, $result['status'], $label . ': HTTP status');
                FsmtpTest::assertSame([[($isFirst ? 'add' : 'update') . '_option_fluentmail-settings', 1, 'yes']], $writes, $label . ': writes of the settings (hook, connections, Email Simulation)');
            });
        }
    });

    FsmtpTest::case('the save the dashboard sends for an accepted offer: masked password and the request together', function () use ($withSettings) {
        // WP Mail SMTP's stored shape; a password that is not encrypted is read as typed.
        $source = function () {
            return [
                'mail'    => ['from_name' => 'Probe Sender', 'from_email' => 'sender@example.test', 'mailer' => 'smtp', 'return_path' => false, 'from_name_force' => false, 'from_email_force' => true],
                'smtp'    => ['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'tls', 'autotls' => true, 'auth' => true, 'user' => 'probe-user', 'pass' => 'offer-secret'],
                'general' => ['do_not_send' => true],
            ];
        };
        add_filter('pre_option_wp_mail_smtp', $source, PHP_INT_MAX);

        try {
            $withSettings([], function () {
                $offer = (new \FluentMail\App\Services\Converter())->getSuggestedConnection();
                FsmtpTest::assertSame(true, isset($offer['simulate']) ? $offer['simulate'] : null, 'the offer asks for simulation');

                $shown = \FluentMail\App\Services\SecretMasker::maskFields($offer['settings']);
                FsmtpTest::assertSame(\FluentMail\App\Services\SecretMasker::MASK, $shown['password'], 'the page gets the password masked');

                FsmtpTest::assertSame('wp_mail_smtp', isset($offer['source']) ? $offer['source'] : null, 'the offer names where it was read from');

                // The masked password is put back only for the source the page was shown.
                foreach (['none' => [], 'another plugin' => ['import_source' => 'easy_wp_smtp']] as $label => $source) {
                    $refused = FsmtpTest::ajax('POST', '/settings', ['connection' => $shown, 'connection_key' => 'false'] + $source);
                    FsmtpTest::assertSame(422, $refused['status'], 'source ' . $label . ': HTTP status');
                    FsmtpTest::assertSame([], (new Settings())->getConnections(), 'source ' . $label . ': nothing stored');
                }

                $result = FsmtpTest::ajax('POST', '/settings', ['connection' => $shown, 'connection_key' => 'false', 'simulate_emails' => 'yes', 'import_source' => $offer['source']]);
                $connections = (new Settings())->getConnections();
                $saved = $connections ? reset($connections)['provider_settings'] : [];

                FsmtpTest::assertSame(200, $result['status'], 'HTTP status; got ' . wp_json_encode($result['data']));
                FsmtpTest::assertSame('offer-secret', isset($saved['password']) ? $saved['password'] : null, 'the stored password is the source plugin\'s');
                FsmtpTest::assertSame('yes', fluentMailGetSettings([], false)['misc']['simulate_emails'], 'stored switch');
            });
        } finally {
            remove_filter('pre_option_wp_mail_smtp', $source, PHP_INT_MAX);
        }
    });

    FsmtpTest::case('switching Email Simulation on does not rewrite the connection just saved', function () use ($withSettings) {
        // A sender name is decoded each time the settings are read, so writing them back would change it.
        $stored = [];
        foreach (['with' => ['simulate_emails' => 'yes'], 'without' => []] as $label => $ask) {
            $withSettings([], function () use (&$stored, $label, $ask) {
                $connection = ['provider' => 'sendgrid', 'sender_name' => 'A &amp;amp;amp; B', 'sender_email' => 'sender@example.test', 'force_from_name' => 'yes', 'api_key' => 'SG.suite-key', 'key_store' => 'db'];
                $result = FsmtpTest::ajax('POST', '/settings', ['connection' => $connection, 'connection_key' => 'false'] + $ask);
                FsmtpTest::assertSame(200, $result['status'], $label . ' the request: HTTP status');

                $raw = get_option('fluentmail-settings');
                $stored[$label] = reset($raw['connections'])['provider_settings']['sender_name'];
                FsmtpTest::assertSame($label === 'with' ? 'yes' : 'no', $raw['misc']['simulate_emails'], $label . ' the request: stored switch');
            });
        }

        FsmtpTest::assertSame('A &amp;amp; B', $stored['without'], 'stored sender name without the request');
        FsmtpTest::assertSame($stored['without'], $stored['with'], 'stored sender name with the request');
    });

    FsmtpTest::case('a save that does not ask for Email Simulation leaves it alone', function () use ($withSettings, $smtp) {
        foreach (['absent' => null, 'no' => 'no', '1' => '1', 'true' => 'true'] as $label => $value) {
            $withSettings([], function () use ($smtp, $label, $value) {
                $params = ['connection' => $smtp(FsmtpTest::uniq('import-simulate') . '@example.test'), 'connection_key' => 'false'];
                if ($value !== null) {
                    $params['simulate_emails'] = $value;
                }
                $result = FsmtpTest::ajax('POST', '/settings', $params);
                $stored = fluentMailGetSettings([], false);

                FsmtpTest::assertSame(200, $result['status'], $label . ': HTTP status');
                FsmtpTest::assertSame('Settings saved.', $result['data']['data']['message'], $label . ': message');
                FsmtpTest::assertSame('no', $stored['misc']['simulate_emails'], $label . ': stored switch');
            });
        }
    });

    FsmtpTest::case('asking for Email Simulation is refused once a connection is stored', function () use ($withSettings, $smtp) {
        $existing = $smtp('stored@example.test');
        $connections = [md5('stored@example.test') => ['title' => 'SMTP', 'provider_settings' => $existing]];

        foreach (['a new connection' => 'false', 'an edit of the stored one' => md5('stored@example.test')] as $label => $key) {
            $withSettings($connections, function () use ($smtp, $connections, $label, $key) {
                $params = ['connection' => $smtp('second@example.test'), 'connection_key' => $key];

                $result = FsmtpTest::ajax('POST', '/settings', $params + ['simulate_emails' => 'yes']);
                $stored = fluentMailGetSettings([], false);
                FsmtpTest::assertSame(422, $result['status'], $label . ': HTTP status');
                FsmtpTest::assert(!empty($result['data']['data']['simulate_emails']['refused']), $label . ': the error is on simulate_emails; got ' . wp_json_encode($result['data']));
                FsmtpTest::assertSame('no', $stored['misc']['simulate_emails'], $label . ': stored switch');
                FsmtpTest::assertSame(array_keys($connections), array_keys($stored['connections']), $label . ': stored connections unchanged');

                $control = FsmtpTest::ajax('POST', '/settings', $params);
                FsmtpTest::assertSame(200, $control['status'], $label . ': the same save without the request succeeds');
            });
        }
    });

    FsmtpTest::case('a save that fails does not switch Email Simulation on', function () use ($withSettings, $smtp) {
        $withSettings([], function () use ($smtp) {
            $connection = ['host' => ''] + $smtp(FsmtpTest::uniq('import-simulate') . '@example.test');
            $result = FsmtpTest::ajax('POST', '/settings', ['connection' => $connection, 'connection_key' => 'false', 'simulate_emails' => 'yes']);
            $stored = fluentMailGetSettings([], false);

            FsmtpTest::assertSame(422, $result['status'], 'HTTP status');
            FsmtpTest::assertSame('no', $stored['misc']['simulate_emails'], 'stored switch');
            FsmtpTest::assertSame([], $stored['connections'], 'nothing stored');

            // The request ends with the refused save; a later one that does not ask must not inherit the switch.
            $later = FsmtpTest::ajax('POST', '/settings', ['connection' => $smtp(FsmtpTest::uniq('import-simulate') . '@example.test'), 'connection_key' => 'false']);
            FsmtpTest::assertSame(200, $later['status'], 'a later save: HTTP status');
            FsmtpTest::assertSame('no', fluentMailGetSettings([], false)['misc']['simulate_emails'], 'a later save: stored switch');
        });
    });

    FsmtpTest::case('an import that asks for Email Simulation is not reported as saved when the database refuses it', function () use ($withSettings, $smtp) {
        foreach (['settings stored before', 'first save', 'Email Simulation already on'] as $label) {
            $withSettings([], function () use ($smtp, $label) {
                if ($label === 'first save') {
                    delete_option('fluentmail-settings');
                    fluentMailGetSettings([], false);
                } elseif ($label === 'Email Simulation already on') {
                    (new Settings())->updateMiscSettings(['simulate_emails' => 'yes'] + (new Settings())->getMisc());
                    FsmtpTest::assertSame('yes', fluentMailGetSettings([], false)['misc']['simulate_emails'], $label . ': seeded');
                }

                // $wpdb answers an empty query with false, as it does a failed one.
                $refused = 0;
                $refuse = function ($query) use (&$refused) {
                    if (preg_match('/^\s*(INSERT|UPDATE)\b.*fluentmail-settings/s', $query)) {
                        $refused++;
                        return '';
                    }
                    return $query;
                };
                add_filter('query', $refuse);
                try {
                    $result = FsmtpTest::ajax('POST', '/settings', ['connection' => $smtp(FsmtpTest::uniq('import-simulate') . '@example.test'), 'connection_key' => 'false', 'simulate_emails' => 'yes']);
                } finally {
                    remove_filter('query', $refuse);
                }

                FsmtpTest::assertSame(1, $refused, $label . ': writes refused');
                FsmtpTest::assertSame(422, $result['status'], $label . ': HTTP status');
                FsmtpTest::assertSame('The settings could not be saved. Please reload the page and try again.', $result['data']['data']['message'], $label . ': message');
            });
        }
    });
};
