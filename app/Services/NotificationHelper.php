<?php

namespace FluentMail\App\Services;

use InvalidArgumentException;
use FluentMail\App\Models\Settings;
use FluentMail\App\Services\Notification\Manager as NotificationManager;
use FluentMail\Includes\Support\Arr;

class NotificationHelper
{
    /**
     * What a webhook's body template can use. {{error}} is the reason alone, {{message}} is the whole alert as text for people.
     */
    const WEBHOOK_PLACEHOLDERS = [
        'event', 'title', 'message', 'error', 'provider', 'sender_email', 'to', 'subject', 'site_title', 'site_url', 'logs_url', 'sent_at'
    ];

    const WEBHOOK_PLACEHOLDER_PATTERN = '/{{\s*([^{}]*?)\s*}}/';

    public static function getRemoteServerUrl()
    {
        if (defined('FLUENTSMTP_SERVER_REMOTE_SERVER_URL')) {
            return FLUENTSMTP_SERVER_REMOTE_SERVER_URL;
        }

        return 'https://fluentsmtp.com/wp-json/fluentsmtp_notify/v1/';
    }

    public static function issueTelegramPinCode($data)
    {
        return self::sendTeleRequest('register-site', $data, 'POST');
    }

    public static function registerSlackSite($data)
    {
        return self::sendSlackRequest('register-site', $data, 'POST');
    }

    public static function getTelegramConnectionInfo($token)
    {
        return self::sendTeleRequest('get-site-info', [], 'GET', $token);
    }

    public static function sendTestTelegramMessage($token = '')
    {
        if (!$token) {
            $settings = (new Settings())->notificationSettings();
            $token = Arr::get($settings, 'telegram.token');
        }

        return self::sendTeleRequest('send-test', [], 'POST', $token);
    }

    /**
     * The alert channels' test message: one sentence with a placeholder, so translators can place the URL and punctuation.
     *
     * @return string
     */
    public static function getTestMessage()
    {
        return sprintf(
            /* translators: %s: the site URL */
            __('Test message from %s. If you can read this, the connection is working.', 'fluent-smtp'),
            site_url()
        );
    }

    public static function sendTestPushoverMessage($apiToken, $userKey)
    {
        return self::sendPushoverMessage(self::getTestMessage(), $apiToken, $userKey, true, 1);
    }

    public static function disconnectTelegram($token)
    {
        self::sendTeleRequest('disconnect', [], 'POST', $token);

        self::updateChannelSettings('telegram', [
            'status' => 'no',
            'token'  => ''
        ]);

        return true;
    }

    public static function getTelegramBotTokenId()
    {
        static $token = null;

        if ($token !== null) {
            return $token;
        }

        $settings = (new Settings())->notificationSettings();

        $token = Arr::get($settings, 'telegram.token', false);

        if (!$token) {
            $token = false;
        }

        return $token;
    }

    public static function getSlackWebhookUrl()
    {
        static $url = null;

        if ($url !== null) {
            return $url;
        }

        $settings = (new Settings())->notificationSettings();

        $url = Arr::get($settings, 'slack.webhook_url');

        if (!$url) {
            $url = false;
        }

        return $url;
    }

    public static function sendFailedNotificationTele($data)
    {
        wp_remote_post(self::getRemoteServerUrl() . 'telegram/send-failed-notification', array(
            'timeout'   => 0.01,
            'blocking'  => false,
            'body'      => $data,
            'cookies'   => false,
            'sslverify' => true,
        ));

        return true;
    }

    private static function sendTeleRequest($route, $data = [], $method = 'POST', $token = '')
    {
        $url = self::getRemoteServerUrl() . 'telegram/' . $route;

        if ($token) {
            $url .= '?site_token=' . $token;
        }

        if ($method == 'POST') {
            $response = wp_remote_post($url, [
                'body'      => $data,
                'sslverify' => true,
                'timeout'   => 50
            ]);
        } else {
            $response = wp_remote_get($url, [
                'sslverify' => true,
                'timeout'   => 50
            ]);
        }

        if (is_wp_error($response)) {
            return $response;
        }

        $responseCode = wp_remote_retrieve_response_code($response);

        $body = wp_remote_retrieve_body($response);
        $responseData = json_decode($body, true);

        if (!$responseData || empty($responseData['success']) || $responseCode !== 200) {
            return new \WP_Error('invalid_data', __('Something went wrong', 'fluent-smtp'), $responseData);
        }

        return $responseData;
    }

