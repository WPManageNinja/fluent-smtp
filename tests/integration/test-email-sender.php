<?php

use FluentMail\App\Models\Settings;
use FluentMail\App\Services\Mailer\Providers\SendGrid\Handler as SendGridHandler;

/**
 * The test screen says so when the test email used another sender than the one
 * the admin picked, for example because a plugin filters wp_mail_from.
 *
 * The suite simulates every send, so the notice is built here from the facts
 * of a send instead of from a real one.
 */
return function () {
    FsmtpTest::requirePhpMailer();

    $connection = function ($title, $sender) {
        return ['title' => $title, 'provider_settings' => ['provider' => 'sendgrid', 'sender_email' => $sender, 'force_from_email' => 'yes', 'key_store' => 'db', 'api_key' => '']];
    };
    $stored = [
        'connections' => ['a' => $connection('Mailgun', 'a@example.test'), 'b' => $connection('SendGrid', 'b@example.test')],
        'mappings'    => ['a@example.test' => 'a', 'b@example.test' => 'b', 'extra@example.test' => 'b'],
        'misc'        => ['default_connection' => 'a', 'simulate_emails' => 'yes'],
    ];

    $contains = function ($needle, $text, $message) {
        FsmtpTest::assert(strpos($text, $needle) !== false, $message . ': ' . $text);
    };

    /** Run with the two connections above as the saved settings. The real option is never written. */
    $with = function ($callback) use ($stored) {
        $read = function () use ($stored) {
            return $stored;
        };
        $refuse = function ($new, $previous) {
            return $previous;
        };
        add_filter('pre_option_fluentmail-settings', $read, PHP_INT_MAX);
        add_filter('pre_update_option_fluentmail-settings', $refuse, PHP_INT_MAX, 2);
        fluentMailGetSettings([], false);

        try {
            return $callback(new Settings());
        } finally {
            remove_filter('pre_option_fluentmail-settings', $read, PHP_INT_MAX);
            remove_filter('pre_update_option_fluentmail-settings', $refuse, PHP_INT_MAX);
            fluentMailGetSettings([], false);
        }
    };

    FsmtpTest::case('a test email that used the picked sender gives no notice', function () use ($with) {
        $with(function (Settings $settings) {
            FsmtpTest::assertSame('', $settings->describeSenderChange('b@example.test', 'b@example.test', 'b@example.test'), 'a normal test gave a notice');
            FsmtpTest::assertSame('', $settings->describeSenderChange('B@Example.test', 'b@example.test', 'b@example.test'), 'capital letters gave a notice');
            FsmtpTest::assertSame('', $settings->describeSenderChange('extra@example.test', 'extra@example.test', 'b@example.test'), 'an extra sender gave a notice');
        });
    });

    FsmtpTest::case('a test email that used another connection names it and the likely cause', function () use ($with, $contains) {
        $with(function (Settings $settings) use ($contains) {
            $notice = $settings->describeSenderChange('b@example.test', 'a@example.test', 'a@example.test');

            $contains('b@example.test', $notice, 'the picked sender is missing');
            $contains('used a@example.test through the Mailgun connection', $notice, 'the sender and connection that were used are missing');
            $contains('Another plugin or your theme', $notice, 'the cause is missing');
        });
    });

    FsmtpTest::case('the notice names the connection\'s own sender when the email used another address', function () use ($with, $contains) {
        $with(function (Settings $settings) use ($contains) {
            $contains(
                'used extra@example.test through the SendGrid (b@example.test) connection',
                $settings->describeSenderChange('a@example.test', 'extra@example.test', 'b@example.test'),
                'the connection cannot be told from another one of the same service'
            );
        });
    });

    FsmtpTest::case('a sender that no connection has is not blamed on a plugin', function () use ($with, $contains) {
        $with(function (Settings $settings) use ($contains) {
            $notice = $settings->describeSenderChange('nobody@example.test', 'a@example.test', 'a@example.test');

            $contains('No connection is set up for nobody@example.test', $notice, 'the cause is missing');
            FsmtpTest::assert(strpos($notice, 'Another plugin') === false, 'a plugin was blamed');
        });
    });

    FsmtpTest::case('a simulated test email gives no sender notice', function () {
        global $phpmailer;
        $before = $phpmailer;
        $phpmailer = new \PHPMailer\PHPMailer\PHPMailer(true);
        $phpmailer->From = 'someone@example.test';

        try {
            FsmtpTest::assertSame('', (new Settings())->testSenderNotice('b@example.test'), 'a simulated send named a connection');
        } finally {
            $phpmailer = $before;
        }
    });

    FsmtpTest::case('the address reported for a send is the one the provider gets', function () use ($with) {
        $with(function () {
            $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
            // SendGrid has no "force sender" switch, so a leftover "no" does not count.
            $handler = (new SendGridHandler())->setSettings(['provider' => 'sendgrid', 'sender_email' => 'b@example.test', 'force_from_email' => 'no']);

            $mailer->From = 'other@example.test';
            FsmtpTest::assertSame('b@example.test', $handler->getSenderEmailFor($mailer), 'an address the provider replaces was reported');
            $mailer->From = 'extra@example.test';
            FsmtpTest::assertSame('extra@example.test', $handler->getSenderEmailFor($mailer), 'an extra sender was not kept');
            FsmtpTest::assertSame(null, $handler->getPhpMailer(), 'asking for the address took the message over');
        });
    });
};
