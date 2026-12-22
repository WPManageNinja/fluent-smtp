<?php

use FluentMail\App\Hooks\Handlers\SchedulerHandler;

/**
 * The alert channels that post JSON: Slack, Discord, Microsoft Teams and the webhook.
 *
 * Driven through the real routes and the real scheduler handler. Stored
 * settings come from pre_option filters, writes are caught before they reach
 * the table, and the HTTP interceptor answers every request, so nothing is
 * stored and nothing leaves the process.
 */
return function () {
    $option = '_fluent_smtp_notify_settings';
    $channels = [
        'slack'   => ['status' => 'yes', 'token' => '', 'webhook_url' => 'https://slack.example.test/hook'],
        'discord' => ['status' => 'yes', 'channel_name' => 'suite', 'webhook_url' => 'https://discord.example.test/hook'],
        'teams'   => ['status' => 'yes', 'webhook_url' => 'https://teams.example.test/hook'],
        'webhook' => ['status' => 'yes', 'webhook_url' => 'https://webhook.example.test/hook'],
    ];

    /** Run something with the channels stored, and return its result, the requests it made and the settings it tried to save. */
    $run = function ($callback, $stored, $answer) use ($option) {
        $saved = null;
        $read = function () use ($stored) {
            return $stored;
        };
        $write = function ($new, $old) use (&$saved) {
            $saved = $new;
            return $old;
        };
        $never = function () {
            return 0;
        };
        $keep = function ($new, $old) {
            return $old;
        };
        add_filter('pre_option_' . $option, $read, PHP_INT_MAX);
        add_filter('pre_update_option_' . $option, $write, PHP_INT_MAX, 2);
        add_filter('pre_option__fsmtp_last_notification_sent', $never, PHP_INT_MAX);
        add_filter('pre_update_option__fsmtp_last_notification_sent', $keep, PHP_INT_MAX, 2);
        FsmtpTest::interceptHttp(function () use ($answer) {
            return ['headers' => [], 'cookies' => [], 'response' => ['code' => $answer[0], 'message' => ''], 'body' => $answer[1]];
        });

        try {
            $result = $callback();
            $requests = FsmtpTest::httpRequests();
        } finally {
            FsmtpTest::releaseHttpInterceptor();
            remove_filter('pre_option_' . $option, $read, PHP_INT_MAX);
            remove_filter('pre_update_option_' . $option, $write, PHP_INT_MAX);
            remove_filter('pre_option__fsmtp_last_notification_sent', $never, PHP_INT_MAX);
            remove_filter('pre_update_option__fsmtp_last_notification_sent', $keep, PHP_INT_MAX);
        }

        return ['result' => $result, 'requests' => $requests, 'saved' => $saved];
    };

    $test = function ($channel, $answer) use ($run, $channels) {
        return $run(function () use ($channel) {
            return FsmtpTest::ajax('POST', 'settings/' . $channel . '/send-test');
        }, ['active_channel' => [$channel], $channel => $channels[$channel]], $answer);
    };

    /** The channel in a request, and the JSON it posted. */
    $byChannel = function ($requests) {
        $posted = [];
        foreach ($requests as $request) {
            $posted[strtok(wp_parse_url($request['url'], PHP_URL_HOST), '.')] = json_decode($request['args']['body'], true);
        }
        return $posted;
    };

    /** All text of a Teams card, one line per block. */
    $cardText = function ($message) {
        return implode("\n", array_map(function ($block) {
            return implode('', array_column($block['inlines'], 'text'));
        }, $message['attachments'][0]['content']['body']));
    };

    foreach (array_keys($channels) as $channel) {
        FsmtpTest::case('a test message the ' . $channel . ' channel refuses is reported as a failure', function () use ($channel, $test) {
            $refused = $test($channel, [404, 'no_service']);
            $message = $refused['result']['data']['data']['message'];

            FsmtpTest::assertSame(false, $refused['result']['data']['success'], 'success flag');
            FsmtpTest::assert(false !== strpos($message, 'HTTP 404'), 'names the status: ' . $message);
            // The admin picks the webhook's host, so what that host answers is not repeated.
            FsmtpTest::assertSame(in_array($channel, ['slack', 'discord'], true), false !== strpos($message, 'no_service'), 'the answer is shown: ' . $message);

            // Teams answers 202, Discord 204.
            $accepted = $test($channel, [202, '']);
            FsmtpTest::assertSame(true, $accepted['result']['data']['success'], 'an accepted message');
        });
    }

    FsmtpTest::case('the Teams test is an Adaptive Card and the webhook test has the keys of an alert', function () use ($test, $byChannel, $cardText) {
        $card = $byChannel($test('teams', [202, ''])['requests'])['teams'];
        FsmtpTest::assertSame('message', $card['type'], 'Teams message type');
        FsmtpTest::assertSame('application/vnd.microsoft.card.adaptive', $card['attachments'][0]['contentType'], 'Teams attachment type');
        FsmtpTest::assert(false !== strpos($cardText($card), site_url()), 'Teams test names the site');

        $payload = $byChannel($test('webhook', [200, ''])['requests'])['webhook'];
        FsmtpTest::assertSame(['version', 'event', 'time', 'title', 'message', 'site', 'provider', 'email', 'logs_url'], array_keys($payload), 'webhook keys');
        FsmtpTest::assertSame('test', $payload['event'], 'webhook event');
        FsmtpTest::assertSame(['to' => [], 'subject' => ''], $payload['email'], 'no email in a test');
    });

    $handler = new class {
        public function getSetting($key) { return 'smtp'; }
    };
    $failure = function ($method, $logData) use ($run, $channels, $handler, $byChannel) {
        return $run(function () use ($method, $logData, $handler) {
            (new SchedulerHandler())->$method(1, $handler, $logData);
        }, array_merge(['active_channel' => array_keys($channels)], $channels), [200, 'ok']);
    };

    FsmtpTest::case('a failed email reaches every channel', function () use ($failure, $byChannel, $cardText) {
        $logData = [
            'to'       => maybe_serialize([['email' => 'one@example.test', 'name' => 'One'], ['email' => 'two@example.test']]),
            'subject'  => 'Suite subject',
            'response' => maybe_serialize(['message' => 'connection refused']),
        ];
        $sent = $failure('maybeSendNotification', $logData);
        $posted = $byChannel($sent['requests']);
        FsmtpTest::assertSame(['slack', 'discord', 'teams', 'webhook'], array_keys($posted), 'channels reached');

        $text = $cardText($posted['teams']);
        foreach (['Failed to send email', site_url(), 'SMTP', 'one@example.test', 'Suite subject', 'connection refused'] as $part) {
            FsmtpTest::assert(false !== strpos($text, $part), 'Teams card has: ' . $part);
        }
        FsmtpTest::assert(false !== strpos($posted['teams']['attachments'][0]['content']['actions'][0]['url'], 'status=failed'), 'Teams button opens the failed emails');

        FsmtpTest::assertSame('email_failed', $posted['webhook']['event'], 'webhook event');
        FsmtpTest::assertSame('connection refused', $posted['webhook']['message'], 'webhook message');
        FsmtpTest::assertSame('smtp', $posted['webhook']['provider'], 'webhook provider');
        FsmtpTest::assertSame(['to' => ['one@example.test', 'two@example.test'], 'subject' => 'Suite subject'], $posted['webhook']['email'], 'webhook email');

        foreach ($sent['requests'] as $request) {
            FsmtpTest::assertSame(false, $request['args']['blocking'], 'an alert does not wait for an answer');
            FsmtpTest::assertSame(5, $request['args']['timeout'], 'but has time to get through');
            $anyHost = 1 === preg_match('#//(teams|webhook)\.#', $request['url']);
            FsmtpTest::assertSame($anyHost, !empty($request['args']['reject_unsafe_urls']), 'private addresses refused for ' . $request['url']);
        }

        $fallback = $byChannel($failure('maybeSendFallbackNotification', $logData)['requests']);
        FsmtpTest::assertSame('email_sent_via_fallback', $fallback['webhook']['event'], 'webhook event after a fallback');
        FsmtpTest::assert(false !== strpos($cardText($fallback['teams']), 'sent via fallback'), 'Teams heading after a fallback');
    });

    FsmtpTest::case('a visitor\'s subject cannot ping a channel, and a long error does not lose the alert', function () use ($failure, $byChannel) {
        $posted = $byChannel($failure('maybeSendNotification', [
            'to'       => maybe_serialize([['email' => 'one@example.test']]),
            'subject'  => '<!channel> @everyone [link](https://evil.example.test) ' . str_repeat('s', 500),
            'response' => maybe_serialize(['message' => '550 <one@example.test> ' . str_repeat('é', 5000)]),
        ])['requests']);

        $slack = $posted['slack']['blocks'];
        FsmtpTest::assert(false !== strpos($slack[1]['fields'][3]['text'], '&lt;!channel&gt;'), 'Slack mention is escaped');
        FsmtpTest::assert(false !== strpos($slack[2]['text']['text'], '550 &lt;one@example.test&gt;'), 'Slack error is escaped');
        FsmtpTest::assert(mb_strlen($slack[2]['text']['text']) <= 3000, 'Slack section limit');
        FsmtpTest::assert(mb_strlen($slack[1]['fields'][3]['text']) <= 2000, 'Slack field limit');
        FsmtpTest::assertSame(['parse' => []], $posted['discord']['allowed_mentions'], 'Discord mentions are off');
        FsmtpTest::assert(mb_strlen($posted['discord']['content']) <= 2000, 'Discord length limit');
        // TextRun shows Markdown as typed. TextBlock would make a link of it.
        foreach ($posted['teams']['attachments'][0]['content']['body'] as $block) {
            FsmtpTest::assertSame('RichTextBlock', $block['type'], 'Teams block type');
        }
        FsmtpTest::assert(mb_strlen($posted['webhook']['message']) > 5000, 'the webhook gets the whole error');
    });

    FsmtpTest::case('a connection that stopped working reaches Teams and the webhook', function () use ($run, $channels, $byChannel, $cardText) {
        $posted = $byChannel($run(function () {
            (new SchedulerHandler())->notifyUnhealthyConnections([['provider' => 'gmail', 'sender_email' => 'sender@example.test', 'message' => 'Token revoked']]);
        }, array_merge(['active_channel' => ['teams', 'webhook']], $channels), [200, ''])['requests']);

        FsmtpTest::assert(false !== strpos($cardText($posted['teams']), 'Token revoked'), 'Teams names the error');
        FsmtpTest::assertSame('connection_failed', $posted['webhook']['event'], 'webhook event');
        FsmtpTest::assertSame('gmail', $posted['webhook']['provider'], 'webhook provider');
        FsmtpTest::assert(false !== strpos($posted['webhook']['message'], 'Token revoked'), 'webhook message');
    });

    // [route, URL, the URL that is saved, or a part of the refusal]
    $urls = [
        'a webhook on a public address' => ['webhook/register', 'https://93.184.216.34/hook?a=1&b=%2Frun', 'https://93.184.216.34/hook?a=1&b=%2Frun'],
        'ntfy message templates'        => ['webhook/register', 'https://93.184.216.34/topic?template=yes&title={{.title}}', 'https://93.184.216.34/topic?template=yes&title=%7B%7B.title%7D%7D'],
        'a webhook without https'       => ['webhook/register', 'http://93.184.216.34/hook', null, 'https://'],
        'a webhook on a private network' => ['webhook/register', 'https://192.168.1.10/hook', null, 'public address'],
        'an empty webhook'              => ['webhook/register', '', null, 'https://'],
        'a Teams webhook'               => ['teams/register', 'https://93.184.216.34/workflows/x', 'https://93.184.216.34/workflows/x'],
        'a retired Teams connector'     => ['teams/register', 'https://contoso.webhook.office.com/webhookb2/x', null, 'retired'],
        'an old Outlook connector'      => ['teams/register', 'https://outlook.office.com/webhook/x', null, 'retired'],
        'the admin\'s own Slack webhook' => ['slack/webhook', ' https://hooks.slack.com/services/T000/B000/abcDEF123 ', 'https://hooks.slack.com/services/T000/B000/abcDEF123'],
        'a Slack webhook on another host' => ['slack/webhook', 'https://hooks.slack.com.example.test/services/T/B/x', null, 'hooks.slack.com'],
        'a Slack workflow trigger'      => ['slack/webhook', 'https://hooks.slack.com/triggers/T/1/x', null, 'hooks.slack.com'],
    ];
    foreach ($urls as $label => $case) {
        FsmtpTest::case('connecting ' . $label, function () use ($run, $case) {
            $channel = strtok($case[0], '/');
            $outcome = $run(function () use ($case) {
                return FsmtpTest::ajax('POST', 'settings/' . $case[0], ['settings' => ['webhook_url' => $case[1]]]);
            }, [], [200, '']);
            $response = $outcome['result']['data'];

            if ($case[2]) {
                FsmtpTest::assertSame(true, $response['success'], 'accepted');
                FsmtpTest::assertSame($case[2], $outcome['saved'][$channel]['webhook_url'], 'saved URL');
                FsmtpTest::assertSame('yes', $outcome['saved'][$channel]['status'], 'saved status');
                FsmtpTest::assertSame([$channel], $outcome['saved']['active_channel'], 'switched on');
                return;
            }

            FsmtpTest::assertSame(false, $response['success'], 'refused');
            FsmtpTest::assertSame(null, $outcome['saved'], 'nothing saved');
            FsmtpTest::assert(false !== strpos($response['data']['message'], $case[3]), 'reason: ' . $response['data']['message']);
        });
    }

    FsmtpTest::case('the browser never gets a Teams or webhook URL', function () use ($run, $channels) {
        $outcome = $run(function () {
            return FsmtpTest::ajax('GET', 'settings/notification-settings')['raw'] . FsmtpTest::ajax('GET', 'settings/notification-channels')['raw'];
        }, array_merge(['active_channel' => ['teams', 'webhook']], $channels), [200, '']);
        FsmtpTest::assert(false !== strpos($outcome['result'], '"teams"'), 'the channels are listed');
        FsmtpTest::assertSame(false, strpos($outcome['result'], 'example.test'), 'no webhook URL');
    });
};
