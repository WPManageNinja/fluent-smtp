<?php

use FluentMail\App\Services\Mailer\Providers\Factory;
use FluentMail\App\Services\Mailer\Providers\Scaleway\Handler;
use FluentMail\Includes\Support\ValidationException;
use PHPMailer\PHPMailer\PHPMailer;

return function () {
    FsmtpTest::requirePhpMailer();

    $settings = [
        'provider'     => 'scaleway',
        'key_store'    => 'db',
        'api_key'      => 'suite-key',
        'project_id'   => '6170692e-7363-616c-6577-61792e636f6d',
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
            $handler = fluentMail(Factory::class)->make('scaleway');
            FsmtpTest::assert($handler instanceof Handler, 'Scaleway is registered');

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

    $ok = [200, ['emails' => [['id' => 'suite-id', 'status' => 'new']]]];

    FsmtpTest::case('Scaleway asks for its missing settings', function () use ($settings) {
        try {
            (new Handler())->validateProviderInformation(array_merge($settings, ['api_key' => '', 'project_id' => 'my-project']));
            FsmtpTest::fail('missing settings accepted');
        } catch (ValidationException $e) {
            FsmtpTest::assertSame(['api_key', 'project_id'], array_keys($e->errors()), 'fields with an error');
        }

        (new Handler())->validateProviderInformation($settings);
    });

    FsmtpTest::case('Scaleway refuses a wrong key, and accepts one that can only send', function () use ($checkErrors) {
        FsmtpTest::assertSame(['api_key'], $checkErrors([401, ['message' => 'authentication is denied', 'type' => 'denied_authentication']]), 'wrong key');
        FsmtpTest::assertSame([], $checkErrors([403, ['message' => 'insufficient permissions', 'type' => 'permissions_denied']]), 'sending permission only');
        FsmtpTest::assertSame([], $checkErrors([200, ['domains' => []]]), 'full access');
        FsmtpTest::assertSame(['api_key'], $checkErrors([503, null]), 'service down, so the key is not checked');
    });

    FsmtpTest::case('Scaleway sends a plain-text email', function () use ($run, $ok) {
        $requests = $run([$ok], function ($handler) {
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        FsmtpTest::assertSame('POST https://api.scaleway.com/transactional-email/v1alpha1/regions/fr-par/emails', $requests[0]['call'], 'endpoint');
        FsmtpTest::assertSame('suite-key', $requests[0]['headers']['X-Auth-Token'], 'key');
        FsmtpTest::assertSame([
            'project_id' => '6170692e-7363-616c-6577-61792e636f6d',
            'from'       => ['email' => 'sender@example.test', 'name' => 'Suite, Inc'],
            'to'         => [['email' => 'to@example.test', 'name' => 'Zoë']],
            'subject'    => 'Suite subject',
            'text'       => 'Plain text',
        ], $requests[0]['body'], 'request');
    });

    FsmtpTest::case('Scaleway gets every part of an HTML email', function () use ($run, $ok) {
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
            'project_id'         => '6170692e-7363-616c-6577-61792e636f6d',
            'from'               => ['email' => 'sender@example.test', 'name' => 'Suite, Inc'],
            'to'                 => [['email' => 'to@example.test', 'name' => 'Zoë'], ['email' => 'second@example.test']],
            'subject'            => 'Suite subject',
            'cc'                 => [['email' => 'cc@example.test', 'name' => 'Copy']],
            'bcc'                => [['email' => 'bcc@example.test']],
            'additional_headers' => [
                ['key' => 'X-Reference', 'value' => 'ref'],
                ['key' => 'Reply-To', 'value' => 'Help Desk <reply@example.test>'],
            ],
            'html'               => '<img src="cid:logo">',
            'text'               => 'Logo',
            'attachments'        => [
                ['name' => 'logo.png', 'type' => 'image/png', 'content' => base64_encode('image')],
                ['name' => 'sample.pdf', 'type' => 'application/pdf', 'content' => base64_encode("a\0b")],
            ],
        ], $requests[0]['body'], 'request');
    });

    // Scaleway encodes a non-ASCII header value as a whole, and then the address in it is lost.
    FsmtpTest::case('Scaleway gets a Reply-To in ASCII, with the names encoded', function () use ($run, $ok) {
        $long = 'Zoë ' . trim(str_repeat('Zoë ', 30));
        $requests = $run([$ok], function ($handler, $mailer) use ($long) {
            $mailer->addReplyTo('one@example.test', 'Reply, Zoë');
            $mailer->addReplyTo('two@example.test', $long);
            FsmtpTest::assert($handler->send(), 'accepted');
        });

        $value = $requests[0]['body']['additional_headers'][0]['value'];
        FsmtpTest::assertSame(0, preg_match('/[^\x20-\x7e]/', $value), 'printable ASCII on one line');
        FsmtpTest::assertSame('"Reply, Zoë" <one@example.test>, ' . $long . ' <two@example.test>', str_replace('Reply, Zoë <', '"Reply, Zoë" <', iconv_mime_decode($value, 0, 'UTF-8')), 'names and addresses');
    });

    FsmtpTest::case('Scaleway passes on why it refused an email', function () use ($run, $failure) {
        $run([[400, ['message' => 'invalid argument(s)', 'type' => 'invalid_arguments']]], function ($handler) use ($failure) {
            FsmtpTest::assertSame('invalid argument(s)', $failure($handler), 'reason');
        });
    });

    FsmtpTest::case('Scaleway gets the sender name in UTF-8 when the email is in ISO-8859-1', function () use ($run, $ok, $settings) {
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

    FsmtpTest::case('Scaleway gets a Reply-To that was added as a custom header', function () use ($run, $ok) {
        $requests = $run([$ok, $ok], function ($handler, $mailer) {
            $mailer->addCustomHeader('Reply-To', '"Desk, Zoë" <custom@example.test>, second@example.test');
            FsmtpTest::assert($handler->send(), 'custom header accepted');

            $mailer->addReplyTo('reply@example.test');
            FsmtpTest::assert($handler->send(), 'both accepted');
        });

        $header = $requests[0]['body']['additional_headers'][0];
        FsmtpTest::assertSame(1, count($requests[0]['body']['additional_headers']), 'one header');
        FsmtpTest::assertSame('Reply-To', $header['key'], 'custom header only');
        FsmtpTest::assertSame(1, preg_match('/^[\x20-\x7e]+ <custom@example\.test>, second@example\.test$/D', $header['value']), 'ASCII with the addresses intact: ' . $header['value']);
        FsmtpTest::assertSame('Desk, Zoë <custom@example.test>, second@example.test', iconv_mime_decode($header['value'], 0, 'UTF-8'), 'name');
        FsmtpTest::assertSame([['key' => 'Reply-To', 'value' => 'reply@example.test']], $requests[1]['body']['additional_headers'], 'the Reply-To list wins');
    });

    FsmtpTest::case('Scaleway takes the project ID from wp-config.php when the key is there', function () use ($settings) {
        if (defined('FLUENTMAIL_SCALEWAY_PROJECT_ID')) {
            FsmtpTest::skip('FLUENTMAIL_SCALEWAY_PROJECT_ID is defined');
            return;
        }

        FsmtpTest::assertSame('', (new Handler())->setSettings(array_merge($settings, ['key_store' => 'wp_config']))->getSetting('project_id'), 'a saved project ID is not used');
    });
};
