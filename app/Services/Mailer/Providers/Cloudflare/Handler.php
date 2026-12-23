<?php

namespace FluentMail\App\Services\Mailer\Providers\Cloudflare;

use FluentMail\Includes\Support\Arr;
use FluentMail\App\Services\Mailer\BaseHandler;

class Handler extends BaseHandler
{
    use ValidatorTrait;

    protected $emailSentCode = 200;

    protected $url = 'https://api.cloudflare.com/client/v4/accounts/{account_id}/email/sending/send';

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
        ];

        $contentType = $this->getHeader('content-type');

        if ($contentType == 'text/html') {
            $body['html'] = $this->getParam('message');
        } elseif ($contentType == 'multipart/alternative') {
            $body['html'] = $this->getParam('message');
            $body['text'] = $this->phpMailer->AltBody;
        } else {
            $body['text'] = $this->getParam('message');
        }

        if ($replyTo = $this->getReplyTo()) {
            $body['reply_to'] = $replyTo;
        }

        if ($cc = $this->getCarbonCopy()) {
            $body['cc'] = $cc;
        }

        if ($bcc = $this->getBlindCarbonCopy()) {
            $body['bcc'] = $bcc;
        }

        if (!empty($this->getParam('attachments'))) {
            $body['attachments'] = $this->getAttachments();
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
            'headers' => $this->getRequestHeaders(),
            'body'    => wp_json_encode($body),
        ], $this->getDefaultParams());

        $response = wp_safe_remote_post($this->getEndpoint(), $params);

        if (is_wp_error($response)) {
            $returnResponse = new \WP_Error($response->get_error_code(), $response->get_error_message(), $response->get_error_messages());
        } else {
            $responseBody = wp_remote_retrieve_body($response);
            $responseCode = wp_remote_retrieve_response_code($response);

            $responseBody = \json_decode($responseBody, true);

            $isOKCode = $responseCode == $this->emailSentCode && Arr::get($responseBody, 'success');

            if ($isOKCode) {
                $returnResponse = [
                    'id'      => Arr::get($responseBody, 'result.id', ''),
                    'message' => __('Email sent successfully via Cloudflare', 'fluent-smtp')
                ];
            } else {
                $errorMessage = Arr::get($responseBody, 'errors.0.message', __('Unknown Error', 'fluent-smtp'));
                $returnResponse = new \WP_Error($responseCode ?: 400, $errorMessage, $responseBody);
            }
        }

        $this->response = $returnResponse;

        return $this->handleResponse($this->response);
    }

    public function setSettings($settings)
    {
        if (Arr::get($settings, 'key_store') == 'wp_config') {
            $settings['api_key']    = defined('FLUENTMAIL_CLOUDFLARE_API_KEY') ? FLUENTMAIL_CLOUDFLARE_API_KEY : '';
            $settings['account_id'] = defined('FLUENTMAIL_CLOUDFLARE_ACCOUNT_ID') ? FLUENTMAIL_CLOUDFLARE_ACCOUNT_ID : Arr::get($settings, 'account_id');
        }

        $this->settings = $settings;
        return $this;
    }

    protected function getEndpoint()
    {
        $accountId = rawurlencode((string) $this->getSetting('account_id'));
        return str_replace('{account_id}', $accountId, $this->url);
    }

    public function getConnectionInfo($connection)
    {
        $settings = $connection;
        if (Arr::get($settings, 'key_store') == 'wp_config') {
            $settings['api_key']    = defined('FLUENTMAIL_CLOUDFLARE_API_KEY') ? FLUENTMAIL_CLOUDFLARE_API_KEY : '';
            $settings['account_id'] = defined('FLUENTMAIL_CLOUDFLARE_ACCOUNT_ID') ? FLUENTMAIL_CLOUDFLARE_ACCOUNT_ID : Arr::get($settings, 'account_id');
        }

        $accountId = Arr::get($settings, 'account_id');
        $apiKey    = Arr::get($settings, 'api_key');

        $extraRows = [
            [
                'title'   => __('Cloudflare Account ID', 'fluent-smtp'),
                'content' => esc_html((string) $accountId),
            ],
        ];

        $verification = $this->verifyToken($apiKey, $accountId);

        if (is_wp_error($verification)) {
            $extraRows[] = [
                'title'   => __('Connection Status', 'fluent-smtp'),
                'content' => '<span style="color:#dc3232;">' . esc_html($verification->get_error_message()) . '</span>',
            ];
        } else {
            $extraRows[] = [
                'title'   => __('Connection Status', 'fluent-smtp'),
                'content' => '<span style="color:#46b450;">' . esc_html__('API Token is valid and active', 'fluent-smtp') . '</span>',
            ];
            if (!empty($verification['token_id'])) {
                $extraRows[] = [
                    'title'   => __('Token ID', 'fluent-smtp'),
                    'content' => esc_html($verification['token_id']),
                ];
            }
        }

        $connection['extra_rows'] = $extraRows;

        return [
            'info' => (string) fluentMail('view')->make('admin.general_connection_info', [
                'connection' => $connection
            ])
        ];
    }

    protected function verifyToken($apiKey, $accountId)
    {
        if (!$apiKey || !$accountId) {
            return new \WP_Error(422, __('API token and Account ID are required.', 'fluent-smtp'));
        }

        $result = $this->requestTokenStatus('accounts/' . rawurlencode($accountId) . '/tokens/verify', $apiKey);

        // The account endpoint only knows account tokens. A user token has its own endpoint.
        if (is_wp_error($result) && in_array($result->get_error_code(), [401, 403], true)) {
            $userTokenResult = $this->requestTokenStatus('user/tokens/verify', $apiKey);

            if (!is_wp_error($userTokenResult) || $userTokenResult->get_error_code() === 'token_not_active') {
                return $userTokenResult;
            }
        }

        return $result;
    }

    protected function requestTokenStatus($path, $apiKey)
    {
        $response = wp_safe_remote_get(
            'https://api.cloudflare.com/client/v4/' . $path,
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Accept'        => 'application/json',
                ],
                'timeout' => 15,
            ]
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $code = wp_remote_retrieve_response_code($response);

        if ($code != 200 || empty($body['success'])) {
            $message = Arr::get($body, 'errors.0.message', __('Invalid Cloudflare API token or Account ID.', 'fluent-smtp'));
            return new \WP_Error($code ?: 400, $message);
        }

        $status = Arr::get($body, 'result.status');
        if ($status !== 'active') {
            return new \WP_Error('token_not_active', sprintf(__('Cloudflare token is not active (status: %s).', 'fluent-smtp'), $status));
        }

        return [
            'token_id' => Arr::get($body, 'result.id', ''),
            'status'   => $status,
        ];
    }

    public function checkConnection($connection)
    {
        $this->setSettings($connection);

        $result = $this->verifyToken($this->getSetting('api_key'), $this->getSetting('account_id'));

        if (is_wp_error($result)) {
            $this->throwValidationException([
                'api_key' => [
                    'required' => $result->get_error_message()
                ]
            ]);
        }

        return true;
    }

    protected function getFrom()
    {
        $email = $this->getParam('sender_email');

        if ($name = $this->getParam('sender_name')) {
            return [
                'address' => $email,
                'name'    => $name,
            ];
        }

        return $email;
    }

    protected function getReplyTo()
    {
        if ($replyTo = $this->getParam('headers.reply-to')) {
            $replyTo = reset($replyTo);

            if (!isset($replyTo['email'])) {
                return null;
            }

            if (isset($replyTo['name'])) {
                return [
                    'address' => $replyTo['email'],
                    'name'    => $replyTo['name'],
                ];
            }

            return $replyTo['email'];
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

    protected function getAttachments()
    {
        $data = [];

        foreach ($this->getParam('attachments') as $attachment) {
            try {
                $file = self::attachmentContent($attachment);
            } catch (\Exception $e) {
                $this->logAttachmentFailure('Cloudflare', $e);
                continue;
            }

            $row = [
                'filename'    => self::attachmentName($attachment),
                'content'     => base64_encode($file),
                'type'        => self::attachmentType($attachment),
                'disposition' => 'attachment',
            ];

            // An embedded image goes out inline, so the HTML's cid: reference shows it.
            $contentId = self::inlineContentId($attachment);
            if ($contentId !== '') {
                $row['disposition'] = 'inline';
                $row['content_id'] = $contentId;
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
