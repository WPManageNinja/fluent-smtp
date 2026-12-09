<?php

namespace FluentMail\App\Services\Mailer\Providers\SparkPost;

use WP_Error as WPError;
use FluentMail\Includes\Support\Arr;
use FluentMail\Includes\Core\Application;
use FluentMail\App\Services\Mailer\Manager;
use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\App\Services\Mailer\Providers\SparkPost\ValidatorTrait;

class Handler extends BaseHandler
{
    use ValidatorTrait;

    protected $emailSentCode = 202;

    protected $url = 'https://api.sparkpost.com/api/v1/transmissions';

    /*
     * SparkPost US and EU are separate accounts, and an EU key works only on the EU
     * host (developers.sparkpost.com/api). Anything but 'eu' - including every
     * connection saved before this setting existed - keeps the US host.
     */
    protected $regionHosts = [
        'us' => 'api.sparkpost.com',
        'eu' => 'api.eu.sparkpost.com',
    ];

    public function send()
    {   
        if ($this->preSend()) {
            return $this->postSend();
        }

        return $this->handleResponse(new \WP_Error(422, __('Something went wrong.', 'fluent-smtp'), []) );
    }

    public function postSend()
    {
        $body = [
            'options' => [
                'sandbox' => false
            ],
            'content' => [
                'from' => $this->getFrom(),
                'subject' => $this->getSubject(),
                'html' => $this->phpMailer->Body,
                'text' => $this->phpMailer->AltBody,
                'headers' => (object) []
            ],
            'recipients' => $this->getTo(),
            'cc' => $this->getCarbonCopy(),
            'bcc' => $this->getBlindCarbonCopy()
        ];

        if ($this->getParam('headers.content-type') == 'text/plain') {
            $body['content']['text'] = $this->phpMailer->Body;
            unset($body['content']['html']);
        }

        if ($replyTo = $this->getReplyTo()) {
            $body['content']['reply_to'] = $replyTo;
        }

        /*
         * SparkPost treats a transmission without this flag as marketing mail for
         * unsubscribe and suppression purposes, and adds its own unsubscribe link.
         * A connection saved before this setting existed has none, so it counts as
         * transactional. An email with its own List-Unsubscribe (a newsletter)
         * stays marketing either way.
         */
        if ($this->getSetting('mail_type') !== 'marketing' && !$this->hasListUnsubscribe()) {
            $body['options']['transactional'] = true;
        }

        if (!empty($this->getParam('attachments'))) {
            $parts = $this->attachmentParts(isset($body['content']['html']) ? (string) $body['content']['html'] : '');

            if ($parts['attachments']) {
                $body['content']['attachments'] = $parts['attachments'];
            }

            if ($parts['inline_images']) {
                $body['content']['inline_images'] = $parts['inline_images'];
            }

            if (isset($body['content']['html'])) {
                $body['content']['html'] = $parts['html'];
            }
        }

        $params = [
            'body' => json_encode($body),
            'headers' => $this->getRequestHeaders()
        ];

        $params = array_merge($params, $this->getDefaultParams());

        $response = wp_safe_remote_post($this->getUrl(), $params);

        if (is_wp_error($response)) {
            $returnResponse = new \WP_Error($response->get_error_code(), $response->get_error_message(), $response->get_error_messages());
        } else {
            $responseBody = wp_remote_retrieve_body($response);
            $responseCode = wp_remote_retrieve_response_code($response);

            $isOKCode = $responseCode < 300;

            $responseBody = \json_decode($responseBody, true);

            if($isOKCode) {
                $returnResponse = [
                    'response' => $responseBody
                ];
            } else {
                $returnResponse = new \WP_Error($responseCode, __('SparkPost API Error', 'fluent-smtp'), $responseBody);
            }
        }

        $this->response = $returnResponse;

        return $this->handleResponse($this->response);
    }

