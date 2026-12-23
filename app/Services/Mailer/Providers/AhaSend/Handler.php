<?php

namespace FluentMail\App\Services\Mailer\Providers\AhaSend;

use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\Includes\Support\Arr;

class Handler extends BaseHandler
{
    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') === 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_AHASEND_API_KEY') ? FLUENTMAIL_AHASEND_API_KEY : '';
            $settings['account_id'] = defined('FLUENTMAIL_AHASEND_ACCOUNT_ID') ? FLUENTMAIL_AHASEND_ACCOUNT_ID : '';
        }

        return parent::setSettings($settings);
    }

    public function validateProviderInformation($connection)
    {
        $this->setSettings($connection);
        $errors = [];

        if (!$this->getSetting('api_key')) {
            $errors['api_key']['required'] = __('AhaSend API key is required.', 'fluent-smtp');
        }
        if (!wp_is_uuid($this->getSetting('account_id'))) {
            $errors['account_id']['required'] = __('Enter a valid AhaSend account ID (UUID).', 'fluent-smtp');
        }

        if ($errors) {
            $this->throwValidationException($errors);
        }
    }

    public function checkConnection($connection)
    {
        $this->setSettings($connection);

        // A sandbox send checks the actual sender domain with a send-only key.
        $result = $this->request([
            'sandbox'      => true,
            'from'         => ['email' => $this->getSetting('sender_email')],
            'recipients'   => [['email' => 'test@example.com']],
            'subject'      => 'FluentSMTP',
            'text_content' => 'AhaSend connection check',
        ]);

        if (is_wp_error($result)) {
            $field = $result->get_error_code() === 401 ? 'api_key' : 'connection';
            $this->throwValidationException([$field => ['required' => $result->get_error_message()]]);
        }

        return true;
    }

    public function send()
    {
        if (!$this->preSend() || !$this->phpMailer->preSend()) {
            return $this->handleResponse(new \WP_Error(422, __('Something went wrong.', 'fluent-smtp')));
        }

        $count = count($this->getParam('to')) + count($this->getHeader('cc')) + count($this->getHeader('bcc'));
        if (!$this->getParam('to')) {
            return $this->handleResponse(new \WP_Error(422, __('AhaSend requires at least one To address.', 'fluent-smtp')));
        }
        if ($count > 50) {
            return $this->handleResponse(new \WP_Error(422, __('AhaSend allows up to 50 recipients across To, CC and BCC.', 'fluent-smtp')));
        }

        $this->response = $this->request($this->getMessage());

        return $this->handleResponse($this->response);
    }

    protected function getMessage()
    {
        $body = [
            'from'    => ['email' => $this->getParam('sender_email')],
            'subject' => $this->getSubject(),
        ];
        if ($name = $this->getParam('sender_name')) {
            $body['from']['name'] = $name;
        }

        // /messages sends separate copies. A conversation preserves a shared To list and CC/BCC.
        $to = array_values($this->getParam('to'));
        if (count($to) === 1 && !$this->getHeader('cc') && !$this->getHeader('bcc')) {
            $body['recipients'] = $to;
        } else {
            $body['to'] = $to;
            foreach (['cc', 'bcc'] as $field) {
                if ($addresses = $this->getHeader($field)) {
                    $body[$field] = array_values($addresses);
                }
            }
        }

        // AhaSend accepts one Reply-To and a header map (last value wins for repeated names).
        if ($replyTo = $this->getHeader('reply-to')) {
            $body['reply_to'] = reset($replyTo);
        }
        foreach ($this->getCustomHeaderList() as $header) {
            if (!in_array(strtolower($header['key']), ['to', 'cc', 'bcc', 'reply-to'], true)) {
                $body['headers'][$header['key']] = $header['value'];
            }
        }

        if (in_array(strtolower($this->getHeader('content-type')), ['text/html', 'multipart/alternative'], true)) {
            $body['html_content'] = $this->getParam('message');
            if ($this->getParam('alt_body') !== '') {
                $body['text_content'] = $this->getParam('alt_body');
            }
        } else {
            $body['text_content'] = $this->getParam('message');
        }

        foreach ($this->getParam('attachments') as $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('AhaSend', $e);
                continue;
            }

            $part = [
                'file_name'    => self::attachmentName($attachment),
                'content_type' => self::attachmentType($attachment),
                'base64'       => true,
                'data'         => base64_encode($file),
            ];
            $cid = self::inlineContentId($attachment);
            if ($cid !== '') {
                $part['content_id'] = '<' . trim($cid, '<>') . '>';
            }
            $body['attachments'][] = $part;
        }

        return self::toUtf8($body, $this->phpMailer->CharSet, ['data']);
    }

    protected function request($body)
    {
        $url = 'https://api.ahasend.com/v2/accounts/' . rawurlencode($this->getSetting('account_id')) . '/messages';
        if (isset($body['to'])) {
            $url .= '/conversation';
        }

        $response = wp_safe_remote_post($url, array_merge($this->getDefaultParams(), [
            'redirection' => 0,
            'headers'     => [
                'Authorization' => 'Bearer ' . $this->getSetting('api_key'),
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
            'body' => wp_json_encode($body),
        ]));

        if (is_wp_error($response)) {
            return $response;
        }

        return $this->parseResponse($response);
    }

    protected function parseResponse($response)
    {
        $code = wp_remote_retrieve_response_code($response);
        $result = json_decode(wp_remote_retrieve_body($response), true);
        $unknown = __('Unexpected response from AhaSend.', 'fluent-smtp');
        if ($code !== 202 || empty($result['data']) || !is_array($result['data'])) {
            $message = isset($result['message']) && is_string($result['message']) ? $result['message'] : $unknown;
            return new \WP_Error($code ?: 400, $message);
        }

        // HTTP 202 can include per-recipient failures. Fallback resends the whole
        // message, so only trigger it if AhaSend accepted no copies at all.
        $ids = [];
        $rejected = [];
        foreach ($result['data'] as $item) {
            if (!empty($item['error']) || empty($item['id']) || !is_string($item['id']) || ($item['status'] ?? '') === 'error') {
                $rejected[] = [
                    'email' => $item['recipient']['email'] ?? '',
                    'error' => !empty($item['error']) && is_string($item['error']) ? $item['error'] : $unknown,
                ];
                continue;
            }
            $ids[] = $item['id'];
        }

        if (!$ids) {
            return new \WP_Error(422, $rejected[0]['error'], $rejected);
        }

        $response = ['id' => $ids[0], 'ids' => $ids];
        if ($rejected) {
            $response['message'] = __('AhaSend accepted the email for some recipients only.', 'fluent-smtp');
            $response['rejected'] = $rejected;
        }

        return $response;
    }
}
