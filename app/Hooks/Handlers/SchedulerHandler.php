<?php

namespace FluentMail\App\Hooks\Handlers;

use FluentMail\App\Models\Logger;
use FluentMail\App\Models\Settings;
use FluentMail\App\Services\AutoRetry;
use FluentMail\App\Services\ConnectionHealth;
use FluentMail\App\Services\NotificationHelper;
use FluentMail\App\Services\Notification\Manager as NotificationManager;
use FluentMail\Includes\Support\Arr;

class SchedulerHandler
{
    protected $dailyActionName = 'fluentmail_do_daily_scheduled_tasks';

    public function register()
    {
        add_action($this->dailyActionName, array($this, 'handleScheduledJobs'));
        add_filter('fluentmail_email_sending_failed', array($this, 'maybeHandleFallbackConnection'), 10, 4);

        add_action('fluentsmtp_renew_gmail_token', array($this, 'renewGmailToken'));
        add_action('fluentsmtp_renew_outlook_token', array($this, 'renewOutlookToken'));

        add_action('fluentmail_email_sending_failed_no_fallback', array($this, 'maybeSendNotification'), 10, 3);
        add_action(AutoRetry::EVENT, array($this, 'retryFailedEmails'));

        add_action('fluentmail_email_sent_via_fallback', array($this, 'maybeSendFallbackNotification'), 10, 3);

        add_action('fluentmail_connection_health_failed', array($this, 'notifyUnhealthyConnections'));
    }

    public function handleScheduledJobs()
    {
        $this->deleteOldEmails();
        $this->sendDailyDigest();
        (new Settings())->upgradeEncryption();
        $this->checkConnectionHealth();
        (new AutoRetry())->run(true);
    }

    public function retryFailedEmails()
    {
        (new AutoRetry())->run();
    }

    /**
     * Doubles as the safety net for token renewal. The single events that keep
     * the OAuth tokens fresh are only ever armed by a successful renewal, so a
     * single failed one used to end the chain silently - this daily pass picks
     * it back up.
     */
    private function checkConnectionHealth()
    {
        (new ConnectionHealth())->checkAll();
    }

    private function deleteOldEmails()
    {
        $settings = fluentMailGetSettings();
        $logSaveDays = intval(Arr::get($settings, 'misc.log_saved_interval_days'));
        if ($logSaveDays) {
            (new \FluentMail\App\Models\Logger())->deleteLogsOlderThan($logSaveDays);
        }
    }

