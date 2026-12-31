<?php

namespace FluentMail\App\Services\Mailer\Providers\Resend;

use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\Includes\Support\Arr;

class Handler extends BaseHandler
{
    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') === 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_RESEND_API_KEY') ? FLUENTMAIL_RESEND_API_KEY : '';
        }

        return parent::setSettings($settings);
    }

    public function validateProviderInformation($connection)
    {
        $this->setSettings($connection);

        if (!$this->getSetting('api_key')) {
            $this->throwValidationException(['api_key' => ['required' => __('Resend API key is required.', 'fluent-smtp')]]);
        }
    }

    public function checkConnection($connection)
    {
        $this->setSettings($connection);

        $response = wp_safe_remote_get('https://api.resend.com/domains', [
            'timeout' => 15,
            'headers' => $this->getRequestHeaders(),
        ]);
        $result = json_decode(wp_remote_retrieve_body($response), true);

        // A key with sending access only may not list domains. That answer proves the key exists.
        if (
            wp_remote_retrieve_response_code($response) !== 200 &&
            Arr::get((array) $result, 'name') !== 'restricted_api_key'
        ) {
            $message = is_wp_error($response) ? $response->get_error_message() : $this->getErrorMessage($result);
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
            'from'    => self::formatQuotedAddress($this->getParam('sender_email'), $this->getParam('sender_name')),
            'to'      => $this->formatRecipients($this->getParam('to')),
            'subject' => $this->getSubject(),
        ];

        foreach (['cc' => 'cc', 'bcc' => 'bcc', 'reply-to' => 'reply_to'] as $header => $field) {
            if ($addresses = $this->getHeader($header)) {
                $body[$field] = $this->formatRecipients($addresses);
            }
        }

        // A map, so the last value wins when a header repeats.
        foreach ($this->getCustomHeaderList() as $header) {
            if (strtolower($header['key']) !== 'reply-to') {
                $body['headers'][$header['key']] = $header['value'];
            }
        }

        if (in_array(strtolower($this->getHeader('content-type')), ['text/html', 'multipart/alternative'], true)) {
            $body['html'] = $this->getParam('message');
            if ((string) $this->getParam('alt_body') !== '') {
                $body['text'] = $this->getParam('alt_body');
            }
        } else {
            $body['text'] = $this->getParam('message');
        }

        if ($attachments = $this->getAttachments()) {
            $body['attachments'] = $attachments;
        }

        // A sender name from the connection settings is in the site's charset, not the message's.
        $charset = $this->phpMailer->CharSet;
        $fromCharset = $this->senderNameFromSettings() ? (string) get_option('blog_charset') : $charset;
        $body = self::toUtf8($body, $charset, ['content', 'from']);
        $body['from'] = self::toUtf8($body['from'], $fromCharset);

        // Resend refuses an email without a subject. The translation is in UTF-8 already.
        if (trim($body['subject']) === '') {
            $body['subject'] = __('(no subject)', 'fluent-smtp');
        }

        return $body;
    }

    protected function formatRecipients($recipients)
    {
        return array_values(array_map(function ($recipient) {
            return self::formatQuotedAddress($recipient['email'], Arr::get($recipient, 'name', ''));
        }, $recipients));
    }

    protected function getAttachments()
    {
        $data = [];
        $attachments = $this->getParam('attachments');
        $contentIds = self::inlineContentIds($attachments);

        foreach ($attachments as $key => $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('Resend', $e);
                continue;
            }

            $row = [
                'filename'     => self::attachmentName($attachment),
                'content'      => base64_encode($file),
                'content_type' => self::attachmentType($attachment),
            ];

            // With a content_id Resend embeds the image the HTML shows with cid:.
            if ($contentIds[$key] !== '') {
                $row['content_id'] = $contentIds[$key];
            }

            $data[] = $row;
        }

        return $data;
    }

    protected function request($body)
    {
        $response = wp_safe_remote_post('https://api.resend.com/emails', array_merge($this->getDefaultParams(), [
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

        return ['id' => $result['id']];
    }

    protected function getErrorMessage($result)
    {
        $message = Arr::get((array) $result, 'message');

        return $message && is_string($message) ? $message : __('Unexpected response from Resend.', 'fluent-smtp');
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
