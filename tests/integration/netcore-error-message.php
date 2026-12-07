<?php

use FluentMail\App\Services\Mailer\Providers\PepiPost\Handler as PepiPostHandler;

return function () {
    /*
     * Netcore sends `error` as a string for some failures and as a list of
     * {message, field} for others. Both must reach the log as readable text;
     * the list used to arrive as an array ("Array").
     */
    $failWith = function ($status, $body) {
        $table = FsmtpFactory::emailLogTable();
        $redirect = FsmtpFactory::productionLogTableRedirect($table);

        if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
            require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
            require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
            require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
        }

        $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->setFrom('sender@example.test', 'Suite');
        $mailer->addAddress('to@example.test');
        $mailer->Subject = 'netcore error suite';
        $mailer->Body = 'body';

        FsmtpTest::interceptHttp(function ($url) use ($status, $body) {
            if (strpos($url, 'https://api.pepipost.com/') !== 0) {
                return null;
            }
            return ['headers' => [], 'body' => $body, 'response' => ['code' => $status, 'message' => 'Error'], 'cookies' => [], 'filename' => null];
        });

        add_filter('query', $redirect, PHP_INT_MAX);
        try {
            $result = (new PepiPostHandler())
                ->setSettings(['key_store' => 'db', 'api_key' => 'k', 'sender_email' => 'sender@example.test', 'sender_name' => '', 'force_from_name' => 'no', 'provider' => 'pepipost'])
                ->setPhpMailer($mailer)
                ->send();
        } catch (\Exception $e) {
            $result = $e;
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            FsmtpTest::interceptHttp();
        }

        return $result instanceof \Exception ? $result->getMessage() : (is_wp_error($result) ? $result->get_error_message() : wp_json_encode($result));
    };

    FsmtpTest::case('a Netcore error list reaches the log as its message', function () use ($failWith) {
        $message = $failWith(400, '{"error":[{"message":"invalid from domain","field":"from[email]"}]}');
        FsmtpTest::assert(strpos((string) $message, 'invalid from domain (from[email])') !== false, 'message was: ' . $message);
    });

    FsmtpTest::case('a Netcore error string reaches the log as it is', function () use ($failWith) {
        $message = $failWith(401, '{"error":"invalid api_key"}');
        FsmtpTest::assert(strpos((string) $message, 'invalid api_key') !== false, 'message was: ' . $message);
    });
};