    protected function getUrl()
    {
        $region = $this->getSetting('region');

        return is_string($region) && isset($this->regionHosts[$region])
            ? 'https://' . $this->regionHosts[$region] . '/api/v1/transmissions'
            : $this->url;
    }

    public function setSettings($settings)
    {
        if($settings['key_store'] == 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_SPARKPOST_API_KEY') ? FLUENTMAIL_SPARKPOST_API_KEY : '';
        }
        $this->settings = $settings;
        return $this;
    }

    protected function getFrom()
    {
        $email = $this->getParam('sender_email');

        if ($name = $this->getParam('sender_name')) {
            $from = self::formatAddress($email, $name);
        } else {
            $from = $email;
        }

        return $from;
    }

    protected function getTo()
    {
        $address = [];

        foreach ($this->getParam('to') as $to) {
            $address[] = [
                'address' => [
                    'email' => $to['email']
                ]
            ];
        }

        return $address;
    }

    protected function getReplyTo()
    {
        if ($replyTo = $this->getParam('headers.reply-to')) {
            $replyTo = reset($replyTo);
        
            return isset($replyTo['name'])
                ? self::formatQuotedAddress($replyTo['email'], $replyTo['name'])
                : $replyTo['email'];
        }
    }

    protected function getCarbonCopy()
    {
        $address = [];

        foreach ($this->getParam('headers.cc') as $cc) {
            $address[] = [
                'address' => [
                    'email' => $cc['email']
                ]
            ];
        }

        return $address;
    }

    protected function getBlindCarbonCopy()
    {
        $address = [];

        foreach ($this->getParam('headers.bcc') as $bcc) {
            $address[] = [
                'address' => [
                    'email' => $bcc['email']
                ]
            ];
        }

        return $address;
    }

    /**
     * The normal attachments and the embedded images, and the HTML to send.
     *
     * SparkPost puts an inline image's name in its Content-ID header and uses it as
     * the part's file name, so an image under the cid "abc@example.com" goes out
     * named like a program and Gmail refuses the email. Such an image gets a name
     * like inline-1.png and the HTML is pointed at it, as on Mailgun and SMTP2GO; one
     * that cannot be renamed goes as a normal attachment under its real name.
     *
     * @param string $html The HTML being sent, '' for a plain-text email.
     * @return array ['attachments' => array, 'inline_images' => array, 'html' => string]
     */
    protected function attachmentParts($html)
    {
        $parts = ['attachments' => [], 'inline_images' => [], 'html' => $html];

        $attachments = $this->getParam('attachments');
        $contentIds = self::inlineContentIds($attachments);
        $inlineNames = self::inlineNamesForUnsafeCids($attachments, $html);
        $sentNames = [];

        foreach ($attachments as $key => $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('SparkPost', $e);
                continue;
            }

            $contentId = $contentIds[$key];
            $name = self::attachmentName($attachment);
            $inline = $contentId !== '';

            if (isset($inlineNames[$key])) {
                $name = $inlineNames[$key]['name'];
            } elseif ($inline && self::isImageAttachment($attachment, $name) && !self::canNameByCid($contentId, $attachment, $name)) {
                $inline = false;
            } elseif ($inline) {
                $name = $contentId;
            }

            $sentNames[] = $name;

            // SparkPost's attachment object is name, type and data (all required).
            $parts[$inline ? 'inline_images' : 'attachments'][] = [
                'name' => $name,
                'type' => self::attachmentType($attachment),
                'data' => base64_encode($file)
            ];
        }

        if ($inlineNames) {
            $parts['html'] = self::pointHtmlAtInlineNames($html, $inlineNames, $sentNames);
        }

        return $parts;
    }

    protected function getCustomEmailHeaders()
    {
        return [
            'X-Mailer' => 'FluentMail - SparkPost'
        ];
    }

    protected function getRequestHeaders()
    {
        return [
            'Content-Type' => 'application/json',
            'Authorization' => $this->getSetting('api_key')
        ];
    }
}
