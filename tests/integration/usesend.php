<?php

use FluentMail\App\Services\Mailer\Providers\Factory;
use FluentMail\App\Services\Mailer\Providers\UseSend\Handler;
use FluentMail\App\Services\SecretMasker;
use FluentMail\Includes\Support\ValidationException;
use PHPMailer\PHPMailer\PHPMailer;

return function () {
    FsmtpTest::requirePhpMailer();

    $settings = [
        'provider'     => 'usesend',
        'key_store'    => 'db',
        'api_key'      => 'suite-key',
        'api_url'      => 'https://app.usesend.com',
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
            $handler = fluentMail(Factory::class)->make('usesend');
            FsmtpTest::assert($handler instanceof Handler, 'useSend is registered');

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

    $ok = [200, ['emailId' => 'suite-id']];

    FsmtpTest::case('useSend asks for its missing settings', function () use ($settings) {
        try {
            (new Handler())->validateProviderInformation(array_merge($settings, ['api_key' => '', 'api_url' => 'app.usesend.com']));
            FsmtpTest::fail('missing settings accepted');
        } catch (ValidationException $e) {
            FsmtpTest::assertSame(['api_key', 'api_url'], array_keys($e->errors()), 'fields with an error');
        }

        (new Handler())->validateProviderInformation($settings);
    });

    FsmtpTest::case('useSend refuses a wrong key, and accepts one that can only send', function () use ($checkErrors) {
        FsmtpTest::assertSame(['api_key'], $checkErrors([403, ['error' => ['code' => 'FORBIDDEN', 'message' => 'Invalid API token']]]), 'wrong key');
        FsmtpTest::assertSame([], $checkErrors([403, ['error' => ['code' => 'FORBIDDEN', 'message' => 'SENDING API keys can only send email via POST /emails or POST /emails/batch.']]]), 'sending access only');
        FsmtpTest::assertSame([], $checkErrors([200, []]), 'full access');
        FsmtpTest::assertSame(['api_url'], $checkErrors([404, null]), 'no useSend at the URL');
    });

    FsmtpTest::case('useSend sends a plain-text email', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler) {
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame('POST https://app.usesend.com/api/v1/emails', $requests[0]['call'], 'endpoint');
        FsmtpTest::assertSame('Bearer suite-key', $requests[0]['headers']['Authorization'], 'key');
        FsmtpTest::assertSame([
            'from'    => '"Suite, Inc" <sender@example.test>',
            'to'      => ['Zoë <to@example.test>'],
            'subject' => 'Suite subject',
            'text'    => 'Plain text',
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('useSend gets every part of an HTML email', function () use ($run, $ok) {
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
            'replyTo'     => ['Help Desk <reply@example.test>'],
            'headers'     => ['X-Reference' => 'ref'],
            'html'        => '<img src="cid:logo">',
            'text'        => 'Logo',
            'attachments' => [
                ['filename' => 'logo.png', 'content' => base64_encode('image')],
                ['filename' => 'sample.pdf', 'content' => base64_encode("a\0b")],
            ],
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('useSend passes on why it refused an email', function () use ($run, $failure) {
        $run([[400, ['error' => ['code' => 'BAD_REQUEST', 'message' => 'Domain: example.test is not verified']]]], function ($handler) use ($failure) {
            FsmtpTest::assertSame('Domain: example.test is not verified', $failure($handler), 'reason');
        });
    });

    FsmtpTest::case('useSend gets a placeholder for an empty subject', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler, $mailer) {
            $mailer->Subject = '';
            FsmtpTest::assert($handler->send(), 'accepted');
        });
        FsmtpTest::assertSame('(no subject)', $requests[0]['body']['subject'], 'subject');
    });

    FsmtpTest::case('useSend sends to a self-hosted server, and a saved key does not follow a new URL', function () use ($run, $ok, $settings) {
        $own = array_merge($settings, ['api_url' => 'http://10.0.0.5:3000/']);
        $requests = $run([$ok], function ($handler) use ($own) {
            FsmtpTest::assert($handler->setSettings($own)->send(), 'accepted');
        });
        FsmtpTest::assertSame('POST http://10.0.0.5:3000/api/v1/emails', $requests[0]['call'], 'endpoint');

        $masked = ['api_key' => SecretMasker::MASK];
        FsmtpTest::assertSame('suite-key', SecretMasker::resolve(array_merge($settings, $masked), $settings)['api_key'], 'same URL');
        FsmtpTest::assertSame('', SecretMasker::resolve(array_merge($own, $masked), $settings)['api_key'], 'new URL');
    });
};
