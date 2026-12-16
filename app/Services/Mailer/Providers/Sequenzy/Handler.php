<?php

namespace FluentMail\App\Services\Mailer\Providers\Sequenzy;

use FluentMail\Includes\Support\Arr;
use FluentMail\App\Services\Mailer\BaseHandler;

class Handler extends BaseHandler
{
    use ValidatorTrait;

    protected $emailSentCode = 200;

    protected $url = 'https://api.sequenzy.com/api/v1/transactional/send';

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
            'body'    => $this->getMessageHtml(),
        ];

        if ($replyTo = $this->getReplyTo()) {
            $body['replyTo'] = $replyTo;
        }

        if ($cc = $this->getCarbonCopy()) {
            $body['cc'] = $cc;
        }

        if ($bcc = $this->getBlindCarbonCopy()) {
            $body['bcc'] = $bcc;
        }

        if (!empty($this->getParam('attachments'))) {
            $attachments = $this->getAttachments();
            if (!empty($attachments)) {
                $body['attachments'] = $attachments;
            }
        }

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

        $params = array_merge([
            'headers'     => $this->getRequestHeaders(),
            'body'        => wp_json_encode($body),
            'redirection' => 0,
        ], $this->getDefaultParams());

        $response = wp_safe_remote_post($this->url, $params);

        if (is_wp_error($response)) {
            $returnResponse = new \WP_Error(
                $response->get_error_code(),
                $response->get_error_message(),
                $response->get_error_messages()
            );
        } else {
            $responseBody = wp_remote_retrieve_body($response);
            $responseCode = (int) wp_remote_retrieve_response_code($response);

            $decoded = \json_decode($responseBody, true);
            $isOKCode = $responseCode >= 200
                && $responseCode < 300
                && is_array($decoded)
                && Arr::get($decoded, 'success') === true
                && !empty(Arr::get($decoded, 'emailSendId'));

            if ($isOKCode) {
                $returnResponse = [
                    'id'      => (string) Arr::get($decoded, 'emailSendId', ''),
                    'message' => __('Email sent successfully via Sequenzy', 'fluent-smtp'),
                ];
            } else {
                $errorMessage = is_array($decoded)
                    ? Arr::get($decoded, 'error', Arr::get($decoded, 'message', __('Unknown Error', 'fluent-smtp')))
                    : __('Invalid response from Sequenzy API.', 'fluent-smtp');
                $returnResponse = new \WP_Error($responseCode ?: 400, (string) $errorMessage, $decoded ?: $responseBody);
            }
        }

        $this->response = $returnResponse;

        return $this->handleResponse($this->response);
    }

    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') == 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_SEQUENZY_API_KEY') ? FLUENTMAIL_SEQUENZY_API_KEY : '';
        }

        $this->settings = $settings;
        return $this;
    }

    protected function getMessageHtml()
    {
        $contentType = $this->getHeader('content-type');
        $message = (string) $this->getParam('message');

        if ($contentType == 'text/html' || $contentType == 'multipart/alternative') {
            return $message;
        }

        return '<pre>' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
    }

    protected function getFrom()
    {
        return $this->formatNamedAddress(
            (string) $this->getParam('sender_email'),
            (string) $this->getParam('sender_name')
        );
    }

    protected function getReplyTo()
    {
        if ($replyTo = $this->getParam('headers.reply-to')) {
            $replyTo = reset($replyTo);

            if (empty($replyTo['email'])) {
                return null;
            }

            return $this->formatNamedAddress(
                (string) $replyTo['email'],
                isset($replyTo['name']) ? (string) $replyTo['name'] : ''
            );
        }

        return null;
    }

    protected function getTo()
    {
        return $this->formatRecipients($this->getParam('to'));
    }

    protected function getCarbonCopy()
    {
        return $this->formatRecipients($this->getParam('headers.cc'));
    }

    protected function getBlindCarbonCopy()
    {
        return $this->formatRecipients($this->getParam('headers.bcc'));
    }

    protected function formatRecipients($recipients)
    {
        if (empty($recipients)) {
            return [];
        }

        $list = [];
        foreach ($recipients as $recipient) {
            if (empty($recipient['email'])) {
                continue;
            }
            $list[] = $recipient['email'];
        }

        return $list;
    }

    protected function formatNamedAddress($email, $name = '')
    {
        $email = trim((string) $email);
        $name = trim(preg_replace('/[\r\n\0]+/', ' ', (string) $name));

        if ($name === '') {
            return $email;
        }

        if (preg_match('/[\\\\"<>,;:()@\[\]\.]/', $name)) {
            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $name);
            return '"' . $escaped . '" <' . $email . '>';
        }

        return $name . ' <' . $email . '>';
    }

    protected function getAttachments()
    {
        $data = [];

        foreach ($this->getParam('attachments') as $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('Sequenzy', $e);
                continue;
            }

            $row = [
                'filename'    => self::attachmentName($attachment),
                'content'     => base64_encode($file),
                'contentType' => self::attachmentType($attachment),
            ];

            // An embedded image goes out inline so HTML cid: references resolve.
            $contentId = self::inlineContentId($attachment);
            if ($contentId !== '') {
                $row['contentId'] = $contentId;
            }

            $data[] = $row;
        }

        return $data;
    }

    protected function getRequestHeaders()
    {
        return [
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $this->getSetting('api_key'),
        ];
    }
}
