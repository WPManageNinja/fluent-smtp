<?php

namespace FluentMail\App\Services\Mailer\Providers\ToSend;

use FluentMail\Includes\Support\Arr;
use FluentMail\App\Models\Settings;
use FluentMail\App\Services\Mailer\BaseHandler;

class Handler extends BaseHandler
{
    use ValidatorTrait;

    protected $emailSentCode = 200;

    protected $baseUrl = 'https://api.tosend.com/v2/';

    private static $curlHandle = null;

    public function send()
    {
        if ($this->preSend() && $this->phpMailer->preSend()) {
            return $this->postSend();
        }

        return $this->handleResponse(new \WP_Error(422, __('Something went wrong.', 'fluent-smtp'), []));
    }

    public function postSend()
    {
        $body = [
            'from'    => $this->getFrom(),
            'to'      => $this->getTo(),
            'subject' => $this->getSubject(),
            'api_key' => $this->getSetting('api_key')
        ];


        if ($replyTo = $this->getReplyTo()) {
            $body['reply_to'] = $replyTo;
        }

        if ($bcc = $this->getBlindCarbonCopy()) {
            $body['bcc'] = $bcc;
        }

        if ($cc = $this->getCarbonCopy()) {
            $body['cc'] = $cc;
        }

        $contentType = $this->getHeader('content-type');

        if ($contentType == 'text/html') {
            $body['html'] = $this->getParam('message');
        } else if ($contentType == 'multipart/alternative') {
            $body['html'] = $this->getParam('message');
            $body['text'] = $this->phpMailer->AltBody;
        } else {
            $body['text'] = $this->getParam('message');
        }

        if (!empty($this->getParam('attachments'))) {
            $body['attachments'] = $this->getAttachments();
        }

        /*
         * toSend documents `headers` as an object map of name to value, so the
         * names are assigned as keys rather than appended. Appending produced a
         * JSON array of single-key objects, which the API accepted with a 200
         * and a message_id while dropping every header — taking
         * List-Unsubscribe with it on bulk sends. A map cannot express a
         * repeated header name, so the last occurrence wins; this matches the
         * Cloudflare handler, which builds the same shape.
         */
        $customHeaders = $this->getCustomHeaderList();
        if (!empty($customHeaders)) {
            $headers = [];
            foreach ($customHeaders as $header) {
                $headers[$header['key']] = $header['value'];
            }
            if (!empty($headers)) {
                $body['headers'] = $headers;
            }
        }

        $response = $this->sendViaCurl($this->baseUrl . 'emails', json_encode($body));

        if (is_wp_error($response)) {
            $returnResponse = new \WP_Error($response->get_error_code(), $response->get_error_message(), $response->get_error_messages());
        } else {
            $responseCode = (int)$response['code'];
            $isOKCode = $responseCode == $this->emailSentCode;
            $responseBody = \json_decode($response['body'], true);
            $messageId = Arr::get($responseBody, 'message_id');

            if ($isOKCode && $messageId) {
                $returnResponse = [
                    'id' => $messageId
                ];
            } else {
                $returnResponse = new \WP_Error($responseCode, Arr::get($responseBody, 'message', __('Unknown Error', 'fluent-smtp')), $responseBody);
            }
        }

        $this->response = $returnResponse;

        return $this->handleResponse($this->response);
    }

    public function getFrom()
    {
        $fromEmail = $this->phpMailer->From;
        if ($this->isForcedEmail() && !$this->isOwnSender($fromEmail)) {
            $fromEmail = $this->getSetting('sender_email');
        }

        $fromName = '';
        if (isset($this->phpMailer->FromName)) {
            $fromName = $this->phpMailer->FromName;
            if ($this->getSetting('force_from_name') == 'yes' &&
                $customFrom = $this->getSetting('sender_name')
            ) {
                $fromName = $customFrom;
            }
        }

        return [
            'name'  => $fromName,
            'email' => $fromEmail
        ];
    }

