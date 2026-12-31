<?php

use FluentMail\App\Services\Mailer\Providers\Factory;
use FluentMail\App\Services\Mailer\Providers\Mandrill\Handler;
use FluentMail\Includes\Support\ValidationException;
use PHPMailer\PHPMailer\PHPMailer;

return function () {
    FsmtpTest::requirePhpMailer();

    $settings = [
        'provider'     => 'mandrill',
        'key_store'    => 'db',
        'api_key'      => 'suite-key',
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
            $handler = fluentMail(Factory::class)->make('mandrill');
            FsmtpTest::assert($handler instanceof Handler, 'Mandrill is registered');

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

    $ok = [200, [['email' => 'to@example.test', 'status' => 'sent', '_id' => 'suite-id']]];

    FsmtpTest::case('Mandrill asks for its missing settings', function () use ($settings) {
        try {
            (new Handler())->validateProviderInformation(array_merge($settings, ['api_key' => '']));
            FsmtpTest::fail('missing settings accepted');
        } catch (ValidationException $e) {
            FsmtpTest::assertSame(['api_key'], array_keys($e->errors()), 'fields with an error');
        }

        (new Handler())->validateProviderInformation($settings);
    });

    FsmtpTest::case('Mandrill refuses a wrong key only', function () use ($checkErrors) {
        FsmtpTest::assertSame(['api_key'], $checkErrors([401, ['status' => 'error', 'code' => 401, 'name' => 'Invalid_Key', 'message' => 'Invalid API key']]), 'wrong key');
        FsmtpTest::assertSame([], $checkErrors([200, ['PING' => 'PONG!']]), 'valid key');
        FsmtpTest::assertSame(['api_key'], $checkErrors([503, null]), 'service down, so the key is not checked');
        FsmtpTest::assertSame(['api_key'], $checkErrors([200, new stdClass()]), 'another answer than the ping');
    });

    FsmtpTest::case('Mandrill sends a plain-text email', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler) {
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame('POST https://mandrillapp.com/api/1.3/messages/send', $requests[0]['call'], 'endpoint');
        FsmtpTest::assertSame('suite-key', $requests[0]['body']['key'], 'key');
        FsmtpTest::assertSame([
            'from_email'          => 'sender@example.test',
            'from_name'           => 'Suite, Inc',
            'to'                  => [['email' => 'to@example.test', 'name' => 'Zoë', 'type' => 'to']],
            'subject'             => 'Suite subject',
            'preserve_recipients' => true,
            'text'                => 'Plain text',
        ], $requests[0]['body']['message'], 'request');
    });

    FsmtpTest::case('Mandrill gets every part of an HTML email', function () use ($run, $ok) {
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
            'from_email'          => 'sender@example.test',
            'from_name'           => 'Suite, Inc',
            'to'                  => [
                ['email' => 'to@example.test', 'name' => 'Zoë', 'type' => 'to'],
                ['email' => 'second@example.test', 'name' => '', 'type' => 'to'],
                ['email' => 'cc@example.test', 'name' => 'Copy', 'type' => 'cc'],
                ['email' => 'bcc@example.test', 'name' => '', 'type' => 'bcc'],
            ],
            'subject'             => 'Suite subject',
            'preserve_recipients' => true,
            'headers'             => ['X-Reference' => 'ref', 'Reply-To' => 'Help Desk <reply@example.test>'],
            'html'                => '<img src="cid:logo">',
            'text'                => 'Logo',
            'images'              => [
                ['type' => 'image/png', 'name' => 'logo', 'content' => base64_encode('image')],
            ],
            'attachments'         => [
                ['type' => 'application/pdf', 'name' => 'sample.pdf', 'content' => base64_encode("a\0b")],
            ],
        ], $requests[0]['body']['message'], 'request');
    });

    FsmtpTest::case('Mandrill passes on why it refused an email', function () use ($run, $failure) {
        $run([[500, ['status' => 'error', 'code' => -2, 'name' => 'ValidationError', 'message' => 'Validation error: subject']]], function ($handler) use ($failure) {
            FsmtpTest::assertSame('Validation error: subject', $failure($handler), 'reason');
        });
    });

    FsmtpTest::case('Mandrill reports an email as failed only when it rejects every recipient', function () use ($run, $failure) {
        $sent = ['email' => 'to@example.test', 'status' => 'queued', '_id' => 'suite-id'];
        $rejected = ['email' => 'second@example.test', 'status' => 'rejected', 'reject_reason' => 'hard-bounce', '_id' => 'suite-id-2'];

        $run([[200, [$rejected]]], function ($handler) use ($failure) {
            FsmtpTest::assertSame('Mandrill rejected the email: hard-bounce', $failure($handler), 'all rejected');
            FsmtpTest::assertSame(Handler::REFUSED, Handler::lastNoRetryReason(), 'not tried again');
        });
        $run([[200, [$rejected, $sent]]], function ($handler, $mailer) {
            $mailer->addAddress('second@example.test');
            FsmtpTest::assert($handler->send(), 'a fallback would send the accepted copy twice');
        });
    });

    FsmtpTest::case('Mandrill gets the sender name in UTF-8 when the email is in ISO-8859-1', function () use ($run, $ok, $settings) {
        $requests = $run([$ok, $ok], function ($handler, $mailer) use ($settings) {
            $mailer->CharSet = 'ISO-8859-1';
            $mailer->Subject = "R\xE9sum\xE9";
            $mailer->FromName = "Zo\xEB";
            FsmtpTest::assert($handler->send(), 'name from the email accepted');

            $handler->setSettings(array_merge($settings, ['sender_name' => 'Café', 'force_from_name' => 'yes']));
            FsmtpTest::assert($handler->send(), 'name from the settings accepted');
        });

        FsmtpTest::assertSame('Zoë', $requests[0]['body']['message']['from_name'], 'name from the email');
        FsmtpTest::assertSame('Café', $requests[1]['body']['message']['from_name'], 'name from the settings');
        FsmtpTest::assertSame('Résumé', $requests[1]['body']['message']['subject'], 'subject');
    });

    FsmtpTest::case('Mandrill gets a Reply-To that was added as a custom header', function () use ($run, $ok) {
        $requests = $run([$ok, $ok], function ($handler, $mailer) {
            $mailer->addCustomHeader('Reply-To', 'custom@example.test');
            FsmtpTest::assert($handler->send(), 'custom header accepted');

            $mailer->addReplyTo('reply@example.test');
            FsmtpTest::assert($handler->send(), 'both accepted');
        });

        FsmtpTest::assertSame(['Reply-To' => 'custom@example.test'], $requests[0]['body']['message']['headers'], 'custom header only');
        FsmtpTest::assertSame(['Reply-To' => 'reply@example.test'], $requests[1]['body']['message']['headers'], 'the Reply-To list wins');
    });

    FsmtpTest::case('Mandrill embeds an image whose type is in capitals', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler, $mailer) {
            $mailer->isHTML(true);
            $mailer->Body = '<img src="cid:logo">';
            $mailer->addStringEmbeddedImage('image', 'logo', 'logo.png', 'base64', 'IMAGE/PNG');
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame([['type' => 'image/png', 'name' => 'logo', 'content' => base64_encode('image')]], $requests[0]['body']['message']['images'], 'images');
    });
};
