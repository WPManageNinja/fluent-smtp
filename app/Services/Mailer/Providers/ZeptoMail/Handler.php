<?php

namespace FluentMail\App\Services\Mailer\Providers\ZeptoMail;

use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\Includes\Support\Arr;

class Handler extends BaseHandler
{
    /**
     * An account lives in one Zoho data center, and its token works on that API host only.
     */
    const HOSTS = [
        'com'    => 'cpaas.zoho.com',
        'eu'     => 'cpaas.zoho.eu',
        'in'     => 'cpaas.zoho.in',
        'com.au' => 'cpaas.zoho.com.au',
        'jp'     => 'cpaas.zoho.jp',
        'ca'     => 'cpaas.zohocloud.ca',
        'sa'     => 'cpaas.zoho.sa',
        'com.cn' => 'cpaas.zoho.com.cn',
    ];

    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') === 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_ZEPTOMAIL_API_KEY') ? FLUENTMAIL_ZEPTOMAIL_API_KEY : '';
        }

        return parent::setSettings($settings);
    }

    public function validateProviderInformation($connection)
    {
        $this->setSettings($connection);

        if (!$this->getSetting('api_key')) {
            $this->throwValidationException(['api_key' => ['required' => __('Zoho CPaaS Send Mail token is required.', 'fluent-smtp')]]);
        }
    }

    public function checkConnection($connection)
    {
        $this->setSettings($connection);

        // Send Mail tokens can only send, so this posts an empty message. A valid token gets an error about its missing fields.
        $response = wp_safe_remote_post($this->getEndpoint(), [
            'timeout' => 15,
            'headers' => $this->getRequestHeaders(),
            'body'    => '{}',
        ]);

        $code = wp_remote_retrieve_response_code($response);

        if ($code === 401) {
            $this->throwValidationException([
                'api_key' => [
                    'required' => __('Zoho CPaaS does not accept this token. Check the token and the data center.', 'fluent-smtp')
                ]
            ]);
        }

        if ($code !== 400) {
            $message = is_wp_error($response) ? $response->get_error_message() : $this->getErrorMessage(json_decode(wp_remote_retrieve_body($response), true));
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
            'from'    => $this->formatAddressObject([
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

        if ($replyTo = $this->getHeader('reply-to')) {
            $body['reply_to'] = array_values(array_map([$this, 'formatAddressObject'], $replyTo));
        }

        // A map, so the last value wins when a header repeats.
        foreach ($this->getCustomHeaderList() as $header) {
            if (strtolower($header['key']) !== 'reply-to') {
                $body['mime_headers'][$header['key']] = $header['value'];
            }
        }

        if (in_array(strtolower($this->getHeader('content-type')), ['text/html', 'multipart/alternative'], true)) {
            $body['htmlbody'] = $this->getParam('message');
            if ((string) $this->getParam('alt_body') !== '') {
                $body['textbody'] = $this->getParam('alt_body');
            }
        } else {
            $body['textbody'] = $this->getParam('message');
        }

        // A sender name from the connection settings is in the site's charset, not the message's.
        $charset = $this->phpMailer->CharSet;
        $fromCharset = $this->senderNameFromSettings() ? (string) get_option('blog_charset') : $charset;
        $body = self::toUtf8(array_merge($body, $this->getAttachments()), $charset, ['content', 'from']);
        $body['from'] = self::toUtf8($body['from'], $fromCharset);

        // ZeptoMail refuses an email without a subject. The translation is in UTF-8 already.
        if (trim($body['subject']) === '') {
            $body['subject'] = __('(no subject)', 'fluent-smtp');
        }

        return $body;
    }

    protected function formatRecipients($recipients)
    {
        return array_values(array_map(function ($recipient) {
            return ['email_address' => $this->formatAddressObject($recipient)];
        }, $recipients));
    }

    protected function formatAddressObject($address)
    {
        return array_filter([
            'address' => $address['email'],
            'name'    => (string) Arr::get($address, 'name', ''),
        ], 'strlen');
    }

    /**
     * @return array The "attachments" and "inline_images" fields, each only when it has files.
     */
    protected function getAttachments()
    {
        $data = [];
        $attachments = $this->getParam('attachments');
        // The HTML does not refer to an ID that inlineContentId() has to change, so that image is not embedded.
        $contentIds = self::inlineContentIds(array_filter($attachments, function ($attachment) {
            return self::inlineContentId($attachment) === (string) Arr::get($attachment, 7, '');
        }));

        foreach ($attachments as $key => $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('ZeptoMail', $e);
                continue;
            }

            $row = [
                'name'      => self::attachmentName($attachment),
                'mime_type' => self::attachmentType($attachment),
                'content'   => base64_encode($file),
            ];

            if (Arr::get($contentIds, $key, '') !== '') {
                $data['inline_images'][] = $row + ['cid' => $contentIds[$key]];
            } else {
                $data['attachments'][] = $row;
            }
        }

        return $data;
    }

    protected function request($body)
    {
        $response = wp_safe_remote_post($this->getEndpoint(), array_merge($this->getDefaultParams(), [
            'redirection' => 0,
            'headers'     => $this->getRequestHeaders(),
            'body'        => wp_json_encode($body),
        ]));

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $result = json_decode(wp_remote_retrieve_body($response), true);

        if (!in_array($code, [200, 201], true) || empty($result['data']) || !empty($result['error'])) {
            return new \WP_Error($code ?: 400, $this->getErrorMessage($result), $result);
        }

        return [
            'id'      => Arr::get($result, 'request_id', ''),
            'message' => Arr::get($result, 'data.0.message', ''),
        ];
    }

    protected function getErrorMessage($result)
    {
        // "details" says which field is wrong. "message" is a general one.
        foreach (['error.details.0.message', 'error.message', 'data.message', 'message'] as $path) {
            $message = Arr::get((array) $result, $path);
            if ($message && is_string($message)) {
                return $message;
            }
        }

        return __('Unexpected response from Zoho CPaaS.', 'fluent-smtp');
    }

    protected function getEndpoint()
    {
        return 'https://' . (self::HOSTS[$this->getSetting('region')] ?? self::HOSTS['com']) . '/v1.1/email';
    }

    protected function getRequestHeaders()
    {
        // ZeptoMail shows the token with this prefix, so it can be part of what was pasted.
        $token = preg_replace('/^Zoho-enczapikey\s+/i', '', trim((string) $this->getSetting('api_key')));

        return [
            'Authorization' => 'Zoho-enczapikey ' . $token,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ];
    }
}
