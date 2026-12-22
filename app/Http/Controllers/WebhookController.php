<?php

namespace FluentMail\App\Http\Controllers;

use FluentMail\App\Models\Settings;
use FluentMail\App\Services\NotificationHelper;
use FluentMail\App\Services\Notification\Manager as NotificationManager;
use FluentMail\Includes\Request\Request;
use FluentMail\Includes\Support\Arr;

/**
 * An alert channel that is only a URL to post to: the generic webhook, and Microsoft Teams through TeamsController.
 */
class WebhookController extends Controller
{
    /**
     * The channel's key in Notification/config.php.
     *
     * @var string
     */
    protected $channel = 'webhook';

    public function registerSite(Request $request)
    {
        $this->verify();

        $webhookUrl = trim((string) Arr::get($request->get('settings', []), 'webhook_url'));

        // sanitize_url() drops braces, and ntfy's message templates are written with them.
        $webhookUrl = sanitize_url(str_replace(['{', '}'], ['%7B', '%7D'], $webhookUrl));

        $error = $this->urlError($webhookUrl);

        if ($error) {
            return $this->sendError([
                'message' => $error
            ], 422);
        }

        NotificationHelper::updateChannelSettings($this->channel, [
            'status'      => 'yes',
            'webhook_url' => $webhookUrl
        ]);

        return $this->sendSuccess([
            'message' => __('Settings saved.', 'fluent-smtp')
        ]);
    }

    public function sendTestMessage()
    {
        $this->verify();

        $settings = Arr::get((new Settings())->notificationSettings(), $this->channel, []);

        if (Arr::get($settings, 'status') != 'yes') {
            return $this->sendError([
                /* translators: %s: alert channel name */
                'message' => sprintf(__('%s notifications are not enabled.', 'fluent-smtp'), $this->title())
            ], 422);
        }

        $result = $this->sendTest(Arr::get($settings, 'webhook_url'));

        if (is_wp_error($result)) {
            return $this->sendError([
                'message' => $result->get_error_message()
            ], 422);
        }

        return $this->sendSuccess([
            'message' => __('Test message sent.', 'fluent-smtp')
        ]);
    }

    public function disconnect()
    {
        $this->verify();

        NotificationHelper::updateChannelSettings($this->channel, [
            'status'      => 'no',
            'webhook_url' => ''
        ]);

        return $this->sendSuccess([
            /* translators: %s: alert channel name */
            'message' => sprintf(__('%s has been disconnected.', 'fluent-smtp'), $this->title())
        ]);
    }

    /**
     * Why this URL cannot be used, or '' when it can.
     *
     * An alert carries recipients and subjects, so plain http and local addresses are refused, here and again on every send.
     *
     * @param string $url
     * @return string
     */
    protected function urlError($url)
    {
        if (!NotificationHelper::isAllowedWebhook($url)) {
            return __('Enter a public address that starts with https://. Local and private network addresses are not allowed.', 'fluent-smtp');
        }

        return '';
    }

    /**
     * @param string $url
     * @return true|\WP_Error
     */
    protected function sendTest($url)
    {
        return NotificationHelper::sendWebhookMessage(
            NotificationHelper::formatWebhookPayload('test', __('Test message', 'fluent-smtp'), NotificationHelper::getTestMessage()),
            $url,
            true
        );
    }

    private function title()
    {
        return Arr::get((new NotificationManager())->getChannel($this->channel), 'title');
    }
}
