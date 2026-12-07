<?php

use FluentMail\App\Services\Mailer\Providers\ElasticMail\Handler as ElasticHandler;

return function () {
    /*
     * Elastic Email API v4 (api.elasticemail.com/public/v4/swagger). Transactional
     * mail goes to /emails/transactional with To, CC and BCC; marketing mail goes
     * to /emails, which takes recipients as [{Email}] and has no CC or BCC. Errors
     * come back as {"Error": "..."}.
     */
    $send = function (array $settings, callable $configure, $reply = null) {
        FsmtpTest::requirePhpMailer();
        $table = FsmtpFactory::emailLogTable();
        $redirect = FsmtpFactory::productionLogTableRedirect($table);

        $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->CharSet = 'UTF-8';
        $mailer->setFrom('sender@example.test', 'Suite, Sender');
        $mailer->addAddress('to@example.test', 'To Person');
        $mailer->Subject = 'elastic v4 suite';
        $mailer->Body = '<p>body</p>';
        $mailer->isHTML(true);
        $configure($mailer);

        $seen = ['url' => null, 'body' => null];
        FsmtpTest::interceptHttp(function ($url, $args) use (&$seen, $reply) {
            if (strpos($url, 'api.elasticemail.com') === false) {
                return null;
            }
            $seen = ['url' => $url, 'body' => json_decode($args['body'], true)];
            return $reply ?: ['headers' => [], 'body' => '{"TransactionID":"t","MessageID":"m"}', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
        });

        add_filter('query', $redirect, PHP_INT_MAX);
        try {
            $result = (new ElasticHandler())
                ->setSettings(array_merge(['provider' => 'elasticmail', 'key_store' => 'db', 'api_key' => 'suite-key', 'sender_email' => 'sender@example.test', 'sender_name' => 'Suite, Sender', 'force_from_name' => 'yes', 'mail_type' => 'transactional'], $settings))
                ->setPhpMailer($mailer)
                ->send();
        } catch (\Exception $e) {
            $result = $e;
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            FsmtpTest::interceptHttp();
        }

        $seen['result'] = $result;
        return $seen;
    };

    FsmtpTest::case('Elastic Email transactional: To, CC, BCC and every Reply-To, with names', function () use ($send) {
        $seen = $send([], function ($m) {
            $m->addCC('cc@example.test', 'Cc Person');
            $m->addBCC('bcc@example.test');
            $m->addReplyTo('one@example.test', 'One');
            $m->addReplyTo('two@example.test');
        });
        FsmtpTest::assertSame('https://api.elasticemail.com/v4/emails/transactional', $seen['url'], 'endpoint');
        FsmtpTest::assertSame(['To' => ['To Person <to@example.test>'], 'CC' => ['Cc Person <cc@example.test>'], 'BCC' => ['bcc@example.test']], $seen['body']['Recipients'], 'recipients');
        FsmtpTest::assertSame('"Suite, Sender" <sender@example.test>', $seen['body']['Content']['From'], 'a name with a comma is quoted');
        FsmtpTest::assertSame('One <one@example.test>,two@example.test', $seen['body']['Content']['ReplyTo'], 'every Reply-To');
    });

    FsmtpTest::case('Elastic Email marketing: /emails, every address a recipient once, no CC or BCC', function () use ($send) {
        $seen = $send(['mail_type' => 'marketing'], function ($m) {
            $m->addCC('cc@example.test', 'Cc Person');
            $m->addBCC('TO@example.test');
            $m->addBCC('bcc@example.test');
        });
        FsmtpTest::assertSame('https://api.elasticemail.com/v4/emails', $seen['url'], 'endpoint');
        FsmtpTest::assertSame([['Email' => 'to@example.test'], ['Email' => 'cc@example.test'], ['Email' => 'bcc@example.test']], $seen['body']['Recipients'], 'recipients, deduplicated');
    });

    FsmtpTest::case('Elastic Email v4 errors reach the log as their message', function () use ($send) {
        $message = function ($result) {
            return $result instanceof \Exception ? $result->getMessage() : (is_wp_error($result) ? $result->get_error_message() : wp_json_encode($result));
        };
        $seen = $send([], function () {}, ['headers' => [], 'body' => '{"Error":"APIKey Expired"}', 'response' => ['code' => 400, 'message' => 'Bad Request'], 'cookies' => [], 'filename' => null]);
        FsmtpTest::assert(strpos((string) $message($seen['result']), 'APIKey Expired') !== false, 'Error field: ' . $message($seen['result']));
        $seen = $send([], function () {}, ['headers' => [], 'body' => '', 'response' => ['code' => 503, 'message' => 'Unavailable'], 'cookies' => [], 'filename' => null]);
        FsmtpTest::assert(strpos((string) $message($seen['result']), '503') !== false, 'no body: ' . $message($seen['result']));
    });
    FsmtpTest::case('Elastic Email: an email with List-Unsubscribe goes as marketing even on a transactional connection', function () use ($send) {
        $seen = $send(['mail_type' => 'transactional'], function ($m) {
            $m->addCustomHeader('List-Unsubscribe', '<https://example.test/u>');
        });
        FsmtpTest::assertSame('https://api.elasticemail.com/v4/emails', $seen['url'], 'marketing endpoint');
        FsmtpTest::assertSame([['Email' => 'to@example.test']], $seen['body']['Recipients'], 'marketing recipients');

        $seen = $send(['mail_type' => 'transactional'], function ($m) {
            $m->addCustomHeader('X-Other', 'value');
        });
        FsmtpTest::assertSame('https://api.elasticemail.com/v4/emails/transactional', $seen['url'], 'other headers stay transactional');
    });
    FsmtpTest::case('Elastic Email: an ISO-8859-1 email reaches v4 as UTF-8', function () use ($send) {
        // The sender name comes from settings, so it is in the site's charset (UTF-8 here).
        $seen = $send(['sender_name' => 'Café'], function ($m) {
            $m->CharSet = 'ISO-8859-1';
            $m->Subject = "R\xE9sum\xE9";
            $m->Body = "<p>Cr\xE8me br\xFBl\xE9e</p>";
        });
        FsmtpTest::assertSame('Résumé', $seen['body']['Content']['Subject'] ?? null, 'subject');
        FsmtpTest::assertSame('<p>Crème brûlée</p>', $seen['body']['Content']['Body'][0]['Content'] ?? null, 'body');
        FsmtpTest::assertSame('utf-8', $seen['body']['Content']['Body'][0]['Charset'] ?? null, 'charset');
        FsmtpTest::assertSame('Café <sender@example.test>', $seen['body']['Content']['From'] ?? null, 'from name');
    });
    FsmtpTest::case('Elastic Email: a charset mbstring does not know (Windows-1250) still sends, converted by iconv', function () use ($send) {
        $seen = $send([], function ($m) {
            $m->CharSet = 'Windows-1250';
            $m->Subject = "\x8Aped\xE1t"; // Špedát in Windows-1250
            $m->Body = '<p>body</p>';
        });
        FsmtpTest::assert(!($seen['result'] instanceof \Throwable) || $seen['result'] instanceof \PHPMailer\PHPMailer\Exception, 'no fatal: ' . (is_object($seen['result']) ? get_class($seen['result']) : 'ok'));
        FsmtpTest::assertSame('Špedát', $seen['body']['Content']['Subject'] ?? null, 'subject converted');
    });

    FsmtpTest::case('Elastic Email: a sender name from settings is read in the site charset, not the email\'s', function () use ($send) {
        $seen = $send(['sender_name' => 'Café'], function ($m) {
            $m->CharSet = 'ISO-8859-1';
            $m->Subject = "R\xE9sum\xE9";
        });
        FsmtpTest::assertSame('Café <sender@example.test>', $seen['body']['Content']['From'] ?? null, 'UTF-8 sender name kept');
        FsmtpTest::assertSame('Résumé', $seen['body']['Content']['Subject'] ?? null, 'ISO-8859-1 subject converted');
    });
    FsmtpTest::case('Elastic Email: ISO-2022-JP text, whose bytes are also valid UTF-8, is converted', function () use ($send) {
        if (!function_exists('mb_convert_encoding')) {
            FsmtpTest::skip('mbstring is not available');
            return;
        }
        $subject = mb_convert_encoding('日本語の件名', 'ISO-2022-JP', 'UTF-8');
        $seen = $send([], function ($m) use ($subject) {
            $m->CharSet = 'ISO-2022-JP';
            $m->Subject = $subject;
        });
        FsmtpTest::assertSame('日本語の件名', $seen['body']['Content']['Subject'] ?? null, 'subject');
    });

    FsmtpTest::case('Elastic Email: ISO-8859-1 bytes that also form valid UTF-8 are still read as ISO-8859-1', function () use ($send) {
        $seen = $send([], function ($m) {
            $m->CharSet = 'ISO-8859-1';
            $m->Subject = "\xC3\xA9t\xE9"; // "Ã©té" in ISO-8859-1
        });
        FsmtpTest::assertSame('Ã©té', $seen['body']['Content']['Subject'] ?? null, 'subject');
    });
    FsmtpTest::case('Elastic Email: a sender name from the email, and attachment names, are read in the email charset', function () use ($send) {
        $seen = $send(['sender_name' => 'Settings Name', 'force_from_name' => 'no'], function ($m) {
            $m->CharSet = 'ISO-8859-1';
            $m->FromName = "Caf\xE9 Bar";
            $m->addStringAttachment('x', "caf\xE9.txt");
        });
        FsmtpTest::assertSame('Café Bar <sender@example.test>', $seen['body']['Content']['From'] ?? null, 'email sender name converted');
        FsmtpTest::assertSame('café.txt', $seen['body']['Content']['Attachments'][0]['Name'] ?? null, 'attachment name converted');
    });
};