    private static function sendSlackRequest($route, $data = [], $method = 'POST', $token = '')
    {
        $url = self::getRemoteServerUrl() . 'slack/' . $route;

        if ($token) {
            $url .= '?site_token=' . $token;
        }

        if ($method == 'POST') {
            $response = wp_remote_post($url, [
                'body'      => $data,
                'sslverify' => true,
                'timeout'   => 50
            ]);
        } else {
            $response = wp_remote_get($url, [
                'sslverify' => true,
                'timeout'   => 50
            ]);
        }

        if (is_wp_error($response)) {
            return $response;
        }

        $responseCode = wp_remote_retrieve_response_code($response);

        $body = wp_remote_retrieve_body($response);

        $responseData = json_decode($body, true);

        if (!$responseData || empty($responseData['success']) || $responseCode !== 200) {
            return new \WP_Error('invalid_data', __('Something went wrong', 'fluent-smtp'), $responseData);
        }

        return $responseData;
    }

    /**
     * @param string|array $message A sentence, or the result of formatSlackMessageBlock().
     * @param string $webhookUrl
     * @param bool $blocking Whether to wait for Slack's answer and report a refusal.
     * @return true|\WP_Error
     */
    public static function sendSlackMessage($message, $webhookUrl, $blocking = false)
    {
        if (!is_array($message)) {
            $message = ['text' => self::escapeSlack($message)];
        }

        return self::postJson($webhookUrl, $message, $blocking);
    }

    /**
     * @param string $message
     * @param string $webhookUrl
     * @param bool $blocking Whether to wait for Discord's answer and report a refusal.
     * @return true|\WP_Error
     */
    public static function sendDiscordMessage($message, $webhookUrl, $blocking = false)
    {
        return self::postJson($webhookUrl, [
            'content'          => $message,
            'username'         => 'FluentSMTP',
            // An email subject can come from a visitor, so "@everyone" in it must not ping the server.
            'allowed_mentions' => ['parse' => []]
        ], $blocking);
    }

    /**
     * @param string|array $message A sentence, or the result of formatTeamsCard().
     * @param string $webhookUrl
     * @param bool $blocking Whether to wait for the answer and report a refusal.
     * @return true|\WP_Error
     */
    public static function sendTeamsMessage($message, $webhookUrl, $blocking = false)
    {
        if (!is_array($message)) {
            $message = self::teamsCard([self::teamsText($message)]);
        }

        return self::postJson($webhookUrl, $message, $blocking);
    }

    /**
     * @param array $values The result of webhookValues() or webhookValuesForEmail().
     * @param array $settings The channel's settings.
     * @param bool $blocking Whether to wait for the answer and report a refusal.
     * @return true|\WP_Error
     */
    public static function sendWebhookMessage($values, $settings, $blocking = false)
    {
        $template = Arr::get($settings, 'body_template') ?: self::defaultWebhookTemplate();

        /**
         * Filter the body before it is sent, for what a template cannot express.
         *
         * @param string $body The JSON body.
         * @param array $values The value of each placeholder.
         */
        $body = apply_filters('fluentsmtp_webhook_payload', self::fillWebhookTemplate($template, $values), $values);

        return self::postJson(Arr::get($settings, 'webhook_url'), $body, $blocking);
    }

