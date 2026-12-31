<?php

use FluentMail\App\Services\Mailer\Providers\Factory;
use FluentMail\App\Services\Mailer\Providers\ZeptoMail\Handler;
use FluentMail\Includes\Support\ValidationException;
use PHPMailer\PHPMailer\PHPMailer;

return function () {
    FsmtpTest::requirePhpMailer();

    $settings = [
        'provider'     => 'zeptomail',
        'key_store'    => 'db',
        'api_key'      => 'suite-key',
        'region'       => 'eu',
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
            $handler = fluentMail(Factory::class)->make('zeptomail');
            FsmtpTest::assert($handler instanceof Handler, 'ZeptoMail is registered');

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

    $ok = [201, ['data' => [['code' => 'EM_104', 'message' => 'Email request received']], 'message' => 'OK', 'request_id' => 'suite-id']];

    FsmtpTest::case('ZeptoMail asks for its missing settings', function () use ($settings) {
        try {
            (new Handler())->validateProviderInformation(array_merge($settings, ['api_key' => '']));
            FsmtpTest::fail('missing settings accepted');
        } catch (ValidationException $e) {
            FsmtpTest::assertSame(['api_key'], array_keys($e->errors()), 'fields with an error');
        }

        (new Handler())->validateProviderInformation($settings);
    });

    FsmtpTest::case('ZeptoMail refuses a wrong key only', function () use ($checkErrors) {
        FsmtpTest::assertSame(['api_key'], $checkErrors([401, ['error' => ['code' => 'TM_4001', 'details' => [['code' => 'SERR_157', 'message' => 'Invalid API Token found']], 'message' => 'Access Denied']]]), 'wrong token or data center');
        FsmtpTest::assertSame([], $checkErrors([400, ['error' => ['code' => 'TM_3201', 'details' => [['code' => 'GE_102', 'message' => 'Mandatory field missing']], 'message' => 'Mandatory']]]), 'valid token');
        FsmtpTest::assertSame(['api_key'], $checkErrors([503, null]), 'service down, so the key is not checked');
    });

    FsmtpTest::case('ZeptoMail sends a plain-text email', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler) {
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame('POST https://cpaas.zoho.eu/v1.1/email', $requests[0]['call'], 'endpoint');
        FsmtpTest::assertSame('Zoho-enczapikey suite-key', $requests[0]['headers']['Authorization'], 'token');
        FsmtpTest::assertSame([
            'from'     => ['address' => 'sender@example.test', 'name' => 'Suite, Inc'],
            'to'       => [['email_address' => ['address' => 'to@example.test', 'name' => 'Zoë']]],
            'subject'  => 'Suite subject',
            'textbody' => 'Plain text',
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('ZeptoMail gets every part of an HTML email', function () use ($run, $ok) {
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
            'from'          => ['address' => 'sender@example.test', 'name' => 'Suite, Inc'],
            'to'            => [
                ['email_address' => ['address' => 'to@example.test', 'name' => 'Zoë']],
                ['email_address' => ['address' => 'second@example.test']],
            ],
            'subject'       => 'Suite subject',
            'cc'            => [['email_address' => ['address' => 'cc@example.test', 'name' => 'Copy']]],
            'bcc'           => [['email_address' => ['address' => 'bcc@example.test']]],
            'reply_to'      => [['address' => 'reply@example.test', 'name' => 'Help Desk']],
            'mime_headers'  => ['X-Reference' => 'ref'],
            'htmlbody'      => '<img src="cid:logo">',
            'textbody'      => 'Logo',
            'inline_images' => [
                ['name' => 'logo.png', 'mime_type' => 'image/png', 'content' => base64_encode('image'), 'cid' => 'logo'],
            ],
            'attachments'   => [
                ['name' => 'sample.pdf', 'mime_type' => 'application/pdf', 'content' => base64_encode("a\0b")],
            ],
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('ZeptoMail passes on why it refused an email', function () use ($run, $failure) {
        $run([[400, ['error' => ['code' => 'TM_4001', 'details' => [['code' => 'SM_111', 'message' => 'Sender Domain not verified']], 'message' => 'Access Denied']]]], function ($handler) use ($failure) {
            FsmtpTest::assertSame('Sender Domain not verified', $failure($handler), 'reason');
        });
    });

    FsmtpTest::case('ZeptoMail gets a placeholder for an empty subject', function () use ($run, $ok) {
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

    FsmtpTest::case('ZeptoMail accepts a token pasted with its prefix', function () use ($run, $ok, $settings) {
        $requests = $run([$ok], function ($handler) use ($settings) {
            $handler->setSettings(array_merge($settings, ['api_key' => 'Zoho-enczapikey suite-key']));
            FsmtpTest::assert($handler->send(), 'accepted');
        });
        FsmtpTest::assertSame('Zoho-enczapikey suite-key', $requests[0]['headers']['Authorization'], 'one prefix');
    });

    FsmtpTest::case('ZeptoMail gets the sender name in UTF-8 when the email is in ISO-8859-1', function () use ($run, $ok, $settings) {
        $requests = $run([$ok, $ok], function ($handler, $mailer) use ($settings) {
            $mailer->CharSet = 'ISO-8859-1';
            $mailer->Subject = "R\xE9sum\xE9";
            $mailer->FromName = "Zo\xEB";
            FsmtpTest::assert($handler->send(), 'name from the email accepted');

            $handler->setSettings(array_merge($settings, ['sender_name' => 'Café', 'force_from_name' => 'yes']));
            FsmtpTest::assert($handler->send(), 'name from the settings accepted');
        });

        FsmtpTest::assertSame(['address' => 'sender@example.test', 'name' => 'Zoë'], $requests[0]['body']['from'], 'name from the email');
        FsmtpTest::assertSame(['address' => 'sender@example.test', 'name' => 'Café'], $requests[1]['body']['from'], 'name from the settings');
        FsmtpTest::assertSame('Résumé', $requests[1]['body']['subject'], 'subject');
    });

    FsmtpTest::case('ZeptoMail does not get another image under a content ID the HTML uses', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler, $mailer) {
            $mailer->isHTML(true);
            $mailer->Body = '<img src="cid:logo1">';
            $mailer->addStringEmbeddedImage('other', 'logo"1', 'other.png', 'base64', 'image/png');
            $mailer->addStringEmbeddedImage('logo', 'logo1', 'logo.png', 'base64', 'image/png');
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame(['logo1' => 'logo.png'], array_column($requests[0]['body']['inline_images'], 'name', 'cid'), 'embedded');
        FsmtpTest::assertSame(['other.png'], array_column($requests[0]['body']['attachments'], 'name'), 'sent as a normal attachment');
    });
};
