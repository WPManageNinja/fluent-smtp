<?php

use FluentMail\App\Services\Mailer\Providers\Factory;
use FluentMail\App\Services\Mailer\Providers\HyvorRelay\Handler;
use FluentMail\App\Services\SecretMasker;
use FluentMail\Includes\Support\ValidationException;
use PHPMailer\PHPMailer\PHPMailer;

return function () {
    FsmtpTest::requirePhpMailer();

    $settings = [
        'provider'     => 'hyvorrelay',
        'key_store'    => 'db',
        'api_key'      => 'suite-key',
        'api_url'      => 'https://relay.hyvor.com',
        'sender_email' => 'sender@example.test',
    ];

    /*
     * Run $action on the real handler. Each request gets the next of $answers: [status, body, headers].
     * Returns the requests, with their JSON decoded.
     */
    $run = function (array $answers, callable $action) use ($settings) {
        $requests = [];
        FsmtpTest::interceptHttp(function ($url, $args) use (&$requests, &$answers) {
            $requests[] = [
                'call'    => $args['method'] . ' ' . $url,
                'headers' => $args['headers'],
                'body'    => json_decode((string) $args['body'], true),
            ];
            $answer = array_shift($answers);

            return [
                'headers'  => isset($answer[2]) ? $answer[2] : [],
                'body'     => $answer[1] === null ? '' : wp_json_encode($answer[1]),
                'response' => ['code' => $answer[0], 'message' => ''],
            ];
        });

        $redirect = FsmtpFactory::productionLogTableRedirect(FsmtpFactory::emailLogTable());
        add_filter('query', $redirect, PHP_INT_MAX);
        try {
            $handler = fluentMail(Factory::class)->make('hyvorrelay');
            FsmtpTest::assert($handler instanceof Handler, 'Hyvor Relay is registered');

            $mailer = new PHPMailer(true);
            $mailer->CharSet = 'UTF-8';
            $mailer->setFrom('sender@example.test', 'Suite, Inc', false);
            $mailer->addAddress('to@example.test', 'Zoë');
            $mailer->Subject = 'Suite subject';
            $mailer->Body = 'Plain text';
            $action($handler->setSettings($settings)->setPhpMailer($mailer), $mailer);
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            FsmtpTest::interceptHttp();
        }

        return $requests;
    };

    /* The message of the exception a failed send ends in. */
    $failure = function ($handler) {
        try {
            $handler->send();
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            return $e->getMessage();
        }

        return FsmtpTest::fail('a failed send reported as sent');
    };

    $checkErrors = function (array $answer, array $change = []) use ($run, $settings) {
        $errors = [];
        $run([$answer], function ($handler) use ($settings, $change, &$errors) {
            try {
                $handler->checkConnection(array_merge($settings, $change));
            } catch (ValidationException $e) {
                $errors = array_keys($e->errors());
            }
        });

        return $errors;
    };

    $ok = [200, ['id' => 1, 'message_id' => 'suite-id']];

    FsmtpTest::case('Hyvor Relay asks for its missing settings', function () use ($settings) {
        try {
            (new Handler())->validateProviderInformation(array_merge($settings, ['api_key' => '', 'api_url' => 'relay.hyvor.com']));
            FsmtpTest::fail('missing settings accepted');
        } catch (ValidationException $e) {
            FsmtpTest::assertSame(['api_key', 'api_url'], array_keys($e->errors()), 'fields with an error');
        }

        (new Handler())->validateProviderInformation($settings);
    });

    FsmtpTest::case('Hyvor Relay refuses a wrong key, and accepts one that can only send', function () use ($checkErrors) {
        FsmtpTest::assertSame(['api_key'], $checkErrors([403, ['message' => 'API key is invalid or does not exist.', 'status' => 403]]), 'wrong key');
        FsmtpTest::assertSame([], $checkErrors([403, ['message' => "You do not have the required scope 'domains.read' to access this resource.", 'status' => 403]]), 'sends.send scope only');
        FsmtpTest::assertSame([], $checkErrors([200, []]), 'full access');
        FsmtpTest::assertSame(['api_url'], $checkErrors([404, null]), 'no Hyvor Relay at the URL');
    });

    FsmtpTest::case('Hyvor Relay sends a plain-text email', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler) {
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame('POST https://relay.hyvor.com/api/console/sends', $requests[0]['call'], 'endpoint');
        FsmtpTest::assertSame('Bearer suite-key', $requests[0]['headers']['Authorization'], 'key');
        FsmtpTest::assertSame([
            'from'      => ['email' => 'sender@example.test', 'name' => 'Suite, Inc'],
            'to'        => [['email' => 'to@example.test', 'name' => 'Zoë']],
            'subject'   => 'Suite subject',
            'body_text' => 'Plain text',
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('Hyvor Relay gets every part of an HTML email', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler, $mailer) {
            $mailer->addAddress('second@example.test');
            $mailer->addCC('cc@example.test', 'Copy');
            $mailer->addBCC('bcc@example.test');
            $mailer->addReplyTo('reply@example.test', 'Help Desk');
            $mailer->addCustomHeader('X-Reference', 'ref');
            $mailer->isHTML(true);
            $mailer->Body = '<img src="cid:logo">';
            $mailer->AltBody = 'Logo';
            $mailer->addStringEmbeddedImage('image', 'logo', 'logo.png', 'base64', 'image/png');
            $mailer->addStringAttachment("a\0b", 'sample.pdf', 'base64', 'application/pdf');
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame([
            'from'        => ['email' => 'sender@example.test', 'name' => 'Suite, Inc'],
            'to'          => [['email' => 'to@example.test', 'name' => 'Zoë'], ['email' => 'second@example.test']],
            'subject'     => 'Suite subject',
            'cc'          => [['email' => 'cc@example.test', 'name' => 'Copy']],
            'bcc'         => [['email' => 'bcc@example.test']],
            'headers'     => ['X-Reference' => 'ref', 'Reply-To' => 'Help Desk <reply@example.test>'],
            'body_html'   => '<img src="cid:logo">',
            'body_text'   => 'Logo',
            'attachments' => [
                ['name' => 'logo.png', 'content' => base64_encode('image'), 'content_type' => 'image/png'],
                ['name' => 'sample.pdf', 'content' => base64_encode("a\0b"), 'content_type' => 'application/pdf'],
            ],
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('Hyvor Relay passes on why it refused an email', function () use ($run, $failure) {
        $run([[400, ['message' => 'Domain example.test is not registered', 'status' => 400]]], function ($handler) use ($failure) {
            FsmtpTest::assertSame('Domain example.test is not registered', $failure($handler), 'reason');
        });
    });

    FsmtpTest::case('Hyvor Relay sends to a self-hosted server, and a saved key does not follow a new URL', function () use ($run, $ok, $settings) {
        $own = array_merge($settings, ['api_url' => 'http://10.0.0.5:3000/']);
        $requests = $run([$ok], function ($handler) use ($own) {
            FsmtpTest::assert($handler->setSettings($own)->send(), 'accepted');
        });
        FsmtpTest::assertSame('POST http://10.0.0.5:3000/api/console/sends', $requests[0]['call'], 'endpoint');

        $masked = ['api_key' => SecretMasker::MASK];
        FsmtpTest::assertSame('suite-key', SecretMasker::resolve(array_merge($settings, $masked), $settings)['api_key'], 'same URL');
        FsmtpTest::assertSame('', SecretMasker::resolve(array_merge($own, $masked), $settings)['api_key'], 'new URL');
    });

    FsmtpTest::case('Hyvor Relay does not get the headers it refuses an email for', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler, $mailer) {
            $mailer->addCustomHeader('X-Mailer', 'Suite');
            $mailer->addCustomHeader('Message-ID', '<suite@example.test>');
            $mailer->addCustomHeader('List-Unsubscribe', '<https://example.test/u>');
            FsmtpTest::assert($handler->send(), 'accepted');
        });
        FsmtpTest::assertSame(['List-Unsubscribe' => '<https://example.test/u>'], $requests[0]['body']['headers'], 'headers');
    });

    FsmtpTest::case('Hyvor Relay gets one Reply-To address when it was added as a custom header', function () use ($run, $ok) {
        $requests = $run([$ok, $ok], function ($handler, $mailer) {
            $mailer->addCustomHeader('reply-to', '"Desk, Help" <custom@example.test>, second@example.test');
            FsmtpTest::assert($handler->send(), 'custom header accepted');

            $mailer->addReplyTo('reply@example.test');
            FsmtpTest::assert($handler->send(), 'both accepted');
        });

        FsmtpTest::assertSame(['Reply-To' => '"Desk, Help" <custom@example.test>'], $requests[0]['body']['headers'], 'custom header only');
        FsmtpTest::assertSame(['Reply-To' => 'reply@example.test'], $requests[1]['body']['headers'], 'the Reply-To list wins');
    });

    FsmtpTest::case('Hyvor Relay gets the sender name in UTF-8 when the email is in ISO-8859-1', function () use ($run, $ok, $settings) {
        $requests = $run([$ok, $ok], function ($handler, $mailer) use ($settings) {
            $mailer->CharSet = 'ISO-8859-1';
            $mailer->Subject = "R\xE9sum\xE9";
            $mailer->FromName = "Zo\xEB";
            FsmtpTest::assert($handler->send(), 'name from the email accepted');

            $handler->setSettings(array_merge($settings, ['sender_name' => 'Café', 'force_from_name' => 'yes']));
            FsmtpTest::assert($handler->send(), 'name from the settings accepted');
        });

        FsmtpTest::assertSame(['email' => 'sender@example.test', 'name' => 'Zoë'], $requests[0]['body']['from'], 'name from the email');
        FsmtpTest::assertSame(['email' => 'sender@example.test', 'name' => 'Café'], $requests[1]['body']['from'], 'name from the settings');
        FsmtpTest::assertSame('Résumé', $requests[1]['body']['subject'], 'subject');
    });
};
