<?php

namespace FluentMail\App\Services\Mailer\Providers\ElasticMail;

use FluentMail\Includes\Support\Arr;
use FluentMail\App\Services\Mailer\BaseHandler;

class Handler extends BaseHandler
{
    use ValidatorTrait;

    /*
     * Elastic Email REST API v4 (api.elasticemail.com/public/v4/swagger). v2, which
     * this used before, is deprecated. The key goes in a header, never the URL:
     * URLs end up in server, proxy and HTTP-logging plugin logs.
     */
    protected $url = 'https://api.elasticemail.com/v4/';

    public function send()
    {
        if ($this->preSend()) {
            return $this->postSend();
        }

        return $this->handleResponse(new \WP_Error(422, __('Something went wrong.', 'fluent-smtp'), []));
    }

    public function postSend()
    {
        $html = '';
        $text = '';
        $contentType = $this->getHeader('content-type');

        if ($contentType == 'text/html') {
            $html = (string) $this->getBody();
        } else if ($contentType == 'multipart/alternative') {
            $html = (string) $this->getBody();
            $text = (string) $this->phpMailer->AltBody;
        } else {
            $text = (string) $this->getBody();
        }

        $parts = $this->attachmentParts($html);
        $html = $parts['html'];

        // JSON is UTF-8, so every text goes as UTF-8, converted below from the
        // email's charset; v2's form fields carried the raw bytes and the charset.
        $charset = (string) $this->phpMailer->CharSet;
        $body = [];
        if ($html !== '') {
            $body[] = ['ContentType' => 'HTML', 'Charset' => 'utf-8', 'Content' => $html];
        }
        if ($text !== '' || !$body) {
            $body[] = ['ContentType' => 'PlainText', 'Charset' => 'utf-8', 'Content' => $text];
        }

        $content = [
            'From'    => self::formatAddress($this->getParam('sender_email'), (string) $this->getParam('sender_name')),
            'Subject' => $this->getSubject(),
            'Body'    => $body,
        ];

        if ($replyTo = $this->getReplyToFormatted()) {
            $content['ReplyTo'] = $replyTo;
        }

        // A name => value object; v2 took "Name: value" form fields.
        $headers = [];
        foreach ($this->getCustomHeaderList() as $header) {
            $key = trim($header['key']);
            if ($key !== '' && strtolower($key) !== 'reply-to') {
                $headers[$key] = trim($header['value']);
            }
        }
        if ($headers) {
            $content['Headers'] = (object) $headers;
        }

        if ($parts['files']) {
            $content['Attachments'] = [];
            foreach ($parts['files'] as $file) {
                $content['Attachments'][] = [
                    'BinaryContent' => base64_encode($file['content']),
                    'Name'          => $file['name'],
                    'ContentType'   => $file['type'],
                ];
            }
        }
        unset($parts); // the request body now holds the file contents

        /*
         * v4 has no transactional flag: the endpoint sets the type. Transactional
         * mail goes to /emails/transactional, which keeps To, CC and BCC as they
         * are. Marketing mail goes to /emails, which has no CC or BCC and sends
         * each recipient a copy of their own, so every address is a recipient.
         * An email with its own List-Unsubscribe header (a newsletter) is
         * marketing whatever the setting says, as on SparkPost; Elastic Email
         * documents that List-Unsubscribe cannot be passed in transactional mail.
         */
        if ($this->getSetting('mail_type') == 'marketing' || $this->hasListUnsubscribe()) {
            $endpoint = 'emails';
            $payload = ['Recipients' => $this->marketingRecipients(), 'Content' => $content];
        } else {
            $endpoint = 'emails/transactional';
            $recipients = ['To' => $this->addressStrings($this->getParam('to'))];
            if ($cc = $this->addressStrings($this->getCarbonCopy())) {
                $recipients['CC'] = $cc;
            }
            if ($bcc = $this->addressStrings($this->getBlindCarbonCopy())) {
                $recipients['BCC'] = $bcc;
            }
            $payload = ['Recipients' => $recipients, 'Content' => $content];
        }

        /*
         * Each text from the charset it is in. Message text (subject, body,
         * recipients, Reply-To, headers) is in the message's charset. The sender name
         * is in the site's charset when it comes from the connection settings (as
         * setFrom() takes it: Force Sender Name, or a name left as "WordPress"),
         * and in the message's otherwise. Attachment names are in the message's
         * charset too: PHPMailer writes them with encodeHeader(), which uses CharSet.
         */
        $fromCharset = $this->senderNameFromSettings() ? (string) get_option('blog_charset') : $charset;
        $payload = self::toUtf8($payload, $charset, ['BinaryContent', 'From']);
        $payload['Content']['From'] = self::toUtf8($payload['Content']['From'], $fromCharset);

        try {
            $response = wp_remote_post($this->url . $endpoint, array_merge($this->getDefaultParams(), [
                'headers' => $this->getRequestHeaders(),
                'body'    => wp_json_encode($payload),
            ]));
            unset($payload);

            if (is_wp_error($response)) {
                $returnResponse = new \WP_Error($response->get_error_code(), $response->get_error_message(), $response->get_error_messages());
            } else {
                $code = (int) wp_remote_retrieve_response_code($response);
                $responseBody = json_decode(wp_remote_retrieve_body($response), true);

                if ($code >= 200 && $code < 300) {
                    $returnResponse = [
                        'code'    => $code,
                        'message' => $responseBody
                    ];
                } else {
                    $this->noteLostAnswer('', $code);
                    $returnResponse = new \WP_Error('api_error', $this->errorMessage($responseBody, $code), $responseBody);
                }
            }
        } catch (\Exception $exception) {
            $returnResponse = new \WP_Error($exception->getCode(), $exception->getMessage(), []);
        }

        $this->response = $returnResponse;

        return $this->handleResponse($this->response);
    }

