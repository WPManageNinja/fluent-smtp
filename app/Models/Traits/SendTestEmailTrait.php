<?php

namespace FluentMail\App\Models\Traits;

use FluentMail\Includes\Support\Arr;

trait SendTestEmailTrait
{
    /**
     * The From address after wp_mail_from filters during the latest test send.
     *
     * @var string|null
     */
    protected static $testFilteredFrom = null;

    public function sendTestEmail($data, $settings)
    {
        if (empty($settings) || empty($data)) return;

        self::$testFilteredFrom = null;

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

        if (!$connectionId && !empty($data['from'])) {
            $mappings = (array)Arr::get($settings, 'mappings', []);
            $connectionId = (string)\FluentMail\App\Models\Settings::findMappingKey($mappings, $data['from']);
        }

        if (!$connectionId && empty($data['from'])) {
            $connections = (array)Arr::get($settings, 'connections', []);
            $defaultConnectionId = (string)Arr::get($settings, 'misc.default_connection');

            if (!$defaultConnectionId || !isset($connections[$defaultConnectionId])) {
                $defaultConnectionId = $connections ? (string)array_key_first($connections) : '';
            }

            $connectionId = $defaultConnectionId;
        }

        if ($connectionId) {
            $connections = (array)Arr::get($settings, 'connections', []);
            if (!isset($connections[$connectionId])) {
                throw new \Exception(
                    __('The selected connection no longer exists. Please refresh the connection list and try again.', 'fluent-smtp'),
                    422
                );
            }
        }

        if (!$connectionId) {
            return wp_mail($to, $subject, $body, $headers);
        }

        // Record the From address other plugins filter in for this send only, so
        // nested sends that mail hooks start cannot change the notice.
        $recordFrom = static function ($from) {
            self::$testFilteredFrom = $from;
        };

        // Keep the selection local to this send, including when mail hooks send another message.
        return wp_mail($to, $subject, $body, $headers, [], [], [
            'id' => $connectionId,
            'recordFrom' => $recordFrom,
        ]);
    }

    /**
     * What to tell the admin when a test email used a different sender or route
     * than the one they picked.
     *
     * The test uses the selected connection even when a plugin changes the From
     * address (wp_mail_from). This reports that change so the test does not hide
     * how the site's other emails are routed.
     *
     * @param string $pickedFrom Empty for the default connection.
     * @return string Empty when the test used the picked sender.
     */
    public function testSenderNotice($pickedFrom)
    {
        global $phpmailer;

        $filteredFrom = self::$testFilteredFrom;
        self::$testFilteredFrom = null;

        // No From: the test stopped before it had a sender.
        if (!$phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer || !$phpmailer->From) {
            return '';
        }

        $pickedFrom = trim((string)$pickedFrom) ?: (string)Arr::get(fluentMailDefaultConnection(), 'sender_email');

        $handler = fluentMailGetProvider($phpmailer->From);

        if (!$handler) {
            return '';
        }

        // A simulated send has no sender of its own, so it gives no notice.
        if ($handler instanceof \FluentMail\App\Services\Mailer\Providers\Simulator\Handler) {
            return '';
        }

        if ($filteredFrom && $pickedFrom && strcasecmp($filteredFrom, $pickedFrom) !== 0) {
            return $this->describeRoutingChange($pickedFrom, $filteredFrom);
        }

        return $this->describeSenderChange(
            $pickedFrom,
            $handler->getSenderEmailFor($phpmailer),
            $handler->getSetting('sender_email')
        );
    }

    /**
     * Explains that another plugin changed the From address and where ordinary
     * mail from that address would go.
     *
     * @param string $pickedFrom   The From address picked in the test form.
     * @param string $filteredFrom The From address after the wp_mail_from filter.
     * @return string
     */
    protected function describeRoutingChange($pickedFrom, $filteredFrom)
    {
        $connectionName = (string)Arr::get($this->getConnection($filteredFrom), 'title');

        if (!$connectionName) {
            $connectionName = (string)Arr::get(fluentMailDefaultConnection(), 'title');
        }

        if (!$connectionName) {
            $connectionName = __('default', 'fluent-smtp');
        }

        return sprintf(
            /* translators: 1: the email address the admin picked, 2: the email address that was used, 3: connection name */
            __('This test used the connection you selected. Another plugin or your theme changed the From address from %1$s to %2$s, so your other emails may go through the %3$s connection.', 'fluent-smtp'),
            $pickedFrom,
            $filteredFrom,
            $connectionName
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
