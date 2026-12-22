<?php

use FluentMail\App\Hooks\Handlers\SchedulerHandler;
use FluentMail\App\Models\Settings;
use FluentMail\App\Services\ConnectionHealth;
use FluentMail\App\Services\Mailer\Manager;
use FluentMail\App\Services\NotificationHelper;
use FluentMail\App\Services\SecretMasker;
use FluentMail\Includes\Support\Arr;

return function () {
    /**
     * Run option mutations in a real transaction, then restore both SQL and
     * WordPress/FluentSMTP caches. Fingerprints keep real credentials out of
     * failure output while proving the original option rows were restored.
     */
    $withOptionTransaction = function (callable $callback) {
        global $wpdb;

        $optionNames = [
            'fluentmail-settings',
            '_fluent_smtp_notify_settings',
            ConnectionHealth::OPTION_KEY,
        ];
        $fingerprints = function () use ($wpdb, $optionNames) {
            $result = [];
            foreach ($optionNames as $name) {
                $row = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s",
                        $name
                    ),
                    ARRAY_A
                );
                $result[$name] = $row
                    ? hash('sha256', $row['option_value'] . '|' . $row['autoload'])
                    : null;
            }
            return $result;
        };

        $beforeOptions = $fingerprints();
        $beforeTables = FsmtpTest::protectedTableCounts();
        $wpdb->query('START TRANSACTION');

        try {
            return $callback();
        } finally {
            $wpdb->query('ROLLBACK');
            foreach ($optionNames as $name) {
                wp_cache_delete($name, 'options');
            }
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
            fluentMailGetSettings([], false);

            FsmtpTest::assertSame($beforeOptions, $fingerprints(), 'round-trip option restoration');
            FsmtpTest::assertSame($beforeTables, FsmtpTest::protectedTableCounts(), 'round-trip protected tables');
        }
    };

    $readSettings = function () {
        $result = FsmtpTest::ajax('GET', '/settings');
        FsmtpTest::assertAjaxHealthy($result, 'read FluentSMTP settings');
        return Arr::get($result, 'data.data.settings', []);
    };

    /**
     * One connection's settings as the mailers read them. The GET above hands
     * connections to the browser through SecretMasker, which withholds the OAuth
     * tokens entirely, so anything about a token has to be asserted here.
     */
    $storedProviderSettings = function ($connectionKey) {
        return Arr::get(fluentMailGetSettings([], false), 'connections.' . $connectionKey . '.provider_settings', []);
    };

    $readNotificationSettings = function () {
        $result = FsmtpTest::ajax('GET', 'settings/notification-settings');
        FsmtpTest::assertAjaxHealthy($result, 'read notification settings');
        return Arr::get($result, 'data.data.settings', []);
    };

    /** Assert one changed path and strict identity of the complete remainder. */
    $assertOnlyFieldChanged = function ($before, $after, $path, $expected, $label) {
        FsmtpTest::assertSame($expected, Arr::get($after, $path), $label . ' changed field');

        $beforeRemainder = $before;
        $afterRemainder = $after;
        Arr::forget($beforeRemainder, $path);
        Arr::forget($afterRemainder, $path);
        FsmtpTest::assertSame(
            $beforeRemainder,
            $afterRemainder,
            $label . ' every other field unchanged'
        );
    };

    /**
     * Seeded straight into storage, so it has to look like what a real save
     * leaves there: Request::clean() turns an empty SPA field into null before
     * any controller sees it, which is why the fallback is null and not ''.
     */
    $baseMisc = function ($defaultConnection = '') {
        return [
            'log_emails'              => 'yes',
            'log_saved_interval_days' => '14',
            'disable_fluentcrm_logs'  => 'no',
            'default_connection'      => $defaultConnection,
            'fallback_connection'     => null,
            'simulate_emails'         => 'yes',
            'send_as_text'            => 'no',
        ];
    };

    FsmtpTest::case('global settings round-trip preserves OAuth tokens during an unrelated misc save', function () use (
        $withOptionTransaction,
        $readSettings,
        $storedProviderSettings,
        $assertOnlyFieldChanged,
        $baseMisc
    ) {
        $withOptionTransaction(function () use ($readSettings, $storedProviderSettings, $assertOnlyFieldChanged, $baseMisc) {
            $sender = 'outlook-roundtrip-' . FsmtpTest::uniq() . '@example.test';
            $connectionKey = md5($sender);
            $expireStamp = time() + 7200;
            $initial = [
                'connections' => [
                    $connectionKey => [
                        'title' => 'Suite Outlook',
                        'provider_settings' => [
                            'provider'           => 'outlook',
                            'sender_name'        => 'Suite OAuth Sender',
                            'sender_email'       => $sender,
                            'force_from_name'    => 'no',
                            'force_from_email'   => 'yes',
                            'key_store'          => 'db',
                            'client_id'          => 'suite-client-id',
                            'client_secret'      => 'suite-client-secret',
                            'access_token'       => 'suite-access-token',
                            'refresh_token'      => 'suite-refresh-token',
                            'expire_stamp'       => $expireStamp,
                            'disable_encryption' => 'yes',
                        ],
                    ],
                ],
                'mappings' => [$sender => $connectionKey],
                'misc'     => $baseMisc($connectionKey),
                'suite_marker' => ['source' => 'global-roundtrip', 'version' => 1],
            ];

            FsmtpTest::assert(fluentMailSetSettings($initial), 'create global settings');
            $before = $readSettings();

            $browserView = Arr::get($before, 'connections.' . $connectionKey . '.provider_settings', []);
            FsmtpTest::assert(!array_key_exists('access_token', $browserView), 'GET handed the access token to the browser');
            FsmtpTest::assert(!array_key_exists('refresh_token', $browserView), 'GET handed the refresh token to the browser');
            FsmtpTest::assertSame('yes', Arr::get($browserView, 'has_access_token'), 'authenticated flag in place of the token');

            FsmtpTest::assertSame(
                'suite-access-token',
                Arr::get($storedProviderSettings($connectionKey), 'access_token'),
                'created OAuth access token'
            );
            FsmtpTest::assertSame(
                'suite-refresh-token',
                Arr::get($storedProviderSettings($connectionKey), 'refresh_token'),
                'created OAuth refresh token'
            );
            FsmtpTest::assertSame(
                $expireStamp,
                Arr::get($before, 'connections.' . $connectionKey . '.provider_settings.expire_stamp'),
                'created OAuth expiry'
            );

            $misc = $before['misc'];
            $misc['log_saved_interval_days'] = '30';
            $update = FsmtpTest::ajax('POST', '/misc-settings', ['settings' => $misc]);
            FsmtpTest::assertAjaxHealthy($update, 'update one global misc field');
            $after = $readSettings();

            $assertOnlyFieldChanged(
                $before,
                $after,
                'misc.log_saved_interval_days',
                '30',
                'unrelated global save'
            );
            FsmtpTest::assertSame(
                'suite-access-token',
                Arr::get($storedProviderSettings($connectionKey), 'access_token'),
                'OAuth access token after unrelated save'
            );
            FsmtpTest::assertSame(
                'suite-refresh-token',
                Arr::get($storedProviderSettings($connectionKey), 'refresh_token'),
                'OAuth refresh token after unrelated save'
            );
            FsmtpTest::assertSame(
                $expireStamp,
                Arr::get($after, 'connections.' . $connectionKey . '.provider_settings.expire_stamp'),
                'OAuth expiry after unrelated save'
            );

            if (isset($after['connections'][$connectionKey])) {
                $delete = FsmtpTest::ajax('POST', '/settings/delete', ['key' => $connectionKey]);
                FsmtpTest::assertAjaxHealthy($delete, 'delete global round-trip connection');
                $deleted = $readSettings();
                FsmtpTest::assert(!isset($deleted['connections'][$connectionKey]), 'deleted connection still exists');
                FsmtpTest::assert(!isset($deleted['mappings'][$sender]), 'deleted connection mapping still exists');
            }
        });
    });

    FsmtpTest::case('General Settings keep every known and stored key, and nothing else', function () use ($withOptionTransaction, $baseMisc) {
        $withOptionTransaction(function () use ($baseMisc) {
            $stored = function () {
                return Arr::get(fluentMailGetSettings([], false), 'misc');
            };
            $model = new Settings();
            // A key that another plugin, or a later version, has stored.
            $model->updateMiscSettings(array_merge($baseMisc(), ['suite_stored' => ['mode' => 'keep', 'limit' => '50']]));

            $posted = array_merge($model->getMisc(), ['auto_retry' => 'yes', 'send_as_text' => 'yes', 'default_connection' => null, 'fallback_connection' => null]);
            FsmtpTest::assertAjaxHealthy(FsmtpTest::ajax('POST', '/misc-settings', ['settings' => array_merge($posted, ['suite_unknown' => 'x'])]), 'save');
            FsmtpTest::assertSame($posted, $stored(), 'saved settings');

            $before = $stored();
            foreach ([['settings' => 'x'], []] as $input) {
                $response = FsmtpTest::ajax('POST', '/misc-settings', $input);
                FsmtpTest::assertSame(422, $response['status'], 'answer to a request without settings');
                FsmtpTest::assertSame($before, $stored(), 'settings after a request without settings');
            }
        });
    });

    FsmtpTest::case('updateConnection changes one provider field and preserves the complete settings graph', function () use (
        $withOptionTransaction,
        $assertOnlyFieldChanged,
        $baseMisc
    ) {
        $withOptionTransaction(function () use ($assertOnlyFieldChanged, $baseMisc) {
            $sender = 'gmail-update-' . FsmtpTest::uniq() . '@example.test';
            $connectionKey = md5($sender);
            $initial = [
                'connections' => [
                    $connectionKey => [
                        'title' => 'Suite Gmail',
                        'provider_settings' => [
                            'provider'           => 'gmail',
                            'sender_name'        => 'Before Name',
                            'sender_email'       => $sender,
                            'force_from_name'    => 'no',
                            'force_from_email'   => 'yes',
                            'key_store'          => 'db',
                            'client_id'          => 'suite-client-id',
                            'client_secret'      => 'suite-client-secret',
                            'access_token'       => 'suite-access-token',
                            'refresh_token'      => 'suite-refresh-token',
                            'expire_stamp'       => time() + 3600,
                            'disable_encryption' => 'yes',
                        ],
                    ],
                ],
                'mappings' => [$sender => $connectionKey],
                'misc'     => $baseMisc($connectionKey),
                'suite_marker' => ['source' => 'update-connection', 'version' => 1],
            ];

            $model = new Settings();
            $model->saveGlobalSettings($initial);
            $before = $model->getSettings();
            $updatedConnection = $before['connections'][$connectionKey]['provider_settings'];
            $updatedConnection['sender_name'] = 'After Name';

            $model->updateConnection($sender, $updatedConnection);
            $after = $model->getSettings();
            $assertOnlyFieldChanged(
                $before,
                $after,
                'connections.' . $connectionKey . '.provider_settings.sender_name',
                'After Name',
                'updateConnection'
            );

            $model->delete($connectionKey);
            $deleted = $model->getSettings();
            FsmtpTest::assert(!isset($deleted['connections'][$connectionKey]), 'updateConnection fixture was not deleted');
            FsmtpTest::assert(!isset($deleted['mappings'][$sender]), 'updateConnection fixture mapping was not deleted');
        });
    });

    FsmtpTest::case('saving a connection drops its stale health result, under the old and the new key', function () use (
        $withOptionTransaction,
        $baseMisc
    ) {
        $withOptionTransaction(function () use ($baseMisc) {
            $sender = 'health-save-' . FsmtpTest::uniq() . '@example.test';
            $renamed = 'health-renamed-' . FsmtpTest::uniq() . '@example.test';
            $other = 'health-other-' . FsmtpTest::uniq() . '@example.test';
            $key = md5($sender);
            $renamedKey = md5($renamed);
            $otherKey = md5($other);

            $smtp = function ($email) {
                return [
                    'provider'           => 'smtp',
                    'sender_name'        => 'Suite Health',
                    'sender_email'       => $email,
                    'force_from_name'    => 'no',
                    'force_from_email'   => 'yes',
                    'host'               => 'smtp.example.test',
                    'port'               => '2525',
                    'auth'               => 'no',
                    'username'           => '',
                    'password'           => '',
                    'encryption'         => 'none',
                    'key_store'          => 'db',
                    'disable_encryption' => 'yes',
                ];
            };

            $model = new Settings();
            $model->saveGlobalSettings([
                'connections' => [
                    $key      => ['title' => 'SMTP', 'provider_settings' => $smtp($sender)],
                    $otherKey => ['title' => 'SMTP', 'provider_settings' => $smtp($other)],
                ],
                'mappings' => [$sender => $key, $other => $otherKey],
                'misc'     => $baseMisc($key),
            ]);

            $errorRow = function ($email) {
                return [
                    'sender_email' => $email,
                    'provider'     => 'smtp',
                    'status'       => ConnectionHealth::STATUS_ERROR,
                    'message'      => 'Secret key is required.',
                    'checked_at'   => gmdate('Y-m-d H:i:s'),
                ];
            };
            $readHealth = function () {
                wp_cache_delete(ConnectionHealth::OPTION_KEY, 'options');
                return (array) get_option(ConnectionHealth::OPTION_KEY, []);
            };

            update_option(ConnectionHealth::OPTION_KEY, [
                $key      => $errorRow($sender),
                $otherKey => $errorRow($other),
            ], false);

            $model->store([
                'connection_key' => $key,
                'connection'     => $smtp($sender),
                'valid_senders'  => [$sender],
            ]);

            $health = $readHealth();
            FsmtpTest::assert(!isset($health[$key]), 'saved connection kept its old health result');
            FsmtpTest::assertSame($errorRow($other)['status'], $health[$otherKey]['status'], 'other connection health result kept');

            // A changed sender email moves the connection to a new key. A row
            // left under either key would show the old error again.
            update_option(ConnectionHealth::OPTION_KEY, [
                $key        => $errorRow($sender),
                $renamedKey => $errorRow($renamed),
                $otherKey   => $errorRow($other),
            ], false);

            $model->store([
                'connection_key' => $key,
                'connection'     => $smtp($renamed),
                'valid_senders'  => [$renamed],
            ]);

            $health = $readHealth();
            FsmtpTest::assert(!isset($health[$key]), 'old key health result kept after sender change');
            FsmtpTest::assert(!isset($health[$renamedKey]), 'new key health result kept after sender change');
            FsmtpTest::assert(isset($health[$otherKey]), 'other connection health result dropped after sender change');
        });
    });

    FsmtpTest::case('the settings route clears a stale health result on save and keeps it when the save fails', function () use (
        $withOptionTransaction,
        $baseMisc
    ) {
        $withOptionTransaction(function () use ($baseMisc) {
            $sender = 'health-route-' . FsmtpTest::uniq() . '@example.test';
            $key = md5($sender);

            // A no-auth SMTP fixture reaches the real save path without opening a socket.
            $smtp = function ($host = 'smtp.example.test') use ($sender) {
                return [
                    'provider'         => 'smtp',
                    'sender_name'      => 'Suite Health',
                    'sender_email'     => $sender,
                    'force_from_name'  => 'no',
                    'force_from_email' => 'yes',
                    'return_path'      => 'yes',
                    'host'             => $host,
                    'port'             => '2525',
                    'auth'             => 'no',
                    'username'         => '',
                    'password'         => '',
                    'auto_tls'         => 'yes',
                    'encryption'       => 'none',
                    'key_store'        => 'db',
                ];
            };

            (new Settings())->saveGlobalSettings([
                'connections' => [$key => ['title' => 'SMTP', 'provider_settings' => $smtp()]],
                'mappings'    => [$sender => $key],
                'misc'        => $baseMisc($key),
            ]);

            $errorRow = [
                'sender_email' => $sender,
                'provider'     => 'smtp',
                'status'       => ConnectionHealth::STATUS_ERROR,
                'message'      => 'Connection needs attention.',
                'checked_at'   => '2026-01-01 00:00:00',
            ];
            $readHealth = function () {
                wp_cache_delete(ConnectionHealth::OPTION_KEY, 'options');
                return (array) get_option(ConnectionHealth::OPTION_KEY, []);
            };

            // A save the validator rejects never reaches store(), so the old error stays.
            update_option(ConnectionHealth::OPTION_KEY, [$key => $errorRow], false);
            $failed = FsmtpTest::ajax('POST', '/settings', ['connection_key' => $key, 'connection' => $smtp('')]);
            FsmtpTest::assert(isset($failed['data']['success']) && $failed['data']['success'] === false, 'invalid connection save was rejected');
            FsmtpTest::assertSame($errorRow, Arr::get($readHealth(), $key), 'failed save kept the health result');

            // A save that passes validation drops it.
            $saved = FsmtpTest::ajax('POST', '/settings', ['connection_key' => $key, 'connection' => $smtp()]);
            FsmtpTest::assertAjaxHealthy($saved, 'save valid SMTP connection');
            FsmtpTest::assert(!isset($readHealth()[$key]), 'saved connection kept its old health result');
        });
    });

    FsmtpTest::case('saving a connection maps its own sender and drops case-only duplicates', function () use (
        $withOptionTransaction,
        $baseMisc
    ) {
        $withOptionTransaction(function () use ($baseMisc) {
            $uniq = FsmtpTest::uniq();
            $primary = 'primary-' . $uniq . '@example.test';
            $other = 'other-' . $uniq . '@example.test';
            $extra = 'extra-' . $uniq . '@example.test';
            $otherKey = md5($other);

            $smtp = function ($email) {
                return [
                    'provider'           => 'smtp',
                    'sender_name'        => 'Suite',
                    'sender_email'       => $email,
                    'force_from_name'    => 'no',
                    'force_from_email'   => 'yes',
                    'host'               => 'smtp.example.test',
                    'port'               => '2525',
                    'auth'               => 'no',
                    'username'           => '',
                    'password'           => '',
                    'encryption'         => 'none',
                    'key_store'          => 'db',
                    'disable_encryption' => 'yes',
                ];
            };

            $model = new Settings();
            $model->saveGlobalSettings([
                'connections' => [$otherKey => ['title' => 'SMTP', 'provider_settings' => $smtp($other)]],
                'mappings'    => [$other => $otherKey],
                'misc'        => $baseMisc($otherKey),
            ]);

            // The additional senders list leaves out the primary, repeats one
            // address in two spellings, and names the other connection's
            // primary in upper case.
            $settings = $model->store([
                'connection_key' => md5($primary),
                'connection'     => $smtp($primary),
                'valid_senders'  => [$extra, strtoupper($extra), strtoupper($other)],
            ]);

            $mappings = $settings['mappings'];
            $key = md5($primary);

            // Read keys directly: Arr::get() treats the dots in an address as a path.
            FsmtpTest::assertSame($key, isset($mappings[$primary]) ? $mappings[$primary] : null, 'own sender is mapped');
            FsmtpTest::assertSame($key, isset($mappings[$extra]) ? $mappings[$extra] : null, 'additional sender is mapped');
            FsmtpTest::assert(!isset($mappings[strtoupper($extra)]), 'case-only duplicate of an additional sender dropped');
            FsmtpTest::assert(!isset($mappings[strtoupper($other)]), 'other connection primary in another case dropped');
            FsmtpTest::assertSame($otherKey, isset($mappings[$other]) ? $mappings[$other] : null, 'other connection mapping kept');
        });
    });

    FsmtpTest::case('sender alias round-trip adds and removes one mapping and its alias without touching other connection data', function () use (
        $withOptionTransaction,
        $readSettings,
        $baseMisc
    ) {
        FsmtpTest::interceptHttp(function ($url) {
            // The key travels in the Authorization header, so the URL has no query string.
            if ($url === 'https://api.tosend.com/v2/info') {
                return [
                    'headers'  => [],
                    'body'     => wp_json_encode([
                        'account' => ['status' => 'active'],
                        'domains' => [[
                            'domain_name'        => 'example.test',
                            'verification_status' => 'verified',
                        ]],
                    ]),
                    'response' => ['code' => 200, 'message' => 'OK'],
                    'cookies'  => [],
                    'filename' => null,
                ];
            }
            return null;
        });

        try {
            $withOptionTransaction(function () use ($readSettings, $baseMisc) {
                $sender = 'tosend-primary-' . FsmtpTest::uniq() . '@example.test';
                $alias = 'tosend-alias-' . FsmtpTest::uniq() . '@example.test';
                $connectionKey = md5($sender);
                $initial = [
                    'connections' => [
                        $connectionKey => [
                            'title' => 'Suite toSend',
                            'provider_settings' => [
                                'provider'           => 'tosend',
                                'sender_name'        => 'Suite toSend Sender',
                                'sender_email'       => $sender,
                                'force_from_name'    => 'no',
                                'force_from_email'   => 'yes',
                                'key_store'          => 'db',
                                'api_key'            => 'suite-api-key',
                                'additional_senders' => [],
                                'disable_encryption' => 'yes',
                            ],
                        ],
                    ],
                    'mappings' => [$sender => $connectionKey],
                    'misc'     => $baseMisc($connectionKey),
                    'suite_marker' => ['source' => 'sender-alias', 'version' => 1],
                ];

                FsmtpTest::assert(fluentMailSetSettings($initial), 'create sender alias connection');
                $before = $readSettings();

                $add = FsmtpTest::ajax('POST', 'settings/add_new_sender_email', [
                    'connection_id' => $connectionKey,
                    'new_sender'    => $alias,
                ]);
                FsmtpTest::assertAjaxHealthy($add, 'add sender alias');
                fluentMailGetSettings([], false);
                $afterAdd = $readSettings();

                FsmtpTest::assertSame(
                    $connectionKey,
                    isset($afterAdd['mappings'][$alias]) ? $afterAdd['mappings'][$alias] : null,
                    'added sender mapping'
                );
                // toSend records the alias on the connection too, so it can be offered as a sender.
                FsmtpTest::assertSame(
                    [$alias],
                    Arr::get($afterAdd, 'connections.' . $connectionKey . '.provider_settings.additional_senders'),
                    'alias recorded on the connection'
                );
                $withoutAlias = $afterAdd;
                unset($withoutAlias['mappings'][$alias]);
                Arr::set($withoutAlias, 'connections.' . $connectionKey . '.provider_settings.additional_senders', []);
                FsmtpTest::assertSame($before, $withoutAlias, 'sender add every other field unchanged');

                $remove = FsmtpTest::ajax('POST', 'settings/remove_sender_email', [
                    'connection_id' => $connectionKey,
                    'email'         => $alias,
                ]);
                FsmtpTest::assertAjaxHealthy($remove, 'remove sender alias');
                fluentMailGetSettings([], false);
                $afterRemove = $readSettings();
                FsmtpTest::assertSame($before, $afterRemove, 'sender remove restored the exact settings graph');

                $delete = FsmtpTest::ajax('POST', '/settings/delete', ['key' => $connectionKey]);
                FsmtpTest::assertAjaxHealthy($delete, 'delete sender alias connection');
                $deleted = $readSettings();
                FsmtpTest::assert(!isset($deleted['connections'][$connectionKey]), 'sender alias connection was not deleted');
            });

            $requests = FsmtpTest::httpRequests();
            FsmtpTest::assertSame(1, count($requests), 'toSend account-info request count');
            $requestUrl = isset($requests[0]['url']) ? $requests[0]['url'] : '';
            FsmtpTest::assertSame(
                'https://api.tosend.com/v2/info',
                strtok($requestUrl, '?'),
                'toSend account-info endpoint'
            );
        } finally {
            FsmtpTest::interceptHttp();
        }
    });

    FsmtpTest::case('notification settings update one summary field without losing channel configuration', function () use (
        $withOptionTransaction,
        $readNotificationSettings,
        $assertOnlyFieldChanged
    ) {
        $withOptionTransaction(function () use ($readNotificationSettings, $assertOnlyFieldChanged) {
            delete_option('_fluent_smtp_notify_settings');
            wp_cache_delete('_fluent_smtp_notify_settings', 'options');

            $create = FsmtpTest::ajax('POST', 'settings/notification-settings', [
                'settings' => [
                    'enabled'      => 'yes',
                    'notify_email' => 'summary-before@example.test',
                    'notify_days'  => ['Mon', 'Wed', 'Fri'],
                ],
            ]);
            FsmtpTest::assertAjaxHealthy($create, 'create notification summary settings');

            NotificationHelper::updateChannelSettings('slack', [
                'status'      => 'yes',
                'token'       => 'suite-slack-token',
                'webhook_url' => 'https://hooks.example.test/suite',
            ]);
            $before = $readNotificationSettings();

            $update = FsmtpTest::ajax('POST', 'settings/notification-settings', [
                'settings' => [
                    'enabled'      => $before['enabled'],
                    'notify_email' => 'summary-after@example.test',
                    'notify_days'  => $before['notify_days'],
                ],
            ]);
            FsmtpTest::assertAjaxHealthy($update, 'update one notification summary field');
            $after = $readNotificationSettings();

            $assertOnlyFieldChanged(
                $before,
                $after,
                'notify_email',
                'summary-after@example.test',
                'notification settings'
            );
            // The GET masks channel credentials (SecretMasker::NOTIFICATION_SECRET_FIELDS); storage keeps them.
            FsmtpTest::assertSame(SecretMasker::MASK, Arr::get($after, 'slack.token'), 'Slack token on its way to the browser');
            FsmtpTest::assertSame(SecretMasker::MASK, Arr::get($after, 'slack.webhook_url'), 'Slack webhook on its way to the browser');
            $stored = (new Settings())->notificationSettings();
            FsmtpTest::assertSame('suite-slack-token', Arr::get($stored, 'slack.token'), 'Slack token after summary save');
            FsmtpTest::assertSame(
                'https://hooks.example.test/suite',
                Arr::get($stored, 'slack.webhook_url'),
                'Slack webhook after summary save'
            );
            FsmtpTest::assert(
                in_array('slack', (array)Arr::get($after, 'active_channel', []), true),
                'Slack active channel was lost'
            );

            delete_option('_fluent_smtp_notify_settings');
            wp_cache_delete('_fluent_smtp_notify_settings', 'options');
            FsmtpTest::assertSame(
                null,
                get_option('_fluent_smtp_notify_settings', null),
                'notification fixture delete'
            );
        });
    });
    FsmtpTest::case('saving a configured channel leaves the Alerts toggle as the admin set it', function () use ($withOptionTransaction) {
        $withOptionTransaction(function () {
            delete_option('_fluent_smtp_notify_settings');
            wp_cache_delete('_fluent_smtp_notify_settings', 'options');

            $slack = [
                'status'      => 'yes',
                'token'       => 'suite-slack-token',
                'webhook_url' => 'https://hooks.example.test/suite',
            ];
            $isOn = function () {
                wp_cache_delete('_fluent_smtp_notify_settings', 'options');
                $stored = (new Settings())->notificationSettings();
                return in_array('slack', (array) Arr::get($stored, 'active_channel', []), true);
            };

            NotificationHelper::updateChannelSettings('slack', $slack);
            FsmtpTest::assert($isOn(), 'connecting a channel switches it on');

            NotificationHelper::updateChannelSettings('slack', $slack);
            FsmtpTest::assert($isOn(), 'saving a channel that is on keeps it on');

            $toggle = FsmtpTest::ajax('POST', 'settings/notification-channels/toggle', ['channel_keys' => []]);
            FsmtpTest::assertAjaxHealthy($toggle, 'switch every channel off');
            FsmtpTest::assert(!$isOn(), 'the toggle switched the channel off');

            // The regression: this used to put the channel back in active_channel.
            NotificationHelper::updateChannelSettings('slack', $slack);
            FsmtpTest::assert(!$isOn(), 'saving a configured channel must not switch it back on');

            // Switch it back on first, so the disconnect has something to switch off.
            FsmtpTest::assertAjaxHealthy(FsmtpTest::ajax('POST', 'settings/notification-channels/toggle', ['channel_keys' => ['slack']]), 'switch Slack back on');
            FsmtpTest::assert($isOn(), 'the toggle switched the channel back on');
            NotificationHelper::updateChannelSettings('slack', ['status' => 'no', 'token' => '', 'webhook_url' => '']);
            FsmtpTest::assert(!$isOn(), 'disconnecting switches the channel off');

            NotificationHelper::updateChannelSettings('slack', $slack);
            FsmtpTest::assert($isOn(), 'reconnecting after a disconnect switches it on again');

            delete_option('_fluent_smtp_notify_settings');
            wp_cache_delete('_fluent_smtp_notify_settings', 'options');
        });
    });

    FsmtpTest::case('OAuth tokens and the SES access key are ciphertext at rest and plaintext on read', function () use (
        $withOptionTransaction,
        $baseMisc
    ) {
        $withOptionTransaction(function () use ($baseMisc) {
            $gmailSender = 'gmail-cipher-' . FsmtpTest::uniq() . '@example.test';
            $sesSender = 'ses-cipher-' . FsmtpTest::uniq() . '@example.test';
            $gmailKey = md5($gmailSender);
            $sesKey = md5($sesSender);
            $settings = [
                'connections' => [
                    $gmailKey => [
                        'title' => 'Suite Gmail',
                        'provider_settings' => [
                            'provider'      => 'gmail',
                            'sender_name'   => 'Suite Gmail Sender',
                            'sender_email'  => $gmailSender,
                            'key_store'     => 'db',
                            'client_id'     => 'suite-client-id',
                            'client_secret' => 'suite-client-secret',
                            'access_token'  => 'suite-access-token',
                            'refresh_token' => 'suite-refresh-token',
                            'expire_stamp'  => time() + 3600,
                        ],
                    ],
                    $sesKey => [
                        'title' => 'Suite SES',
                        'provider_settings' => [
                            'provider'     => 'ses',
                            'sender_name'  => 'Suite SES Sender',
                            'sender_email' => $sesSender,
                            'key_store'    => 'db',
                            'access_key'   => 'AKIASUITEACCESSKEY00',
                            'secret_key'   => 'suite-ses-secret-key',
                            'region'       => 'us-east-1',
                        ],
                    ],
                ],
                'mappings' => [$gmailSender => $gmailKey, $sesSender => $sesKey],
                'misc'     => $baseMisc($gmailKey),
            ];

            FsmtpTest::assert(fluentMailSetSettings($settings), 'settings write failed');

            wp_cache_delete('fluentmail-settings', 'options');
            $raw = get_option('fluentmail-settings');
            $rawSerialized = serialize($raw);

            FsmtpTest::assertSame(SecretMasker::ENCRYPT_VERSION, (int) Arr::get($raw, 'encrypt_version'), 'stored encryption version');
            foreach (['suite-access-token', 'suite-refresh-token', 'suite-client-secret', 'AKIASUITEACCESSKEY00', 'suite-ses-secret-key'] as $secret) {
                FsmtpTest::assert(strpos($rawSerialized, $secret) === false, 'plaintext secret at rest: ' . $secret);
            }

            $read = fluentMailGetSettings([], false);
            FsmtpTest::assertSame('suite-access-token', Arr::get($read, 'connections.' . $gmailKey . '.provider_settings.access_token'), 'decrypted access token');
            FsmtpTest::assertSame('suite-refresh-token', Arr::get($read, 'connections.' . $gmailKey . '.provider_settings.refresh_token'), 'decrypted refresh token');
            FsmtpTest::assertSame('suite-client-secret', Arr::get($read, 'connections.' . $gmailKey . '.provider_settings.client_secret'), 'decrypted client secret');
            FsmtpTest::assertSame('AKIASUITEACCESSKEY00', Arr::get($read, 'connections.' . $sesKey . '.provider_settings.access_key'), 'decrypted SES access key');
            FsmtpTest::assertSame('suite-ses-secret-key', Arr::get($read, 'connections.' . $sesKey . '.provider_settings.secret_key'), 'decrypted SES secret key');
        });
    });

    FsmtpTest::case('a blob written before tokens were encrypted reads intact and the next save encrypts it', function () use (
        $withOptionTransaction,
        $baseMisc
    ) {
        $withOptionTransaction(function () use ($baseMisc) {
            $sender = 'gmail-legacy-' . FsmtpTest::uniq() . '@example.test';
            $key = md5($sender);

            // What a 2.3.x release left in wp_options: client_secret encrypted, tokens plain, no version.
            $legacy = [
                'connections' => [
                    $key => [
                        'title' => 'Suite Legacy Gmail',
                        'provider_settings' => [
                            'provider'      => 'gmail',
                            'sender_name'   => 'Suite Legacy Sender',
                            'sender_email'  => $sender,
                            'key_store'     => 'db',
                            'client_id'     => 'suite-client-id',
                            'client_secret' => fluentMailEncryptDecrypt('suite-client-secret', 'e'),
                            'access_token'  => 'ya29.suite-legacy-access',
                            'refresh_token' => '1//suite-legacy-refresh',
                            'expire_stamp'  => time() + 3600,
                        ],
                    ],
                ],
                'mappings'    => [$sender => $key],
                'misc'        => $baseMisc($key),
                'use_encrypt' => 'yes',
                'test'        => fluentMailEncryptDecrypt('test', 'e'),
            ];
            update_option('fluentmail-settings', $legacy);

            $read = fluentMailGetSettings([], false);
            FsmtpTest::assertSame('ya29.suite-legacy-access', Arr::get($read, 'connections.' . $key . '.provider_settings.access_token'), 'legacy access token read as-is');
            FsmtpTest::assertSame('1//suite-legacy-refresh', Arr::get($read, 'connections.' . $key . '.provider_settings.refresh_token'), 'legacy refresh token read as-is');
            FsmtpTest::assertSame('suite-client-secret', Arr::get($read, 'connections.' . $key . '.provider_settings.client_secret'), 'legacy client secret decrypted');

            // What a token refresh does: Settings::updateConnection() -> fluentMailSetSettings() with the read settings.
            FsmtpTest::assert(fluentMailSetSettings($read), 'legacy blob save failed');

            wp_cache_delete('fluentmail-settings', 'options');
            $raw = get_option('fluentmail-settings');
            FsmtpTest::assertSame(SecretMasker::ENCRYPT_VERSION, (int) Arr::get($raw, 'encrypt_version'), 'rewritten blob version');
            FsmtpTest::assert(strpos(serialize($raw), 'suite-legacy') === false, 'legacy token still plaintext after rewrite');

            $reread = fluentMailGetSettings([], false);
            FsmtpTest::assertSame('ya29.suite-legacy-access', Arr::get($reread, 'connections.' . $key . '.provider_settings.access_token'), 'access token after rewrite');
            FsmtpTest::assertSame('1//suite-legacy-refresh', Arr::get($reread, 'connections.' . $key . '.provider_settings.refresh_token'), 'refresh token after rewrite');
            FsmtpTest::assertSame('suite-client-secret', Arr::get($reread, 'connections.' . $key . '.provider_settings.client_secret'), 'client secret after rewrite');

        });
    });

    FsmtpTest::case('every secret field a provider offers is in ENCRYPTED_FIELDS', function () {
        $secretFields = array_merge(SecretMasker::SECRET_FIELDS, SecretMasker::WITHHELD_FIELDS);
        $missing = [];

        foreach (fluentMail(Manager::class)->getConfig('providers') as $provider => $config) {
            $offered = array_intersect(array_keys(Arr::get($config, 'options', [])), $secretFields);
            foreach (array_diff($offered, array_keys(Arr::get(SecretMasker::ENCRYPTED_FIELDS, $provider, []))) as $field) {
                $missing[] = $provider . '.' . $field;
            }
        }

        FsmtpTest::assertSame([], $missing, 'secret fields stored as plaintext');
    });

    /**
     * What 2.5.0 left in wp_options for an SMTP2GO connection, alone or beside a
     * SendGrid one: the SMTP2GO key is plaintext, and alone it also turned
     * use_encrypt off.
     */
    $smtp2goBlob = function ($withSendGrid) use ($baseMisc) {
        $smtp2go = 'smtp2go-' . FsmtpTest::uniq() . '@example.test';
        $sendgrid = 'sendgrid-' . FsmtpTest::uniq() . '@example.test';
        $connection = function ($provider, $sender, $apiKey) {
            return [
                'title'             => 'Suite ' . $provider,
                'provider_settings' => [
                    'provider'     => $provider,
                    'sender_name'  => 'Suite Sender',
                    'sender_email' => $sender,
                    'key_store'    => 'db',
                    'api_key'      => $apiKey,
                ],
            ];
        };

        $blob = [
            'connections'     => [md5($smtp2go) => $connection('smtp2go', $smtp2go, 'api-suite-smtp2go')],
            'mappings'        => [$smtp2go => md5($smtp2go)],
            'misc'            => array_merge($baseMisc(md5($smtp2go)), ['log_saved_interval_days' => '']),
            'use_encrypt'     => '',
            'encrypt_version' => 2,
            'test'            => '',
        ];

        if ($withSendGrid) {
            $blob['connections'][md5($sendgrid)] = $connection('sendgrid', $sendgrid, fluentMailEncryptDecrypt('SG.suite-sendgrid', 'e'));
            $blob['mappings'][$sendgrid] = md5($sendgrid);
            $blob['use_encrypt'] = 'yes';
            $blob['test'] = fluentMailEncryptDecrypt('test', 'e');
        }

        return [$blob, md5($smtp2go), md5($sendgrid)];
    };

    foreach (['alone' => false, 'beside SendGrid' => true] as $label => $withSendGrid) {
        FsmtpTest::case('a plaintext SMTP2GO key from 2.5.0 reads intact and the daily job encrypts it: ' . $label, function () use (
            $withOptionTransaction,
            $smtp2goBlob,
            $withSendGrid
        ) {
            $withOptionTransaction(function () use ($smtp2goBlob, $withSendGrid) {
                list($blob, $smtp2goKey, $sendgridKey) = $smtp2goBlob($withSendGrid);
                update_option('fluentmail-settings', $blob);
                update_option('_fluent_smtp_notify_settings', ['enabled' => 'no', 'active_channel' => []]);

                $assertReadable = function ($when) use ($smtp2goKey, $sendgridKey, $withSendGrid) {
                    $read = fluentMailGetSettings([], false);
                    FsmtpTest::assertSame('api-suite-smtp2go', Arr::get($read, 'connections.' . $smtp2goKey . '.provider_settings.api_key'), 'SMTP2GO key ' . $when);
                    if ($withSendGrid) {
                        FsmtpTest::assertSame('SG.suite-sendgrid', Arr::get($read, 'connections.' . $sendgridKey . '.provider_settings.api_key'), 'SendGrid key ' . $when);
                    }
                };

                $assertReadable('before the upgrade');
                (new SchedulerHandler())->handleScheduledJobs();

                wp_cache_delete('fluentmail-settings', 'options');
                $raw = get_option('fluentmail-settings');
                FsmtpTest::assertSame(SecretMasker::ENCRYPT_VERSION, (int) Arr::get($raw, 'encrypt_version'), 'upgraded blob version');
                FsmtpTest::assertSame('yes', Arr::get($raw, 'use_encrypt'), 'upgraded use_encrypt');
                FsmtpTest::assert(strpos(serialize($raw), 'api-suite-smtp2go') === false, 'SMTP2GO key still plaintext after the upgrade');
                $assertReadable('after the upgrade');

                FsmtpTest::assertSame(false, (new Settings())->upgradeEncryption(), 'a current blob is not rewritten');
            });
        });
    }

    FsmtpTest::case('the encryption upgrade leaves the settings alone when the SALT keys have changed', function () use (
        $withOptionTransaction,
        $smtp2goBlob
    ) {
        $withOptionTransaction(function () use ($smtp2goBlob) {
            list($blob, , $sendgridKey) = $smtp2goBlob(true);

            // Ciphertext from other SALT keys: valid base64 that decrypts to nothing usable.
            $foreign = base64_encode(str_repeat('x', 64));
            $blob['connections'][$sendgridKey]['provider_settings']['api_key'] = $foreign;
            $blob['test'] = $foreign;
            update_option('fluentmail-settings', $blob);

            FsmtpTest::assertSame(false, (new Settings())->upgradeEncryption(), 'upgrade result');

            wp_cache_delete('fluentmail-settings', 'options');
            FsmtpTest::assertSame($blob, get_option('fluentmail-settings'), 'stored settings');
        });
    });

    FsmtpTest::case('the daily task does not write the settings of a site that has nothing to encrypt', function () use ($withOptionTransaction, $smtp2goBlob) {
        $withOptionTransaction(function () use ($smtp2goBlob) {
            list($blob, $smtp2goKey) = $smtp2goBlob(true);
            $withoutEncryption = $blob;
            $withoutEncryption['connections'][$smtp2goKey]['provider_settings']['disable_encryption'] = 'yes';
            unset($blob['connections'][$smtp2goKey]);

            // Saved by a version from before the encryption: plain text, and it works whatever happens to the keys.
            list($old) = $smtp2goBlob(false);
            $old['connections'][md5('suite-smtp')] = ['title' => 'Suite SMTP', 'provider_settings' => ['provider' => 'smtp', 'sender_email' => 'smtp@example.test', 'key_store' => 'db', 'password' => 'plain-password']];
            unset($old['use_encrypt'], $old['encrypt_version'], $old['test']);

            foreach (['no SMTP2GO' => $blob, 'encryption turned off' => $withoutEncryption, 'from before the encryption' => $old] as $label => $stored) {
                update_option('fluentmail-settings', $stored);
                FsmtpTest::assertSame(false, (new Settings())->upgradeEncryption(), $label);
                FsmtpTest::assertSame($stored, get_option('fluentmail-settings'), $label . ': stored settings');
            }
        });
    });

    FsmtpTest::case('the upgrade of the SMTP2GO key keeps an access token that was saved since the daily task began', function () use ($withOptionTransaction, $smtp2goBlob) {
        $withOptionTransaction(function () use ($smtp2goBlob) {
            global $wpdb;
            list($blob, , $sendgridKey) = $smtp2goBlob(true);
            update_option('fluentmail-settings', $blob);
            get_option('fluentmail-settings');

            // Another request saves; this one still has the old settings in its cache.
            $newer = $blob;
            $newer['connections'][$sendgridKey]['provider_settings']['api_key'] = fluentMailEncryptDecrypt('SG.newer', 'e');
            $wpdb->update($wpdb->options, ['option_value' => serialize($newer)], ['option_name' => 'fluentmail-settings']);

            FsmtpTest::assertSame(true, (bool) (new Settings())->upgradeEncryption(), 'upgraded');
            FsmtpTest::assertSame('SG.newer', Arr::get(fluentMailGetSettings([], false), 'connections.' . $sendgridKey . '.provider_settings.api_key'), 'the newer key');
        });
    });
};
