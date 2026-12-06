<?php

use FluentMail\App\Services\Mailer\Providers\AmazonSes\Handler;
use FluentMail\App\Services\Mailer\Providers\AmazonSes\SimpleEmailService;
use FluentMail\App\Services\Mailer\Providers\AmazonSes\SimpleEmailServiceRequest;

return function () {
    // Replace only the outbound SES boundary. No cURL handle is allocated.
    $request = new class extends SimpleEmailServiceRequest {
        public $fixtureResponse;

        public function getResponse()
        {
            $this->clearParameters();
            return clone $this->fixtureResponse;
        }
    };
    $ses = new SimpleEmailService('test', 'test', 'email.eu-west-2.amazonaws.com', false);
    $ses->setRequestHandler($request);
    $methods = ['sendRawEmail', 'listVerifiedEmailAddresses', 'getSendQuota'];
    $invoke = function ($method) use ($ses) {
        return $method === 'sendRawEmail' ? $ses->$method('synthetic MIME') : $ses->$method();
    };
    $transportResponse = function ($errno) {
        return (object) [
            'body' => '', 'code' => 0,
            'error' => ['curl' => true, 'code' => $errno, 'message' => 'Synthetic transport failure'],
        ];
    };

    foreach ($methods as $method) {
        FsmtpTest::case('SES ' . $method . ' preserves transport diagnostics without an HTTP status', function () use (
            $request, $invoke, $transportResponse, $method
        ) {
            foreach ([6, 7, 28, 35, 56] as $errno) {
                $request->fixtureResponse = $transportResponse($errno);
                $result = $invoke($method);
                FsmtpTest::assert(is_wp_error($result), 'transport failure returns WP_Error');
                FsmtpTest::assertSame('ses_transport_error', $result->get_error_code(), 'transport error is distinct from HTTP status');
                FsmtpTest::assert(strpos($result->get_error_message(), $errno . ' Synthetic transport failure') !== false, 'cURL diagnostic retained');
                FsmtpTest::assertSame($request->fixtureResponse->error, $result->get_error_data(), 'original transport data retained');
            }
        });
    }

    FsmtpTest::case('SES transport diagnostics survive failed-email logging', function () use ($request, $invoke, $transportResponse) {
        global $wpdb, $wp_filter;
        // This file sorts before resend suites, which permanently disable logging.
        if (defined('FLUENTMAIL_LOG_OFF') && FLUENTMAIL_LOG_OFF) {
            throw new RuntimeException('SES log regression must run before resend disables logging.');
        }
        FsmtpTest::requirePhpMailer();
        $table = FsmtpFactory::emailLogTable();
        $redirect = FsmtpFactory::productionLogTableRedirect($table);
        $failureHook = 'fluentmail_email_sending_failed';
        $savedHook = isset($wp_filter[$failureHook]) ? clone $wp_filter[$failureHook] : null;
        // Prevent fallback sends and channel notifications while retaining real log persistence.
        remove_all_filters($failureHook);
        add_filter('query', $redirect, PHP_INT_MAX);
        try {
            $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mailer->setFrom('sender@example.test', 'Suite', false);
            $mailer->addAddress('recipient@example.test');
            $mailer->Subject = FsmtpTest::uniq('ses-error');
            $mailer->Body = 'Synthetic message';
            $handler = (new Handler())->setSettings([
                'provider' => 'ses', 'sender_email' => 'sender@example.test',
                'force_from_name' => 'no', 'force_from_email' => 'no',
            ])->setPhpMailer($mailer);
            $prepare = new ReflectionMethod($handler, 'preSend');
            $prepare->setAccessible(true);
            $prepare->invoke($handler);
            $request->fixtureResponse = $transportResponse(7);
            $error = $invoke('sendRawEmail');
            $exception = null;
            try {
                $handler->handleResponse($error);
            } catch (\PHPMailer\PHPMailer\Exception $e) {
                $exception = $e;
            }
            FsmtpTest::assert($exception !== null, 'failed send still throws');
            FsmtpTest::assert($exception && strpos($exception->getMessage(), '7 Synthetic transport failure') !== false, 'caller receives the connection diagnostic');
            $rows = $wpdb->get_results("SELECT status, response FROM `{$table}`", ARRAY_A);
            FsmtpTest::assertSame(1, count($rows), 'one isolated failure logged');
            if (count($rows) !== 1) {
                return;
            }
            FsmtpTest::assertSame('failed', $rows[0]['status'], 'failure is not reported as sent');
            $logged = unserialize($rows[0]['response'], ['allowed_classes' => false]);
            FsmtpTest::assertSame(400, $logged['code'], 'existing generic presentation code retained');
            FsmtpTest::assert(strpos($logged['message'], '7 Synthetic transport failure') !== false, 'log message retains diagnostic');
            FsmtpTest::assertSame($request->fixtureResponse->error, $logged['errors'], 'log retains cURL error data');
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            if ($savedHook === null) {
                unset($wp_filter[$failureHook]);
            } else {
                $wp_filter[$failureHook] = $savedHook;
            }
            FsmtpFactory::dropTable($table);
        }
    });

    FsmtpTest::case('SES service rejections keep the HTTP status and structured details', function () use ($methods, $request, $invoke) {
        $request->fixtureResponse = (object) [
            'code' => 400,
            'error' => [
                'curl' => false,
                'Error' => ['Type' => 'Sender', 'Code' => 'MessageRejected', 'Message' => 'Synthetic rejection'],
                'RequestId' => 'synthetic-request',
            ],
        ];
        foreach ($methods as $method) {
            $result = $invoke($method);
            FsmtpTest::assertSame(400, $result->get_error_code(), $method . ' HTTP status retained');
            FsmtpTest::assert(strpos($result->get_error_message(), 'MessageRejected: Synthetic rejection') !== false, $method . ' SES diagnostic retained');
            FsmtpTest::assertSame($request->fixtureResponse->error, $result->get_error_data(), $method . ' structured error retained');
        }
    });

    FsmtpTest::case('SES successful send after a transport failure retains message and request IDs', function () use ($request, $invoke, $transportResponse) {
        $request->fixtureResponse = $transportResponse(28);
        $invoke('sendRawEmail');
        $request->fixtureResponse = (object) [
            'code' => 200, 'error' => false,
            'body' => simplexml_load_string('<SendRawEmailResponse><SendRawEmailResult><MessageId>synthetic-message</MessageId></SendRawEmailResult><ResponseMetadata><RequestId>synthetic-request</RequestId></ResponseMetadata></SendRawEmailResponse>'),
        ];
        FsmtpTest::assertSame(
            ['MessageId' => 'synthetic-message', 'RequestId' => 'synthetic-request'],
            $invoke('sendRawEmail'),
            'successful response is not changed by the preceding failure'
        );
    });
};