    /**
     * Post an alert as JSON.
     *
     * @param string $url
     * @param array|string $payload A string is JSON already.
     * @param bool $blocking Whether the answer matters. An alert ignores it, a test reports it.
     * @return true|\WP_Error
     */
    private static function postJson($url, $payload, $blocking)
    {
        $args = [
            'body'                => is_string($payload) ? $payload : wp_json_encode($payload),
            'headers'             => [
                'Content-Type' => 'application/json',
            ],
            // Long enough for a far-away server's TLS handshake. An alert still being sent at the limit is lost.
            'timeout'             => $blocking ? 30 : 5,
            // A redirect could lead to an address that was not checked.
            'redirection'         => 0,
            'blocking'            => $blocking,
            'sslverify'           => true,
            'data_format'         => 'body',
            'limit_response_size' => 10 * KB_IN_BYTES,
        ];

        $isService = self::isAlertService($url);

        $response = $isService ? wp_remote_post($url, $args) : self::postToPublicAddress($url, $args);

        if (is_wp_error($response)) {
            return $response;
        }

        if (!$blocking) {
            return true;
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code >= 200 && $code < 300) {
            return true;
        }

        /* translators: %d: HTTP status code */
        $error = sprintf(__('The message was not accepted (HTTP %d).', 'fluent-smtp'), $code);

        // Slack and Discord say what is wrong. The words of a server we do not know stay out of the admin.
        if ($isService) {
            $error .= ' ' . self::shorten(wp_strip_all_tags(wp_remote_retrieve_body($response)), 200);
        }

        return new \WP_Error('alert_not_accepted', trim($error));
    }

    /**
     * Whether alerts may be posted to this URL: Slack, Discord, or any https:// address on the public internet.
     *
     * @param string $url
     * @return bool
     */
    public static function isAllowedWebhook($url)
    {
        return self::isAlertService($url) || self::publicAddress($url) !== '';
    }

    /**
     * Slack's and Discord's own hosts, which need no address check.
     */
    private static function isAlertService($url)
    {
        return (bool) preg_match('#^https://(hooks\.slack(-gov)?\.com|((ptb|canary)\.)?discord(app)?\.com)/#i', (string) $url);
    }

    /**
     * Post to a host the admin chose, but only to a public address.
     *
     * The name is looked up once and the connection is held to that answer. With a
     * second lookup, a name could be public for the check and local for the request.
     *
     * @param string $url
     * @param array $args
     * @return array|\WP_Error
     */
    private static function postToPublicAddress($url, $args)
    {
        $ip = self::publicAddress($url);

        if ($ip === '') {
            return new \WP_Error(
                'alert_address_refused',
                __('Nothing was sent. The webhook does not lead to a public https:// address.', 'fluent-smtp')
            );
        }

        // Without cURL the name is looked up again, over IPv6 too, and that answer is not checked.
        if (!function_exists('curl_exec')) {
            return new \WP_Error(
                'alert_needs_curl',
                __('Nothing was sent. This channel needs the cURL extension for PHP. Ask your hosting company to turn it on.', 'fluent-smtp')
            );
        }

        return self::postToAddress($url, $args, $ip);
    }

    /**
     * Post with the connection held to one address. TLS still checks the certificate against the URL's host.
     *
     * @param string $url
     * @param array $args
     * @param string $ip
     * @return array|\WP_Error
     */
    private static function postToAddress($url, $args, $ip)
    {
        $host = wp_parse_url($url, PHP_URL_HOST);
        $port = wp_parse_url($url, PHP_URL_PORT) ?: 443;

        $holdCurl = function ($handle) use ($host, $port, $ip) {
            curl_setopt($handle, CURLOPT_RESOLVE, [$host . ':' . $port . ':' . $ip]);
        };

        add_action('http_api_curl', $holdCurl, PHP_INT_MAX);

        try {
            return wp_remote_post($url, $args);
        } finally {
            remove_action('http_api_curl', $holdCurl, PHP_INT_MAX);
        }
    }

    /**
     * The public IPv4 address behind an https:// URL, or '' when any of its addresses is not public.
     *
     * Stricter than wp_http_validate_url(), which trusts the site's own host, lets a
     * filter allow local addresses, and in a WordPress without its later security fixes
     * misses ranges such as 169.254.0.0/16, where cloud servers keep their credentials.
     *
     * @param string $url
     * @return string
     */
    private static function publicAddress($url)
    {
        if (stripos((string) $url, 'https://') !== 0 || !wp_http_validate_url($url)) {
            return '';
        }

        $host = (string) wp_parse_url($url, PHP_URL_HOST);

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return self::isPublicIp($host) ? $host : '';
        }

