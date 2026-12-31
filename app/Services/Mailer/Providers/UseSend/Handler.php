<?php

namespace FluentMail\App\Services\Mailer\Providers\UseSend;

use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\Includes\Support\Arr;

class Handler extends BaseHandler
{
    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') === 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_USESEND_API_KEY') ? FLUENTMAIL_USESEND_API_KEY : '';
        }

        return parent::setSettings($settings);
    }

    public function validateProviderInformation($connection)
    {
        $this->setSettings($connection);
        $errors = [];

        if (!$this->getSetting('api_key')) {
            $errors['api_key']['required'] = __('Enter the useSend API key. After a change of the useSend URL it has to be entered again.', 'fluent-smtp');
        }

        if (!preg_match('#^https?://[^/\s]+#i', (string) $this->getSetting('api_url'))) {
            $errors['api_url']['required'] = __('Enter the full useSend URL, starting with https://.', 'fluent-smtp');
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
            $this->throwValidationException(['api_url' => ['required' => __('There is no useSend API at this URL.', 'fluent-smtp')]]);
        }

        // A key with sending access only may not list domains. That answer names the key type, so the key exists.
        if (in_array($code, [401, 403], true) && strpos($message, 'SENDING') === false) {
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
            // useSend refuses an email without a subject.
            'subject' => trim($this->getSubject()) === '' ? __('(no subject)', 'fluent-smtp') : $this->getSubject(),
        ];

        foreach (['cc' => 'cc', 'bcc' => 'bcc', 'reply-to' => 'replyTo'] as $header => $field) {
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

        return self::toUtf8($body, $this->phpMailer->CharSet, ['content']);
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

        // The API takes a name and contents only: no type, and no content ID to embed an image with.
        foreach ($this->getParam('attachments') as $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('useSend', $e);
                continue;
            }

            $data[] = [
                'filename' => self::attachmentName($attachment),
                'content'  => base64_encode($file),
            ];
        }

        return $data;
    }

    protected function request($body)
    {
        // Not wp_safe_remote_post(): a self-hosted useSend may be on the site's own network.
        $response = wp_remote_post($this->getEndpoint('emails'), array_merge($this->getDefaultParams(), [
            'redirection' => 0,
            'headers'     => $this->getRequestHeaders(),
            'body'        => wp_json_encode($body),
        ]));

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $result = json_decode(wp_remote_retrieve_body($response), true);

        if ($code !== 200 || empty($result['emailId'])) {
            return new \WP_Error($code ?: 400, $this->getErrorMessage($result), $result);
        }

        return ['id' => $result['emailId']];
    }

    protected function getEndpoint($path)
    {
        return untrailingslashit($this->getSetting('api_url')) . '/api/v1/' . $path;
    }

    protected function getErrorMessage($result)
    {
        $message = Arr::get((array) $result, 'error.message');

        return $message && is_string($message) ? $message : __('Unexpected response from useSend.', 'fluent-smtp');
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