    // Whether setFrom() took the sender name from the connection settings.
    protected function senderNameFromSettings()
    {
        $name = (string) $this->getSetting('sender_name');

        return $name !== '' && (string) $this->getParam('sender_name') === $name
            && ($this->getSetting('force_from_name') == 'yes' || $this->phpMailer->FromName == 'WordPress' || $this->phpMailer->FromName === $name);
    }

    /**
     * v4 answers an error with {"Error": "..."}; some statuses (409, 503) may
     * come without a body.
     *
     * @param mixed $responseBody
     * @param int $code
     * @return string
     */
    protected function errorMessage($responseBody, $code)
    {
        if (is_array($responseBody) && !empty($responseBody['Error']) && is_string($responseBody['Error'])) {
            return $responseBody['Error'];
        }

        /* translators: %d: HTTP status code */
        return sprintf(__('Elastic Email returned HTTP %d.', 'fluent-smtp'), $code);
    }

    /**
     * Addresses as "Name <email>" strings, the form v4 documents for From and
     * ReplyTo; a live send showed To, CC and BCC take it too.
     *
     * @param mixed $addresses
     * @return string[]
     */
    protected function addressStrings($addresses)
    {
        $list = [];

        foreach ((array) $addresses as $address) {
            if (empty($address['email'])) {
                continue;
            }
            $list[] = self::formatAddress($address['email'], isset($address['name']) ? (string) $address['name'] : '');
        }

        return $list;
    }

    // Every Reply-To address, comma separated; v2 took only the first.
    protected function getReplyToFormatted()
    {
        return implode(',', $this->addressStrings($this->getParam('headers.reply-to')));
    }