        // A full domain name. This leaves out "localhost" and the other ways to write an IP address, such as 2130706433 and 0x7f.1.
        if (!preg_match('/^([a-z0-9_-]+\.)+[a-z][a-z0-9-]*$/i', $host)) {
            return '';
        }

        $ips = gethostbynamel($host) ?: [];

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return '';
            }
        }

        return $ips ? $ips[0] : '';
    }

    /**
     * Whether an IPv4 address is on the public internet, by IANA's list of special-purpose ranges.
     *
     * @param string $ip
     * @return bool
     */
    private static function isPublicIp($ip)
    {
        $notPublic = [
            '0.0.0.0'      => 8,  // this network
            '10.0.0.0'     => 8,  // private
            '100.64.0.0'   => 10, // shared by providers
            '127.0.0.0'    => 8,  // this server
            '169.254.0.0'  => 16, // link-local, cloud metadata
            '172.16.0.0'   => 12, // private
            '192.0.0.0'    => 24, // protocol assignments
            '192.0.2.0'    => 24, // documentation
            '192.88.99.0'  => 24, // 6to4 relays
            '192.168.0.0'  => 16, // private
            '198.18.0.0'   => 15, // benchmarking
            '198.51.100.0' => 24, // documentation
            '203.0.113.0'  => 24, // documentation
            '224.0.0.0'    => 3,  // multicast, reserved, broadcast
        ];

        $address = ip2long($ip);

        if ($address === false) {
            return false;
        }

        foreach ($notPublic as $range => $bits) {
            if ((($address ^ ip2long($range)) >> (32 - $bits)) === 0) {
                return false;
            }
        }

        return true;
    }

    public static function sendPushoverMessage($message, $apiToken, $userKey, $blocking = false, $priority = 1, $title = '')
    {
        if (!$title) {
            $title = self::getNotificationHeading();
        }

        $args = array(
            'body'        => array(
                'token'   => $apiToken,
                'user'    => $userKey,
                'message' => $message,
                'title'   => $title,
                'priority' => $priority,
                'html'    => 1, // Enable HTML formatting
            ),
            'timeout'     => 60,
            'redirection' => 5,
            'blocking'    => true,
            'httpversion' => '1.0',
            'sslverify'   => true,
        );

        if (!$blocking) {
            $args['blocking'] = false;
            $args['timeout'] = 0.01;
        }

        $response = wp_remote_post('https://api.pushover.net/1/messages.json', $args);

        if (!$blocking) {
            return true;
        }

        if (is_wp_error($response)) {
            return $response;
        }

        $responseCode = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $responseData = json_decode($body, true);

        if ($responseCode !== 200 || empty($responseData['status']) || $responseData['status'] != 1) {
            $errorMessage = __('Pushover API error', 'fluent-smtp');
            if (!empty($responseData['errors'])) {
                $errorMessage = is_array($responseData['errors']) ? implode(', ', $responseData['errors']) : $responseData['errors'];
            }
            return new \WP_Error('pushover_api_error', $errorMessage, $responseData);
        }

        return $responseData;
    }

    /**
     * The heading every alert channel starts with. $viaFallback flips it to
     * the "primary failed, the fallback delivered" wording.
     *
     * @param bool $viaFallback
     * @return string
     */
    public static function getNotificationHeading($viaFallback = false)
    {
        if ($viaFallback) {
            return sprintf(
                /* translators: %s: site title */
                __('[%s] Email sent via fallback after primary failure', 'fluent-smtp'),
                fluentMailSiteTitle()
            );
        }

        return sprintf(
            /* translators: %s: site title */
            __('[%s] Failed to send email', 'fluent-smtp'),
            fluentMailSiteTitle()
        );
    }

    /**
     * The logs deep link. The failed filter only helps for outright failures;
     * a fallback success updates the row to sent, so that variant links the
     * plain log list.
     *
     * @param bool $viaFallback
     * @return string
     */
    public static function getLogsLinkLabel($viaFallback = false)
    {
        return $viaFallback ? __('View Email Logs', 'fluent-smtp') : __('View Failed Email(s)', 'fluent-smtp');
    }

    /**
     * Where that link goes: the failed emails, or the whole log after a
     * fallback delivery.
     *
     * @param bool $viaFallback
     * @return string
     */
    public static function getLogsUrl($viaFallback = false)
    {
        return admin_url(
            'options-general.php?page=fluent-mail#/logs?per_page=10&page=1&'
            . ($viaFallback ? '' : 'status=failed&') . 'search='
        );
    }

    public static function formatSlackMessageBlock($handler, $logData = [], $viaFallback = false)
    {
        $sendingTo = self::unserialize(Arr::get($logData, 'to'));

        if (is_array($sendingTo)) {
            $sendingTo = Arr::get($sendingTo, '0.email', '');
        }

        if (is_array($sendingTo) || !$sendingTo) {
            $sendingTo = Arr::get($logData, 'to');
        }

        $heading = self::getNotificationHeading($viaFallback);

        $logsUrl = self::getLogsUrl($viaFallback);

        return [
            'text'   => self::escapeSlack($heading),
            'blocks' => [
                [
                    'type' => 'header',
                    'text' => [
                        'type'  => 'plain_text',
                        'text'  => self::shorten($heading, 150),
                        "emoji" => true
                    ]
                ],
                [
                    'type'   => 'section',
                    'fields' => [
                        [
                            'type' => "mrkdwn",
                            'text' => '*' . __('Website URL:', 'fluent-smtp') . "*\n " . site_url()
                        ],
                        [
                            'type' => "mrkdwn",
                            'text' => '*' . __('Email Service:', 'fluent-smtp') . "*\n " . strtoupper($handler->getSetting('provider'))
                        ],
                        [
                            'type' => "mrkdwn",
                            'text' => '*' . __('To Email Address:', 'fluent-smtp') . "*\n " . self::escapeSlack($sendingTo)
                        ],
                        [
                            'type' => "mrkdwn",
                            'text' => '*' . __('Email Subject:', 'fluent-smtp') . "*\n " . self::escapeSlack(self::shorten(Arr::get($logData, 'subject'), 200))
                        ]
                    ]
                ],
                [
                    'type' => 'section',
                    'text' => [
                        'type' => "mrkdwn",
                        'text' => '*' . __('Error Message:', 'fluent-smtp') . "*\n ```" . self::escapeSlack(self::shorten(self::getErrorMessageFromResponse(self::unserialize(Arr::get($logData, 'response'))), 1000)) . "```"
                    ]
                ],
                [
                    'type' => 'section',
                    'text' => [
                        'type' => "mrkdwn",
                        'text' => "<" . $logsUrl . '|' . self::getLogsLinkLabel($viaFallback) . '>'
                    ]
                ]
            ]
        ];
    }

    public static function formatDiscordMessageBlock($handler, $logData = [], $viaFallback = false)
    {
        $sendingTo = self::unserialize(Arr::get($logData, 'to'));

        if (is_array($sendingTo)) {
            $sendingTo = Arr::get($sendingTo, '0.email', '');
        }

        if (is_array($sendingTo) || !$sendingTo) {
            $sendingTo = Arr::get($logData, 'to');
        }

        $heading = self::getNotificationHeading($viaFallback);

        $logsUrl = self::getLogsUrl($viaFallback);

        $content = '## ' . $heading . "\n";
        $content .= __('**Website URL:** ', 'fluent-smtp') . site_url() . "\n";
        $content .= __('**Email Service:** ', 'fluent-smtp') . strtoupper($handler->getSetting('provider')) . "\n";
        $content .= __('**To Email Address:** ', 'fluent-smtp') . self::escapeDiscord($sendingTo) . "\n";
        $content .= __('**Email Subject:** ', 'fluent-smtp') . self::escapeDiscord(self::shorten(Arr::get($logData, 'subject'), 200)) . "\n";
        // A code block shows everything as typed, up to the next ```.
        $error = str_replace('```', "'''", self::getErrorMessageFromResponse(self::unserialize(Arr::get($logData, 'response'))));
        $content .= __('**Error Message:** ```', 'fluent-smtp') . self::shorten($error, 1000) . "```\n";
        $content .= '[' . self::getLogsLinkLabel($viaFallback) . '](' . $logsUrl . ')';

        return $content;
    }

    public static function formatPushoverMessage($handler, $logData = [], $viaFallback = false)
    {
        $sendingTo = self::unserialize(Arr::get($logData, 'to'));

        if (is_array($sendingTo)) {
            $sendingTo = Arr::get($sendingTo, '0.email', '');
        }

        if (is_array($sendingTo) || !$sendingTo) {
            $sendingTo = Arr::get($logData, 'to');
        }

        $provider = strtoupper($handler->getSetting('provider'));
        $subject = Arr::get($logData, 'subject');

        $message = '<b>' . __('Website URL:', 'fluent-smtp') . '</b> ' . esc_html(site_url()) . "<br>";
        $message .= '<b>' . __('Email Service:', 'fluent-smtp') . '</b> ' . esc_html($provider) . "<br>";
        $message .= '<b>' . __('To Email Address:', 'fluent-smtp') . '</b> ' . esc_html($sendingTo) . "<br>";
        $message .= '<b>' . __('Email Subject:', 'fluent-smtp') . '</b> ' . esc_html($subject) . "<br>";
        $message .= '<b>' . __('Error Message:', 'fluent-smtp') . '</b><br>';
        $message .= '<code>' . esc_html(self::getErrorMessageFromResponse(
            self::unserialize(Arr::get($logData, 'response'))
        )) . '</code><br>';
        $logsUrl = self::getLogsUrl($viaFallback);
        $message .= '<a href="' . esc_url($logsUrl) . '">' . self::getLogsLinkLabel($viaFallback) . '</a>';

        return $message;
    }

    /**
     * What an alert about an email says, as pairs of a label and a value.
     *
     * @param \FluentMail\App\Services\Mailer\BaseHandler $handler
     * @param array $logData
     * @return array
     */
    private static function alertFacts($handler, $logData)
    {
        return [
            [__('Website URL:', 'fluent-smtp'), site_url()],
            [__('Email Service:', 'fluent-smtp'), strtoupper($handler->getSetting('provider'))],
            [__('To Email Address:', 'fluent-smtp'), Arr::get(self::recipients($logData), '0', '')],
            [__('Email Subject:', 'fluent-smtp'), self::shorten(Arr::get($logData, 'subject'), 200)],
            [__('Error Message:', 'fluent-smtp'), self::shorten(self::getErrorMessageFromResponse(self::unserialize(Arr::get($logData, 'response'))), 1000)]
        ];
    }

    /**
     * The Teams message for a failed email: an Adaptive Card with a button to the log.
     *
     * @param \FluentMail\App\Services\Mailer\BaseHandler $handler
     * @param array $logData
     * @param bool $viaFallback
     * @return array
     */
    public static function formatTeamsCard($handler, $logData = [], $viaFallback = false)
    {
        $body = [self::teamsText(self::getNotificationHeading($viaFallback), '', 'Large')];

        foreach (self::alertFacts($handler, $logData) as $fact) {
            $body[] = self::teamsText($fact[1], $fact[0]);
        }

        return self::teamsCard($body, [
            [
                'type'  => 'Action.OpenUrl',
                'title' => self::getLogsLinkLabel($viaFallback),
                'url'   => self::getLogsUrl($viaFallback)
            ]
        ]);
    }

    /**
     * A line of a Teams card. TextRun, because TextBlock reads Markdown and an email subject can come from a visitor.
     *
     * @param string $text
     * @param string $label
     * @param string $size
     * @return array
     */
    private static function teamsText($text, $label = '', $size = 'Default')
    {
        $runs = [];

        if ($label) {
            $runs[] = ['type' => 'TextRun', 'text' => $label . ' ', 'weight' => 'Bolder'];
        }

        $runs[] = [
            'type'   => 'TextRun',
            'text'   => (string) $text,
            'size'   => $size,
            'weight' => $size === 'Default' ? 'Default' : 'Bolder'
        ];

        return ['type' => 'RichTextBlock', 'inlines' => $runs];
    }

    /**
     * The message a Teams Workflows webhook expects around an Adaptive Card.
     *
     * @param array $body
     * @param array $actions
     * @return array
     */
    private static function teamsCard($body, $actions = [])
    {
        $card = [
            '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
            'type'    => 'AdaptiveCard',
            'version' => '1.2',
            'body'    => $body,
        ];

        if ($actions) {
            $card['actions'] = $actions;
        }

        return [
            'type'        => 'message',
            'attachments' => [
                [
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'contentUrl'  => null,
                    'content'     => $card
                ]
            ]
        ];
    }

    /**
     * The value of each webhook placeholder for one alert. One that does not apply to the event is empty.
     *
     * @param string $event email_failed, email_sent_via_fallback, connection_failed or test.
     * @param string $title
     * @param string $message
     * @param array $values The other values.
     * @return array
     */
    public static function webhookValues($event, $title, $message, $values = [])
    {
        return array_merge(array_fill_keys(self::WEBHOOK_PLACEHOLDERS, ''), [
            'event'      => $event,
            'title'      => $title,
            // Chat apps read <users/all>, <!channel> and @channel as "ping everyone" and [text](address) as a link, and a subject can come from a visitor.
            // A zero-width space stops that. {{subject}} and {{error}} stay exact.
            'message'    => preg_replace('/<|\](?=\()|(?<!\w)@/', "$0\u{200B}", $message),
            'site_title' => fluentMailSiteTitle(),
            'site_url'   => site_url(),
            'logs_url'   => self::getLogsUrl($event !== 'email_failed'),
            'sent_at'    => gmdate('c')
        ], $values);
    }

    /**
     * @param \FluentMail\App\Services\Mailer\BaseHandler $handler
     * @param array $logData
     * @param bool $viaFallback
     * @return array
     */
    public static function webhookValuesForEmail($handler, $logData = [], $viaFallback = false)
    {
        $title = self::getNotificationHeading($viaFallback);
        $lines = [$title];

        foreach (self::alertFacts($handler, $logData) as $fact) {
            $lines[] = implode(' ', $fact);
        }

        $lines[] = self::getLogsLinkLabel($viaFallback) . ': ' . self::getLogsUrl($viaFallback);

        return self::webhookValues($viaFallback ? 'email_sent_via_fallback' : 'email_failed', $title, implode("\n", $lines), [
            'error'        => self::getErrorMessageFromResponse(self::unserialize(Arr::get($logData, 'response'))),
            'provider'     => $handler->getSetting('provider'),
            'sender_email' => $handler->getSetting('sender_email'),
            'to'           => implode(', ', self::recipients($logData)),
            'subject'      => Arr::get($logData, 'subject', '')
        ]);
    }

    /**
     * The body a webhook gets until the admin changes it: one key for each placeholder.
     *
     * @return string
     */
    public static function defaultWebhookTemplate()
    {
        return "{\n" . implode(",\n", array_map(function ($name) {
            return '    "' . $name . '": "{{' . $name . '}}"';
        }, self::WEBHOOK_PLACEHOLDERS)) . "\n}";
    }

    /**
     * Why this body template cannot be used, or '' when it can.
     *
     * @param string $template
     * @return string
     */
    public static function webhookTemplateError($template)
    {
        preg_match_all(self::WEBHOOK_PLACEHOLDER_PATTERN, $template, $used);

        $unknown = array_diff($used[1], self::WEBHOOK_PLACEHOLDERS);

        if ($unknown) {
            /* translators: %s: the unknown placeholder, for example {{name}} */
            return sprintf(__('This placeholder does not exist: %s', 'fluent-smtp'), '{{' . reset($unknown) . '}}');
        }

        // With a quote as every value, a placeholder outside of a JSON string breaks the JSON here and not in an alert.
        json_decode(self::fillWebhookTemplate($template, array_fill_keys(self::WEBHOOK_PLACEHOLDERS, '"')));

        if (json_last_error()) {
            return __('The request body is not valid JSON. Check the commas and brackets, and keep every placeholder inside double quotes.', 'fluent-smtp');
        }

        return '';
    }

    /**
     * Put the values into a body template, escaped, so a quote or a line break in an error cannot break the JSON.
     *
     * @param string $template
     * @param array $values
     * @return string
     */
    private static function fillWebhookTemplate($template, $values)
    {
        return preg_replace_callback(self::WEBHOOK_PLACEHOLDER_PATTERN, function ($placeholder) use ($values) {
            $value = json_encode(
                (string) Arr::get($values, $placeholder[1], ''),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );

            // The quotes around it are in the template.
            return substr($value, 1, -1);
        }, $template);
    }

    /**
     * The addresses a logged email was sent to.
     *
     * @param array $logData
     * @return string[]
     */
    private static function recipients($logData)
    {
        $to = self::unserialize(Arr::get($logData, 'to'));

        if (is_array($to)) {
            return array_values(array_filter(array_column($to, 'email')));
        }

        return $to ? [(string) $to] : [];
    }

    /**
     * Slack and Discord refuse a message over their length limit, so a long error would lose the whole alert.
     *
     * @param string $text
     * @param int $length
     * @return string
     */
    private static function shorten($text, $length)
    {
        $text = (string) $text;

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
    }

    /**
     * Slack reads <...> as a link or a mention, so "<!channel>" in a subject would ping everyone.
     *
     * @param string $text
     * @return string
     */
    private static function escapeSlack($text)
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string) $text);
    }

    /**
     * Discord reads [text](address) as a link that hides its address, and an email subject can come from a visitor.
     *
     * "_" stays: it is common in addresses, and can only make text italic.
     *
     * @param string $text
     * @return string
     */
    private static function escapeDiscord($text)
    {
        return addcslashes((string) $text, '\\`*~|[]<>');
    }

    public static function getErrorMessageFromResponse($response)
    {
        if (!$response || !is_array($response)) {
            return '';
        }

        if (!empty($response['fallback_response']['message'])) {
            $message = $response['fallback_response']['message'];
        } else {
            $message = Arr::get($response, 'message');
        }

        if (!$message) {
            return '';
        }

        if (!is_string($message)) {
            $message = json_encode($message);
        }

        return $message;
    }

    protected static function unserialize($data)
    {
        if (is_serialized($data)) {
            if (preg_match('/(^|;)O:[0-9]+:/', $data)) {
                return '';
            }
            return unserialize(trim($data), ['allowed_classes' => false]);
        }

        return $data;
    }

    public static function updateChannelSettings($channelName, $channelSettings)
    {
        $settings = (new Settings())->notificationSettings();

        // `status` means configured; `active_channel` holds the Alerts list toggle.
        // Switch on only when newly configured, so a re-save keeps an admin's "off".
        $wasConfigured = Arr::get($settings, $channelName . '.status') === 'yes';

        $settings[$channelName] = $channelSettings;

        $isActive = Arr::get($channelSettings, 'status') === 'yes' ? true : false;

        $activeChannels = $settings['active_channel'];

        if ($isActive) {
            if (!$wasConfigured && !in_array($channelName, $activeChannels)) {
                $activeChannels[] = $channelName;
            }
        } else {
            if (($key = array_search($channelName, $activeChannels)) !== false) {
                unset($activeChannels[$key]);
            }
        }

        $activeChannels = array_values($activeChannels);
        $settings['active_channel'] = $activeChannels;

        update_option('_fluent_smtp_notify_settings', $settings, false);

        return true;
    }
}
