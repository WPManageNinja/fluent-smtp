<?php

use FluentMail\App\Services\Mailer\Providers\ElasticMail\Handler;
use PHPMailer\PHPMailer\PHPMailer;

return function () {
    /*
     * The API key travels in the X-ElasticEmail-ApiKey header, never in the URL:
     * request URLs end up in web server, proxy and HTTP-logging plugin logs.
     */
    $key = 'suite-elastic-key-' . FsmtpTest::uniq();
    $settings = [
        'provider'     => 'elasticmail',
        'key_store'    => 'db',
        'api_key'      => $key,
        'sender_email' => 'sender@example.test',
        'sender_name'  => 'Suite',
        'mail_type'    => 'transactional',
    ];

    $capture = function (&$requests, $body) {
        return function ($url, $args) use (&$requests, $body) {
            if (strpos($url, 'https://api.elasticemail.com/') !== 0) {
                return null;
            }
            $requests[] = ['url' => $url, 'args' => $args];

            return [
                'headers'  => [],
                'body'     => $body,
                'response' => ['code' => 200, 'message' => 'OK'],
            ];
        };
    };

    $assertKeyInHeaderOnly = function ($request, $label) use ($key) {
        $headers = array_change_key_case((array) $request['args']['headers'], CASE_LOWER);
        $body = isset($request['args']['body']) ? $request['args']['body'] : '';

        FsmtpTest::assert(strpos($request['url'], $key) === false, $label . ': key not in the URL');
        FsmtpTest::assert(stripos($request['url'], 'apikey') === false, $label . ': no apikey query parameter');
        FsmtpTest::assertSame($key, isset($headers['x-elasticemail-apikey']) ? $headers['x-elasticemail-apikey'] : null, $label . ': key in the header');
        FsmtpTest::assert(strpos(is_string($body) ? $body : serialize($body), $key) === false, $label . ': key not in the body');
    };

    FsmtpTest::case('Elastic Email send carries the API key in a header, not the URL', function () use ($settings, $capture, $assertKeyInHeaderOnly) {
        FsmtpTest::requirePhpMailer();
        FsmtpTest::assertMailSimulationActive();

        $mailer = new PHPMailer(true);
        $mailer->setFrom('sender@example.test');
        $mailer->addAddress('recipient@example.test');
        $mailer->Subject = 'Elastic key suite';
        $mailer->ContentType = 'text/html';
        $mailer->Body = '<p>Body</p>';

        $requests = [];
        FsmtpTest::interceptHttp($capture($requests, '{"success":true,"data":{"transactionid":"t","messageid":"m"}}'));
        add_filter('fluentmail_will_log_email', '__return_false', PHP_INT_MAX);
        try {
            (new Handler())->setSettings($settings)->setPhpMailer($mailer)->send();
        } finally {
            remove_filter('fluentmail_will_log_email', '__return_false', PHP_INT_MAX);
            FsmtpTest::interceptHttp();
        }

        FsmtpTest::assertSame(1, count($requests), 'one Elastic Email request');
        if ($requests) {
            FsmtpTest::assertSame('https://api.elasticemail.com/v2/email/send', $requests[0]['url'], 'send URL');
            $assertKeyInHeaderOnly($requests[0], 'send');
        }
    });

    FsmtpTest::case('Elastic Email connection check carries the API key in a header, not the URL', function () use ($settings, $capture, $assertKeyInHeaderOnly) {
        $requests = [];
        FsmtpTest::interceptHttp($capture($requests, '{"success":true,"data":{}}'));
        try {
            $result = (new Handler())->checkConnection($settings);
        } finally {
            FsmtpTest::interceptHttp();
        }

        FsmtpTest::assert($result !== false, 'connection check passes on a successful response');
        FsmtpTest::assertSame(1, count($requests), 'one Elastic Email request');
        if ($requests) {
            FsmtpTest::assertSame('https://api.elasticemail.com/v2/account/profileoverview', $requests[0]['url'], 'connection check URL');
            $assertKeyInHeaderOnly($requests[0], 'connection check');
        }
    });
};
