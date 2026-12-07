<?php

namespace FluentMail\App\Services\Mailer\Providers\ToSend;

use FluentMail\Includes\Support\Arr;
use FluentMail\App\Services\Mailer\ValidatorTrait as BaseValidatorTrait;

trait ValidatorTrait
{
    use BaseValidatorTrait;

    public function validateProviderInformation($connection)
    {
        $errors = [];

        $keyStoreType = $connection['key_store'];

        $apiKey = '';

        if ($keyStoreType == 'db') {
            $apiKey = Arr::get($connection, 'api_key');
            if (!$apiKey) {
                $errors['api_key']['required'] = __('Api key is required.', 'fluent-smtp');
            }
        } else if ($keyStoreType == 'wp_config') {
            if (!defined('FLUENTMAIL_TOSEND_API_KEY') || !FLUENTMAIL_TOSEND_API_KEY) {
                $errors['api_key']['required'] = __('Please define FLUENTMAIL_TOSEND_API_KEY in wp-config.php file.', 'fluent-smtp');
            } else {
                $apiKey = FLUENTMAIL_TOSEND_API_KEY;
            }
        }

        // validate the api key

        if ($apiKey) {
            $senderEmail = Arr::get($connection, 'sender_email');
            $additionalSenders = array_filter((array) Arr::get($connection, 'additional_senders', []));

            if ($senderEmail || $additionalSenders) {
                $accountInfo = $this->getAccountInfo($apiKey);
                if (is_wp_error($accountInfo)) {
                    $errors['api_key']['required'] = $accountInfo->get_error_message();
                } else {
                    if (empty($accountInfo['verified_domains'])) {
                        $errors['api_key']['required'] = __('No verified domains found for this toSend API key.', 'fluent-smtp');
                    } else {
                        $verifiedDomains = $accountInfo['verified_domains'];
                        // Domains are case-insensitive, and toSend lowercases the
                        // sender domain when it sends, so compare the same way here.
                        $verifiedLower = array_map('strtolower', $verifiedDomains);
                        $domainListMsg = sprintf(
                            __('Verified domains on this API key: %s.', 'fluent-smtp'),
                            implode(', ', $verifiedDomains)
                        );

                        if ($senderEmail) {
                            $emailDomain = substr(strrchr($senderEmail, '@'), 1);
                            if (!$emailDomain || !in_array(strtolower($emailDomain), $verifiedLower, true)) {
                                $errors['sender_email']['required'] = __('Sender email domain is not verified in toSend. ', 'fluent-smtp') . $domainListMsg;
                            }
                        }

                        $invalidAdditional = [];
                        foreach ($additionalSenders as $extra) {
                            if (!is_email($extra)) {
                                $invalidAdditional[] = $extra . ' ' . __('(invalid format)', 'fluent-smtp');
                                continue;
                            }
                            $extraDomain = substr(strrchr($extra, '@'), 1);
                            if (!$extraDomain || !in_array(strtolower($extraDomain), $verifiedLower, true)) {
                                $invalidAdditional[] = $extra;
                            }
                        }

                        if ($invalidAdditional) {
                            $errors['additional_senders']['required'] = __('These additional senders are not on a verified toSend domain: ', 'fluent-smtp') . implode(', ', $invalidAdditional) . '. ' . $domainListMsg;
                        }
                    }
                }
            }
        }

        if ($errors) {
            $this->throwValidationException($errors);
        }
    }

    public function getAccountInfo($apiKey)
    {
        // The key goes in the Authorization header, never the URL: URLs end up in
        // server, proxy and HTTP-logging plugin logs. toSend reads the header first.
        $request = wp_remote_get($this->baseUrl . 'info', [
            'sslverify' => true,
            'headers'   => [
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer ' . $apiKey,
            ],
        ]);

        if (is_wp_error($request)) {
            return $request;
        }

        // remote status code
        $statusCode = wp_remote_retrieve_response_code($request);
        $body = wp_remote_retrieve_body($request);
        $body = json_decode($body, true);

        if (!$body || !is_array($body)) {
            return new \WP_Error('invalid_response', __('Invalid Response from remote server', 'fluent-smtp'));
        }

        if ($statusCode === 200) {

            $verifiedDomains = [];

            foreach ((array) Arr::get($body, 'domains', []) as $domain) {
                if (is_array($domain) && Arr::get($domain, 'verification_status') === 'verified'
                    && is_string(Arr::get($domain, 'domain_name')) && $domain['domain_name'] !== '') {
                    $verifiedDomains[] = $domain['domain_name'];
                }
            }

            $body['verified_domains'] = $verifiedDomains;

            return $body;
        }

        $message = Arr::get($body, 'message');

        if (!$message) {
            $message = __('Unknown error from remote server', 'fluent-smtp');
        }

        return new \WP_Error('invalid_response', $message, $body);

    }
}
