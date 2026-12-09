<?php

use FluentMail\App\Services\Mailer\Providers\SparkPost\Handler as SparkPostHandler;

/*
 * SparkPost names an inline image after its cid, so an image embedded as
 * "abc@example.com" would go out named like a program (#531). A cid that cannot
 * be a file name gets a generated one instead, as on Mailgun and SMTP2GO.
 */
return function () {
    FsmtpTest::requirePhpMailer();

    $png = "\x89PNG\r\n\x1a\n" . str_repeat("\x00\xff", 40);
    $pdf = "%PDF-1.4\n%%EOF";
    $image = function ($mailer, $cid, $name = 'logo.png', $type = 'image/png') use ($png) {
        $mailer->addStringEmbeddedImage($png, $cid, $name, 'base64', $type);
    };

    /* Send through SparkPost's handler; return the decoded request content, the parts and the mailer. */
    $send = function ($html, callable $build, $isHtml = true) {
        $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->CharSet = 'UTF-8';
        $mailer->setFrom('sender@example.test', 'Suite');
        $mailer->addAddress('to@example.test');
        $mailer->Subject = 'sparkpost cid names';
        $mailer->isHTML($isHtml);
        $mailer->Body = $html;
        $build($mailer);

        $table = FsmtpFactory::emailLogTable();
        $redirect = FsmtpFactory::productionLogTableRedirect($table);
        $request = null;

        FsmtpTest::interceptHttp(function ($url, $args) use (&$request) {
            if (strpos($url, 'sparkpost.com') === false) {
                return null;
            }
            $request = $args;
            return ['headers' => [], 'body' => '{"results":{"id":"suite"}}', 'response' => ['code' => 202, 'message' => 'Accepted'], 'cookies' => [], 'filename' => null];
        });

        add_filter('query', $redirect, PHP_INT_MAX);
        add_filter('fluentmail_will_log_email', '__return_true', PHP_INT_MAX);
        try {
            (new SparkPostHandler())
                ->setSettings(['key_store' => 'db', 'api_key' => 'suite-key', 'sender_email' => 'sender@example.test', 'sender_name' => '', 'force_from_name' => 'no', 'force_from_email' => 'no'])
                ->setPhpMailer($mailer)
                ->send();
        } finally {
            remove_filter('fluentmail_will_log_email', '__return_true', PHP_INT_MAX);
            remove_filter('query', $redirect, PHP_INT_MAX);
            FsmtpTest::interceptHttp();
        }

        FsmtpTest::assert(is_array($request), 'a request reached SparkPost');
        $content = json_decode($request['body'], true)['content'];
        $rows = [];
        foreach (['inline_images' => 'inline', 'attachments' => 'attachment'] as $key => $kind) {
            foreach (isset($content[$key]) ? $content[$key] : [] as $row) {
                $rows[] = [$kind, $row['name']];
            }
        }

        return ['content' => $content, 'html' => isset($content['html']) ? $content['html'] : '', 'parts' => $rows, 'mailer' => $mailer];
    };

    FsmtpTest::case('SparkPost: a cid that cannot be a file name gets a generated name, and the request HTML points at it', function () use ($send, $image) {
        foreach ([
            'com'     => ['abc@example.com', 'embed0'],
            'program' => ['photo.exe', 'photo.png'],
            'space'   => ['my logo', 'logo.png'],
        ] as $label => $file) {
            $html = '<p>Signed:</p><img src="cid:' . $file[0] . '">';
            $sent = $send($html, function ($m) use ($image, $file) { $image($m, $file[0], $file[1]); });
            FsmtpTest::assertSame([['inline', 'inline-1.png']], $sent['parts'], $label . ': parts');
            FsmtpTest::assertSame('<p>Signed:</p><img src="cid:inline-1.png">', $sent['html'], $label . ': html points at the new name');
            FsmtpTest::assertSame('image/png', $sent['content']['inline_images'][0]['type'], $label . ': type');
            FsmtpTest::assertSame($html, $sent['mailer']->Body, $label . ': the email itself keeps its HTML');
        }
    });

    FsmtpTest::case('SparkPost: a cid that can be a file name goes out under it, as before', function () use ($send, $image) {
        $sent = $send('<img src="cid:logo">', function ($m) use ($image) { $image($m, 'logo'); });
        FsmtpTest::assertSame([['inline', 'logo']], $sent['parts'], 'parts');
        FsmtpTest::assertSame('<img src="cid:logo">', $sent['html'], 'html');
    });

    FsmtpTest::case('SparkPost: an unsafe cid used only without quotes goes as a normal attachment under its real name', function () use ($send, $image) {
        $sent = $send('<img src=cid:abc@example.com>', function ($m) use ($image) { $image($m, 'abc@example.com', 'embed0'); });
        FsmtpTest::assertSame([['attachment', 'embed0']], $sent['parts'], 'parts');
        FsmtpTest::assertSame('<img src=cid:abc@example.com>', $sent['html'], 'html');
    });

    FsmtpTest::case('SparkPost: a plain-text email sends an unsafe-cid image as a normal attachment and keeps its text', function () use ($send, $image) {
        $sent = $send('see <img src="cid:abc@example.com">', function ($m) use ($image) { $image($m, 'abc@example.com', 'embed0'); }, false);
        FsmtpTest::assertSame([['attachment', 'embed0']], $sent['parts'], 'parts');
        FsmtpTest::assert(!array_key_exists('html', $sent['content']), 'no html part');
        FsmtpTest::assertSame('see <img src="cid:abc@example.com">', $sent['content']['text'], 'text unchanged');
    });

    FsmtpTest::case('SparkPost: a normal attachment beside a renamed image keeps its name', function () use ($send, $image, $pdf) {
        $sent = $send('<img src="cid:abc@example.com">', function ($m) use ($image, $pdf) {
            $image($m, 'abc@example.com', 'embed0');
            $m->addStringAttachment($pdf, 'terms.pdf', 'base64', 'application/pdf');
        });
        FsmtpTest::assertSame([['inline', 'inline-1.png'], ['attachment', 'terms.pdf']], $sent['parts'], 'parts');
    });

    FsmtpTest::case('SparkPost: a generated name never takes a name a kept cid uses', function () use ($send, $image) {
        $sent = $send('<img src="cid:abc@example.com"><img src=cid:inline-1.png>', function ($m) use ($image) {
            $image($m, 'abc@example.com', 'embed0');
            $image($m, 'inline-1.png', 'b.png');
        });
        FsmtpTest::assertSame([['inline', 'inline-2.png'], ['inline', 'inline-1.png']], $sent['parts'], 'parts');
    });
};
