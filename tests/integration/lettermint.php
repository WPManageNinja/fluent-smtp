<?php

use FluentMail\App\Services\Mailer\Providers\Factory;
use FluentMail\App\Services\Mailer\Providers\Lettermint\Handler;
use FluentMail\Includes\Support\ValidationException;
use PHPMailer\PHPMailer\PHPMailer;

return function () {
    FsmtpTest::requirePhpMailer();

    $settings = [
        'provider'     => 'lettermint',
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
            $handler = fluentMail(Factory::class)->make('lettermint');
            FsmtpTest::assert($handler instanceof Handler, 'Lettermint is registered');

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

    $ok = [202, ['message_id' => 'suite-id', 'status' => 'pending']];

    FsmtpTest::case('Lettermint asks for its missing settings', function () use ($settings) {
        try {
            (new Handler())->validateProviderInformation(array_merge($settings, ['api_key' => '']));
            FsmtpTest::fail('missing settings accepted');
        } catch (ValidationException $e) {
            FsmtpTest::assertSame(['api_key'], array_keys($e->errors()), 'fields with an error');
        }

        (new Handler())->validateProviderInformation($settings);
    });

    FsmtpTest::case('Lettermint refuses a wrong key only', function () use ($checkErrors) {
        FsmtpTest::assertSame(['api_key'], $checkErrors([401, ['message' => 'Unauthenticated.']]), 'wrong token');
        FsmtpTest::assertSame([], $checkErrors([200, 'pong']), 'valid token');
        FsmtpTest::assertSame(['api_key'], $checkErrors([503, null]), 'service down, so the key is not checked');
    });

    FsmtpTest::case('Lettermint sends a plain-text email', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler) {
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame('POST https://api.lettermint.co/v1/send', $requests[0]['call'], 'endpoint');
        FsmtpTest::assertSame('suite-key', $requests[0]['headers']['x-lettermint-token'], 'token');
        FsmtpTest::assertSame([
            'from'    => '"Suite, Inc" <sender@example.test>',
            'to'      => ['Zoë <to@example.test>'],
            'subject' => 'Suite subject',
            'text'    => 'Plain text',
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('Lettermint gets every part of an HTML email', function () use ($run, $ok) {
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
            'from'        => '"Suite, Inc" <sender@example.test>',
            'to'          => ['Zoë <to@example.test>', 'second@example.test'],
            'subject'     => 'Suite subject',
            'cc'          => ['Copy <cc@example.test>'],
            'bcc'         => ['bcc@example.test'],
            'reply_to'    => ['Help Desk <reply@example.test>'],
            'headers'     => ['X-Reference' => 'ref'],
            'html'        => '<img src="cid:logo">',
            'text'        => 'Logo',
            'attachments' => [
                ['filename' => 'logo.png', 'content' => base64_encode('image'), 'content_type' => 'image/png', 'content_id' => 'logo'],
                ['filename' => 'sample.pdf', 'content' => base64_encode("a\0b"), 'content_type' => 'application/pdf'],
            ],
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('Lettermint passes on why it refused an email', function () use ($run, $failure) {
        $run([[422, ['error' => ['code' => 'invalid', 'message' => 'The domain is not verified.', 'details' => null]]]], function ($handler) use ($failure) {
            FsmtpTest::assertSame('The domain is not verified.', $failure($handler), 'reason');
        });
    });

    FsmtpTest::case('Lettermint gets a placeholder for an empty subject', function () use ($run, $ok) {
        $requests = $run([$ok, $ok], function ($handler, $mailer) {
            $mailer->Subject = '';
            FsmtpTest::assert($handler->send(), 'accepted');

            // A translation is in UTF-8, whatever the email is in.
            $translate = function ($translation, $text) {
                return $text === '(no subject)' ? '(kein Betreff für Sie)' : $translation;
            };
            add_filter('gettext', $translate, 10, 2);
            $mailer->CharSet = 'ISO-8859-1';
            try {
                FsmtpTest::assert($handler->send(), 'translated accepted');
            } finally {
                remove_filter('gettext', $translate, 10);
            }
        });

        FsmtpTest::assertSame('(no subject)', $requests[0]['body']['subject'], 'subject');
        FsmtpTest::assertSame('(kein Betreff für Sie)', $requests[1]['body']['subject'], 'translated subject');
    });

    FsmtpTest::case('Lettermint gets a content ID it accepts, and the HTML follows it', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler, $mailer) {
            $mailer->isHTML(true);
            $mailer->Body = '<img alt="Logo" src="cid:my logo">';
            $mailer->addStringEmbeddedImage('image', 'my logo', 'logo.png', 'base64', 'image/png');
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        $contentId = $requests[0]['body']['attachments'][0]['content_id'];
        FsmtpTest::assert(preg_match('/^[a-zA-Z0-9._@-]+$/', $contentId) === 1, 'allowed characters only');
        FsmtpTest::assertSame('<img alt="Logo" src="cid:' . $contentId . '">', $requests[0]['body']['html'], 'HTML');

        // inlineContentIds() removes the angle brackets, so what is left is allowed, but not what the HTML has.
        $requests = $run([$ok], function ($handler, $mailer) {
            $mailer->isHTML(true);
            $mailer->Body = '<img src="cid:a<b>c">';
            $mailer->addStringEmbeddedImage('image', 'a<b>c', 'logo.png', 'base64', 'image/png');
            FsmtpTest::assert($handler->send(), 'accepted');
        });
        FsmtpTest::assertSame('<img src="cid:' . $requests[0]['body']['attachments'][0]['content_id'] . '">', $requests[0]['body']['html'], 'HTML of an ID with angle brackets');
    });

    FsmtpTest::case('Lettermint gets the sender name in UTF-8 when the email is in ISO-8859-1', function () use ($run, $ok, $settings) {
        $requests = $run([$ok, $ok], function ($handler, $mailer) use ($settings) {
            $mailer->CharSet = 'ISO-8859-1';
            $mailer->Subject = "R\xE9sum\xE9";
            $mailer->FromName = "Zo\xEB";
            FsmtpTest::assert($handler->send(), 'name from the email accepted');

            $handler->setSettings(array_merge($settings, ['sender_name' => 'Café', 'force_from_name' => 'yes']));
            FsmtpTest::assert($handler->send(), 'name from the settings accepted');
        });

        FsmtpTest::assertSame('Zoë <sender@example.test>', $requests[0]['body']['from'], 'name from the email');
        FsmtpTest::assertSame('Café <sender@example.test>', $requests[1]['body']['from'], 'name from the settings');
        FsmtpTest::assertSame('Résumé', $requests[1]['body']['subject'], 'subject');
    });
};
