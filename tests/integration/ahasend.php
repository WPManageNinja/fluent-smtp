<?php

use FluentMail\App\Services\Mailer\Providers\AhaSend\Handler;
use FluentMail\App\Services\Mailer\Providers\Factory;
use FluentMail\Includes\Support\ValidationException;
use PHPMailer\PHPMailer\PHPMailer;

return function () {
    FsmtpTest::requirePhpMailer();

    $settings = [
        'provider'     => 'ahasend',
        'key_store'    => 'db',
        'account_id'   => wp_generate_uuid4(),
        'api_key'      => FsmtpTest::uniq('key'),
        'sender_email' => 'sender@example.test',
    ];
    $endpoint = 'https://api.ahasend.com/v2/accounts/' . $settings['account_id'] . '/messages';
    $queued = ['id' => wp_generate_uuid4(), 'status' => 'queued', 'error' => null];

    $capture = function ($url, $result, $action, $code = 202) use ($settings) {
        $request = null;
        FsmtpTest::interceptHttp(function ($target, $args) use ($url, $settings, $code, $result, &$request) {
            if ($target !== $url) {
                return null;
            }
            FsmtpTest::assert($args['headers']['Authorization'] === 'Bearer ' . $settings['api_key'], 'Bearer authentication');
            $request = json_decode($args['body'], true);
            return ['response' => ['code' => $code], 'body' => wp_json_encode($result)];
        });

        $table = FsmtpFactory::emailLogTable();
        $redirect = FsmtpFactory::productionLogTableRedirect($table);
        add_filter('query', $redirect, PHP_INT_MAX);
        try {
            $handler = fluentMail(Factory::class)->make('ahasend');
            FsmtpTest::assert($handler instanceof Handler, 'AhaSend registered');
            $mailer = new PHPMailer(true);
            $mailer->CharSet = 'UTF-8';
            $mailer->addAddress('to@example.test', 'Zoë');
            $mailer->Subject = 'AhaSend';
            $mailer->Body = 'Plain text';
            $action($handler->setSettings($settings)->setPhpMailer($mailer), $mailer, $table);
            FsmtpTest::assert($request !== null, 'AhaSend request captured');
            return $request;
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            FsmtpTest::interceptHttp();
        }
    };

    FsmtpTest::case('AhaSend rejects missing credentials before sending', function () use ($settings) {
        $settings['account_id'] = 'bad-id';
        $settings['api_key'] = '';
        try {
            (new Handler())->validateProviderInformation($settings);
            FsmtpTest::fail('missing key and invalid account ID accepted');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            FsmtpTest::assert(isset($errors['account_id'], $errors['api_key']), 'errors for both fields');
        }
    });

    FsmtpTest::case('AhaSend checks send-only credentials in sandbox mode', function () use ($settings, $capture, $endpoint, $queued) {
        $body = $capture($endpoint, ['data' => [$queued]], function ($handler) use ($settings) {
            FsmtpTest::assert($handler->checkConnection($settings), 'sandbox check accepted');
        });
        FsmtpTest::assertSame(true, $body['sandbox'] ?? false, 'sandbox flag');
        FsmtpTest::assertSame($settings['sender_email'], $body['from']['email'], 'verified sender');
    });

    FsmtpTest::case('AhaSend sends plain text to one named recipient', function () use ($capture, $endpoint, $queued) {
        $body = $capture($endpoint, ['data' => [$queued]], function ($handler) {
            FsmtpTest::assert($handler->send(), 'message accepted');
        });
        FsmtpTest::assert(!isset($body['sandbox']), 'normal mail uses production mode');
        FsmtpTest::assertSame('Plain text', $body['text_content'] ?? null, 'text body');
        FsmtpTest::assertSame([['email' => 'to@example.test', 'name' => 'Zoë']], $body['recipients'], 'recipient');
    });

    FsmtpTest::case('AhaSend preserves shared recipients, reply address, headers and inline data', function () use ($capture, $endpoint, $queued) {
        $body = $capture($endpoint . '/conversation', ['data' => [$queued, $queued, $queued]], function ($handler, $mailer) {
            $mailer->addCC('cc@example.test');
            $mailer->addBCC('bcc@example.test');
            $mailer->addReplyTo('reply@example.test', 'Support');
            $mailer->addCustomHeader('X-Reference', 'ref');
            $mailer->isHTML();
            $mailer->Body = '<img src="cid:logo">';
            $mailer->AltBody = 'Logo';
            $mailer->addStringEmbeddedImage('image', 'logo', 'logo.png', 'base64', 'image/png');
            $mailer->addStringAttachment("a\0b", 'sample.pdf', 'base64', 'application/pdf');
            FsmtpTest::assert($handler->send(), 'conversation accepted');
        });
        FsmtpTest::assertSame('to@example.test', $body['to'][0]['email'], 'to');
        FsmtpTest::assertSame('cc@example.test', $body['cc'][0]['email'], 'cc');
        FsmtpTest::assertSame('bcc@example.test', $body['bcc'][0]['email'], 'bcc');
        FsmtpTest::assertSame('Support', $body['reply_to']['name'], 'reply name');
        FsmtpTest::assertSame(['X-Reference' => 'ref'], $body['headers'], 'custom headers');
        FsmtpTest::assertSame('<img src="cid:logo">', $body['html_content'], 'HTML body');
        FsmtpTest::assertSame('Logo', $body['text_content'], 'alternative text');
        FsmtpTest::assertSame('<logo>', $body['attachments'][0]['content_id'] ?? null, 'inline Content-ID');
        FsmtpTest::assertSame([
            'file_name' => 'sample.pdf', 'content_type' => 'application/pdf',
            'base64' => true, 'data' => base64_encode("a\0b"),
        ], $body['attachments'][1], 'PDF attachment');
    });

    FsmtpTest::case('AhaSend surfaces a rejection even on HTTP 202', function () use ($capture, $endpoint) {
        $failed = ['id' => null, 'status' => 'error', 'error' => 'Rejected recipient'];
        $capture($endpoint, ['data' => [$failed]], function ($handler) {
            try {
                $handler->send();
                FsmtpTest::fail('rejection reported as success');
            } catch (\PHPMailer\PHPMailer\Exception $e) {
                FsmtpTest::assertSame('Rejected recipient', $e->getMessage(), 'recipient error');
            }
        });
    });

    FsmtpTest::case('AhaSend logs partial rejection without asking fallback to resend accepted copies', function () use ($capture, $endpoint, $queued) {
        $failed = ['recipient' => ['email' => 'second@example.test'], 'error' => 'Rejected recipient', 'status' => 'error'];
        $capture($endpoint . '/conversation', ['data' => [$queued, $failed]], function ($handler, $mailer, $table) use ($queued) {
            global $wpdb;
            $mailer->addAddress('second@example.test');
            add_filter('fluentmail_will_log_email', '__return_true', PHP_INT_MAX);
            try {
                FsmtpTest::assert($handler->send(), 'partial send must not trigger fallback');
            } finally {
                remove_filter('fluentmail_will_log_email', '__return_true', PHP_INT_MAX);
            }
            $response = maybe_unserialize($wpdb->get_var("SELECT response FROM `{$table}`"));
            FsmtpTest::assertSame([$queued['id']], $response['ids'] ?? null, 'accepted copy');
            FsmtpTest::assertSame('second@example.test', $response['rejected'][0]['email'] ?? null, 'rejected recipient');
        });
    });

    FsmtpTest::case('AhaSend enforces the combined conversation limit before posting', function () use ($settings) {
        $mailer = new PHPMailer(true);
        $mailer->Body = 'Plain text';
        $mailer->addAddress('to@example.test');
        for ($i = 0; $i < 50; $i++) {
            $mailer->addBCC("copy{$i}@example.test");
        }

        $redirect = FsmtpFactory::productionLogTableRedirect(FsmtpFactory::emailLogTable());
        add_filter('query', $redirect, PHP_INT_MAX);
        FsmtpTest::interceptHttp();
        try {
            (new Handler())->setSettings($settings)->setPhpMailer($mailer)->send();
            FsmtpTest::fail('51 recipients accepted');
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            FsmtpTest::assertSame(422, $e->getCode(), 'conversation limit');
            FsmtpTest::assertSame(0, count(FsmtpTest::httpRequests()), 'no request for over-limit mail');
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            FsmtpTest::interceptHttp();
        }
    });

    FsmtpTest::case('AhaSend shows a failed API check on the key field', function () use ($settings, $capture, $endpoint) {
        $capture($endpoint, ['message' => 'Invalid API key'], function ($handler) use ($settings) {
            try {
                $handler->checkConnection($settings);
                FsmtpTest::fail('invalid key accepted');
            } catch (ValidationException $e) {
                FsmtpTest::assertSame('Invalid API key', $e->errors()['api_key']['required'] ?? null, 'API error');
            }
        }, 401);
    });
};
