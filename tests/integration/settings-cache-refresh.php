<?php

return function () {
    FsmtpTest::case('refreshing the settings when no option is stored drops the cached copy', function () {
        $stored = function () {
            return [
                'connections' => [
                    'suite-key' => [
                        'provider_settings' => ['provider' => 'smtp', 'sender_email' => 'cached@example.test'],
                    ],
                ],
            ];
        };
        // An empty value reads as "no option stored", whatever this site has saved.
        $none = function () {
            return [];
        };

        add_filter('pre_option_fluentmail-settings', $stored, PHP_INT_MAX);

        try {
            $read = fluentMailGetSettings([], false);
            FsmtpTest::assertSame(
                'cached@example.test',
                $read['connections']['suite-key']['provider_settings']['sender_email'],
                'the refresh read the stored settings'
            );

            remove_filter('pre_option_fluentmail-settings', $stored, PHP_INT_MAX);
            add_filter('pre_option_fluentmail-settings', $none, PHP_INT_MAX);

            FsmtpTest::assertSame(['marker' => 'default'], fluentMailGetSettings(['marker' => 'default'], false), 'the refresh returns the defaults');
            FsmtpTest::assertSame(['marker' => 'default'], fluentMailGetSettings(['marker' => 'default']), 'the next cached read returns the defaults too');
        } finally {
            remove_filter('pre_option_fluentmail-settings', $stored, PHP_INT_MAX);
            remove_filter('pre_option_fluentmail-settings', $none, PHP_INT_MAX);
            fluentMailGetSettings([], false);
        }
    });
};