    public function sendDailyDigest()
    {
        $settings = (new Settings())->notificationSettings();

        if ($settings['enabled'] != 'yes' || empty($settings['notify_days']) || empty($settings['notify_email'])) {
            return;
        }

        $currentDay = gmdate('D');
        if (!in_array($currentDay, $settings['notify_days'])) {
            return;
        }

        $sendTo = $settings['notify_email'];
        $sendTo = str_replace(['{site_admin}', '{admin_email}'], get_option('admin_email'), $sendTo);

        $sendToArray = array_map('trim', explode(',', $sendTo));

        $sendToArray = array_filter($sendToArray, function ($email) {
            return is_email($email);
        });

        if (!$sendToArray) {
            return false;
        }

        // we can send a summary email
        $lastDigestSent = get_option('_fluentmail_last_email_digest');
        if ($lastDigestSent) {
            if ((time() - strtotime($lastDigestSent)) < 72000) {
                return false; // we don't want to send another email if sent time within 20 hours
            }
        } else {
            $lastDigestSent = gmdate('Y-m-d', strtotime('-7 days'));
        }

        // Let's create the stats
        $startDate = gmdate('Y-m-d 00:00:01', (strtotime($lastDigestSent) - 86400));
        $endDate = gmdate('Y-m-d 23:59:59', strtotime('-1 days'));

        $reportingDays = floor((strtotime($endDate) - strtotime($startDate)) / 86400);

        $loggerModel = new Logger();
        $sentCount = $loggerModel->getTotalCountStat('sent', $startDate, $endDate);

        $sentStats = [
            'total'           => $sentCount,
            'subjects'        => [],
            'unique_subjects' => 0
        ];
        if ($sentCount) {
            $sentStats['unique_subjects'] = $loggerModel->getSubjectCountStat('sent', $startDate, $endDate);
            $sentStats['subjects'] = $loggerModel->getSubjectStat('sent', $startDate, $endDate, 10);
        }

        $failedCount = $loggerModel->getTotalCountStat('failed', $startDate, $endDate);
        $failedStats = [
            'total'           => $sentCount,
            'subjects'        => [],
            'unique_subjects' => 0
        ];
        if ($failedCount) {
            $failedStats['unique_subjects'] = $loggerModel->getSubjectCountStat('failed', $startDate, $endDate);
            $failedStats['subjects'] = $loggerModel->getSubjectStat('failed', $startDate, $endDate);
        }

        $reportingPeriod = ($reportingDays < 2)
            ? __('day', 'fluent-smtp')
            : sprintf(
                /* translators: %s: number of days covered by the email summary */
                _n('%s day', '%s days', $reportingDays, 'fluent-smtp'),
                number_format_i18n($reportingDays)
            );

        $sentSubTitle = sprintf(
            /* translators: 1: number of subject lines shown, 2: number of unique subject lines, 3: reporting period, e.g. "7 days" */
            __('Showing %1$s of %2$s different subject lines sent in the past %3$s', 'fluent-smtp'),
            number_format_i18n(count($sentStats['subjects'])),
            number_format_i18n($sentStats['unique_subjects']),
            $reportingPeriod
        );

        $failedSubTitle = sprintf(
            /* translators: 1: number of subject lines shown, 2: number of unique subject lines, 3: reporting period, e.g. "7 days" */
            __('Showing %1$s of %2$s different subject lines failed in the past %3$s', 'fluent-smtp'),
            number_format_i18n(count($failedStats['subjects'])),
            number_format_i18n($failedStats['unique_subjects']),
            $reportingPeriod
        );

        $sentTitle = __('Emails Sent', 'fluent-smtp');
        if ($sentCount) {
            $sentTitle .= ' <span style="font-size: 12px; vertical-align: middle;">(' . number_format_i18n($sentCount) . ')</span>';
        }
        $failedTitle = __('Email Failures', 'fluent-smtp');
        if ($failedCount) {
            $failedTitle .= ' <span style="font-size: 12px; vertical-align: middle;">(' . number_format_i18n($failedCount) . ')</span>';
        }

        $reportingDate = gmdate(get_option('date_format'), strtotime($startDate));

        $data = [
            'sent'        => [
                'total'         => $sentCount,
                'title'         => $sentTitle,
                'subtitle'      => $sentSubTitle,
                'subject_items' => $sentStats['subjects']
            ],
            'fail'        => [
                'total'         => $failedCount,
                'title'         => $failedTitle,
                'subtitle'      => $failedSubTitle,
                'subject_items' => $failedStats['subjects']
            ],
            'date_range'  => $reportingDate,
            'domain_name' => $this->getDomainName()
        ];

        $emailBody = (string)fluentMail('view')->make('admin.digest_email', $data);
        $emailSubject = sprintf(
            /* translators: 1: reporting date range, 2: site domain name */
            __('%1$s email sending stats for %2$s', 'fluent-smtp'),
            $reportingDate,
            $this->getDomainName()
        );

        $headers = array('Content-Type: text/html; charset=UTF-8');

        update_option('_fluentmail_last_email_digest', gmdate('Y-m-d H:i:s'));

        return wp_mail($sendToArray, $emailSubject, $emailBody, $headers);
    }

    private function getDomainName()
    {
        $parts = parse_url(site_url());
        $url = $parts['host'] . (isset($parts['path']) ? $parts['path'] : '');
        return untrailingslashit($url);
    }

