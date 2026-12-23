<?php

use FluentMail\App\Services\Mailer\Providers\Cloudflare\Handler;
use FluentMail\Includes\Support\ValidationException;

return function () {
    /*
     * Cloudflare has two kinds of API token, and each one has its own verify
     * endpoint: account tokens under /accounts/{id}/tokens/verify and user
     * tokens under /user/tokens/verify. The connection check has to accept both.
     */
    $accountUrl = 'https://api.cloudflare.com/client/v4/accounts/suiteaccount/tokens/verify';
    $userUrl = 'https://api.cloudflare.com/client/v4/user/tokens/verify';

    $active = [200, '{"success":true,"errors":[],"messages":[],"result":{"id":"suite-token-id","status":"active"}}'];
    $disabled = [200, '{"success":true,"errors":[],"messages":[],"result":{"id":"suite-token-id","status":"disabled"}}'];
    $invalid = [401, '{"success":false,"errors":[{"code":1000,"message":"Invalid API Token"}],"messages":[],"result":null}'];
    $down = [503, '{"success":false,"errors":[{"code":10000,"message":"Service unavailable"}],"messages":[],"result":null}'];

    $settings = [
        'provider'        => 'cloudflare',
        'key_store'       => 'db',
        'api_key'         => 'suite-cloudflare-token-' . FsmtpTest::uniq(),
        'account_id'      => 'suiteaccount',
        'sender_email'    => 'sender@example.test',
        'sender_name'     => 'Suite',
        'force_from_name' => 'no',
    ];

    // Runs the callback with stubbed verify endpoints, and returns the URLs it requested.
    $withResponses = function (array $responses, callable $callback) use ($settings) {
        $requests = [];
        FsmtpTest::interceptHttp(function ($url, $args) use ($responses, $settings, &$requests) {
            if (!isset($responses[$url])) {
                return null;
            }

            FsmtpTest::assertSame('Bearer ' . $settings['api_key'], $args['headers']['Authorization'], 'token in the Authorization header');
            $requests[] = $url;

            return [
                'headers'  => [],
                'body'     => $responses[$url][1],
                'response' => ['code' => $responses[$url][0], 'message' => ''],
            ];
        });

        try {
            $callback();
        } finally {
            FsmtpTest::interceptHttp();
        }

        return $requests;
    };

    // The message shown under the API Token field, or null when the connection is accepted.
    $check = function (array $responses, &$requests = []) use ($withResponses, $settings) {
        $message = null;
        $requests = $withResponses($responses, function () use ($settings, &$message) {
            try {
                (new Handler())->checkConnection($settings);
            } catch (ValidationException $exception) {
                $errors = $exception->errors();
                $message = $errors['api_key']['required'];
            }
        });

        return $message;
    };

    FsmtpTest::case('Cloudflare accepts an account API token with one request', function () use ($check, $accountUrl, $userUrl, $active, $invalid) {
        $message = $check([$accountUrl => $active, $userUrl => $invalid], $requests);

        FsmtpTest::assertSame(null, $message, 'account token');
        FsmtpTest::assertSame([$accountUrl], $requests, 'verify requests');
    });

    FsmtpTest::case('Cloudflare accepts a user API token', function () use ($check, $accountUrl, $userUrl, $active, $invalid) {
        $message = $check([$accountUrl => $invalid, $userUrl => $active], $requests);

        FsmtpTest::assertSame(null, $message, 'user token');
        FsmtpTest::assertSame([$accountUrl, $userUrl], $requests, 'verify requests');
    });

    FsmtpTest::case('Cloudflare connection info shows a user API token as active', function () use ($withResponses, $settings, $accountUrl, $userUrl, $active, $invalid) {
        $info = '';
        $withResponses([$accountUrl => $invalid, $userUrl => $active], function () use ($settings, &$info) {
            $result = (new Handler())->getConnectionInfo($settings);
            $info = $result['info'];
        });

        FsmtpTest::assert(strpos($info, 'suite-token-id') !== false, 'token ID is listed');
        FsmtpTest::assert(strpos($info, 'Invalid API Token') === false, 'no token error');
    });

    FsmtpTest::case('Cloudflare still rejects a token that neither endpoint knows', function () use ($check, $accountUrl, $userUrl, $invalid) {
        FsmtpTest::assertSame('Invalid API Token', $check([$accountUrl => $invalid, $userUrl => $invalid]), 'unknown token');
    });

    FsmtpTest::case('Cloudflare still rejects a disabled user API token', function () use ($check, $accountUrl, $userUrl, $invalid, $disabled) {
        $message = $check([$accountUrl => $invalid, $userUrl => $disabled]);

        FsmtpTest::assert(strpos((string) $message, 'disabled') !== false, 'the message names the token status');
    });

    FsmtpTest::case('Cloudflare tries the user endpoint only when the token was refused', function () use ($check, $accountUrl, $userUrl, $active, $down) {
        $message = $check([$accountUrl => $down, $userUrl => $active], $requests);

        FsmtpTest::assertSame('Service unavailable', $message, 'server error');
        FsmtpTest::assertSame([$accountUrl], $requests, 'verify requests');
    });
};
