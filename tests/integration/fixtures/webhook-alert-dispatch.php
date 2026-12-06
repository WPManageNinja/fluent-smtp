<?php
/**
 * Child process for webhook-channel.php. Run through FsmtpTest::wpCli() with
 * `eval-file`, because the alert loop caches the active channels in a static
 * for the life of a process. FSMTP_CHILD_HOOK names the alert action to fire.
 * Prints one JSON line: the webhook requests the alert loop made.
 */

use FluentMail\App\Services\Mailer\Providers\Simulator\Handler as SimulatorHandler;

// The webhook channel switched on, without storing anything.
add_filter('pre_option__fluent_smtp_notify_settings', function () {
    return [
        'active_channel' => ['webhook'],
        'webhook'        => [
            'status'        => 'yes',
            'webhook_url'   => 'https://example.test/hook',
            'body_template' => '{"event": "{{event}}", "logs_url": "{{logs_url}}"}',
        ],
    ];
}, PHP_INT_MAX);

// The shared 60 second throttle: never recently sent, and never written.
add_filter('pre_option__fsmtp_last_notification_sent', function () {
    return 0;
}, PHP_INT_MAX);
add_filter('pre_update_option__fsmtp_last_notification_sent', function ($newValue, $oldValue) {
    return $oldValue;
}, PHP_INT_MAX, 2);

// Record each request; the suite's bootstrap then blocks it.
$requests = [];
add_filter('pre_http_request', function ($preempt, $args, $url) use (&$requests) {
    $requests[] = ['url' => $url, 'body' => json_decode($args['body'], true)];
    return $preempt;
}, 10, 3);

$handler = new SimulatorHandler();
$handler->setSettings(['provider' => 'simulator', 'sender_email' => 'from@example.test']);

do_action(getenv('FSMTP_CHILD_HOOK'), 0, $handler, [
    'to'       => serialize([['email' => 'someone@example.test']]),
    'subject'  => 'a subject',
    'response' => serialize(['message' => 'a failure reason']),
]);

echo 'FSMTP_CHILD_RESULT ' . wp_json_encode($requests) . "\n";
