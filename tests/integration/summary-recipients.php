<?php

use FluentMail\App\Hooks\Handlers\SchedulerHandler;

return function () {
    FsmtpTest::case('summary email keeps valid recipients separated by comma and whitespace', function () {
        FsmtpTest::assertMailSimulationActive();

        $first = FsmtpTest::uniq('first') . '@example.test';
        $second = FsmtpTest::uniq('second') . '@example.test';
        $settings = function () use ($first, $second) {
            return [
                'enabled'      => 'yes',
                'notify_email' => $first . ', ' . $second . ' , , invalid address',
                'notify_days'  => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
            ];
        };
        $lastSent = function () {
            return gmdate('Y-m-d H:i:s', strtotime('-3 days'));
        };
        $keepLastSent = function ($value, $oldValue) {
            return $oldValue;
        };
        $messages = [];
        $capture = function ($pre, $atts) use (&$messages) {
            $messages[] = array_values((array) $atts['to']);
            return true;
        };

        add_filter('pre_option__fluent_smtp_notify_settings', $settings, PHP_INT_MAX);
        add_filter('pre_option__fluentmail_last_email_digest', $lastSent, PHP_INT_MAX);
        add_filter('pre_update_option__fluentmail_last_email_digest', $keepLastSent, PHP_INT_MAX, 2);
        add_filter('pre_wp_mail', $capture, PHP_INT_MAX, 2);
        try {
            (new SchedulerHandler())->sendDailyDigest();
        } finally {
            remove_filter('pre_wp_mail', $capture, PHP_INT_MAX);
            remove_filter('pre_update_option__fluentmail_last_email_digest', $keepLastSent, PHP_INT_MAX);
            remove_filter('pre_option__fluentmail_last_email_digest', $lastSent, PHP_INT_MAX);
            remove_filter('pre_option__fluent_smtp_notify_settings', $settings, PHP_INT_MAX);
        }

        FsmtpTest::assertSame([[$first, $second]], $messages, 'one summary to both valid addresses');
    });
};