    public function maybeHandleFallbackConnection($status, $logId, $handler, $data = [])
    {
        if (defined('FLUENTMAIL_EMAIL_TESTING')) {
            return false;
        }

        $settings = (new \FluentMail\App\Models\Settings())->getSettings();

        $fallbackConnectionId = \FluentMail\Includes\Support\Arr::get($settings, 'misc.fallback_connection');
        $hasDurableLog = is_numeric($logId) && (int)$logId > 0;

        if (!$fallbackConnectionId) {
            do_action('fluentmail_email_sending_failed_no_fallback', $logId, $handler, $hasDurableLog ? $data : \FluentMail\App\Services\Mailer\BaseHandler::withUnsavedLogNote($data));
            return false;
        }

        $fallbackConnection = \FluentMail\Includes\Support\Arr::get($settings, 'connections.' . $fallbackConnectionId);

        if (!$fallbackConnection) {
            do_action('fluentmail_email_sending_failed_no_fallback', $logId, $handler, $hasDurableLog ? $data : \FluentMail\App\Services\Mailer\BaseHandler::withUnsavedLogNote($data));
            return false;
        }

        $phpMailer = $handler->getPhpMailer();

        $fallbackSettings = $fallbackConnection['provider_settings'];
        $phpMailer->setFrom($fallbackSettings['sender_email'], $phpMailer->FromName);

        // Trap the fluentSMTPMail mailer here
        $phpMailer = new \FluentMail\App\Services\Mailer\FluentPHPMailer($phpMailer);
        $sent = $phpMailer->sendViaFallback($logId);

        if ($sent) {
            // The mail went out, so the usual failure alert never fires and the
            // broken primary connection would stay silent. Announce it instead.
            do_action('fluentmail_email_sent_via_fallback', $logId, $handler, $data);
        }

        return $sent;
    }

    public function renewGmailToken()
    {
        $settings = fluentMailGetSettings();

        if (!$settings) {
            return;
        }

        $connections = Arr::get($settings, 'connections', []);

        foreach ($connections as $connection) {
            if (Arr::get($connection, 'provider_settings.provider') != 'gmail') {
                continue;
            }
            $providerSettings = $connection['provider_settings'];
            if (($providerSettings['expire_stamp'] - 480) < time() && !empty($providerSettings['refresh_token'])) {
                $this->callGmailApiForNewToken($connection['provider_settings']);
            }
        }
    }

    /**
     * Announce connections that have just started failing their health check,
     * over whichever channels the site has already set up.
     *
     * @param array $failing
     * @return void
     */
    public function notifyUnhealthyConnections($failing)
    {
        if (!$failing) {
            return;
        }

        $notificationManager = new NotificationManager();
        $channels = $notificationManager->getActiveChannels();

        if (!$channels) {
            return;
        }

        foreach ($failing as $connection) {
            $provider = Arr::get($connection, 'provider');
            $errorMessage = Arr::get($connection, 'message');

            $message = sprintf(
            /* translators: 1: site name, 2: provider name, 3: sender email, 4: error message */
                __('FluentSMTP on %1$s cannot use the %2$s connection for %3$s any more: %4$s', 'fluent-smtp'),
                fluentMailSiteTitle(),
                $provider,
                Arr::get($connection, 'sender_email'),
                $errorMessage
            );

            foreach ($channels as $channel) {
                $driver = $channel['driver'];
                $channelSettings = Arr::get($channel, 'settings', []);

                if ($driver == 'telegram') {
                    NotificationHelper::sendFailedNotificationTele([
                        'token_id'      => Arr::get($channelSettings, 'token'),
                        'provider'      => $provider,
                        'error_message' => $errorMessage
                    ]);
                    continue;
                }

                if ($driver == 'slack') {
                    NotificationHelper::sendSlackMessage($message, Arr::get($channelSettings, 'webhook_url'), false);
                    continue;
                }

                if ($driver == 'discord') {
                    NotificationHelper::sendDiscordMessage($message, Arr::get($channelSettings, 'webhook_url'), false);
                    continue;
                }

                if ($driver == 'pushover') {
                    NotificationHelper::sendPushoverMessage(
                        $message,
                        Arr::get($channelSettings, 'api_token'),
                        Arr::get($channelSettings, 'user_key'),
                        false,
                        1
                    );
                    continue;
                }

                if ($driver == 'teams') {
                    NotificationHelper::sendTeamsMessage($message, Arr::get($channelSettings, 'webhook_url'), false);
                    continue;
                }

                if ($driver == 'webhook') {
                    NotificationHelper::sendWebhookMessage(
                        NotificationHelper::webhookValues(
                            'connection_failed',
                            /* translators: %s: site title */
                            sprintf(__('[%s] An email connection stopped working', 'fluent-smtp'), fluentMailSiteTitle()),
                            $message,
                            [
                                'error'        => $errorMessage,
                                'provider'     => $provider,
                                'sender_email' => Arr::get($connection, 'sender_email')
                            ]
                        ),
                        $channelSettings
                    );
                    continue;
                }
            }
        }
    }

