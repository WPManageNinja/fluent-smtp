<?php

use FluentMail\App\Services\Mailer\Providers\ToSend\Handler as ToSendHandler;

return function () {
    /*
     * toSend's GET /v2/info `billing` block, shown in the connection's info panel:
     * plan rows always, a notice only when sending is paused or a trial or free
     * access ends within 30 days, nothing when the block is missing. The key goes
     * in the Authorization header, never the URL.
     */
    $now = strtotime('2026-12-07T00:00:00Z');
    $day = DAY_IN_SECONDS;
    $iso = function ($time) { return gmdate('Y-m-d\TH:i:s\Z', $time); };
    $labels = function ($summary) { return array_column($summary['rows'], 0); };

    FsmtpTest::case('toSend billing: a missing, empty, legacy or unknown block shows nothing', function () use ($now) {
        foreach ([null, [], 'x', ['status' => 'legacy', 'can_send' => true], ['status' => 'enterprise'], ['status' => ['trial']]] as $billing) {
            FsmtpTest::assertSame(null, ToSendHandler::billingSummary($billing, $now), wp_json_encode($billing));
        }
    });

    FsmtpTest::case('toSend billing: a trial ending within 30 days gets the plum notice with the emails left', function () use ($now, $day, $iso, $labels) {
        $s = ToSendHandler::billingSummary(['status' => 'trial', 'valid_until' => $iso($now + 10 * $day), 'trial_emails_left' => 3200, 'can_send' => true], $now);
        FsmtpTest::assertSame(['Plan', 'Sending stops on', 'Trial emails left'], $labels($s), 'rows');
        FsmtpTest::assertSame('Free trial', $s['rows'][0][1], 'plan label');
        FsmtpTest::assertSame('info', $s['notice']['tone'] ?? null, 'notice tone');
        FsmtpTest::assert(strpos($s['notice']['text'], '3,200') !== false, 'emails left: ' . $s['notice']['text']);
        FsmtpTest::assertSame('https://dash.tosend.com/app/billing', $s['subscribe_url'], 'subscribe link');
    });

    FsmtpTest::case('toSend billing: more than 30 days left shows the rows and no notice', function () use ($now, $day, $iso, $labels) {
        $s = ToSendHandler::billingSummary(['status' => 'comped', 'valid_until' => $iso($now + 200 * $day), 'trial_emails_left' => null, 'can_send' => true], $now);
        FsmtpTest::assertSame(['Plan', 'Free access until'], $labels($s), 'rows');
        FsmtpTest::assertSame('Free access', $s['rows'][0][1], 'plan label');
        FsmtpTest::assertSame(null, $s['notice'], 'no notice');
    });

    FsmtpTest::case('toSend billing: a subscribed account is a paid plan with no date and no notice', function () use ($now) {
        $s = ToSendHandler::billingSummary(['status' => 'subscribed', 'valid_until' => null, 'trial_emails_left' => null, 'can_send' => true], $now);
        FsmtpTest::assertSame([['Plan', 'Paid plan']], $s['rows'], 'rows');
        FsmtpTest::assertSame(null, $s['notice'], 'no notice');
    });

    FsmtpTest::case('toSend billing: can_send false is a red "Sending is paused" notice', function () use ($now, $day, $iso, $labels) {
        $s = ToSendHandler::billingSummary(['status' => 'trial', 'valid_until' => $iso($now - 2 * $day), 'trial_emails_left' => 0, 'can_send' => false], $now);
        FsmtpTest::assertSame('danger', $s['notice']['tone'] ?? null, 'tone');
        FsmtpTest::assertSame('Sending is paused.', $s['notice']['title'], 'title');
        FsmtpTest::assert(in_array('Trial ended on', $labels($s), true), 'past date reads as ended');
        FsmtpTest::assert(strpos($s['notice']['text'], 'trial has ended') !== false, 'ended text');
        $s = ToSendHandler::billingSummary(['status' => 'unsubscribed', 'valid_until' => null, 'can_send' => false], $now);
        FsmtpTest::assertSame('No active plan', $s['rows'][0][1], 'unsubscribed label');
        FsmtpTest::assertSame('danger', $s['notice']['tone'] ?? null, 'unsubscribed paused');
    });

    FsmtpTest::case('toSend /v2/info sends the key in the Authorization header, not the URL, and the panel shows the plan', function () use ($now, $day, $iso) {
        $key = 'tsend_suite_' . FsmtpTest::uniq();
        $seen = [];
        FsmtpTest::interceptHttp(function ($url, $args) use (&$seen, $iso, $day) {
            if (strpos($url, 'https://api.tosend.com/') !== 0) {
                return null;
            }
            $seen[] = ['url' => $url, 'headers' => $args['headers'] ?? []];
            return ['headers' => [], 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null, 'body' => wp_json_encode([
                'account' => ['monthly_email_limit' => 12500],
                'domains' => [['domain_name' => 'example.test', 'verification_status' => 'verified']],
                'billing' => ['status' => 'trial', 'valid_until' => $iso(time() + 5 * $day), 'trial_emails_left' => 42, 'can_send' => true],
            ])];
        });
        try {
            $info = (new ToSendHandler())->getConnectionInfo([
                'provider' => 'tosend', 'key_store' => 'db', 'api_key' => $key,
                'sender_email' => 'hello@example.test', 'sender_name' => 'Suite', 'force_from_name' => 'no',
            ]);
        } finally {
            FsmtpTest::interceptHttp();
        }

        FsmtpTest::assert(count($seen) >= 1, 'info was requested');
        foreach ($seen as $request) {
            FsmtpTest::assert(strpos($request['url'], $key) === false && stripos($request['url'], 'api_key') === false, 'key not in the URL: ' . $request['url']);
            FsmtpTest::assertSame('Bearer ' . $key, $request['headers']['Authorization'] ?? null, 'Bearer header');
        }
        $html = (string) ($info['info'] ?? '');
        FsmtpTest::assert(strpos($html, 'fss_tosend_billing_notice is_info') !== false, 'trial notice rendered');
        FsmtpTest::assert(strpos($html, 'Free trial') !== false && strpos($html, 'Trial emails left') !== false, 'plan rows rendered');
    });
    FsmtpTest::case('toSend billing: the date is shown in the site timezone', function () {
        $saved = get_option('timezone_string');
        update_option('timezone_string', 'America/New_York');
        try {
            // 02:00 UTC on Dec 8 is the evening of Dec 7 in New York.
            $s = ToSendHandler::billingSummary(['status' => 'trial', 'valid_until' => '2026-12-08T02:00:00Z', 'trial_emails_left' => 1, 'can_send' => true], strtotime('2026-12-01T00:00:00Z'));
            FsmtpTest::assertSame(wp_date(get_option('date_format') ?: 'F j, Y', strtotime('2026-12-07T21:00:00-05:00')), $s['rows'][1][1], 'local date');
        } finally {
            update_option('timezone_string', $saved);
        }
    });

    FsmtpTest::case('help steps: a translation cannot add markup', function () {
        $inject = function ($translation, $text, $domain) {
            return $domain === 'fluent-smtp' && strpos($text, 'Paste it here and save.') === 0 ? '<img src=x onerror=alert(1)>' : $translation;
        };
        add_filter('gettext', $inject, 10, 3);
        try {
            $providers = include FLUENTMAIL_PLUGIN_PATH . 'app/Services/Mailer/Providers/config.php';
        } finally {
            remove_filter('gettext', $inject, 10);
        }
        $steps = implode("\n", (array) $providers['providers']['sendgrid']['help']['steps']) . implode("\n", (array) $providers['providers']['tosend']['help']['steps']);
        FsmtpTest::assert(strpos($steps, '<img') === false, 'no raw tag from a translation');
        FsmtpTest::assert(strpos($steps, '&lt;img') !== false, 'the translation is escaped');
        FsmtpTest::assert(strpos($providers['providers']['tosend']['help']['steps'][1], '<a href="https://dash.tosend.com/app/api-keys"') !== false, 'the plugin\'s own link is kept');
    });
    FsmtpTest::case('toSend billing: a trial out of emails before its end date is paused with no "stops on" date', function () use ($now, $day, $iso, $labels) {
        $s = ToSendHandler::billingSummary(['status' => 'trial', 'valid_until' => $iso($now + 20 * $day), 'trial_emails_left' => 0, 'can_send' => false], $now);
        FsmtpTest::assertSame('danger', $s['notice']['tone'] ?? null, 'paused');
        FsmtpTest::assert(strpos($s['notice']['text'], 'emails are used up') !== false, 'text: ' . $s['notice']['text']);
        FsmtpTest::assert(!in_array('Sending stops on', $labels($s), true), 'no future "stops on"');
        FsmtpTest::assert(in_array('Trial ends on', $labels($s), true), 'the date is the trial end');
    });
    FsmtpTest::case('toSend billing: a pause with no proven cause gets a neutral notice', function () use ($now, $day, $iso) {
        foreach ([
            'trial with emails left' => ['status' => 'trial', 'valid_until' => $iso($now + 20 * $day), 'trial_emails_left' => 900, 'can_send' => false],
            'free access, future date' => ['status' => 'comped', 'valid_until' => $iso($now + 90 * $day), 'trial_emails_left' => null, 'can_send' => false],
            'subscribed, payment on hold' => ['status' => 'subscribed', 'valid_until' => null, 'trial_emails_left' => null, 'can_send' => false],
        ] as $label => $billing) {
            $s = ToSendHandler::billingSummary($billing, $now);
            FsmtpTest::assertSame('Sending is paused.', $s['notice']['title'] ?? null, $label . ': title');
            FsmtpTest::assertSame('Check your plan in the toSend dashboard to keep sending.', $s['notice']['text'], $label . ': neutral text');
        }
        $s = ToSendHandler::billingSummary(['status' => 'comped', 'valid_until' => $iso($now - $day), 'can_send' => false], $now);
        FsmtpTest::assert(strpos($s['notice']['text'], 'free access has ended') !== false, 'ended free access names it');
    });
};
