<?php

namespace FluentMail\App\Services\Mailer\Providers\Scaleway;

use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\Includes\Support\Arr;

class Handler extends BaseHandler
{
    /**
     * Transactional Email runs in the Paris region only.
     */
    protected $url = 'https://api.scaleway.com/transactional-email/v1alpha1/regions/fr-par';

    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') === 'wp_config') {
            $settings['api_key']    = defined('FLUENTMAIL_SCALEWAY_API_KEY') ? FLUENTMAIL_SCALEWAY_API_KEY : '';
            $settings['project_id'] = defined('FLUENTMAIL_SCALEWAY_PROJECT_ID') ? FLUENTMAIL_SCALEWAY_PROJECT_ID : '';
        }

        return parent::setSettings($settings);
    }

    public function validateProviderInformation($connection)
    {
        $this->setSettings($connection);

        $errors = [];

        if (!$this->getSetting('api_key')) {
            $errors['api_key']['required'] = __('Scaleway API secret key is required.', 'fluent-smtp');
        }

        if (!wp_is_uuid($this->getSetting('project_id'))) {
            $errors['project_id']['required'] = __('Enter a valid Scaleway project ID.', 'fluent-smtp');
        }

        if ($errors) {
            $this->throwValidationException($errors);
        }
    }

    public function checkConnection($connection)
    {
        $this->setSettings($connection);

        $response = wp_safe_remote_get($this->url . '/domains?project_id=' . rawurlencode($this->getSetting('project_id')), [
            'timeout' => 15,
            'headers' => $this->getRequestHeaders(),
        ]);

        $code = wp_remote_retrieve_response_code($response);

        if ($code === 401) {
            $this->throwValidationException(['api_key' => ['required' => __('Scaleway does not accept this secret key.', 'fluent-smtp')]]);
        }

        // A key that can only send may not list domains, and gets a 403.
        if (!in_array($code, [200, 403], true)) {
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
            'project_id' => $this->getSetting('project_id'),
            'from'       => $this->formatRecipient([
                'email' => $this->getParam('sender_email'),
                'name'  => $this->getParam('sender_name'),
            ]),
            'to'         => $this->formatRecipients($this->getParam('to')),
            'subject'    => $this->getSubject(),
        ];

        foreach (['cc', 'bcc'] as $field) {
            if ($addresses = $this->getHeader($field)) {
                $body[$field] = $this->formatRecipients($addresses);
            }
        }

        $customReplyTo = [];

        foreach ($this->getCustomHeaderList() as $header) {
            if (strtolower($header['key']) !== 'reply-to') {
                $body['additional_headers'][] = $header;
                continue;
            }

            foreach (self::splitAddressList($header['value']) as $address) {
                $hasName = preg_match('/^(.*)<(.+)>\s*$/s', $address, $parts);
                $customReplyTo[] = [
                    'email' => trim($hasName ? $parts[2] : $address),
                    'name'  => $hasName ? self::unquoteName(trim($parts[1])) : '',
                ];
            }
        }

        // There is no Reply-To field. The header takes a comma-separated list.
        // Scaleway encodes a non-ASCII value as a whole, address included, so the names are encoded here.
        // PHPMailer's own Reply-To list goes before a Reply-To added as a custom header.
        if ($replyTo = $this->getHeader('reply-to') ?: $customReplyTo) {
            $body['additional_headers'][] = [
                'key'   => 'Reply-To',
                'value' => implode(', ', array_map(function ($address) {
                    return preg_replace('/\s+/', ' ', $this->phpMailer->addrFormat([$address['email'], Arr::get($address, 'name', '')]));
                }, $replyTo)),
            ];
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
                $this->logAttachmentFailure('Scaleway', $e);
                continue;
            }

            $data[] = [
                'name'    => self::attachmentName($attachment),
                'type'    => self::attachmentType($attachment),
                'content' => base64_encode($file),
            ];
        }

        return $data;
    }

    protected function request($body)
    {
        $response = wp_safe_remote_post($this->url . '/emails', array_merge($this->getDefaultParams(), [
            'redirection' => 0,
            'headers'     => $this->getRequestHeaders(),
            'body'        => wp_json_encode($body),
        ]));

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $result = json_decode(wp_remote_retrieve_body($response), true);

        // One entry for each recipient.
        $ids = array_column((array) Arr::get((array) $result, 'emails'), 'id');

        if ($code !== 200 || !$ids) {
            return new \WP_Error($code ?: 400, $this->getErrorMessage($result), $result);
        }

        return ['id' => $ids[0], 'ids' => $ids];
    }

    protected function getErrorMessage($result)
    {
        $message = Arr::get((array) $result, 'message');

        return $message && is_string($message) ? $message : __('Unexpected response from Scaleway.', 'fluent-smtp');
    }

    protected function getRequestHeaders()
    {
        return [
            'X-Auth-Token' => $this->getSetting('api_key'),
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ];
    }
}
