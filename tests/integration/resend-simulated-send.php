<?php

if (!class_exists('FsmtpSuiteLoggingSimulator')) {
    // Logs regardless of FLUENTMAIL_LOG_OFF: an earlier resend in this process
    // defines that constant, and these cases are about what the log row holds.
    class FsmtpSuiteLoggingSimulator extends \FluentMail\App\Services\Mailer\Providers\Simulator\Handler
    {
        protected function shouldBeLogged($status)
        {
            return true;
        }
    }
}

/*
 * A simulated email is resent from the log once simulation is turned off, to
 * deliver it for real. It must be logged the way a real send is logged, or the
 * resend loses the From name, Cc, Bcc and Reply-To, and replays the custom
 * headers under their numeric array keys ("0: X-Header, value").
 */
return function () {
    FsmtpTest::requirePhpMailer();

    $customHeaders = [
        ['key' => 'X-Suite-First', 'value' => 'first-value'],
        ['key' => 'List-Unsubscribe', 'value' => '<https://example.test/unsubscribe>'],
    ];

    /* Simulate one send through the Simulator handler, logged into an isolated table; return the row. */
    $simulate = function ($table, $fromName = 'Suite Sender', $subject = null) use ($customHeaders) {
        global $wpdb;

        $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->CharSet = 'UTF-8';
        $mailer->setFrom('sender@example.test', $fromName);
        $mailer->addAddress('to@example.test', 'Suite To');
        $mailer->addCC('cc@example.test', 'Suite Cc');
        $mailer->addBCC('bcc@example.test');
        $mailer->addReplyTo('reply@example.test', 'Suite Reply');
        $mailer->Subject = $subject !== null ? $subject : 'simulated ' . FsmtpTest::uniq();
        $mailer->isHTML(true);
        $mailer->Body = '<p>simulated body</p>';
        foreach ($customHeaders as $header) {
            $mailer->addCustomHeader($header['key'], $header['value']);
        }

        $redirect = FsmtpFactory::productionLogTableRedirect($table);
        add_filter('query', $redirect, PHP_INT_MAX);
        try {
            $result = (new FsmtpSuiteLoggingSimulator())->setPhpMailer($mailer)->send();
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
        }

        FsmtpTest::assertSame(true, $result, 'Simulator send result');

        $row = $wpdb->get_row("SELECT * FROM `{$table}` ORDER BY id DESC LIMIT 1", ARRAY_A);
        FsmtpTest::assert(is_array($row), 'the simulated send was logged');

        foreach (['to', 'headers', 'extra', 'response'] as $column) {
            $row[$column] = unserialize($row[$column], ['allowed_classes' => false]);
        }

        return $row;
    };

    /* Resend a logged row (simulation stays on, so it reaches the Simulator); return what PHPMailer was given. */
    $resend = function ($table, $id, $from = '') {
        $seen = null;
        $listener = function ($phpmailer) use (&$seen) {
            $seen = [
                'subject'   => $phpmailer->Subject,
                'from'      => $phpmailer->From,
                'from-name' => $phpmailer->FromName,
                'cc'        => array_column($phpmailer->getCcAddresses(), 0),
                'bcc'       => array_column($phpmailer->getBccAddresses(), 0),
                'reply-to'  => array_column($phpmailer->getReplyToAddresses(), 0),
                'headers'   => array_map(function ($header) {
                    return ['key' => $header[0], 'value' => $header[1]];
                }, array_values($phpmailer->getCustomHeaders())),
            ];
        };
        $redirect = FsmtpFactory::productionLogTableRedirect($table);

        add_action('phpmailer_init', $listener, PHP_INT_MAX);
        add_filter('query', $redirect, PHP_INT_MAX);
        try {
            FsmtpFactory::loggerForTable($table)->resendEmailFromLog($id, 'resend', [], $from);
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            remove_action('phpmailer_init', $listener, PHP_INT_MAX);
        }

        FsmtpTest::assert($seen !== null, 'phpmailer_init did not fire during the resend');

        return $seen;
    };

    $emails = function ($list) {
        return array_column((array) $list, 'email');
    };

    FsmtpTest::case('a simulated send logs the From name, Cc, Bcc, Reply-To and custom headers as a real send does', function () use ($simulate, $customHeaders, $emails) {
        FsmtpTest::assertMailSimulationActive();

        $row = $simulate(FsmtpFactory::emailLogTable());

        FsmtpTest::assertSame('Suite Sender <sender@example.test>', $row['from'], 'From');
        FsmtpTest::assertSame(['to@example.test'], $emails($row['to']), 'To');
        FsmtpTest::assertSame(['cc@example.test'], $emails($row['headers']['cc']), 'Cc');
        FsmtpTest::assertSame(['bcc@example.test'], $emails($row['headers']['bcc']), 'Bcc');
        FsmtpTest::assertSame(['reply@example.test'], $emails($row['headers']['reply-to']), 'Reply-To');
        FsmtpTest::assertSame('text/html', $row['headers']['content-type'], 'content type');
        FsmtpTest::assert(!array_key_exists(0, $row['headers']), 'no custom header is logged under a numeric key');
        FsmtpTest::assertSame($customHeaders, $row['extra']['custom_headers'], 'custom headers');
        FsmtpTest::assertSame('Simulator', $row['extra']['provider'], 'provider');
        FsmtpTest::assertSame('sent', $row['status'], 'status');
    });

    FsmtpTest::case('resending a simulated send replays its From name, Cc, Bcc, Reply-To and custom headers', function () use ($simulate, $resend, $customHeaders) {
        FsmtpTest::assertMailSimulationActive();

        $table = FsmtpFactory::emailLogTable();
        $seen = $resend($table, $simulate($table)['id']);

        FsmtpTest::assertSame('sender@example.test', $seen['from'], 'From');
        FsmtpTest::assertSame('Suite Sender', $seen['from-name'], 'From name');
        FsmtpTest::assertSame(['cc@example.test'], $seen['cc'], 'Cc');
        FsmtpTest::assertSame(['bcc@example.test'], $seen['bcc'], 'Bcc');
        FsmtpTest::assertSame(['reply@example.test'], $seen['reply-to'], 'Reply-To');
        FsmtpTest::assertSame($customHeaders, $seen['headers'], 'custom headers');
    });

    FsmtpTest::case('a From name with angle brackets keeps its address and name on resend', function () use ($simulate, $resend) {
        FsmtpTest::assertMailSimulationActive();

        $table = FsmtpFactory::emailLogTable();
        $seen = $resend($table, $simulate($table, 'Sales <West>')['id']);

        FsmtpTest::assertSame('sender@example.test', $seen['from'], 'From');
        FsmtpTest::assertSame('Sales <West>', $seen['from-name'], 'From name');
    });

    FsmtpTest::case('a From name with literal quotes, commas or backslashes round-trips unchanged on resend', function () use ($simulate, $resend) {
        FsmtpTest::assertMailSimulationActive();

        foreach (['"Quoted"', '"Smith, Jr."', 'Doe, John', 'Back\\slash', 'She said "hi"'] as $name) {
            $table = FsmtpFactory::emailLogTable();
            $seen = $resend($table, $simulate($table, $name)['id']);

            FsmtpTest::assertSame('sender@example.test', $seen['from'], $name . ': From');
            FsmtpTest::assertSame($name, $seen['from-name'], $name . ': From name');
        }
    });

    FsmtpTest::case('a resend with another sender uses its name exactly, and logs that sender unquoted', function () use ($simulate, $resend) {
        FsmtpTest::assertMailSimulationActive();
        global $wpdb;

        foreach (['Suite Other', '"Smith, Jr."', 'Sales <West>'] as $name) {
            $table = FsmtpFactory::emailLogTable();
            $id = $simulate($table)['id'];
            $from = $name . ' <other@example.test>';
            $seen = $resend($table, $id, $from);

            FsmtpTest::assertSame('other@example.test', $seen['from'], $name . ': From');
            FsmtpTest::assertSame($name, $seen['from-name'], $name . ': From name');
            FsmtpTest::assertSame($from, $wpdb->get_var($wpdb->prepare("SELECT `from` FROM `{$table}` WHERE id = %d", $id)), $name . ': logged From');
        }

        // Without another sender, the logged one stays as it is.
        $table = FsmtpFactory::emailLogTable();
        $row = $simulate($table, 'Doe, John');
        $resend($table, $row['id']);
        FsmtpTest::assertSame($row['from'], $wpdb->get_var($wpdb->prepare("SELECT `from` FROM `{$table}` WHERE id = %d", $row['id'])), 'logged From after a plain resend');
    });

    FsmtpTest::case('the subject is logged and resent as sent, angle brackets and ampersands included', function () use ($simulate, $resend) {
        FsmtpTest::assertMailSimulationActive();

        $subject = 'Order <123> & more';
        $table = FsmtpFactory::emailLogTable();
        $row = $simulate($table, 'Suite Sender', $subject);
        $seen = $resend($table, $row['id']);

        FsmtpTest::assertSame($subject, $row['subject'], 'logged subject');
        FsmtpTest::assertSame($subject, $seen['subject'], 'resent subject');
    });

    FsmtpTest::case('wp_mail() unquotes a quoted From name and keeps quotes inside a name', function () {
        FsmtpTest::assertMailSimulationActive();

        foreach ([
            '"Doe, John" <sender@example.test>'   => 'Doe, John',
            'The "Best" Team <sender@example.test>' => 'The "Best" Team',
            'Plain Name <sender@example.test>'      => 'Plain Name',
        ] as $header => $expected) {
            $seen = null;
            $listener = function ($phpmailer) use (&$seen) {
                $seen = [$phpmailer->From, $phpmailer->FromName];
            };
            add_action('phpmailer_init', $listener, PHP_INT_MAX);
            add_filter('fluentmail_will_log_email', '__return_false', PHP_INT_MAX);
            try {
                wp_mail('to@example.test', 'from name ' . FsmtpTest::uniq(), 'body', ['From: ' . $header]);
            } finally {
                remove_filter('fluentmail_will_log_email', '__return_false', PHP_INT_MAX);
                remove_action('phpmailer_init', $listener, PHP_INT_MAX);
            }

            FsmtpTest::assertSame(['sender@example.test', $expected], $seen, $header);
        }
    });

    FsmtpTest::case('the Slack alert shows the subject as text, not as a Slack link or entity', function () {
        $handler = new \FluentMail\App\Services\Mailer\Providers\Simulator\Handler();
        $message = \FluentMail\App\Services\NotificationHelper::formatSlackMessageBlock($handler, [
            'to'       => 'to@example.test',
            'subject'  => 'Order <123> & <https://example.test|click> &lt;kept&gt;',
            'response' => serialize(['message' => 'failed']),
        ]);

        $text = '';
        foreach ($message['blocks'][1]['fields'] as $field) {
            if (strpos($field['text'], 'Order') !== false) {
                $text = $field['text'];
            }
        }

        FsmtpTest::assert(strpos($text, 'Order &lt;123&gt; &amp; &lt;https://example.test|click&gt; &amp;lt;kept&amp;gt;') !== false, 'escaped subject in: ' . $text);
    });
};
