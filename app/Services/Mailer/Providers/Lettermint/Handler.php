<?php

namespace FluentMail\App\Services\Mailer\Providers\Lettermint;

use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\Includes\Support\Arr;

class Handler extends BaseHandler
{
    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') === 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_LETTERMINT_API_KEY') ? FLUENTMAIL_LETTERMINT_API_KEY : '';
        }

        return parent::setSettings($settings);
    }

    public function validateProviderInformation($connection)
    {
        $this->setSettings($connection);

        if (!$this->getSetting('api_key')) {
            $this->throwValidationException(['api_key' => ['required' => __('Lettermint API token is required.', 'fluent-smtp')]]);
        }
    }

    public function checkConnection($connection)
    {
        $this->setSettings($connection);

        $response = wp_safe_remote_get('https://api.lettermint.co/v1/ping', [
            'timeout' => 15,
            'headers' => $this->getRequestHeaders(),
        ]);

        $code = wp_remote_retrieve_response_code($response);

        if (in_array($code, [401, 403], true)) {
            $this->throwValidationException(['api_key' => ['required' => __('Lettermint does not accept this API token.', 'fluent-smtp')]]);
        }

        if ($code !== 200) {
            $message = is_wp_error($response) ? $response->get_error_message() : __('Unexpected response from Lettermint.', 'fluent-smtp');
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

        list($attachments, $renamedIds) = $this->getAttachments();

        if (in_array(strtolower($this->getHeader('content-type')), ['text/html', 'multipart/alternative'], true)) {
            $body['html'] = self::pointHtmlAtInlineNames($this->getParam('message'), $renamedIds, array_column($renamedIds, 'name'));
            if ((string) $this->getParam('alt_body') !== '') {
                $body['text'] = $this->getParam('alt_body');
            }
        } else {
            $body['text'] = $this->getParam('message');
        }

        if ($attachments) {
            $body['attachments'] = $attachments;
        }

        // A sender name from the connection settings is in the site's charset, not the message's.
        $charset = $this->phpMailer->CharSet;
        $fromCharset = $this->senderNameFromSettings() ? (string) get_option('blog_charset') : $charset;
        $body = self::toUtf8($body, $charset, ['content', 'from']);
        $body['from'] = self::toUtf8($body['from'], $fromCharset);

        // Lettermint refuses an email without a subject. The translation is in UTF-8 already.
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

    /**
     * @return array The attachments, and the content IDs that got another name.
     */
    protected function getAttachments()
    {
        $data = [];
        $renamedIds = [];
        $attachments = $this->getParam('attachments');
        $contentIds = self::inlineContentIds($attachments);

        foreach ($attachments as $key => $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('Lettermint', $e);
                continue;
            }

            $row = [
                'filename'     => self::attachmentName($attachment),
                'content'      => base64_encode($file),
                'content_type' => self::attachmentType($attachment),
            ];


            if ($contentIds[$key] !== '') {
                // As the HTML has it. inlineContentIds() removes some characters.
                $contentId = (string) $attachment[7];
                // Lettermint refuses an email with any other character in a content ID.
                if (!preg_match('/^[a-zA-Z0-9._@-]+$/D', $contentId)) {
                    $renamedIds[] = ['cid' => $contentId, 'name' => 'inline-' . md5($contentId)];
                    $contentId = 'inline-' . md5($contentId);
                }
                $row['content_id'] = $contentId;
            }

            $data[] = $row;
        }

        return [$data, $renamedIds];
    }

    protected function request($body)
    {
        $response = wp_safe_remote_post('https://api.lettermint.co/v1/send', array_merge($this->getDefaultParams(), [
            'redirection' => 0,
            'headers'     => $this->getRequestHeaders(),
            'body'        => wp_json_encode($body),
        ]));

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $result = (array) json_decode(wp_remote_retrieve_body($response), true);

        if (!in_array($code, [200, 202], true) || empty($result['message_id'])) {
            $message = Arr::get($result, 'error.message') ?: Arr::get($result, 'message');
            $message = $message && is_string($message) ? $message : __('Unexpected response from Lettermint.', 'fluent-smtp');

            return new \WP_Error($code ?: 400, $message, $result);
        }

        return [
            'id'     => $result['message_id'],
            'status' => Arr::get($result, 'status', ''),
        ];
    }

    protected function getRequestHeaders()
    {
        return [
            'x-lettermint-token' => $this->getSetting('api_key'),
            'Content-Type'       => 'application/json',
            'Accept'             => 'application/json',
        ];
    }
}
