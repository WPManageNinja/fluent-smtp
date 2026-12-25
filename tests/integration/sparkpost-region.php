<?php

use FluentMail\App\Services\Mailer\Providers\SparkPost\Handler as SparkPostHandler;

return function () {
    /*
     * SparkPost US and EU are separate accounts, and an EU API key is refused on
     * the US host. A connection set to the EU region must post to the EU host;
     * every other connection, including all saved before the setting existed,
     * keeps posting to the US host.
     */

    $requestUrl = function (array $settings) {
        $table = FsmtpFactory::emailLogTable();
        $redirect = FsmtpFactory::productionLogTableRedirect($table);

        if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
            require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
            require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
            require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
        }

        $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->setFrom('sender@example.test', '', false);
        $mailer->addAddress('to@example.test');
        $mailer->Subject = 'sparkpost region suite';
        $mailer->Body = 'body';
        $mailer->ContentType = 'text/plain';

        $urls = [];
        FsmtpTest::interceptHttp(function ($url) use (&$urls) {
            if (strpos($url, 'sparkpost.com') === false) {
                return null;
            }
            $urls[] = $url;
            return [
                'headers'  => [],
                'body'     => '',
                'response' => ['code' => 202, 'message' => 'Accepted'],
                'cookies'  => [],
                'filename' => null,
            ];
        });

        add_filter('query', $redirect, PHP_INT_MAX);
        try {
            (new SparkPostHandler())
                ->setSettings(array_merge([
                    'key_store'       => 'db',
                    'api_key'         => 'suite-key',
                    'sender_email'    => 'sender@example.test',
                    'sender_name'     => '',
                    'force_from_name' => 'no',
                ], $settings))
                ->setPhpMailer($mailer)
                ->send();
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            FsmtpTest::interceptHttp();
        }

        FsmtpTest::assertSame(1, count($urls), 'one request reached SparkPost');

        return $urls[0];
    };

    FsmtpTest::case('a SparkPost connection set to the EU region posts to the EU host', function () use ($requestUrl) {
        FsmtpTest::assertSame('https://api.eu.sparkpost.com/api/v1/transmissions', $requestUrl(['region' => 'eu']), 'eu');
    });

    FsmtpTest::case('every other SparkPost connection posts to the US host', function () use ($requestUrl) {
        $us = 'https://api.sparkpost.com/api/v1/transmissions';
        FsmtpTest::assertSame($us, $requestUrl([]), 'saved before the region setting existed');
        FsmtpTest::assertSame($us, $requestUrl(['region' => 'us']), 'us');
        FsmtpTest::assertSame($us, $requestUrl(['region' => '']), 'empty');
        FsmtpTest::assertSame($us, $requestUrl(['region' => 'eu.evil.example.test']), 'unknown value');
        FsmtpTest::assertSame($us, $requestUrl(['region' => ['eu']]), 'non-string value');
    });

    FsmtpTest::case('a new SparkPost connection defaults to the US region', function () {
        $providers = fluentMail(\FluentMail\App\Services\Mailer\Manager::class)->getConfig('providers');
        FsmtpTest::assertSame('us', $providers['sparkpost']['options']['region'] ?? null, 'sparkpost default region');
    });
};
