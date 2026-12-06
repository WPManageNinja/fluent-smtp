<?php

namespace FluentMail\App\Services\Mailer\Providers\SendInBlue;

use WP_Error as WPError;
use FluentMail\Includes\Support\Arr;
use FluentMail\Includes\Core\Application;
use FluentMail\App\Services\Mailer\Manager;
use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\App\Services\Mailer\Providers\SendInBlue\ValidatorTrait;

class Handler extends BaseHandler
{
    use ValidatorTrait;

    protected $emailSentCode = 201;

    protected $url = 'https://api.brevo.com/v3/smtp/email';

    protected $allowedAttachmentExts = [
        'xlsx', 'xls', 'ods', 'docx', 'docm', 'doc', 'csv', 'pdf', 'txt', 'gif',
        'jpg', 'jpeg', 'png', 'tif', 'tiff', 'rtf', 'bmp', 'cgm', 'css', 'shtml',
        'html', 'htm', 'zip', 'xml', 'ppt', 'pptx', 'tar', 'ez', 'ics', 'mobi',
        'msg', 'pub', 'eps', 'odt', 'mp3', 'm4a', 'm4v', 'wma', 'ogg', 'flac',
        'wav', 'aif', 'aifc', 'aiff', 'mp4', 'mov', 'avi', 'mkv', 'mpeg', 'mpg', 'wmv'
    ];

    /**
     * Attachment key => ['cid' => string, 'name' => string], set for each send.
     */
    protected $inlineNames = [];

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
            'sender'      => $this->getFrom(),
            'subject'     => $this->getSubject(),
            'htmlContent' => $this->getBody()
        ];
        
        $contentType = $this->getParam('headers.content-type');

        if ($contentType == 'multipart/alternative') {
            $body['textContent'] = $this->phpMailer->AltBody;
        } else if ($contentType == 'text/plain') {
            $body['textContent'] = $this->getBody();
            unset($body['htmlContent']);
        }

        if ($replyTo = $this->getReplyTo()) {
            $body['replyTo'] = $replyTo;
        }

        $recipients = $this->setRecipients();

        $body = array_merge($body, $recipients);

        // Brevo takes headers as a name => value object; replyTo above carries Reply-To.
        $headers = [];
        foreach ($this->getCustomHeaderList() as $header) {
            if (strtolower($header['key']) !== 'reply-to') {
                $headers[$header['key']] = $header['value'];
            }
        }
        if ($headers) {
            $body['headers'] = (object) $headers;
        }

        if (!empty($this->getParam('attachments'))) {
            $this->inlineNames = isset($body['htmlContent']) ? $this->inlineNames($body['htmlContent']) : [];
            $body['attachment'] = $this->getAttachments();

            if ($this->inlineNames) {
                $body['htmlContent'] = self::pointHtmlAtInlineNames($body['htmlContent'], $this->inlineNames, array_column($body['attachment'], 'name'));
            }
        }

        $params = [
            'body'    => wp_json_encode($body),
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
                    'messageId' => Arr::get($responseBody, 'messageId')
                ];
            } else {
                $returnResponse = new \WP_Error($responseCode, Arr::get($responseBody, 'message', __('Sendinblue API Error', 'fluent-smtp')), $responseBody);
            }
        }

        $this->response = $returnResponse;

        return $this->handleResponse($this->response);
    }

    public function setSettings($settings)
    {
        if ($settings['key_store'] == 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_SENDINBLUE_API_KEY') ? FLUENTMAIL_SENDINBLUE_API_KEY : '';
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
            return reset($replyTo);
        }
    }

    protected function setRecipients()
    {
        $recipients = [
            'to'  => $this->getTo(),
            'cc'  => $this->getCarbonCopy(),
            'bcc' => $this->getBlindCarbonCopy()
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

        return $recipients;
    }

    protected function getTo()
    {
        return $this->getParam('to');
    }

    protected function getCarbonCopy()
    {
        return $this->getParam('headers.cc');
    }

    protected function getBlindCarbonCopy()
    {
        return $this->getParam('headers.bcc');
    }

    protected function getBody()
    {
        return $this->getParam('message');
    }

    /**
     * File names for the inline images this HTML shows.
     *
     * Brevo documents no inline images and its staff say they are unsupported,
     * but it embeds an attachment when the HTML's cid equals its whole file
     * name (seen in live sends). It refuses a name without an allowed extension,
     * so most cids cannot be the name: the image gets a generated one, and
     * pointHtmlAtInlineNames() edits the request's HTML to match.
     *
     * @param string $html
     * @return array Attachment key => ['cid' => string, 'name' => string].
     */
    protected function inlineNames($html)
    {
        $attachments = $this->getParam('attachments');
        $allowed = $this->allowedAttachmentExts;

        $keep = function ($cid, $attachment, $name, $plainSrc) use ($allowed) {
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if ($extension !== '' && $cid === $name && $plainSrc) {
                return true;
            }

            if ($extension === '') {
                $extension = ltrim(self::extensionForType(self::attachmentType($attachment)), '.');
            }

            return !in_array($extension, $allowed, true);
        };

        return self::inlineImageNames($attachments, $html, $keep, array_map(function ($attachment) {
            return self::attachmentName($attachment);
        }, $attachments));
    }

    protected function getAttachments()
    {
        $files = [];

        foreach ($this->getParam('attachments') as $key => $attachment) {
            $name = isset($this->inlineNames[$key]) ? $this->inlineNames[$key]['name'] : self::attachmentName($attachment);

            // The allow-list is applied to the delivered name, the only file name
            // Brevo receives; an in-memory attachment has no path. A file on disk
            // also passes on its path's extension, as before, so a name such as
            // "Rechnung Nr. 2024-001" for /uploads/r.pdf is still sent.
            $allowed = in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $this->allowedAttachmentExts, true);
            if (!$allowed && empty($attachment[5])) {
                $allowed = in_array(strtolower(pathinfo((string) $attachment[0], PATHINFO_EXTENSION)), $this->allowedAttachmentExts, true);
            }

            if (!$allowed) {
                fluentMailDebugLog(sprintf(
                    'SendInBlue: Skipped attachment %s - Brevo does not accept this file type',
                    $name
                ));
                continue;
            }

            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('SendInBlue', $e);
                continue;
            }

            $files[] = [
                'name'    => $name,
                'content' => base64_encode($file)
            ];
        }

        return $files;
    }

    protected function getCustomEmailHeaders()
    {
        return [];
    }

    protected function getRequestHeaders()
    {
        return [
            'Api-Key'      => $this->getSetting('api_key'),
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json'
        ];
    }
}
