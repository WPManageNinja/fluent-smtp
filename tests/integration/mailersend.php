<?php

use FluentMail\App\Services\Mailer\Providers\Factory;
use FluentMail\App\Services\Mailer\Providers\MailerSend\Handler;
use FluentMail\Includes\Support\ValidationException;
use PHPMailer\PHPMailer\PHPMailer;

return function () {
    FsmtpTest::requirePhpMailer();

    $settings = [
        'provider'     => 'mailersend',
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
            $handler = fluentMail(Factory::class)->make('mailersend');
            FsmtpTest::assert($handler instanceof Handler, 'MailerSend is registered');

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

    $ok = [202, null, ['x-message-id' => 'suite-id']];

    FsmtpTest::case('MailerSend asks for its missing settings', function () use ($settings) {
        try {
            (new Handler())->validateProviderInformation(array_merge($settings, ['api_key' => '']));
            FsmtpTest::fail('missing settings accepted');
        } catch (ValidationException $e) {
            FsmtpTest::assertSame(['api_key'], array_keys($e->errors()), 'fields with an error');
        }

        (new Handler())->validateProviderInformation($settings);
    });

    FsmtpTest::case('MailerSend refuses a wrong key, and accepts one that can only send', function () use ($checkErrors) {
        FsmtpTest::assertSame(['api_key'], $checkErrors([401, ['message' => 'Unauthenticated.']]), 'wrong token');
        FsmtpTest::assertSame([], $checkErrors([403, ['message' => 'This action is unauthorized.']]), 'sending access only');
        FsmtpTest::assertSame([], $checkErrors([200, ['data' => []]]), 'full access');
        FsmtpTest::assertSame(['api_key'], $checkErrors([503, null]), 'service down, so the key is not checked');
    });

    FsmtpTest::case('MailerSend sends a plain-text email', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler) {
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame('POST https://api.mailersend.com/v1/email', $requests[0]['call'], 'endpoint');
        FsmtpTest::assertSame('Bearer suite-key', $requests[0]['headers']['Authorization'], 'key');
        FsmtpTest::assertSame([
            'from'    => ['email' => 'sender@example.test', 'name' => 'Suite, Inc'],
            'to'      => [['email' => 'to@example.test', 'name' => 'Zoë']],
            'subject' => 'Suite subject',
            'text'    => 'Plain text',
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('MailerSend gets every part of an HTML email', function () use ($run, $ok) {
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
            'reply_to'    => ['email' => 'reply@example.test', 'name' => 'Help Desk'],
            'headers'     => [['name' => 'X-Reference', 'value' => 'ref']],
            'html'        => '<img src="cid:logo">',
            'text'        => 'Logo',
            'attachments' => [
                ['filename' => 'logo.png', 'content' => base64_encode('image'), 'disposition' => 'inline', 'id' => 'logo'],
                ['filename' => 'sample.pdf', 'content' => base64_encode("a\0b"), 'disposition' => 'attachment'],
            ],
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('MailerSend passes on why it refused an email', function () use ($run, $failure) {
        $run([[422, ['message' => 'The given data was invalid.', 'errors' => ['from.email' => ['The from.email domain must be verified. #MS42207']]]]], function ($handler) use ($failure) {
            FsmtpTest::assertSame('The from.email domain must be verified. #MS42207', $failure($handler), 'reason');
        });
    });

    FsmtpTest::case('MailerSend gets a placeholder for an empty subject', function () use ($run, $ok) {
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

    FsmtpTest::case('MailerSend gets the email again without custom headers when the plan has none', function () use ($run, $ok) {
        $refused = [422, ['message' => 'The given data was invalid.', 'errors' => ['headers' => ['This feature requires a Professional plan or higher. #MS42233']]]];
        $requests = $run([$refused, $ok], function ($handler, $mailer) {
            $mailer->addCustomHeader('X-Reference', 'ref');
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame(2, count($requests), 'requests');
        FsmtpTest::assert(isset($requests[0]['body']['headers']), 'first with headers');
        unset($requests[0]['body']['headers']);
        FsmtpTest::assertSame($requests[0]['body'], $requests[1]['body'], 'then the same email without them');
    });

    FsmtpTest::case('MailerSend reports an email as failed only when every recipient is suppressed', function () use ($run, $failure) {
        $warning = function ($type, $text) {
            return ['message' => 'There are some warnings for your request.', 'warnings' => [['type' => $type, 'message' => $text]]];
        };

        $run([[202, $warning('ALL_SUPPRESSED', 'All of the recipients provided have been suppressed.')]], function ($handler) use ($failure) {
            FsmtpTest::assertSame('All of the recipients provided have been suppressed.', $failure($handler), 'all suppressed');
            FsmtpTest::assertSame(Handler::REFUSED, Handler::lastNoRetryReason(), 'not tried again');
        });
        $run([[202, $warning('SOME_SUPPRESSED', 'Some.'), ['x-message-id' => 'suite-id']]], function ($handler) {
            FsmtpTest::assert($handler->send(), 'some suppressed');
        });
    });

    FsmtpTest::case('MailerSend gets the sender name in UTF-8 when the email is in ISO-8859-1', function () use ($run, $ok, $settings) {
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
