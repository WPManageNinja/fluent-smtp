<?php

namespace FluentMail\App\Http\Controllers;

use FluentMail\App\Services\NotificationHelper;
use FluentMail\Includes\Support\Arr;

class TeamsController extends WebhookController
{
    protected $channel = 'teams';

    protected function urlError($url)
    {
        // Microsoft retired the Office 365 connectors in May 2026. Their old URLs are still in many guides.
        if (preg_match('#^https://([^/]+\.)?(webhook\.office\.com|outlook\.office(365)?\.com)/#i', $url)) {
            return __('Microsoft has retired this type of webhook. Create a new one with the Workflows app in Teams.', 'fluent-smtp');
        }

        return parent::urlError($url);
    }

    protected function sendTest($settings)
    {
        return NotificationHelper::sendTeamsMessage(NotificationHelper::getTestMessage(), Arr::get($settings, 'webhook_url'), true);
    }
}
