<?php

use PHPMailer\PHPMailer\PHPMailer;

return function () {
    /*
     * SparkPost treats a transmission without options.transactional as marketing
     * mail ("for unsubscribe and suppression purposes", default false) and adds
     * its own unsubscribe link. Site mail is marked transactional; an email that
     * brings its own List-Unsubscribe, as newsletters do, is left as marketing.
     */
    $optionsFor = function (array $headers, array $settings = []) {
        FsmtpTest::requirePhpMailer();
        FsmtpTest::assertMailSimulationActive();

        $mailer = new PHPMailer(true);
        $mailer->setFrom('sender@example.test');
        $mailer->addAddress('recipient@example.test');
        $mailer->Subject = 'SparkPost transactional suite';
        $mailer->Body = 'Body';
        foreach ($headers as $name => $value) {
            $mailer->addCustomHeader($name, $value);
        }

        $payload = null;
        FsmtpTest::interceptHttp(function ($url, $args) use (&$payload) {
            if (strpos($url, 'sparkpost.com') === false) {
                return null;
            }
            $payload = json_decode($args['body'], true);
            return ['headers' => [], 'body' => '{"results":{"id":"suite","total_accepted_recipients":1}}', 'response' => ['code' => 200, 'message' => 'OK']];
        });
        add_filter('fluentmail_will_log_email', '__return_false', PHP_INT_MAX);
        try {
            (new \FluentMail\App\Services\Mailer\Providers\SparkPost\Handler())->setSettings(array_merge([
                'provider' => 'sparkpost', 'key_store' => 'db', 'api_key' => 'suite', 'sender_email' => 'sender@example.test', 'region' => 'us',
            ], $settings))->setPhpMailer($mailer)->send();
        } finally {
            remove_filter('fluentmail_will_log_email', '__return_false', PHP_INT_MAX);
            FsmtpTest::interceptHttp();
        }

        return is_array($payload) ? $payload['options'] : null;
    };

    FsmtpTest::case('SparkPost marks site mail transactional', function () use ($optionsFor) {
        $options = $optionsFor([], ['mail_type' => 'transactional']);
        FsmtpTest::assertSame(true, $options['transactional'] ?? null, 'transactional set');
    });

    FsmtpTest::case('SparkPost treats a connection saved before the Email Type setting as transactional', function () use ($optionsFor) {
        $options = $optionsFor([]);
        FsmtpTest::assertSame(true, $options['transactional'] ?? null, 'transactional set without mail_type');
    });

    FsmtpTest::case('SparkPost leaves every email non-transactional when the connection is set to Marketing', function () use ($optionsFor) {
        $options = $optionsFor([], ['mail_type' => 'marketing']);
        FsmtpTest::assert(is_array($options), 'request captured');
        FsmtpTest::assert(!array_key_exists('transactional', (array) $options), 'transactional not set');
    });

    FsmtpTest::case('SparkPost leaves an email with its own List-Unsubscribe as non-transactional', function () use ($optionsFor) {
        $options = $optionsFor(['list-unsubscribe' => '<mailto:leave@example.test>']);
        FsmtpTest::assert(is_array($options), 'request captured');
        FsmtpTest::assert(!array_key_exists('transactional', (array) $options), 'transactional not set');
    });
};
