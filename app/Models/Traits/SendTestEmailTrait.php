<?php

namespace FluentMail\App\Models\Traits;

use FluentMail\Includes\Support\Arr;

trait SendTestEmailTrait
{
    public function sendTestEmail($data, $settings)
    {
        if (empty($settings) || empty($data)) return;

        $to = $data['email'];

        $subject = sprintf(__('Fluent SMTP: Test Email - %s', 'fluent-smtp'), fluentMailSiteTitle());

        if ($data['isHtml'] == 'true') {
            $headers[] = 'Content-Type: text/html; charset=UTF-8';
            $body = (string)fluentMail('view')->make('admin.email_html');
            $subject .= ' - ' . __('HTML Version', 'fluent-smtp');
        } else {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            // Plain text body is not rendered as HTML, so decode the entities added by esc_html
            $body = wp_specialchars_decode((string)fluentMail('view')->make('admin.email_text'), ENT_QUOTES);
            $subject .= ' - ' . __('Text Version', 'fluent-smtp');
        }

        if (!empty($data['from'])) {
            $headers[] = 'From: ' . $data['from'];
        }

        if (!defined('FLUENTMAIL_TEST_EMAIL')) {
            define('FLUENTMAIL_TEST_EMAIL', true);
        }

        $connectionId = isset($data['connection_id']) ? sanitize_text_field($data['connection_id']) : '';
        $testingFilter = null;

        if ($connectionId) {
            $testingFilter = function () use ($connectionId) {
                return $connectionId;
            };
            add_filter('fluentmail_email_testing_connection', $testingFilter);
        }

        try {
            return wp_mail($to, $subject, $body, $headers);
        } finally {
            if ($testingFilter) {
                remove_filter('fluentmail_email_testing_connection', $testingFilter);
            }
        }
    }

    /**
     * What to tell the admin when the test email that was just tried used
     * another sender than the one they picked.
     *
     * The From address picks the connection, and a plugin can change it on the
     * way (wp_mail_from). The test does not work around that, because the site's
     * other emails take the same route.
     *
     * @param string $pickedFrom Empty for the default connection.
     * @return string Empty when the test used the picked sender.
     */
    public function testSenderNotice($pickedFrom)
    {
        global $phpmailer;

        // No From: the test stopped before it had a sender.
        if (!$phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer || !$phpmailer->From) {
            return '';
        }

        $handler = fluentMailGetProvider($phpmailer->From);

        if (!$handler) {
            return '';
        }

        // A simulated send has no sender of its own, so it gives no notice.
        return $this->describeSenderChange(
            $pickedFrom,
            $handler->getSenderEmailFor($phpmailer),
            $handler->getSetting('sender_email')
        );
    }

    /**
     * @param string $pickedFrom       Empty for the default connection.
     * @param string $usedFrom         The address the email had when it was sent.
     * @param string $connectionSender The sender of the connection that sent it.
     * @return string
     */
    public function describeSenderChange($pickedFrom, $usedFrom, $connectionSender)
    {
        $pickedFrom = trim((string)$pickedFrom) ?: (string)Arr::get(fluentMailDefaultConnection(), 'sender_email');

        if (!$pickedFrom || !$usedFrom || strcasecmp($pickedFrom, $usedFrom) === 0) {
            return '';
        }

        $connectionName = (string)Arr::get($this->getConnection($connectionSender), 'title');

        if (!$connectionName) {
            $connectionName = $connectionSender;
        } elseif (strcasecmp($usedFrom, $connectionSender) !== 0) {
            $connectionName .= ' (' . $connectionSender . ')';
        }

        $notice = sprintf(
            /* translators: 1: the email address the admin picked, 2: the email address that was used, 3: connection name, for example "Amazon SES" */
            __('This test was meant to use %1$s, but it used %2$s through the %3$s connection.', 'fluent-smtp'),
            $pickedFrom,
            $usedFrom,
            $connectionName
        );

        if (!$this->getConnection($pickedFrom)) {
            /* translators: %s: email address */
            return $notice . ' ' . sprintf(__('No connection is set up for %s.', 'fluent-smtp'), $pickedFrom);
        }

        return $notice . ' ' . __('Another plugin or your theme changes the From address, so your other emails may take the same route.', 'fluent-smtp');
    }
}
