<?php

$app->get('/', 'DashboardController@index');
$app->get('/day-time-stats', 'DashboardController@getDayTimeStats');
$app->get('sending_stats', 'DashboardController@getSendingStats');

$app->get('/settings', 'SettingsController@index');
$app->post('/settings/validate', 'SettingsController@validate');
$app->post('/settings', 'SettingsController@store');
$app->post('/misc-settings', 'SettingsController@storeMiscSettings');
$app->post('/settings/delete', 'SettingsController@delete');
$app->post('/settings/test', 'SettingsController@sendTestEmail');
$app->post('/settings/subscribe', 'SettingsController@subscribe');
$app->post('/settings/subscribe-dismiss', 'SettingsController@subscribeDismiss');
$app->get('settings/connection_info', 'SettingsController@getConnectionInfo');
$app->post('settings/add_new_sender_email', 'SettingsController@addNewSenderEmail');
$app->post('settings/remove_sender_email', 'SettingsController@removeSenderEmail');


$app->get('settings/notification-settings', 'SettingsController@getNotificationSettings');
$app->post('settings/notification-settings', 'SettingsController@saveNotificationSettings');
$app->get('settings/notification-channels', 'SettingsController@getNotificationChannels');
$app->post('settings/notification-channels/toggle', 'SettingsController@toggleNotificationChannel');
$app->post('settings/gmail_auth_url', 'SettingsController@getGmailAuthUrl');
$app->post('settings/outlook_auth_url', 'SettingsController@getOutlookAuthUrl');

/*
 * Telegram Routes
 */
$app->post('settings/telegram/issue-pin-code', 'TelegramController@issuePinCode');
$app->post('settings/telegram/confirm', 'TelegramController@confirmConnection');
$app->get('settings/telegram/info', 'TelegramController@getTelegramConnectionInfo');
$app->post('settings/telegram/send-test', 'TelegramController@sendTestMessage');
$app->post('settings/telegram/disconnect', 'TelegramController@disconnect');

/*
 * Slack Routes
 */
$app->post('settings/slack/register', 'SlackController@registerSite');
$app->post('settings/slack/webhook', 'SlackController@saveWebhook');
$app->post('settings/slack/send-test', 'SlackController@sendTestMessage');
$app->post('settings/slack/disconnect', 'SlackController@disconnect');

/*
 * Discord Routes
 */
$app->post('settings/discord/register', 'DiscordController@registerSite');
$app->post('settings/discord/send-test', 'DiscordController@sendTestMessage');
$app->post('settings/discord/disconnect', 'DiscordController@disconnect');

/*
 * Pushover Routes
 */
$app->post('settings/pushover/register', 'PushoverController@registerSite');
$app->post('settings/pushover/send-test', 'PushoverController@sendTestMessage');
$app->post('settings/pushover/disconnect', 'PushoverController@disconnect');

/*
 * Microsoft Teams Routes
 */
$app->post('settings/teams/register', 'TeamsController@registerSite');
$app->post('settings/teams/send-test', 'TeamsController@sendTestMessage');
$app->post('settings/teams/disconnect', 'TeamsController@disconnect');

/*
 * Webhook Routes
 */
$app->post('settings/webhook/register', 'WebhookController@registerSite');
$app->post('settings/webhook/send-test', 'WebhookController@sendTestMessage');
$app->post('settings/webhook/disconnect', 'WebhookController@disconnect');



$app->get('/logs', 'LoggerController@get');
$app->get('/logs/show', 'LoggerController@show');
$app->get('/logs/attachment-status', 'LoggerController@attachmentStatus');
$app->post('/logs/retry', 'LoggerController@retry');
$app->post('/logs/retry-bulk', 'LoggerController@retryBulk');
$app->post('/logs/delete', 'LoggerController@delete');


$app->post('install_plugin', 'SettingsController@installPlugin');
$app->get('docs', 'DashboardController@getDocs');