    public function setSettings($settings)
    {
        if ($settings['key_store'] == 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_TOSEND_API_KEY') ? FLUENTMAIL_TOSEND_API_KEY : '';
        }

        $this->settings = $settings;
        return $this;
    }

    protected function getReplyTo()
    {
        if ($replyTo = $this->getParam('headers.reply-to')) {
            $replyTo = reset($replyTo);
            if (!filter_var($replyTo['email'], FILTER_VALIDATE_EMAIL)) {
                return null;
            }

            return array_filter([
                'name'  => Arr::get($replyTo, 'name', ''),
                'email' => $replyTo['email']
            ]);
        }

        return '';
    }

    protected function getTo()
    {
        return $this->getRecipients($this->getParam('to'));
    }

    protected function getCarbonCopy()
    {
        return $this->getRecipients($this->getParam('headers.cc'));
    }

    protected function getBlindCarbonCopy()
    {
        return $this->getRecipients($this->getParam('headers.bcc'));
    }

    protected function getRecipients($recipients)
    {
        if (!$recipients) {
            return [];
        }

        $emails = array_map(function ($recipient) {
            $email = Arr::get($recipient, 'email');
            // validate the email
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return null;
            }

            return [
                'name'  => Arr::get($recipient, 'name', ''),
                'email' => Arr::get($recipient, 'email', '')
            ];
        }, $recipients);

