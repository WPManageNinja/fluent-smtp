<?php

namespace FluentMail\App\Services\Mailer\Providers\MailerSend;

use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\Includes\Support\Arr;

class Handler extends BaseHandler
{
    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') === 'wp_config') {
            $settings['api_key'] = defined('FLUENTMAIL_MAILERSEND_API_KEY') ? FLUENTMAIL_MAILERSEND_API_KEY : '';
        }

        return parent::setSettings($settings);
    }

    public function validateProviderInformation($connection)
    {
        $this->setSettings($connection);

        if (!$this->getSetting('api_key')) {
            $this->throwValidationException(['api_key' => ['required' => __('MailerSend API token is required.', 'fluent-smtp')]]);
        }
    }

    public function checkConnection($connection)
    {
        $this->setSettings($connection);

        $response = wp_safe_remote_get('https://api.mailersend.com/v1/domains', [
            'timeout' => 15,
            'headers' => $this->getRequestHeaders(),
        ]);

        $code = wp_remote_retrieve_response_code($response);

        if ($code === 401) {
            $this->throwValidationException(['api_key' => ['required' => __('MailerSend does not accept this API token.', 'fluent-smtp')]]);
        }

        // A token with sending access only may not list domains, and gets a 403.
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

        $body = $this->getMessage();
        $this->response = $this->request($body);

        /*
         * Custom headers need a Professional plan. On a lower plan the API refuses the whole
         * email (MS42233), while MailerSend's SMTP server drops the headers and sends it.
         * Do the same here.
         */
        if (
            !empty($body['headers']) && is_wp_error($this->response) &&
            strpos((string) wp_json_encode($this->response->get_error_data()), 'MS42233') !== false
        ) {
            unset($body['headers']);
            $this->response = $this->request($body);

            if (!is_wp_error($this->response)) {
                $this->response['headers_removed'] = __('Sent without its custom headers, because the MailerSend plan does not include them.', 'fluent-smtp');
            }
        }

        return $this->handleResponse($this->response);
    }

    protected function getMessage()
    {
        $body = [
            'from'    => $this->formatRecipient([
                'email' => $this->getParam('sender_email'),
                'name'  => $this->getParam('sender_name'),
            ]),
            'to'      => $this->formatRecipients($this->getParam('to')),
            'subject' => $this->getSubject(),
        ];

        foreach (['cc', 'bcc'] as $field) {
            if ($addresses = $this->getHeader($field)) {
                $body[$field] = $this->formatRecipients($addresses);
            }
        }

        // MailerSend takes one Reply-To address.
        if ($replyTo = $this->getHeader('reply-to')) {
            $body['reply_to'] = $this->formatRecipient(reset($replyTo));
        }

        foreach ($this->getCustomHeaderList() as $header) {
            if (strtolower($header['key']) !== 'reply-to') {
                $body['headers'][] = ['name' => $header['key'], 'value' => $header['value']];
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

        // A sender name from the connection settings is in the site's charset, not the message's.
        $charset = $this->phpMailer->CharSet;
        $fromCharset = $this->senderNameFromSettings() ? (string) get_option('blog_charset') : $charset;
        $body = self::toUtf8($body, $charset, ['content', 'from']);
        $body['from'] = self::toUtf8($body['from'], $fromCharset);

        // MailerSend refuses an email without a subject. The translation is in UTF-8 already.
        if (trim($body['subject']) === '') {
            $body['subject'] = __('(no subject)', 'fluent-smtp');
        }

        return $body;
    }

    protected function formatRecipients($recipients)
    {
        return array_values(array_map([$this, 'formatRecipient'], $recipients));
    }

    protected function formatRecipient($recipient)
    {
        // MailerSend refuses an email with < or > in a name.
        $name = trim(str_replace(['<', '>'], '', (string) Arr::get($recipient, 'name', '')));

        return array_filter(['email' => $recipient['email'], 'name' => $name], 'strlen');
    }

    protected function getAttachments()
    {
        $data = [];
        $attachments = $this->getParam('attachments');
        $contentIds = self::inlineContentIds($attachments);

        foreach ($attachments as $key => $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('MailerSend', $e);
                continue;
            }

            // The API has no type field: MailerSend takes the type from the file name.
            $row = [
                'filename'    => self::attachmentName($attachment),
                'content'     => base64_encode($file),
                'disposition' => 'attachment',
            ];

            if ($contentIds[$key] !== '') {
                $row['disposition'] = 'inline';
                $row['id'] = $contentIds[$key];
            }

            $data[] = $row;
        }

        return $data;
    }

    protected function request($body)
    {
        $response = wp_safe_remote_post('https://api.mailersend.com/v1/email', array_merge($this->getDefaultParams(), [
            'redirection' => 0,
            'headers'     => $this->getRequestHeaders(),
            'body'        => wp_json_encode($body),
        ]));

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $result = (array) json_decode(wp_remote_retrieve_body($response), true);
        $messageId = wp_remote_retrieve_header($response, 'x-message-id');

        if ($code !== 202) {
            // The first field error says what is wrong. "message" is the same for all of them.
            $errors = Arr::get($result, 'errors');
            $error = is_array($errors) ? reset($errors) : '';
            $error = is_array($error) ? reset($error) : $error;

            return new \WP_Error($code ?: 400, $error && is_string($error) ? $error : $this->getErrorMessage($result), $result);
        }

        $warnings = array_filter((array) Arr::get($result, 'warnings'), 'is_array');

        // Without an ID nothing was sent: every recipient is on the suppression list.
        if (!$messageId) {
            if ($warnings) {
                $this->noRetry = self::REFUSED;
                $warning = reset($warnings);
                $result['message'] = Arr::get($warning, 'message', Arr::get($warning, 'warning'));
            }

            return new \WP_Error($warnings ? 422 : $code, $this->getErrorMessage($result), $result);
        }

        $sent = ['id' => $messageId];

        if ($warnings) {
            $sent['message'] = __('MailerSend accepted the email for some recipients only.', 'fluent-smtp');
            $sent['warnings'] = $warnings;
        } elseif (wp_remote_retrieve_header($response, 'x-send-paused')) {
            $sent['message'] = __('MailerSend accepted the email, but sending is paused for this account.', 'fluent-smtp');
        }

        return $sent;
    }

    protected function getErrorMessage($result)
    {
        $message = Arr::get((array) $result, 'message');

        return $message && is_string($message) ? $message : __('Unexpected response from MailerSend.', 'fluent-smtp');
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
