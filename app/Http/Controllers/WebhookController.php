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

        // WordPress adds slashes to what is posted, and a JSON template has backslashes of its own.
        $input = wp_unslash($request->get('settings', []));

        $webhookUrl = trim((string) Arr::get($input, 'webhook_url'));

        // The browser never gets the saved URL, so an empty field keeps it.
        if (!$webhookUrl) {
            $webhookUrl = (string) Arr::get((new Settings())->notificationSettings(), $this->channel . '.webhook_url');
        }

        $settings = [
            'status'      => 'yes',
            // sanitize_url() drops braces, and ntfy's message templates are written with them.
            'webhook_url' => sanitize_url(str_replace(['{', '}'], ['%7B', '%7D'], $webhookUrl))
        ];

        $error = $this->urlError($settings['webhook_url']);

        // Not sanitized: that would change the JSON. It is only ever sent, and shown in the form. Teams has no template.
        $template = trim((string) Arr::get($input, 'body_template'));

        if (!$error && $template) {
            $settings['body_template'] = $template;
            $error = NotificationHelper::webhookTemplateError($template);
        }

        if ($error) {
            return $this->sendError([
                'message' => $error
            ], 422);
        }

        NotificationHelper::updateChannelSettings($this->channel, $settings);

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

        $result = $this->sendTest($settings);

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
     * @param array $settings
     * @return true|\WP_Error
     */
    protected function sendTest($settings)
    {
        // Every value is filled in, so the receiving side can be set up from a test.
        $values = NotificationHelper::webhookValues('test', __('Test message', 'fluent-smtp'), NotificationHelper::getTestMessage(), [
            'error'        => __('This is a test. No email failed.', 'fluent-smtp'),
            'provider'     => 'smtp',
            'sender_email' => 'sender@example.com',
            'to'           => 'recipient@example.com',
            'subject'      => __('Test message', 'fluent-smtp')
        ]);

        return NotificationHelper::sendWebhookMessage($values, $settings, true);
    }

    private function title()
    {
        return Arr::get((new NotificationManager())->getChannel($this->channel), 'title');
    }
}