        return array_values(array_filter($emails));
    }

    /**
     * The attachments for toSend's `attachments` field.
     *
     * An embedded image carries its cid as `content_id`, which makes toSend send
     * it inline with that Content-ID, so the HTML's `cid:` reference shows it.
     * toSend keeps the cid apart from the file name, so no renaming is needed.
     */
    protected function getAttachments()
    {
        $attachments = [];
        $rows = $this->getParam('attachments');
        $contentIds = self::inlineContentIds($rows);

        foreach ($rows as $key => $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('ToSend', $e);
                continue;
            }

            $row = [
                'type'    => self::toSendType(self::attachmentType($attachment)),
                // toSend writes the name into name="..." and filename="..." unescaped.
                'name'    => str_replace('"', '', self::attachmentName($attachment)),
                // One line: toSend wraps it at 76 itself, counting any \n we add, which
                // left bare LFs and uneven lines in the MIME it builds.
                'content' => base64_encode($file)
            ];

            $contentId = self::toSendContentId($attachment, isset($contentIds[$key]) ? $contentIds[$key] : '');

            // A string compare: "0" is a valid cid (WordPress's list-keyed $embeds use cid:0).
            if ($contentId !== '') {
                $row['content_id'] = $contentId;
            }

            $attachments[] = $row;
        }

        return $attachments;
    }

    /**
     * The cid to send as `content_id`, or '' to send the part as a normal attachment.
     *
     * The cid must be exactly the one the HTML uses: inlineContentIds() removes
     * quotes and angle brackets, so a cid it changed is not sent, or the HTML's
     * cid: would point at nothing. toSend refuses the whole email (422) for a
     * content_id outside 1-250 printable ASCII characters, or holding < > " or a
     * backslash, so such a cid is not sent either.
     *
     * @param array  $attachment One row of PHPMailer::getAttachments()
     * @param string $contentId  Its cid from inlineContentIds(), '' for none.
     * @return string
     */
    protected static function toSendContentId($attachment, $contentId)
    {
        $contentId = (string) $contentId;
        // Compared untrimmed: any change, even trimmed spaces, means the HTML's cid differs.
        $original = isset($attachment[7]) && is_scalar($attachment[7]) ? (string) $attachment[7] : '';

        if ($contentId === '' || $original !== $contentId) {
            return '';
        }

        if (!preg_match('/^[\x21-\x7E]{1,250}$/', $contentId) || preg_match('/[<>"\\\\]/', $contentId)) {
            return '';
        }

        return $contentId;
    }

    /**
     * toSend allow-lists the MIME type and refuses the non-standard spellings of JPEG.
     *
     * @param string $type
     * @return string
     */
    protected static function toSendType($type)
    {
        $type = strtolower((string) $type);

        return in_array($type, ['image/jpg', 'image/pjpeg'], true) ? 'image/jpeg' : $type;
    }

    protected function getRequestHeaders()
    {
        return [
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json'
        ];
    }

    protected function sendViaCurl($url, $jsonBody)
    {
        if (!function_exists('curl_init')) {
            $response = wp_remote_post($url, [
                'headers'   => $this->getRequestHeaders(),
                'body'      => $jsonBody,
                'sslverify' => true,
                'timeout'   => 30,
            ]);

            if (is_wp_error($response)) {
                return $response;
            }

            return [
                'code' => wp_remote_retrieve_response_code($response),
                'body' => wp_remote_retrieve_body($response),
            ];
        }

        if (self::$curlHandle === null) {
            self::$curlHandle = curl_init();
            curl_setopt(self::$curlHandle, CURLOPT_POST, true);
            curl_setopt(self::$curlHandle, CURLOPT_RETURNTRANSFER, true);
            curl_setopt(self::$curlHandle, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt(self::$curlHandle, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt(self::$curlHandle, CURLOPT_SSL_VERIFYHOST, 2);

            /*
             * This transport bypasses WP_Http, so it does not pick up the CA
             * bundle WordPress ships. Point cURL at that bundle when it is
             * readable — a stale system trust store is the usual reason peer
             * verification gets turned off, and the message body and API key
             * travel over this connection. Falls back to the system store
             * rather than to no verification at all.
             */
            $caBundle = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
            if (is_readable($caBundle)) {
                curl_setopt(self::$curlHandle, CURLOPT_CAINFO, $caBundle);
            }

            curl_setopt(self::$curlHandle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
            curl_setopt(self::$curlHandle, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt(self::$curlHandle, CURLOPT_TIMEOUT, 30);
            curl_setopt(self::$curlHandle, CURLOPT_HTTPHEADER, [
                'Accept: application/json',
                'Content-Type: application/json',
                'Connection: keep-alive',
            ]);
        }

        curl_setopt(self::$curlHandle, CURLOPT_URL, $url);
        curl_setopt(self::$curlHandle, CURLOPT_POSTFIELDS, $jsonBody);

        $body = curl_exec(self::$curlHandle);

        if ($body === false) {
            $errno = curl_errno(self::$curlHandle);
            $error = curl_error(self::$curlHandle);

            // Dropping the only reference frees the handle (curl_close() is
            // deprecated in PHP 8.5).
            self::$curlHandle = null;

            return new \WP_Error('curl_' . $errno, $error ?: __('cURL request failed', 'fluent-smtp'), [$error]);
        }

        return [
            'code' => curl_getinfo(self::$curlHandle, CURLINFO_RESPONSE_CODE),
            'body' => $body,
        ];
    }

    private function filterConnectionVars($connection)
    {
        if ($connection['key_store'] == 'wp_config') {
            $connection['api_key'] = defined('FLUENTMAIL_TOSEND_API_KEY') ? FLUENTMAIL_TOSEND_API_KEY : '';
        }

        return $connection;
    }


    /**
     * The plan rows and notice for the connection's info panel, from the `billing`
     * block of toSend's GET /v2/info:
     * { status: trial|comped|subscribed|unsubscribed|legacy, valid_until: ISO-8601|null,
     *   trial_emails_left: int|null, can_send: bool }.
     *
     * Nothing is shown when the block is missing (older API, or an account that
     * never had a trial) or for a legacy account. A notice shows only when sending
     * is paused, or when a trial or free access ends within 30 days. The info panel
     * calls /v2/info when it is opened, never on a send.
     *
     * @param mixed $billing
     * @param int|null $now Unix time, for tests.
     * @return array|null ['rows' => [[label, value]], 'notice' => null|[tone, title, text], 'subscribe_url' => string]
     */
    public static function billingSummary($billing, $now = null)
    {
        if (!is_array($billing) || empty($billing['status']) || !is_string($billing['status'])) {
            return null;
        }

        $labels = [
            'trial'        => __('Free trial', 'fluent-smtp'),
            'comped'       => __('Free access', 'fluent-smtp'),
            'subscribed'   => __('Paid plan', 'fluent-smtp'),
            'unsubscribed' => __('No active plan', 'fluent-smtp'),
        ];

        $status = $billing['status'];
        if (!isset($labels[$status])) {
            return null; // legacy, or a status this version does not know
        }

        $now = $now === null ? time() : (int) $now;
        $canSend = !array_key_exists('can_send', $billing) || $billing['can_send'] !== false;
        $until = !empty($billing['valid_until']) && is_string($billing['valid_until']) ? strtotime($billing['valid_until']) : false;
        // wp_date() shows the moment in the site's timezone; date_i18n() would format it as UTC.
        $date = $until ? wp_date(get_option('date_format') ?: 'F j, Y', $until) : '';

        $rows = [[__('Plan', 'fluent-smtp'), $labels[$status]]];

        /*
         * The date's label follows whether toSend still sends. A trial whose emails
         * ran out before its end date is paused with a future date: that date is
         * when the trial ends, not when sending stops.
         */
        if ($until && in_array($status, ['trial', 'comped'], true)) {
            if ($until <= $now) {
                $rows[] = [$status === 'trial' ? __('Trial ended on', 'fluent-smtp') : __('Free access ended on', 'fluent-smtp'), $date];
            } elseif (!$canSend) {
                $rows[] = [$status === 'trial' ? __('Trial ends on', 'fluent-smtp') : __('Free access ends on', 'fluent-smtp'), $date];
            } else {
                $rows[] = [$status === 'trial' ? __('Sending stops on', 'fluent-smtp') : __('Free access until', 'fluent-smtp'), $date];
            }
        }

        $emailsLeft = null;
        if ($status === 'trial' && isset($billing['trial_emails_left']) && is_numeric($billing['trial_emails_left'])) {
            $emailsLeft = max(0, (int) $billing['trial_emails_left']);
            $rows[] = [__('Trial emails left', 'fluent-smtp'), number_format_i18n($emailsLeft)];
        }

        $notice = null;

        if (!$canSend) {
            /*
             * can_send is false for several reasons (an ended trial, used-up trial
             * emails, a lapsed subscription, a payment on hold). Name the reason only
             * when the other fields prove it; otherwise say only that it is paused.
             */
            $ended = $until && $until <= $now && in_array($status, ['trial', 'comped'], true);
            if ($ended && $status === 'trial') {
                $text = __('Your trial has ended. Subscribe to keep sending.', 'fluent-smtp');
            } elseif ($ended) {
                $text = __('Your free access has ended. Subscribe to keep sending.', 'fluent-smtp');
            } elseif ($status === 'trial' && $emailsLeft === 0) {
                $text = __('Your trial emails are used up. Subscribe to keep sending.', 'fluent-smtp');
            } else {
                $text = __('Check your plan in the toSend dashboard to keep sending.', 'fluent-smtp');
            }
            $notice = ['tone' => 'danger', 'title' => __('Sending is paused.', 'fluent-smtp'), 'text' => $text];
        } elseif ($until && $until > $now && $until - $now <= 30 * DAY_IN_SECONDS && in_array($status, ['trial', 'comped'], true)) {
            if ($status === 'trial') {
                /* translators: %s: the date the trial ends */
                $title = sprintf(__('Your toSend trial ends on %s.', 'fluent-smtp'), $date);
                /* translators: %s: number of trial emails left */
                $text = $emailsLeft === null ? '' : sprintf(__('%s trial emails left.', 'fluent-smtp'), number_format_i18n($emailsLeft));
            } else {
                /* translators: %s: the date free access ends */
                $title = sprintf(__('Your free toSend access ends on %s.', 'fluent-smtp'), $date);
                $text = __('Subscribe to keep sending after that.', 'fluent-smtp');
            }
            $notice = ['tone' => 'info', 'title' => $title, 'text' => $text];
        }

        return [
            'rows'          => $rows,
            'notice'        => $notice,
            'subscribe_url' => 'https://dash.tosend.com/app/billing',
        ];
    }

    public function getConnectionInfo($connection)
    {
        $connection = $this->filterConnectionVars($connection);
        $stats = $this->getAccountInfo($connection['api_key']);
        $error = '';

        if (is_wp_error($stats)) {
            $error = $stats->get_error_message();
            $stats = [];
        }


        if (empty($stats['account'])) {
            $info = (string)fluentMail('view')->make('admin.tosend_mailer_connection_info', [
                'connection'    => $connection,
                'valid_senders' => [$connection['sender_email']],
                'stats'         => $stats['account'] ?? [],
                'billing'       => self::billingSummary($stats['billing'] ?? null),
                'error'         => $error
            ]);

            return [
                'info' => $info
            ];
        }

        $validSenders = $this->getSendersFromMappings($connection);

        $connection['valid_senders'] = $validSenders['all_senders'];

        $info = (string)fluentMail('view')->make('admin.tosend_mailer_connection_info', [
            'connection' => $connection,
            'stats'      => $stats['account'] ?? [],
            'billing'    => self::billingSummary($stats['billing'] ?? null),
            'error'      => $error
        ]);

        /*
         * Whether the manager may take a sender on a domain other than the primary
         * one, which is decided by the account and not by how many senders are already
         * mapped. This counted `verified_senders` - a list that holds the connection's
         * own From address and nothing else - so it was false on every toSend account,
         * and the dialog refused addresses that addNewSenderEmail() would have accepted:
         * that check reads `verified_domains`, so this reads the same thing.
         */
        $verifiedDomains = (array) Arr::get($stats, 'verified_domains', []);
        $hasMultiDomain = count($verifiedDomains) > 1;

        return [
            'info'                 => $info,
            'verificationSettings' => [
                'connection_name'       => 'toSend',
                'all_senders'           => $validSenders['all_senders'],
                'verified_senders'      => $validSenders['verified_senders'],
                'verified_domain'       => $validSenders['verified_domain'],
                'supports_multi_domain' => $hasMultiDomain,
                'api_info'              => $stats,
                'email_help_message'    => $hasMultiDomain ? __('Verify this sender address, or its domain, in your toSend dashboard, and make sure the API key can send from it.', 'fluent-smtp') : ''
            ]
        ];
    }

    public function getValidSenders($connection)
    {
        $senders = [$connection['sender_email']];

        $additional = array_filter((array) Arr::get($connection, 'additional_senders', []));
        foreach ($additional as $extra) {
            if (is_email($extra)) {
                $senders[] = $extra;
            }
        }

        return array_values(array_unique(array_filter($senders)));
    }

    public function addNewSenderEmail($connection, $email)
    {

        $connection = $this->filterConnectionVars($connection);
        $stats = $this->getAccountInfo($connection['api_key']);
        if (is_wp_error($stats)) {
            return new \WP_Error(422, __('Unable to verify the connection details. Please check the API Key.', 'fluent-smtp'));
        }
        $verifiedDomains = array_map('strtolower', (array) Arr::get($stats, 'verified_domains', []));
        $emailDomain = substr((string) strrchr($email, '@'), 1);

        if (!$emailDomain || !in_array(strtolower($emailDomain), $verifiedDomains, true)) {
            return new \WP_Error(422, __('Use an email address on a domain you have verified.', 'fluent-smtp'));
        }

        $settings = fluentMailGetSettings();
        $mappings = Arr::get($settings, 'mappings', []);

        if (Settings::findMappingKey($mappings, $email)) {
            return new \WP_Error(422, __('Email address already exists with another connection. Please choose a different email.', 'fluent-smtp'));
        }

        $settings = get_option('fluentmail-settings');

        $settings['mappings'][$email] = md5($connection['sender_email']);
        $settings = $this->writeAdditionalSenders($settings, $connection, $email, true);

        update_option('fluentmail-settings', $settings);

        return true;
    }

    public function removeSenderEmail($connection, $email)
    {
        $connection = $this->filterConnectionVars($connection);

        $settings = fluentMailGetSettings();
        $mappings = Arr::get($settings, 'mappings', []);

        if (!isset($mappings[$email])) {
            return new \WP_Error(422, __('That email address does not exist. Please try again.', 'fluent-smtp'));
        }

        if ($email == $connection['sender_email']) {
            return new \WP_Error(422, __('You can not remove the primary sender email of this connection.', 'fluent-smtp'));
        }

        // check if the it's the same email or not
        if ($mappings[$email] != md5($connection['sender_email'])) {
            return new \WP_Error(422, __('That email address does not exist. Please try again.', 'fluent-smtp'));
        }

        $settings = get_option('fluentmail-settings');

        unset($settings['mappings'][$email]);
        $settings = $this->writeAdditionalSenders($settings, $connection, $email, false);

        update_option('fluentmail-settings', $settings);

        return true;
    }

    /*
     * A sender added here has to land in the connection's own `additional_senders` as
     * well as in the global mappings, because those two are not equal partners: saving
     * the connection clears every mapping that points at it and rebuilds the list from
     * getValidSenders(), which reads `additional_senders`. A sender written only to the
     * mappings would send correctly right up until the next time anyone opened the
     * connection and pressed Save, and then quietly stop.
     */
    private function writeAdditionalSenders($settings, $connection, $email, $add)
    {
        $key = md5($connection['sender_email']);

        if (!isset($settings['connections'][$key]['provider_settings'])) {
            return $settings;
        }

        $current = Arr::get($settings['connections'][$key]['provider_settings'], 'additional_senders', []);
        $current = array_values(array_filter((array) $current));

        if ($add) {
            $current[] = $email;
        } else {
            $current = array_filter($current, function ($existing) use ($email) {
                return $existing != $email;
            });
        }

        $settings['connections'][$key]['provider_settings']['additional_senders'] = array_values(array_unique($current));

        return $settings;
    }

    private function getSendersFromMappings($connection)
    {
        $validSenders = [
            'emails' => [$connection['sender_email']]
        ];

        /*
         * Read from the connection as well as the mappings. An install that added its
         * extra senders in the connection form - or one saved before those two were kept
         * in step - has them in `additional_senders` only, and the manager listing just
         * the mappings would offer to add addresses that are already sending.
         */
        $additional = array_filter((array) Arr::get($connection, 'additional_senders', []));

        $verifiedDomain = explode('@', $connection['sender_email'])[1] ?? '';

        if ($verifiedDomain) {
            $settings = fluentMailGetSettings();
            $mappings = Arr::get($settings, 'mappings', []);

            $mapKey = md5($connection['sender_email']);
            $mapSenders = array_filter($mappings, function ($key) use ($mapKey) {
                return $key == $mapKey;
            });

            $mapSenders[$connection['sender_email']] = true;

            foreach ($validSenders['emails'] as $email) {
                $mapSenders[$email] = $email;
            }

            foreach ($additional as $email) {
                $mapSenders[$email] = $email;
            }

            $mapSenders = array_keys($mapSenders);

        } else {
            $mapSenders = array_values(array_unique(array_merge($validSenders['emails'], $additional)));
        }

        return [
            'all_senders'      => $mapSenders,
            'verified_senders' => $validSenders['emails'],
            'verified_domain'  => $verifiedDomain
        ];
    }

}
