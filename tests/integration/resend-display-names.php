<?php

return function () {
    /*
     * Logger::resendEmailFromLog() rebuilds the Cc, Bcc and Reply-To headers
     * from the logged headers column, which stores each address with its
     * display name. Each case resends a row from an isolated table and reads
     * the addresses PHPMailer was given at phpmailer_init, after wp_mail() has
     * parsed the rebuilt headers.
     */
    $resend = function (array $headers, $type = 'retry', array $recipients = []) {
        $table = FsmtpFactory::emailLogTable();
        $id = FsmtpFactory::insertLog($table, [
            'to'          => serialize([['email' => 'to@example.test', 'name' => 'Suite To']]),
            'from'        => 'Suite Sender <sender@example.test>',
            'body'        => 'body',
            'status'      => $type === 'resend' ? 'sent' : 'failed',
            'headers'     => serialize(array_merge(['content-type' => 'text/plain'], $headers)),
            'attachments' => serialize([]),
            'extra'       => serialize(['provider' => 'smtp']),
        ]);

        $seen = null;
        $listener = function ($phpmailer) use (&$seen) {
            $pairs = function ($list) {
                return array_map(function ($address) {
                    return [$address[0], $address[1]];
                }, array_values($list));
            };
            $seen = [
                'cc'       => $pairs($phpmailer->getCcAddresses()),
                'bcc'      => $pairs($phpmailer->getBccAddresses()),
                'reply-to' => $pairs($phpmailer->getReplyToAddresses()),
            ];
        };
        $redirect = FsmtpFactory::productionLogTableRedirect($table);

        add_action('phpmailer_init', $listener, PHP_INT_MAX);
        add_filter('query', $redirect, PHP_INT_MAX);
        try {
            FsmtpFactory::loggerForTable($table)->resendEmailFromLog($id, $type, $recipients);
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            remove_action('phpmailer_init', $listener, PHP_INT_MAX);
        }

        FsmtpTest::assert($seen !== null, 'phpmailer_init did not fire during the resend');

        return $seen;
    };

    FsmtpTest::case('Retry and Resend keep the display names of Cc, Bcc and Reply-To addresses', function () use ($resend) {
        FsmtpTest::assertMailSimulationActive();

        foreach (['retry', 'resend', 'check_realtime'] as $type) {
            $seen = $resend([
                'cc'       => [['email' => 'carol@example.test', 'name' => 'Carol Example'], ['email' => 'dan@example.test', 'name' => 'Dan Example']],
                'bcc'      => [['email' => 'bob@example.test', 'name' => 'Bob Example']],
                'reply-to' => [['email' => 'reply@example.test', 'name' => 'Rita Reply']],
            ], $type);

            FsmtpTest::assertSame([['carol@example.test', 'Carol Example'], ['dan@example.test', 'Dan Example']], $seen['cc'], $type . ': Cc');
            FsmtpTest::assertSame([['bob@example.test', 'Bob Example']], $seen['bcc'], $type . ': Bcc');
            FsmtpTest::assertSame([['reply@example.test', 'Rita Reply']], $seen['reply-to'], $type . ': Reply-To');
        }
    });

    FsmtpTest::case('a display name with a comma stays one address on resend', function () use ($resend) {
        $seen = $resend([
            'cc'       => [['email' => 'smith@example.test', 'name' => 'Smith, Jr.'], ['email' => 'carol@example.test', 'name' => 'Carol Example']],
            'reply-to' => [['email' => 'support@example.test', 'name' => 'Support, Team']],
        ]);

        FsmtpTest::assertSame([['smith@example.test', 'Smith, Jr.'], ['carol@example.test', 'Carol Example']], $seen['cc'], 'Cc');
        FsmtpTest::assertSame([['support@example.test', 'Support, Team']], $seen['reply-to'], 'Reply-To');
    });

    FsmtpTest::case('a display name with angle brackets or quotes keeps its address on resend', function () use ($resend) {
        $seen = $resend([
            'cc'       => [['email' => 'west@example.test', 'name' => 'Sales <West>'], ['email' => 'quote@example.test', 'name' => 'The "Best" Team']],
            'reply-to' => [['email' => 'reply@example.test', 'name' => 'Support <Team>, EU']],
        ]);

        FsmtpTest::assertSame([['west@example.test', 'Sales <West>'], ['quote@example.test', 'The "Best" Team']], $seen['cc'], 'Cc');
        FsmtpTest::assertSame([['reply@example.test', 'Support <Team>, EU']], $seen['reply-to'], 'Reply-To');
    });

    FsmtpTest::case('a display name with literal quotes, backslashes and a comma round-trips unchanged', function () use ($resend) {
        $seen = $resend([
            'cc'       => [
                ['email' => 'smith@example.test', 'name' => '"Smith, Jr."'],
                ['email' => 'quoted@example.test', 'name' => '"Quoted"'],
                ['email' => 'slash@example.test', 'name' => 'Back\\slash, Co'],
            ],
            'reply-to' => [['email' => 'reply@example.test', 'name' => 'She said "hi", then left']],
        ]);

        FsmtpTest::assertSame([
            ['smith@example.test', '"Smith, Jr."'],
            ['quoted@example.test', '"Quoted"'],
            ['slash@example.test', 'Back\\slash, Co'],
        ], $seen['cc'], 'Cc');
        FsmtpTest::assertSame([['reply@example.test', 'She said "hi", then left']], $seen['reply-to'], 'Reply-To');
    });

    FsmtpTest::case('addresses logged without a display name resend as bare addresses', function () use ($resend) {
        $seen = $resend([
            'cc'       => [['email' => 'carol@example.test'], ['email' => 'dan@example.test', 'name' => '']],
            'reply-to' => [['email' => 'reply@example.test']],
        ]);

        FsmtpTest::assertSame([['carol@example.test', ''], ['dan@example.test', '']], $seen['cc'], 'Cc');
        FsmtpTest::assertSame([['reply@example.test', '']], $seen['reply-to'], 'Reply-To');
    });

    FsmtpTest::case('a resend to other recipients keeps the Reply-To display name and drops Cc and Bcc', function () use ($resend) {
        $seen = $resend([
            'cc'       => [['email' => 'carol@example.test', 'name' => 'Carol Example']],
            'bcc'      => [['email' => 'bob@example.test', 'name' => 'Bob Example']],
            'reply-to' => [['email' => 'reply@example.test', 'name' => 'Rita Reply']],
        ], 'resend', ['other@example.test']);

        FsmtpTest::assertSame([], $seen['cc'], 'Cc');
        FsmtpTest::assertSame([], $seen['bcc'], 'Bcc');
        FsmtpTest::assertSame([['reply@example.test', 'Rita Reply']], $seen['reply-to'], 'Reply-To');
    });
};
