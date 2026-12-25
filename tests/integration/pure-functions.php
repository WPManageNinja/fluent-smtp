<?php

use FluentMail\App\Http\Controllers\SettingsController;
use FluentMail\App\Models\Logger;
use FluentMail\App\Services\ConnectionHealth;
use FluentMail\App\Services\Mailer\Providers\Simulator\Handler as SimulatorHandler;
use FluentMail\App\Services\NotificationHelper;
use FluentMail\App\Services\Reporting;
use FluentMail\Includes\Support\ValidationException;

return function () {
    /** Invoke a non-public deterministic helper without copying its logic. */
    $invoke = function ($target, $method, array $arguments = []) {
        $reflection = new ReflectionMethod($target, $method);
        $reflection->setAccessible(true);
        return $reflection->invokeArgs(is_object($target) ? $target : null, $arguments);
    };

    $withoutConstructor = function ($class) {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    };

    FsmtpTest::case('reporting frequency changes at the daily weekly and monthly boundaries', function () use ($invoke) {
        $reporting = new Reporting();
        $from = new DateTime('2026-01-01 00:00:00', new DateTimeZone('UTC'));
        $frequencyFor = function ($days) use ($invoke, $reporting, $from) {
            $to = clone $from;
            $to->modify('+' . $days . ' days');
            return $invoke($reporting, 'getFrequency', [$from, $to]);
        };

        FsmtpTest::assertSame('P1D', $frequencyFor(62), '62-day reporting frequency');
        FsmtpTest::assertSame('P1W', $frequencyFor(63), '63-day reporting frequency');
        FsmtpTest::assertSame('P1W', $frequencyFor(181), '181-day reporting frequency');
        FsmtpTest::assertSame('P1M', $frequencyFor(182), '182-day reporting frequency');
    });

    FsmtpTest::case('reporting basic formatter normalizes strings and date objects to ISO dates', function () use ($invoke) {
        $reporting = new Reporting();

        FsmtpTest::assertSame(
            '2026-08-04',
            $invoke($reporting, 'basicFormatter', ['2026-08-04 19:45:00']),
            'basic formatter string input'
        );
        FsmtpTest::assertSame(
            '2026-08-04',
            $invoke($reporting, 'basicFormatter', [new DateTime('2026-08-04 01:15:00', new DateTimeZone('UTC'))]),
            'basic formatter DateTime input'
        );
    });

    FsmtpTest::case('reporting month formatter produces a stable sortable month and year', function () use ($invoke) {
        $reporting = new Reporting();

        /*
         * Machine-readable on purpose: the dashboard chart formats the key into the
         * admin's own language, and an English 'Aug 2026' key would have been handed
         * to a German reader unchanged.
         */
        FsmtpTest::assertSame(
            '2026-08',
            $invoke($reporting, 'monYearFormatter', ['2026-08-04']),
            'month-year formatter string input'
        );
        FsmtpTest::assertSame(
            '2027-01',
            $invoke($reporting, 'monYearFormatter', [new DateTime('2027-01-31', new DateTimeZone('UTC'))]),
            'month-year formatter DateTime input'
        );
    });

    FsmtpTest::case('test-send duration uses milliseconds below one second and seconds at the boundary', function () use (
        $invoke,
        $withoutConstructor
    ) {
        $controller = $withoutConstructor(SettingsController::class);

        FsmtpTest::assertSame(
            sprintf(__('Delivered in %s milliseconds', 'fluent-smtp'), number_format_i18n(125)),
            $invoke($controller, 'formatDuration', [0.125]),
            'sub-second duration'
        );
        FsmtpTest::assertSame(
            sprintf(__('Delivered in %s seconds', 'fluent-smtp'), number_format_i18n(1, 2)),
            $invoke($controller, 'formatDuration', [1.0]),
            'one-second duration'
        );
    });

    FsmtpTest::case('test send throughput is the ceiling one round trip implies', function () use (
        $invoke,
        $withoutConstructor
    ) {
        $controller = $withoutConstructor(SettingsController::class);

        // 1.21 s round trip: under one a second, so the decimal is kept.
        $slow = $invoke($controller, 'throughputFromDuration', [1.21]);
        FsmtpTest::assertSame(number_format_i18n(1 / 1.21, 1), $slow['per_second'], 'slow per second keeps a decimal');
        FsmtpTest::assertSame(number_format_i18n(49), $slow['per_minute'], 'slow per minute floors');
        FsmtpTest::assertSame(number_format_i18n(2975), $slow['per_hour'], 'slow per hour floors');

        // 50 ms round trip: twenty a second, so the decimal is dropped.
        $fast = $invoke($controller, 'throughputFromDuration', [0.05]);
        FsmtpTest::assertSame(number_format_i18n(20), $fast['per_second'], 'fast per second is whole');
        FsmtpTest::assertSame(number_format_i18n(1200), $fast['per_minute'], 'fast per minute');

        // A zero reading must not divide by zero; it is clamped to a millisecond.
        $zero = $invoke($controller, 'throughputFromDuration', [0]);
        FsmtpTest::assertSame(number_format_i18n(1000), $zero['per_second'], 'zero clamps to one millisecond');
    });

    FsmtpTest::case('connection health preserves the message from an ordinary exception', function () use ($invoke) {
        $message = 'provider unavailable ' . FsmtpTest::uniq();

        FsmtpTest::assertSame(
            $message,
            $invoke(new ConnectionHealth(), 'flattenMessage', [new Exception($message)]),
            'ordinary health exception message'
        );
    });

    FsmtpTest::case('attachment names prefer the caller supplied name and stay a bare file name', function () use ($invoke, $withoutConstructor) {
        // getAttachmentName() lives on BaseHandler; every provider reads it, so
        // any concrete handler proves the shared behavior.
        $handler = $withoutConstructor(SimulatorHandler::class);

        $nameFor = function ($path, $name) use ($invoke, $handler) {
            // The shape PHPMailer::getAttachments() returns.
            return $invoke($handler, 'getAttachmentName', [[
                0 => $path,
                1 => basename($path),
                2 => $name,
                3 => 'base64',
                4 => 'application/pdf',
                5 => false,
                6 => 'attachment',
                7 => $name
            ]]);
        };

        FsmtpTest::assertSame(
            'January Invoice.pdf',
            $nameFor('/var/uploads/9f2c1ab7e4.pdf', 'January Invoice.pdf'),
            'custom wp_mail() attachment name'
        );
        FsmtpTest::assertSame(
            '9f2c1ab7e4.pdf',
            $nameFor('/var/uploads/9f2c1ab7e4.pdf', ''),
            'fallback to the stored file name'
        );
        FsmtpTest::assertSame(
            'passwd',
            $nameFor('/var/uploads/9f2c1ab7e4.pdf', '../../../etc/passwd'),
            'directory part stripped from the supplied name'
        );
        FsmtpTest::assertSame(
            'invoice.pdf',
            $nameFor('/var/uploads/9f2c1ab7e4.pdf', "in\r\nvoice.pdf"),
            'header break stripped from the supplied name'
        );
        FsmtpTest::assertSame(
            'invoice.pdf',
            $nameFor('/var/uploads/9f2c1ab7e4.pdf', 'in"voice.pdf'),
            'quote stripped from the supplied name'
        );
    });

    FsmtpTest::case('connection health flattens every validation error in field order', function () use ($invoke) {
        $exception = new ValidationException('Unprocessable Entity', 422, null, [
            'sender_email' => [
                'Sender is required.',
                ['Sender must be valid.', 'Use a mailbox address.'],
            ],
            'api_key' => 'API key is missing.',
        ]);

        FsmtpTest::assertSame(
            'Sender is required. Sender must be valid. Use a mailbox address. API key is missing.',
            $invoke(new ConnectionHealth(), 'flattenMessage', [$exception]),
            'flattened health validation message'
        );
    });

    FsmtpTest::case('truncated serialized log recipients are recovered as addresses', function () use (
        $invoke,
        $withoutConstructor
    ) {
        $logger = $withoutConstructor(Logger::class);
        $full = serialize([
            ['email' => 'ryan@mail.example.test'],
            ['email' => 'mackenzie@mail.example.test'],
            ['email' => 'summar@mail.example.test'],
            ['email' => 'madeline@mail.example.test'],
            ['email' => 'allisen@mail.example.test'],
            ['email' => 'jordan@mail.example.test'],
            ['email' => 'info@mail.example.test'],
        ]);
        $truncated = substr($full, 0, 255);

        FsmtpTest::assert(strlen($full) > 255, 'fixture exceeds VARCHAR(255)');
        FsmtpTest::assert(!is_serialized($truncated), 'clipped blob is not valid serialized PHP');

        $row = $invoke($logger, 'maybeUnserialize', [[
            'to' => $truncated,
            'subject' => 'Contact Form submission',
        ]]);

        $emails = array_column($row['to'], 'email');

        FsmtpTest::assertSame(
            [
                'ryan@mail.example.test',
                'mackenzie@mail.example.test',
                'summar@mail.example.test',
                'madeline@mail.example.test',
            ],
            $emails,
            'complete addresses recovered from a clipped serialize blob'
        );
        FsmtpTest::assert(
            !in_array('allisen@mail.example.test', $emails, true),
            'half-written trailing address is not invented'
        );
    });

    FsmtpTest::case('intact serialized log recipients still unserialize as an array', function () use (
        $invoke,
        $withoutConstructor
    ) {
        $logger = $withoutConstructor(Logger::class);
        $recipients = [
            ['email' => 'ryan@mail.example.test'],
            ['email' => 'mackenzie@mail.example.test'],
        ];

        $row = $invoke($logger, 'maybeUnserialize', [[
            'to' => serialize($recipients),
        ]]);

        FsmtpTest::assertSame($recipients, $row['to'], 'complete serialized to column');
    });

    FsmtpTest::case('notification heading flips to the fallback wording for delivered-by-fallback alerts', function () {
        FsmtpTest::assertSame(
            '[' . fluentMailSiteTitle() . '] Failed to send email',
            NotificationHelper::getNotificationHeading(false),
            'plain failure notification heading'
        );
        FsmtpTest::assertSame(
            '[' . fluentMailSiteTitle() . '] Email sent via fallback after primary failure',
            NotificationHelper::getNotificationHeading(true),
            'fallback notification heading'
        );
    });

    FsmtpTest::case('the alert log link is the one already delivered: failed emails for a failure, the whole log after a fallback', function () {
        // resources/admin/routes.js: these hashes sit in alerts people have already received.
        FsmtpTest::assertSame(
            admin_url('options-general.php?page=fluent-mail#/logs?per_page=10&page=1&status=failed&search='),
            NotificationHelper::getLogsUrl(false),
            'failure log link'
        );
        FsmtpTest::assertSame(
            admin_url('options-general.php?page=fluent-mail#/logs?per_page=10&page=1&search='),
            NotificationHelper::getLogsUrl(true),
            'fallback log link'
        );
    });

    FsmtpTest::case('slack alert block gains fallback wording and a plain logs link when delivered by fallback', function () {
        $handler = new class {
            public function getSetting($key) { return 'smtp'; }
        };
        $logData = [
            'to'       => maybe_serialize([['email' => 'person@example.test', 'name' => 'Person']]),
            'subject'  => 'Suite slack subject',
            'response' => maybe_serialize(['message' => 'primary connection refused']),
        ];

        $failed = NotificationHelper::formatSlackMessageBlock($handler, $logData);
        FsmtpTest::assertSame('[' . fluentMailSiteTitle() . '] Failed to send email', $failed['text'], 'failed slack heading');
        FsmtpTest::assert(
            strpos($failed['blocks'][3]['text']['text'], 'status=failed') !== false,
            'failed slack logs link keeps the failed filter'
        );
        FsmtpTest::assert(
            strpos($failed['blocks'][3]['text']['text'], 'View Failed Email(s)') !== false,
            'failed slack logs link label'
        );

        $fallback = NotificationHelper::formatSlackMessageBlock($handler, $logData, true);
        FsmtpTest::assertSame(
            '[' . fluentMailSiteTitle() . '] Email sent via fallback after primary failure',
            $fallback['text'],
            'fallback slack heading'
        );
        FsmtpTest::assert(
            strpos($fallback['blocks'][3]['text']['text'], 'status=failed') === false,
            'fallback slack logs link drops the failed filter'
        );
        FsmtpTest::assert(
            strpos($fallback['blocks'][3]['text']['text'], 'View Email Logs') !== false,
            'fallback slack logs link label'
        );
        FsmtpTest::assert(
            strpos($fallback['blocks'][2]['text']['text'], 'primary connection refused') !== false,
            'fallback slack shows the primary error message'
        );
    });

    FsmtpTest::case('discord alert block gains fallback wording and a plain logs link when delivered by fallback', function () {
        $handler = new class {
            public function getSetting($key) { return 'smtp'; }
        };
        $logData = [
            'to'       => maybe_serialize([['email' => 'person@example.test', 'name' => 'Person']]),
            'subject'  => 'Suite discord subject',
            'response' => maybe_serialize(['message' => 'primary connection refused']),
        ];

        $failed = NotificationHelper::formatDiscordMessageBlock($handler, $logData);
        FsmtpTest::assert(
            strpos($failed, '## [' . fluentMailSiteTitle() . '] Failed to send email') === 0,
            'failed discord heading'
        );
        FsmtpTest::assert(strpos($failed, 'status=failed') !== false, 'failed discord logs link keeps the failed filter');

        $fallback = NotificationHelper::formatDiscordMessageBlock($handler, $logData, true);
        FsmtpTest::assert(
            strpos($fallback, '## [' . fluentMailSiteTitle() . '] Email sent via fallback after primary failure') === 0,
            'fallback discord heading'
        );
        FsmtpTest::assert(strpos($fallback, 'status=failed') === false, 'fallback discord logs link drops the failed filter');
        FsmtpTest::assert(strpos($fallback, 'View Email Logs') !== false, 'fallback discord logs link label');
        FsmtpTest::assert(strpos($fallback, 'primary connection refused') !== false, 'fallback discord shows the primary error message');
    });

    FsmtpTest::case('pushover alert body gains a plain logs link when delivered by fallback', function () {
        $handler = new class {
            public function getSetting($key) { return 'smtp'; }
        };
        $logData = [
            'to'       => maybe_serialize([['email' => 'person@example.test', 'name' => 'Person']]),
            'subject'  => 'Suite pushover subject',
            'response' => maybe_serialize(['message' => 'primary connection refused']),
        ];

        $failed = NotificationHelper::formatPushoverMessage($handler, $logData);
        FsmtpTest::assert(strpos($failed, 'status=failed') !== false, 'failed pushover logs link keeps the failed filter');
        FsmtpTest::assert(strpos($failed, 'View Failed Email(s)') !== false, 'failed pushover logs link label');

        $fallback = NotificationHelper::formatPushoverMessage($handler, $logData, true);
        FsmtpTest::assert(strpos($fallback, 'status=failed') === false, 'fallback pushover logs link drops the failed filter');
        FsmtpTest::assert(strpos($fallback, 'View Email Logs') !== false, 'fallback pushover logs link label');
        FsmtpTest::assert(strpos($fallback, 'primary connection refused') !== false, 'fallback pushover shows the primary error message');
    });

    FsmtpTest::case('pushover alert accepts a custom title without breaking the default', function () {
        $captured = [];
        $recorder = function ($preempt, $args, $url) use (&$captured) {
            if (strpos((string)$url, 'api.pushover.net') !== false) {
                $captured[] = $args['body'];
                return [
                    'response' => ['code' => 200],
                    'body'     => wp_json_encode(['status' => 1]),
                ];
            }
            return $preempt;
        };
        add_filter('pre_http_request', $recorder, 1, 3);

        try {
            NotificationHelper::sendPushoverMessage('suite body', 'suite-token', 'suite-user', true, 1);
            FsmtpTest::assertSame(
                '[' . fluentMailSiteTitle() . '] Failed to send email',
                isset($captured[0]['title']) ? $captured[0]['title'] : '',
                'default pushover title'
            );

            NotificationHelper::sendPushoverMessage('suite body', 'suite-token', 'suite-user', true, 1, 'Suite Custom Title');
            FsmtpTest::assertSame(
                'Suite Custom Title',
                isset($captured[1]['title']) ? $captured[1]['title'] : '',
                'custom pushover title'
            );
        } finally {
            remove_filter('pre_http_request', $recorder, 1);
        }
    });
};
