<?php

namespace FluentMail\App\Services\Mailer\Providers\Mandrill;

use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\Includes\Support\Arr;

class Handler extends BaseHandler
{
    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') === 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_MANDRILL_API_KEY') ? FLUENTMAIL_MANDRILL_API_KEY : '';
        }

        return parent::setSettings($settings);
    }

    public function validateProviderInformation($connection)
    {
        $this->setSettings($connection);

        if (!$this->getSetting('api_key')) {
            $this->throwValidationException(['api_key' => ['required' => __('Mailchimp Transactional API key is required.', 'fluent-smtp')]]);
        }
    }

    public function checkConnection($connection)
    {
        $this->setSettings($connection);

        $result = $this->post('users/ping2', []);

        if (is_wp_error($result) || Arr::get($result, 'PING') !== 'PONG!') {
            $message = is_wp_error($result) ? $result->get_error_message() : __('Unexpected response from Mandrill.', 'fluent-smtp');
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
        $message = [
            'from_email'          => $this->getParam('sender_email'),
            'from_name'           => (string) $this->getParam('sender_name'),
            'to'                  => array_merge(
                $this->formatRecipients($this->getParam('to'), 'to'),
                $this->formatRecipients($this->getHeader('cc'), 'cc'),
                $this->formatRecipients($this->getHeader('bcc'), 'bcc')
            ),
            'subject'             => $this->getSubject(),
            // Show everyone the same To and Cc, as other providers do. BCC stays hidden.
            'preserve_recipients' => true,
        ];

        $replyTo = $this->getHeader('reply-to');

        // A map, so the last value wins when a header repeats.
        foreach ($this->getCustomHeaderList() as $header) {
            // PHPMailer's own Reply-To list goes before a Reply-To added as a custom header.
            if (!$replyTo || strtolower($header['key']) !== 'reply-to') {
                $message['headers'][$header['key']] = $header['value'];
            }
        }

        // There is no Reply-To field.
        if ($replyTo) {
            $message['headers']['Reply-To'] = implode(', ', array_map(function ($address) {
                return self::formatQuotedAddress($address['email'], Arr::get($address, 'name', ''));
            }, $replyTo));
        }

        if (in_array(strtolower($this->getHeader('content-type')), ['text/html', 'multipart/alternative'], true)) {
            $message['html'] = $this->getParam('message');
            if ((string) $this->getParam('alt_body') !== '') {
                $message['text'] = $this->getParam('alt_body');
            }
        } else {
            $message['text'] = $this->getParam('message');
        }

        // A sender name from the connection settings is in the site's charset, not the message's.
        $charset = $this->phpMailer->CharSet;
        $fromCharset = $this->senderNameFromSettings() ? (string) get_option('blog_charset') : $charset;
        $message = self::toUtf8(array_merge($message, $this->getAttachments()), $charset, ['content', 'from_name']);
        $message['from_name'] = self::toUtf8($message['from_name'], $fromCharset);

        return $message;
    }

    protected function formatRecipients($recipients, $type)
    {
        return array_values(array_map(function ($recipient) use ($type) {
            return [
                'email' => $recipient['email'],
                'name'  => (string) Arr::get($recipient, 'name', ''),
                'type'  => $type,
            ];
        }, (array) $recipients));
    }

    /**
     * @return array The "attachments" and "images" fields, each only when it has files.
     */
    protected function getAttachments()
    {
        $data = [];
        $attachments = $this->getParam('attachments');
        $contentIds = self::inlineContentIds($attachments);

        foreach ($attachments as $key => $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('Mandrill', $e);
                continue;
            }

            $row = [
                'type'    => strtolower(self::attachmentType($attachment)),
                'name'    => self::attachmentName($attachment),
                'content' => base64_encode($file),
            ];

            // "images" takes image types only, and the name is the content ID.
            if ($contentIds[$key] !== '' && strpos($row['type'], 'image/') === 0) {
                $data['images'][] = array_merge($row, ['name' => $contentIds[$key]]);
            } else {
                $data['attachments'][] = $row;
            }
        }

        return $data;
    }

    protected function request($message)
    {
        $result = $this->post('messages/send', ['message' => $message]);

        if (is_wp_error($result)) {
            return $result;
        }

        // One entry for each recipient. The fallback connection sends the whole email again,
        // so this is a failure only when Mandrill took none of them.
        $ids = [];
        $rejected = [];
        foreach ($result as $recipient) {
            if (in_array(Arr::get($recipient, 'status'), ['sent', 'queued', 'scheduled'], true)) {
                $ids[] = Arr::get($recipient, '_id', '');
            } else {
                $rejected[] = $recipient;
            }
        }

        if (!$ids) {
            if ($rejected) {
                $this->noRetry = self::REFUSED;
            }

            $reason = Arr::get($rejected, '0.reject_reason') ?: Arr::get($rejected, '0.status');

            return new \WP_Error(422, $reason
                ? sprintf(__('Mandrill rejected the email: %s', 'fluent-smtp'), $reason)
                : __('Unexpected response from Mandrill.', 'fluent-smtp'), $result);
        }

        $sent = ['id' => $ids[0], 'ids' => $ids];

        if ($rejected) {
            $sent['message'] = __('Mandrill accepted the email for some recipients only.', 'fluent-smtp');
            $sent['rejected'] = $rejected;
        }

        return $sent;
    }

    protected function post($path, $body)
    {
        $response = wp_safe_remote_post('https://mandrillapp.com/api/1.3/' . $path, array_merge($this->getDefaultParams(), [
            'redirection' => 0,
            'headers'     => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            // Mandrill reads the key from the body, not from a header.
            'body'        => wp_json_encode(['key' => $this->getSetting('api_key')] + $body),
        ]));

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $result = json_decode(wp_remote_retrieve_body($response), true);

        if ($code !== 200 || !is_array($result)) {
            $message = Arr::get((array) $result, 'message');
            $message = $message && is_string($message) ? $message : __('Unexpected response from Mandrill.', 'fluent-smtp');

            return new \WP_Error($code ?: 400, $message, $result);
        }

        return $result;
    }
}
