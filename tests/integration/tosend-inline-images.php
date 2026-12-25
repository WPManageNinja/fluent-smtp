<?php

use PHPMailer\PHPMailer\PHPMailer;

return function () {
    /*
     * toSend shows an attachment inline when it carries `content_id`, which it
     * writes as the part's Content-ID apart from the file name. It refuses the
     * whole email (422) for a content_id outside 1-250 printable ASCII characters
     * or holding < > " or a backslash, and for the type image/jpg.
     */
    $send = function (PHPMailer $mailer) {
        $handler = new class extends \FluentMail\App\Services\Mailer\Providers\ToSend\Handler {
            public $sentBody = null;

            protected function sendViaCurl($url, $jsonBody)
            {
                $this->sentBody = $jsonBody;
                return ['code' => 200, 'body' => wp_json_encode(['message_id' => 'suite'])];
            }
        };

        $handler
            ->setSettings(['key_store' => 'db', 'api_key' => 'suite-key', 'sender_email' => 'sender@example.test', 'sender_name' => '', 'force_from_name' => 'no'])
            ->setPhpMailer($mailer);

        $table = FsmtpFactory::emailLogTable();
        $redirect = FsmtpFactory::productionLogTableRedirect($table);
        add_filter('query', $redirect, PHP_INT_MAX);
        try {
            $handler->send();
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            FsmtpFactory::dropTable($table);
        }

        $body = json_decode((string) $handler->sentBody, true);
        $rows = [];
        foreach ((array) ($body['attachments'] ?? []) as $row) {
            $rows[$row['name']] = $row;
        }

        return [$body, $rows];
    };

    $mailer = function () {
        $mailer = new PHPMailer(true);
        $mailer->setFrom('sender@example.test');
        $mailer->addAddress('recipient@example.test');
        $mailer->Subject = 'toSend inline suite';
        $mailer->isHTML(true);
        $mailer->Body = '<img src="cid:5e7c9a1b2c3d@example.com"><img src="cid:logo">';

        return $mailer;
    };

    FsmtpTest::case('toSend sends an embedded image with its cid as content_id', function () use ($send, $mailer) {
        FsmtpTest::requirePhpMailer();
        FsmtpTest::assertMailSimulationActive();

        $email = $mailer();
        $email->addStringEmbeddedImage('png-bytes', '5e7c9a1b2c3d@example.com', 'embed0', 'base64', 'image/png');
        $email->addStringEmbeddedImage('jpg-bytes', 'logo', 'logo.jpg', 'base64', 'image/jpg');
        $email->addStringAttachment('pdf-bytes', 'invoice.pdf', 'base64', 'application/pdf');

        list($body, $rows) = $send($email);

        FsmtpTest::assertSame('5e7c9a1b2c3d@example.com', $rows['embed0']['content_id'] ?? null, 'PHPMailer cid sent as content_id');
        FsmtpTest::assertSame('logo', $rows['logo.jpg']['content_id'] ?? null, 'plain cid sent as content_id');
        FsmtpTest::assertSame('image/jpeg', $rows['logo.jpg']['type'] ?? null, 'image/jpg sent as image/jpeg');
        FsmtpTest::assert(!array_key_exists('content_id', $rows['invoice.pdf'] ?? []), 'a normal attachment has no content_id');
        FsmtpTest::assertSame(base64_encode('pdf-bytes'), $rows['invoice.pdf']['content'] ?? null, 'content is base64 on one line');
        FsmtpTest::assert(strpos($body['html'] ?? '', 'cid:5e7c9a1b2c3d@example.com') !== false, 'HTML is sent unchanged');
    });

    FsmtpTest::case('toSend sends an embedded image with a cid it would refuse as a normal attachment', function () use ($send, $mailer) {
        FsmtpTest::requirePhpMailer();

        $email = $mailer();
        $email->addStringEmbeddedImage('a', 'has space', 'a.png', 'base64', 'image/png');
        $email->addStringEmbeddedImage('b', str_repeat('x', 251), 'b.png', 'base64', 'image/png');
        $email->addStringEmbeddedImage('c', 'caf' . "\xC3\xA9", 'c.png', 'base64', 'image/png');
        // inlineContentIds() strips these, which would send a cid the HTML does not use.
        $email->addStringEmbeddedImage('d', 'logo"1', 'd.png', 'base64', 'image/png');
        $email->addStringEmbeddedImage('e', '<wrapped@example.com>', 'e.png', 'base64', 'image/png');
        $email->addStringEmbeddedImage('f', 'a<b>c', 'f.png', 'base64', 'image/png');
        $email->addStringEmbeddedImage('g', ' padded ', 'g.png', 'base64', 'image/png');

        list(, $rows) = $send($email);

        foreach (['a.png', 'b.png', 'c.png', 'd.png', 'e.png', 'f.png', 'g.png'] as $name) {
            FsmtpTest::assert(isset($rows[$name]), $name . ' is still sent');
            FsmtpTest::assert(!array_key_exists('content_id', $rows[$name] ?? []), $name . ' has no content_id');
        }
    });

    FsmtpTest::case('toSend sends cid 0 as content_id', function () use ($send, $mailer) {
        FsmtpTest::requirePhpMailer();

        // WordPress's list-keyed $embeds give the first image cid 0.
        $email = $mailer();
        $email->Body = '<img src="cid:0">';
        $email->addStringEmbeddedImage('png-bytes', '0', 'first.png', 'base64', 'image/png');

        list(, $rows) = $send($email);

        FsmtpTest::assertSame('0', $rows['first.png']['content_id'] ?? null, 'cid 0 sent as content_id');
    });

    FsmtpTest::case('toSend strips double quotes from an attachment name', function () use ($send, $mailer) {
        FsmtpTest::requirePhpMailer();

        $email = $mailer();
        $email->addStringAttachment('x', 'my "quoted" file.txt', 'base64', 'text/plain');

        list(, $rows) = $send($email);

        FsmtpTest::assert(isset($rows['my quoted file.txt']), 'name sent without double quotes');
    });
};