    public function renewOutlookToken()
    {
        $settings = fluentMailGetSettings();

        if (!$settings) {
            return;
        }

        $connections = Arr::get($settings, 'connections', []);

        foreach ($connections as $connection) {
            $providerSettings = Arr::get($connection, 'provider_settings', []);

            if (Arr::get($providerSettings, 'provider') != 'outlook') {
                continue;
            }

            if (empty($providerSettings['refresh_token'])) {
                continue;
            }

            if ((Arr::get($providerSettings, 'expire_stamp') - 480) >= time()) {
                continue;
            }

            $handler = new \FluentMail\App\Services\Mailer\Providers\Outlook\Handler();
            $handler->renewToken($providerSettings);
        }
    }

    public function callGmailApiForNewToken($settings)
    {
        if (Arr::get($settings, 'key_store') == 'wp_config') {
            $settings['client_id'] = defined('FLUENTMAIL_GMAIL_CLIENT_ID') ? FLUENTMAIL_GMAIL_CLIENT_ID : '';
            $settings['client_secret'] = defined('FLUENTMAIL_GMAIL_CLIENT_SECRET') ? FLUENTMAIL_GMAIL_CLIENT_SECRET : '';
        }

        if (!class_exists('\FluentSmtpLib\Google\Client')) {
            require_once FLUENTMAIL_PLUGIN_PATH . 'includes/libs/google-api-client/build/vendor/autoload.php';
        }

        try {
            $client = new \FluentSmtpLib\Google\Client();
            $client->setClientId($settings['client_id']);
            $client->setClientSecret($settings['client_secret']);
            $client->addScope("https://www.googleapis.com/auth/gmail.send");
            $client->setAccessType('offline');
            $client->setApprovalPrompt('force');

            $tokens = [
                'access_token'  => $settings['access_token'],
                'refresh_token' => $settings['refresh_token'],
                'expires_in'    => $settings['expire_stamp'] - time()
            ];

            $client->setAccessToken($tokens);

            $newTokens = $client->refreshToken($tokens['refresh_token']);
            $result = $this->saveNewGmailTokens($settings, $newTokens);

            if (!$result) {
                // Google says why in error_description - usually that the
                // grant was revoked or expired, which only re-authenticating
                // fixes. Reporting "failed" alone leaves nothing to act on.
                $errorDescription = Arr::get($newTokens, 'error_description');

                if (!$errorDescription) {
                    $errorDescription = __('Failed to renew the token with the Gmail API', 'fluent-smtp');
                }

                return new \WP_Error('api_error', $errorDescription);
            }

            return true;
        } catch (\Exception $exception) {
            return new \WP_Error('api_error', $exception->getMessage());
        }
    }


    public function maybeSendNotification($rowId, $handler, $logData = [])
    {
        // The alert waits until the first automatic retry fails too.
        if ((new AutoRetry())->queue($rowId, $logData)) {
            return false;
        }

        return $this->sendChannelNotifications($handler, $logData, false);
    }

