<?php

namespace FluentMail\App\Services\Mailer\Providers\HyvorRelay;

use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\Includes\Support\Arr;

class Handler extends BaseHandler
{
    /**
     * Hyvor Relay refuses an email that sets one of these through "headers".
     */
    const BLOCKED_HEADERS = [
        'from', 'to', 'cc', 'bcc', 'sender', 'date', 'subject', 'content-type', 'mime-version',
        'content-transfer-encoding', 'content-disposition', 'message-id', 'dkim-signature', 'return-path',
        'x-mailer', 'x-originating-ip', 'x-relay-recipient', 'authentication-results',
    ];

    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') === 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_HYVOR_RELAY_API_KEY') ? FLUENTMAIL_HYVOR_RELAY_API_KEY : '';
        }

        return parent::setSettings($settings);
    }

    public function validateProviderInformation($connection)
    {
        $this->setSettings($connection);
        $errors = [];

        if (!$this->getSetting('api_key')) {
            $errors['api_key']['required'] = __('Enter the Hyvor Relay API key. After a change of the Hyvor Relay URL it has to be entered again.', 'fluent-smtp');
        }

        if (!preg_match('#^https?://[^/\s]+#i', (string) $this->getSetting('api_url'))) {
            $errors['api_url']['required'] = __('Enter the full Hyvor Relay URL, starting with https://.', 'fluent-smtp');
        }

        if ($errors) {
            $this->throwValidationException($errors);
        }
    }

    public function checkConnection($connection)
    {
        $this->setSettings($connection);

        $response = wp_remote_get($this->getEndpoint('domains'), [
            'timeout'     => 15,
            'redirection' => 0,
            'headers'     => $this->getRequestHeaders(),
        ]);

        if (is_wp_error($response)) {
            $this->throwValidationException(['api_url' => ['required' => $response->get_error_message()]]);
        }

        $code = wp_remote_retrieve_response_code($response);
        $result = json_decode(wp_remote_retrieve_body($response), true);
        $message = $this->getErrorMessage($result);

        if ($code === 404 || !is_array($result)) {
            $this->throwValidationException(['api_url' => ['required' => __('There is no Hyvor Relay API at this URL.', 'fluent-smtp')]]);
        }

        // A key that can only send may not list domains. That answer is about its scopes, so the key exists.
        if (in_array($code, [401, 403], true) && stripos($message, 'scope') === false) {
            $this->throwValidationException(['api_key' => ['required' => $message]]);
        }

        return true;
    }

    public function send()
    {
        if (!$this->preSend() || !$this->phpMailer->preSend()) {
            return $this->handleResponse(new \WP_Error(422, __('Something went wrong.', 'fluent-smtp')));
        }

        $this->response = $this->request($this->getMessage());

        return $this->handleResponse($this->response);
    }

    protected function getMessage()
    {
        $body = [
            'from'    => $this->formatRecipient([
                'email' => $this->getParam('sender_email'),
                'name'  => $this->getParam('sender_name'),
            ]),
            'to'      => $this->formatRecipients($this->getParam('to')),
            'subject' => $this->getSubject(),
        ];

        foreach (['cc', 'bcc'] as $field) {
            if ($addresses = $this->getHeader($field)) {
                $body[$field] = $this->formatRecipients($addresses);
            }
        }

        // A map, so the last value wins when a header repeats.
        foreach ($this->getCustomHeaderList() as $header) {
            // There is no Reply-To field, and the header takes one address.
            if (strtolower($header['key']) === 'reply-to') {
                $header = ['key' => 'Reply-To', 'value' => trim(self::splitAddressList($header['value'])[0])];
            }

            if (!in_array(strtolower($header['key']), self::BLOCKED_HEADERS, true)) {
                $body['headers'][$header['key']] = $header['value'];
            }
        }

        // PHPMailer's own Reply-To list goes before a Reply-To added as a custom header.
        if ($replyTo = $this->getHeader('reply-to')) {
            $replyTo = reset($replyTo);
            $body['headers']['Reply-To'] = self::formatQuotedAddress($replyTo['email'], Arr::get($replyTo, 'name', ''));
        }

        if (in_array(strtolower($this->getHeader('content-type')), ['text/html', 'multipart/alternative'], true)) {
            $body['body_html'] = $this->getParam('message');
            if ((string) $this->getParam('alt_body') !== '') {
                $body['body_text'] = $this->getParam('alt_body');
            }
        } else {
            $body['body_text'] = $this->getParam('message');
        }

        if ($attachments = $this->getAttachments()) {
            $body['attachments'] = $attachments;
        }

        // A sender name from the connection settings is in the site's charset, not the message's.
        $charset = $this->phpMailer->CharSet;
        $fromCharset = $this->senderNameFromSettings() ? (string) get_option('blog_charset') : $charset;
        $body = self::toUtf8($body, $charset, ['content', 'from']);
        $body['from'] = self::toUtf8($body['from'], $fromCharset);

        return $body;
    }

    protected function formatRecipients($recipients)
    {
        return array_values(array_map([$this, 'formatRecipient'], $recipients));
    }

    protected function formatRecipient($recipient)
    {
        return array_filter([
            'email' => $recipient['email'],
            'name'  => (string) Arr::get($recipient, 'name', ''),
        ], 'strlen');
    }

    protected function getAttachments()
    {
        $data = [];

        // The API has no field to embed an image with, so an inline image goes out as an attachment.
        foreach ($this->getParam('attachments') as $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('Hyvor Relay', $e);
                continue;
            }

            $data[] = [
                'name'         => self::attachmentName($attachment),
                'content'      => base64_encode($file),
                'content_type' => self::attachmentType($attachment),
            ];
        }

        return $data;
    }

    protected function request($body)
    {
        // Not wp_safe_remote_post(): a self-hosted Hyvor Relay may be on the site's own network.
        $response = wp_remote_post($this->getEndpoint('sends'), array_merge($this->getDefaultParams(), [
            'redirection' => 0,
            'headers'     => $this->getRequestHeaders(),
            'body'        => wp_json_encode($body),
        ]));

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $result = json_decode(wp_remote_retrieve_body($response), true);

        if ($code !== 200 || empty($result['id'])) {
            return new \WP_Error($code ?: 400, $this->getErrorMessage($result), $result);
        }

        return [
            'id'         => $result['id'],
            'message_id' => Arr::get($result, 'message_id', ''),
        ];
    }

    protected function getEndpoint($path)
    {
        return untrailingslashit($this->getSetting('api_url')) . '/api/console/' . $path;
    }

    protected function getErrorMessage($result)
    {
        $message = Arr::get((array) $result, 'message');

        return $message && is_string($message) ? $message : __('Unexpected response from Hyvor Relay.', 'fluent-smtp');
    }

    protected function getRequestHeaders()
    {
        return [
            'Authorization' => 'Bearer ' . $this->getSetting('api_key'),
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ];
    }
}