    /**
     * /emails takes recipients as [{Email}], with no names and no CC or BCC.
     *
     * @return array[]
     */
    protected function marketingRecipients()
    {
        $recipients = [];
        $seen = [];

        foreach ([(array) $this->getParam('to'), (array) $this->getCarbonCopy(), (array) $this->getBlindCarbonCopy()] as $list) {
            foreach ($list as $address) {
                if (empty($address['email'])) {
                    continue;
                }
                $key = strtolower($address['email']);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $recipients[] = ['Email' => $address['email']];
            }
        }

        return $recipients;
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
     * The attachments as they go to Elastic Email, read first so the HTML is only
     * pointed at images really sent. Elastic Email has no inline field, but embeds
     * an attachment whose file name is a src's cid (undocumented, seen in live
     * sends). An image whose cid can be its name keeps it; one whose cid cannot
     * gets a generated name and the request's HTML is pointed at it; anything
     * else keeps its real name.
     *
     * @param string $html The HTML being sent, '' for a plain-text email.
     * @return array ['html' => string, 'files' => array of [name, type, content, index]]
     */
    protected function attachmentParts($html)
    {
        $attachments = (array) $this->getParam('attachments');
        $files = [];

        if (!$attachments) {
            return ['html' => $html, 'files' => $files];
        }

        $contentIds = self::inlineContentIds($attachments);
        $inlineNames = self::inlineNamesForUnsafeCids($attachments, $html);

        foreach ($attachments as $i => $attachment) {
            if (empty($attachment) === true) {
                continue;
            }

            try {
                $content = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('ElasticMail', $e);
                continue;
            }

            $name = self::attachmentName($attachment);

            if (isset($inlineNames[$i])) {
                $name = $inlineNames[$i]['name'];
            } elseif (self::canNameByCid($contentIds[$i], $attachment, $name) && self::isShownBySrc($contentIds[$i], $html)) {
                $name = $contentIds[$i];
            }

            $files[] = ['name' => $name, 'type' => self::attachmentType($attachment), 'content' => $content, 'index' => $i];
        }

        if ($inlineNames) {
            $html = self::pointHtmlAtInlineNames($html, $inlineNames, array_column($files, 'name'));
        }

        return ['html' => $html, 'files' => $files];
    }

    /**
     * Whether a src uses this cid, quoted or not.
     *
     * @param string $cid
     * @param string $html
     * @return bool
     */
    protected static function isShownBySrc($cid, $html)
    {
        return $cid !== '' && (bool) preg_match('/\ssrc\s*=\s*["\']?cid:(?-i:' . preg_quote($cid, '/') . ')["\'\s>\/]/i', $html);
    }

    protected function getCustomEmailHeaders()
    {
        return [];
    }

    protected function getRequestHeaders()
    {
        return [
            'Content-Type'          => 'application/json',
            'X-ElasticEmail-ApiKey' => $this->getSetting('api_key')
        ];
    }

    public function setSettings($settings)
    {
        if ($settings['key_store'] == 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_ELASTICMAIL_API_KEY') ? FLUENTMAIL_ELASTICMAIL_API_KEY : '';
        }

        $this->settings = $settings;

        return $this;
    }

    /*
     * GET /v4/account needs the key's "View account" access level, the same as
     * v2's account/profileoverview did. It answers 200, or an error with
     * {"Error": "..."}.
     */
    public function checkConnection($connection)
    {
        $this->setSettings($connection);
        $request = wp_remote_get($this->url . 'account', [
            'headers' => [
                'X-ElasticEmail-ApiKey' => $this->getSetting('api_key')
            ]
        ]);

        if (is_wp_error($request)) {
            $this->throwValidationException([
                'api_key' => [
                    'required' => $request->get_error_message()
                ]
            ]);
        }

        $code = (int) wp_remote_retrieve_response_code($request);

        if ($code < 200 || $code >= 300) {
            $response = json_decode(wp_remote_retrieve_body($request), true);
            $error = __('API Key is invalid', 'fluent-smtp');
            if (is_array($response) && !empty($response['Error']) && is_string($response['Error'])) {
                $error = $response['Error'];
            }

            $this->throwValidationException([
                'api_key' => [
                    'required' => $error
                ]
            ]);
        }

        return true;
    }
}