    public function maybeSendFallbackNotification($rowId, $handler, $logData = [])
    {
        return $this->sendChannelNotifications($handler, $logData, true);
    }

    /**
     * Push an email alert over every active channel. The fallback flag flips
     * the copy to "the fallback connection delivered the mail" wording, since
     * the primary connection is the one that broke.
     *
     * @param object $handler
     * @param array $logData
     * @param bool $viaFallback
     * @return bool
     */
    public function sendChannelNotifications($handler, $logData = [], $viaFallback = false)
    {
        $lastNotificationSent = get_option('_fsmtp_last_notification_sent');
        if ($lastNotificationSent && (time() - $lastNotificationSent) < 60) {
            return false;
        }

        update_option('_fsmtp_last_notification_sent', time());

        $notificationManager = new NotificationManager();
        $channels = $notificationManager->getActiveChannels();

        if (!$channels) {
            return false;
        }

        foreach ($channels as $channel) {
            $driver = $channel['driver'];
            $channelSettings = Arr::get($channel, 'settings', []);

            if ($driver == 'telegram') {
                $errorMessage = $this->getErrorMessageFromResponse(maybe_unserialize(Arr::get($logData, 'response')));

                if ($viaFallback) {
                    // Telegram takes plain text only, so the fallback context rides on the message itself.
                    $errorMessage = sprintf(
                        /* translators: %s: error message from the primary connection */
                        __('Primary connection failed but the email was delivered by the fallback connection. %s', 'fluent-smtp'),
                        $errorMessage
                    );
                }

                $data = [
                    'token_id'      => Arr::get($channelSettings, 'token'),
                    'provider'      => $handler->getSetting('provider'),
                    'error_message' => $errorMessage
                ];

                NotificationHelper::sendFailedNotificationTele($data);
                continue;
            }

            if ($driver == 'slack') {
                NotificationHelper::sendSlackMessage(NotificationHelper::formatSlackMessageBlock($handler, $logData, $viaFallback), Arr::get($channelSettings, 'webhook_url'), false);
                continue;
            }

            if ($driver == 'discord') {
                NotificationHelper::sendDiscordMessage(NotificationHelper::formatDiscordMessageBlock($handler, $logData, $viaFallback), Arr::get($channelSettings, 'webhook_url'), false);
                continue;
            }

            if ($driver == 'pushover') {
                NotificationHelper::sendPushoverMessage(
                    NotificationHelper::formatPushoverMessage($handler, $logData, $viaFallback),
                    Arr::get($channelSettings, 'api_token'),
                    Arr::get($channelSettings, 'user_key'),
                    false,
                    1, // High priority for failed emails
                    NotificationHelper::getNotificationHeading($viaFallback)
                );
                continue;
            }

            if ($driver == 'teams') {
                NotificationHelper::sendTeamsMessage(NotificationHelper::formatTeamsCard($handler, $logData, $viaFallback), Arr::get($channelSettings, 'webhook_url'), false);
                continue;
            }

            if ($driver == 'webhook') {
                NotificationHelper::sendWebhookMessage(NotificationHelper::webhookValuesForEmail($handler, $logData, $viaFallback), $channelSettings);
                continue;
            }
        }

        return true;
    }

    private function saveNewGmailTokens($existingData, $tokens)
    {
        if (empty($tokens['access_token']) || empty($tokens['refresh_token'])) {
            return false;
        }

        $senderEmail = $existingData['sender_email'];

        $existingData['access_token'] = $tokens['access_token'];
        $existingData['refresh_token'] = $tokens['refresh_token'];
        $existingData['expire_stamp'] = $tokens['expires_in'] + time();
        $existingData['expires_in'] = $tokens['expires_in'];

        (new Settings())->updateConnection($senderEmail, $existingData);
        fluentMailGetProvider($senderEmail, true); // we are clearing the static cache here
        wp_schedule_single_event($existingData['expire_stamp'] - 360, 'fluentsmtp_renew_gmail_token');
        return true;
    }

    private function getErrorMessageFromResponse($response)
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
}
