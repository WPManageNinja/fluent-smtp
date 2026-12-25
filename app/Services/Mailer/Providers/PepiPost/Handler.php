<?php

namespace FluentMail\App\Services\Mailer\Providers\PepiPost;

use WP_Error as WPError;
use FluentMail\Includes\Support\Arr;
use FluentMail\Includes\Core\Application;
use FluentMail\App\Services\Mailer\Manager;
use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\App\Services\Mailer\Providers\PepiPost\ValidatorTrait;

class Handler extends BaseHandler
{
    use ValidatorTrait;

    protected $emailSentCode = 202;

    protected $url = 'https://api.pepipost.com/v5/mail/send';

    public function send()
    {
        if ($this->preSend()) {
            return $this->postSend();
        }

        return $this->handleResponse(new \WP_Error(422, __('Something went wrong.', 'fluent-smtp'), []));
    }

    public function postSend()
    {
        $body = [
            'from'             => $this->getFrom(),
            'personalizations' => $this->getRecipients(),
            'subject'          => $this->getSubject(),
            'content'          => $this->getBody(),
            'headers'          => $this->getCustomEmailHeaders()
        ];

        if ($replyTo = $this->getReplyTo()) {
            $body['reply_to'] = $replyTo;
        }

        if (!empty($this->getParam('attachments'))) {
            $body['attachments'] = $this->getAttachments();
        }

        $params = [
            'body'    => json_encode($body),
            'headers' => $this->getRequestHeaders()
        ];

        $params = array_merge($params, $this->getDefaultParams());

        $response = wp_safe_remote_post($this->url, $params);

        if (is_wp_error($response)) {
            $returnResponse = new \WP_Error($response->get_error_code(), $response->get_error_message(), $response->get_error_messages());
        } else {
            $responseBody = wp_remote_retrieve_body($response);

            $responseCode = wp_remote_retrieve_response_code($response);

            $isOKCode = $responseCode == $this->emailSentCode;

            $responseBody = \json_decode($responseBody, true);

            if ($isOKCode) {
                $returnResponse = [
                    'id'      => Arr::get($responseBody, 'data.message_id'),
                    'message' => Arr::get($responseBody, 'message')
                ];
            } else {
                $returnResponse = new \WP_Error($responseCode, $this->errorMessage($responseBody), $responseBody);
            }
        }

        $this->response = $returnResponse;

        return $this->handleResponse($this->response);
    }

    /**
     * Netcore's error text. The API sends `error` as a string for some failures
     * (a bad key) and as a list of {message, field} for others (a bad request).
     * The list used to reach WP_Error as an array, so the log showed "Array"
     * instead of the reason.
     *
     * @param mixed $responseBody
     * @return string
     */
    protected function errorMessage($responseBody)
    {
        $error = is_array($responseBody) ? Arr::get($responseBody, 'error') : null;

        if (is_string($error) && $error !== '') {
            return $error;
        }

        if (is_array($error)) {
            $messages = [];
            foreach ($error as $item) {
                if (is_array($item) && !empty($item['message']) && is_string($item['message'])) {
                    $field = isset($item['field']) && is_string($item['field']) && $item['field'] !== '' ? ' (' . $item['field'] . ')' : '';
                    $messages[] = $item['message'] . $field;
                } elseif (is_string($item) && $item !== '') {
                    $messages[] = $item;
                }
            }
            if ($messages) {
                return implode('; ', $messages);
            }
        }

        return __('Unknown Error', 'fluent-smtp');
    }

    public function setSettings($settings)
    {
        if ($settings['key_store'] == 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_PEPIPOST_API_KEY') ? FLUENTMAIL_PEPIPOST_API_KEY : '';
        }

        $this->settings = $settings;
        return $this;
    }

    protected function getFrom()
    {
        return [
            'name'  => $this->getParam('sender_name'),
            'email' => $this->getParam('sender_email')
        ];
    }

    protected function getReplyTo()
    {
        if ($replyTo = $this->getParam('headers.reply-to')) {
            $replyTo = reset($replyTo);

            return $replyTo['email'];
        }
    }

    protected function getRecipients()
    {
        $recipients = [
            'to'  => $this->getTo(),
            'cc'  => $this->getCarbonCopy(),
            'bcc' => $this->getBlindCarbonCopy(),
        ];

        $recipients = array_filter($recipients);

        foreach ($recipients as $key => $recipient) {
            $array = array_map(function ($recipient) {
                return isset($recipient['name'])
                    ? $recipient['name'] . ' <' . $recipient['email'] . '>'
                    : $recipient['email'];
            }, $recipient);

            $this->attributes['formatted'][$key] = implode(', ', $array);
        }

        return [$recipients];
    }

    protected function getTo()
    {
        return $this->getParam('to');
    }

    protected function getCarbonCopy()
    {
        return array_map(function ($cc) {
            return ['email' => $cc['email']];
        }, $this->getParam('headers.cc'));
    }

    protected function getBlindCarbonCopy()
    {
        return array_map(function ($bcc) {
            return ['email' => $bcc['email']];
        }, $this->getParam('headers.bcc'));
    }

    /**
     * The `content` parts of the v5 request.
     *
     * The v5 API accepts only `html` and `amp` parts (the official SDK's TypeEnum),
     * so a plain-text alternative cannot be sent, and AltBody is not AMP. HTML and
     * multipart email goes out as its HTML body. A plain-text email goes out as
     * HTML too, escaped exactly and with its line breaks kept, so it reads as
     * written; one that carries HTML tags is left as it is.
     *
     * @return array[]
     */
    protected function getBody()
    {
        $message = (string) $this->getParam('message');
        $contentType = strtolower((string) $this->phpMailer->ContentType . ' ' . (string) $this->getHeader('content-type'));
        $isHtml = strpos($contentType, 'html') !== false || strpos($contentType, 'multipart/alternative') !== false;

        // A body declared as plain text that carries HTML tags (a plugin that sends
        // HTML without setting the content type) goes out as before, unescaped.
        // Only a real tag counts: a tag name followed by a space, "/" or ">", or a
        // comment or doctype. strip_tags() also treats "Name <john@example.com>"
        // and "<https://...>" as tags, which sent such text raw and lost it.
        if (!$isHtml && !preg_match('~<(?:/?[a-z][a-z0-9-]*(?:[\s/][^<>]*)?>|!--|!doctype\b)~i', $message)) {
            $message = nl2br(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true), false);
        }

        return [
            [
                'type'  => 'html',
                'value' => $message
            ]
        ];
    }

    protected function getAttachments()
    {
        $data = [];

        foreach ($this->getParam('attachments') as $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('PepiPost', $e);
                continue;
            }

            $data[] = [
                'name'    => self::attachmentName($attachment),
                'content' => base64_encode($file)
            ];
        }

        return $data;
    }

    protected function getCustomEmailHeaders()
    {
        return [];
    }

    protected function getRequestHeaders()
    {
        return [
            'content-type' => 'application/json',
            'api_key'      => $this->getSetting('api_key')
        ];
    }
}
