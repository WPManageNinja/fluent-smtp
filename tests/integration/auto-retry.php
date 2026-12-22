<?php

use FluentMail\App\Hooks\Handlers\SchedulerHandler;
use FluentMail\App\Models\Logger;
use FluentMail\App\Services\AutoRetry;
use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\App\Services\Mailer\Providers\Simulator\Handler as SimulatorHandler;
use FluentMail\App\Services\Mailer\Providers\Smtp\Handler as SmtpHandler;

/**
 * A failed email is tried again later, and never when the service may have accepted it.
 *
 * Rows live in a table of their own, and the settings, the cron list and the
 * alert clock in variables, so the site's own are never touched. "Later" is a
 * due time moved into the past: no case waits, and cron never runs.
 */
return function () {
    FsmtpTest::requirePhpMailer();

    /** AutoRetry with scripted sends, alerts noted instead of sent, and the suite's simulation ignored. */
    $retrier = function (array $results = []) {
        return new class($results) extends AutoRetry {
            public $results;
            public $sent = [];
            public $alerts = [];

            public function __construct($results)
            {
                parent::__construct();
                $this->results = $results;
            }

            protected function send($row)
            {
                $this->sent[] = (int) $row['id'];
                $result = array_merge(['sent' => false, 'via_fallback' => false, 'no_retry' => '', 'error' => 'suite: refused again'], $this->results ? array_shift($this->results) : []);

                if ($result['sent']) {
                    $this->logger->updateLog(['status' => 'sent'], ['id' => $row['id']]);
                }

                return $result;
            }

            protected function alert($row, $message, $viaFallback = false)
            {
                $this->alerts[] = ($viaFallback ? 'fallback: ' : '') . $message;
            }

            protected function isSimulating()
            {
                return false;
            }
        };
    };

    /** Run with a table of its own and in-memory options. The callback gets the table and the options by reference. */
    $with = function ($callback, $misc = []) {
        $connection = function ($title, $sender) {
            return ['title' => $title, 'provider_settings' => ['provider' => 'sendgrid', 'sender_email' => $sender, 'key_store' => 'db', 'api_key' => '']];
        };
        $options = [
            'fluentmail-settings'           => [
                'connections' => ['a' => $connection('Mailgun', 'a@example.test'), 'b' => $connection('SendGrid', 'b@example.test')],
                'mappings'    => ['a@example.test' => 'a', 'b@example.test' => 'b'],
                'misc'        => array_merge(['auto_retry' => 'yes', 'default_connection' => 'a', 'fallback_connection' => '', 'simulate_emails' => 'yes'], $misc),
            ],
            'cron'                          => ['version' => 2],
            '_fsmtp_last_notification_sent' => 1,
            '_fluent_smtp_notify_settings'  => ['active_channel' => []],
        ];
        $filters = [];
        foreach (array_keys($options) as $name) {
            $filters['pre_option_' . $name] = function () use (&$options, $name) {
                return $options[$name];
            };
            $filters['pre_update_option_' . $name] = function ($new, $previous) use (&$options, $name) {
                $options[$name] = $new;
                return $previous;
            };
        }

        $table = FsmtpFactory::emailLogTable();
        $redirect = FsmtpFactory::productionLogTableRedirect($table);
        add_filter('query', $redirect, PHP_INT_MAX);
        foreach ($filters as $hook => $filter) {
            add_filter($hook, $filter, PHP_INT_MAX, 2);
        }
        fluentMailGetSettings([], false);

        try {
            $callback($table, $options);
        } finally {
            remove_filter('query', $redirect, PHP_INT_MAX);
            foreach ($filters as $hook => $filter) {
                remove_filter($hook, $filter, PHP_INT_MAX);
            }
            fluentMailGetSettings([], false);
            FsmtpFactory::dropTable($table);
        }
    };

    $insert = function ($table, $extra = [], $columns = []) {
        return FsmtpFactory::insertLog($table, array_merge([
            'to'          => serialize([['email' => 'to1@example.test']]),
            'from'        => 'Suite Sender <a@example.test>',
            'body'        => 'body',
            'headers'     => serialize(['content-type' => 'text/plain']),
            'attachments' => serialize([]),
            'status'      => 'failed',
            'response'    => serialize(['code' => 422, 'message' => 'suite: first error']),
            'extra'       => serialize(array_merge(['provider' => 'sendgrid'], $extra)),
            'created_at'  => current_time('mysql'),
        ], $columns));
    };

    $row = function ($id) {
        return (new Logger())->find($id);
    };

    /** Move the due time of a waiting row into the past. */
    $makeDue = function ($id) use ($row) {
        $extra = $row($id)['extra'];
        FsmtpTest::assert(!empty($extra['retry_at']), 'the row does not wait: ' . wp_json_encode($extra));
        FsmtpTest::assert((new Logger())->replaceExtra($id, $extra, array_merge($extra, ['retry_at' => time() - 1])), 'the due time could not be moved');
    };

    $near = function ($expected, $actual, $label) {
        FsmtpTest::assert(abs($expected - $actual) <= 5, $label . ': expected about ' . $expected . ', got ' . $actual);
    };

    $planned = function ($options) {
        $times = [];
        foreach ($options['cron'] as $time => $hooks) {
            if (is_array($hooks) && isset($hooks[AutoRetry::EVENT])) {
                $times[] = $time;
            }
        }
        return $times;
    };

    FsmtpTest::case('a failed email is not queued while the setting is off', function () use ($with, $insert, $retrier, $row, $planned) {
        $with(function ($table, &$options) use ($insert, $retrier, $row, $planned) {
            $id = $insert($table);
            FsmtpTest::assertSame(false, $retrier()->queue($id), 'queued');
            FsmtpTest::assertSame(['provider' => 'sendgrid'], $row($id)['extra'], 'the row changed');
            FsmtpTest::assertSame([], $planned($options), 'planned runs');
        }, ['auto_retry' => 'no']);
    });

    FsmtpTest::case('a failed email waits two minutes, and one cron event serves them all', function () use ($with, $insert, $retrier, $row, $near, $planned) {
        $with(function ($table, &$options) use ($insert, $retrier, $row, $near, $planned) {
            $first = $insert($table);
            FsmtpTest::assertSame(true, $retrier()->queue($first), 'queued');
            FsmtpTest::assertSame(true, $retrier()->queue($insert($table)), 'second email queued');
            FsmtpTest::assertSame(false, $retrier()->queue($first), 'an email that waits was queued again');

            $near(time() + 120, $row($first)['extra']['retry_at'], 'due');
            $times = $planned($options);
            FsmtpTest::assertSame(1, count($times), 'number of cron events');
            $near(time() + 120, $times[0], 'planned run');

            $list = (new Logger())->get(['page' => 1, 'per_page' => 10]);
            $shown = array_values(array_filter($list['data'], function ($email) use ($first) {
                return $email['id'] === $first;
            }));
            FsmtpTest::assertSame(wp_date('Y-m-d H:i:s', $row($first)['extra']['retry_at']), $shown[0]['next_retry'], 'next retry in the log list');
        });
    });

    FsmtpTest::case('an earlier try moves the planned run forward', function () use ($with, $insert, $retrier, $near, $planned) {
        $with(function ($table, &$options) use ($insert, $retrier, $near, $planned) {
            wp_schedule_single_event(time() + HOUR_IN_SECONDS, AutoRetry::EVENT);
            $retrier()->queue($insert($table));
            $times = $planned($options);
            FsmtpTest::assertSame(1, count($times), 'number of cron events');
            $near(time() + 120, $times[0], 'planned run');
        });
    });

    $missing = get_temp_dir() . FsmtpTest::uniq('suite-gone') . '.pdf';
    $excluded = [
        'the service may have accepted'         => [['no_retry' => BaseHandler::MAYBE_ACCEPTED], []],
        'the service refused for good'          => [['no_retry' => BaseHandler::REFUSED], []],
        'was logged without its content'        => [['body_not_logged' => true], []],
        'has an attachment built in memory'     => [[], ['attachments' => serialize([['data', 'a.pdf', 'a.pdf', 'base64', 'application/pdf', true, 'attachment', 0]])]],
        'has an attachment that is gone'        => [[], ['attachments' => serialize([[$missing, 'a.pdf', 'a.pdf', 'base64', 'application/pdf', false, 'attachment', 0]])]],
        'was sent meanwhile'                    => [[], ['status' => 'sent']],
    ];
    foreach ($excluded as $label => $case) {
        FsmtpTest::case('an email that ' . $label . ' is not queued', function () use ($with, $insert, $retrier, $case) {
            $with(function ($table) use ($insert, $retrier, $case) {
                FsmtpTest::assertSame(false, $retrier()->queue($insert($table, $case[0], $case[1])), 'queued');
            });
        });
    }

    FsmtpTest::case('FluentCRM campaign emails are not queued, and a filter can decide', function () use ($with, $insert, $retrier) {
        $with(function ($table) use ($insert, $retrier) {
            // What FluentCRM does while it works through its queue.
            add_filter('fluentmail_will_log_email', 'fluentcrm_maybe_disable_fsmtp_log', 10, 2);
            try {
                FsmtpTest::assertSame(false, $retrier()->queue($insert($table)), 'campaign email queued');
                add_filter('fluentsmtp_should_auto_retry', '__return_true');
                FsmtpTest::assertSame(true, $retrier()->queue($insert($table)), 'the filter was ignored');
            } finally {
                remove_filter('fluentsmtp_should_auto_retry', '__return_true');
                remove_filter('fluentmail_will_log_email', 'fluentcrm_maybe_disable_fsmtp_log', 10);
            }
        });
    });

    FsmtpTest::case('three tries are made at growing gaps, with one alert after the first', function () use ($with, $insert, $retrier, $row, $makeDue, $near, $planned) {
        $with(function ($table, &$options) use ($insert, $retrier, $row, $makeDue, $near, $planned) {
            $id = $insert($table);
            $service = $retrier();
            $service->queue($id);
            $service->run();
            FsmtpTest::assertSame([], $service->sent, 'an email was sent before it was due');

            foreach ([900, 3600] as $index => $gap) {
                $makeDue($id);
                $options['cron'] = ['version' => 2];
                $service->run();
                $near(time() + $gap, $row($id)['extra']['retry_at'], 'due after try ' . ($index + 1));
                $near(time() + $gap, $planned($options)[0], 'planned run after try ' . ($index + 1));
            }

            $makeDue($id);
            $options['cron'] = ['version' => 2];
            $service->run();

            FsmtpTest::assertSame([$id, $id, $id], $service->sent, 'tries');
            FsmtpTest::assertSame(false, isset($row($id)['extra']['retry_at']), 'the row still waits');
            FsmtpTest::assertSame(3, $row($id)['extra']['auto_retry']['tries'], 'recorded tries');
            FsmtpTest::assertSame('sendgrid', $row($id)['extra']['provider'], 'the rest of extra');
            FsmtpTest::assertSame([], $planned($options), 'planned runs');
            FsmtpTest::assertSame(1, count($service->alerts), 'alerts');
            FsmtpTest::assert(strpos($service->alerts[0], '2 more times. suite: refused again') !== false, 'alert: ' . $service->alerts[0]);
        });
    });

    FsmtpTest::case('an email that goes out on a retry gives no alert', function () use ($with, $insert, $retrier, $row, $makeDue) {
        $with(function ($table) use ($insert, $retrier, $row, $makeDue) {
            $id = $insert($table);
            $service = $retrier([['sent' => true]]);
            $service->queue($id);
            $makeDue($id);
            $service->run();
            $service->run();

            FsmtpTest::assertSame([$id], $service->sent, 'sends');
            FsmtpTest::assertSame([], $service->alerts, 'alerts');
            FsmtpTest::assertSame(['tries' => 1], $row($id)['extra']['auto_retry'], 'recorded state');
            FsmtpTest::assertSame(false, isset($row($id)['extra']['retry_at']), 'the row still waits');
        });
    });

    FsmtpTest::case('an email the fallback connection delivers on a retry gives the fallback alert', function () use ($with, $insert, $retrier, $makeDue) {
        $with(function ($table) use ($insert, $retrier, $makeDue) {
            $id = $insert($table);
            $service = $retrier([['sent' => true, 'via_fallback' => true, 'error' => 'suite: primary down']]);
            $service->queue($id);
            $makeDue($id);
            $service->run();
            FsmtpTest::assertSame(['fallback: suite: primary down'], $service->alerts, 'alerts');
        });
    });

    foreach ([BaseHandler::MAYBE_ACCEPTED => 'may have accepted this email', BaseHandler::REFUSED => 'automatic retry failed too'] as $reason => $text) {
        FsmtpTest::case('a retry that ends as "' . $reason . '" is the last one', function () use ($with, $insert, $retrier, $row, $makeDue, $reason, $text) {
            $with(function ($table) use ($insert, $retrier, $row, $makeDue, $reason, $text) {
                $id = $insert($table);
                $service = $retrier([['no_retry' => $reason]]);
                $service->queue($id);
                $makeDue($id);
                $service->run();
                FsmtpTest::assertSame(false, isset($row($id)['extra']['retry_at']), 'the row still waits');
                FsmtpTest::assertSame(1, count($service->alerts), 'alerts');
                FsmtpTest::assert(strpos($service->alerts[0], $text) !== false, 'alert: ' . $service->alerts[0]);
            });
        });
    }

    $stopped = [
        'whose last try was interrupted' => [['auto_retry' => ['tries' => 1, 'running' => 1]], [], [], 'was interrupted'],
        'from more than a day ago'       => [['auto_retry' => ['tries' => 0]], ['created_at' => wp_date('Y-m-d H:i:s', time() - 25 * HOUR_IN_SECONDS)], [], 'did not run in time'],
        'whose attachment is gone'       => [['auto_retry' => ['tries' => 0]], ['attachments' => serialize([[$missing, 'a.pdf', 'a.pdf', 'base64', 'application/pdf', false, 'attachment', 0]])], [], 'no longer on the server'],
        'after the setting was turned off' => [['auto_retry' => ['tries' => 0]], [], ['auto_retry' => 'no'], 'was turned off'],
    ];
    foreach ($stopped as $label => $case) {
        FsmtpTest::case('an email ' . $label . ' is not sent, and its alert goes out', function () use ($with, $insert, $retrier, $row, $case) {
            list($extra, $columns, $misc, $text) = $case;
            $with(function ($table) use ($insert, $retrier, $row, $extra, $columns, $text) {
                $id = $insert($table, array_merge($extra, ['retry_at' => time() - 1]), $columns);
                $service = $retrier();
                $service->run();
                $service->run();
                FsmtpTest::assertSame([], $service->sent, 'sends');
                FsmtpTest::assertSame(1, count($service->alerts), 'alerts');
                FsmtpTest::assert(strpos($service->alerts[0], $text) !== false && strpos($service->alerts[0], 'suite: first error') !== false, 'alert: ' . $service->alerts[0]);
                FsmtpTest::assertSame(false, isset($row($id)['extra']['retry_at']), 'the row still waits');
            }, $misc);
        });
    }

    FsmtpTest::case('two runs at the same time send an email once', function () use ($with, $insert, $retrier, $row, $makeDue) {
        $with(function ($table) use ($insert, $retrier, $row, $makeDue) {
            $id = $insert($table);
            $retrier()->queue($id);
            $makeDue($id);
            $asRead = $row($id)['extra'];
            $running = array_merge($asRead, ['auto_retry' => ['tries' => 1, 'running' => 1], 'retry_at' => time() + 900]);

            FsmtpTest::assertSame(true, (new Logger())->replaceExtra($id, $asRead, $running), 'the first run could not take the row');
            FsmtpTest::assertSame(false, (new Logger())->replaceExtra($id, $asRead, $running + ['other' => 1]), 'a second run took the row too');

            $service = $retrier();
            $service->run();
            FsmtpTest::assertSame([], $service->sent, 'sends while the row is taken');
        });
    });

    FsmtpTest::case('an email sent by hand while it waits is left alone', function () use ($with, $insert, $retrier, $makeDue) {
        $with(function ($table) use ($insert, $retrier, $makeDue) {
            $id = $insert($table);
            $service = $retrier();
            $service->queue($id);
            $makeDue($id);
            (new Logger())->updateLog(['status' => 'sent'], ['id' => $id]);
            $service->run();
            FsmtpTest::assertSame([], $service->sent, 'sends');
            FsmtpTest::assertSame([], $service->alerts, 'alerts');
        });
    });

    FsmtpTest::case('three failures in a row leave the other emails for a later run', function () use ($with, $insert, $retrier, $row, $makeDue, $near, $planned) {
        $with(function ($table, &$options) use ($insert, $retrier, $row, $makeDue, $near, $planned) {
            $service = $retrier();
            $ids = [];
            for ($i = 0; $i < 5; $i++) {
                $ids[] = $id = $insert($table);
                $service->queue($id);
                $makeDue($id);
            }
            $options['cron'] = ['version' => 2];
            $service->run();

            FsmtpTest::assertSame(array_slice($ids, 0, 3), $service->sent, 'tried emails');
            FsmtpTest::assertSame(0, $row($ids[4])['extra']['auto_retry']['tries'], 'tries of an email that was left');
            $near(time() + 300, $planned($options)[0], 'planned run');
        });
    });

    FsmtpTest::case('the failure alert waits for a queued email, and goes out at once for any other', function () use ($with, $insert) {
        $with(function ($table, &$options) use ($insert) {
            $handler = new SimulatorHandler();
            $queued = $insert($table);
            (new SchedulerHandler())->maybeSendNotification($queued, $handler, []);
            FsmtpTest::assertSame(1, $options['_fsmtp_last_notification_sent'], 'an alert went out for an email that waits');

            (new SchedulerHandler())->maybeSendNotification($insert($table, ['no_retry' => BaseHandler::REFUSED]), $handler, []);
            FsmtpTest::assert($options['_fsmtp_last_notification_sent'] > 1, 'no alert went out for an email that is not tried again');
        });
    });

    FsmtpTest::case('a real retry resends through the first sender and logs nothing new', function () use ($with, $insert, $row) {
        FsmtpTest::assertMailSimulationActive();
        $with(function ($table) use ($insert, $row) {
            global $wpdb;
            $id = $insert($table, ['first_from' => 'Suite Sender <a@example.test>'], ['from' => 'Suite Sender <b@example.test>']);
            $service = new class extends AutoRetry {
                public function sendNow($row)
                {
                    return $this->send($row);
                }
            };
            $paused = new ReflectionProperty(BaseHandler::class, 'loggingPaused');
            $paused->setAccessible(true);
            $during = null;
            $look = function () use (&$during, $paused) {
                $during = $paused->getValue();
            };
            add_action('phpmailer_init', $look);
            try {
                $result = $service->sendNow($row($id));
            } finally {
                remove_action('phpmailer_init', $look);
            }

            FsmtpTest::assertSame(true, $result['sent'], 'sent');
            FsmtpTest::assertSame('sent', $row($id)['status'], 'status');
            FsmtpTest::assertSame('Suite Sender <a@example.test>', $row($id)['from'], 'sender in the log');
            FsmtpTest::assertSame('1', (string) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`"), 'log rows');
            FsmtpTest::assertSame(true, $during, 'logging paused during the resend');
            FsmtpTest::assertSame(false, $paused->getValue(), 'logging paused after the resend');
        });
    });

    FsmtpTest::case('an error thrown while resending ends the retries, because the email may be out', function () use ($with, $insert, $row) {
        $with(function ($table) use ($insert, $row) {
            $service = new class extends AutoRetry {
                public function sendNow($row)
                {
                    return $this->send($row);
                }
            };
            $throw = function () {
                throw new \Error('suite: broken listener');
            };
            add_action('wp_mail_succeeded', $throw);
            try {
                $result = $service->sendNow($row($insert($table)));
            } finally {
                remove_action('wp_mail_succeeded', $throw);
            }
            FsmtpTest::assertSame(['sent' => false, 'via_fallback' => false, 'no_retry' => BaseHandler::MAYBE_ACCEPTED, 'error' => 'suite: broken listener'], $result, 'result');
        });
    });

    FsmtpTest::case('after a failed fallback the row keeps the first sender and a possible delivery', function () {
        $method = new ReflectionMethod(BaseHandler::class, 'extraAfterFailedFallback');
        $method->setAccessible(true);
        $after = function ($firstExtra) use ($method) {
            return unserialize($method->invoke(null, serialize(['provider' => 'smtp']), ['from' => 'Suite <a@example.test>', 'extra' => $firstExtra]));
        };
        FsmtpTest::assertSame(['provider' => 'smtp', 'first_from' => 'Suite <a@example.test>'], $after(['provider' => 'sendgrid', 'no_retry' => BaseHandler::REFUSED]), 'extra');
        FsmtpTest::assertSame(BaseHandler::MAYBE_ACCEPTED, $after(['no_retry' => BaseHandler::MAYBE_ACCEPTED])['no_retry'], 'a possible delivery was forgotten');
    });

    FsmtpTest::case('an API request that lost its answer may have been accepted, a failed connection was not', function () {
        $method = new ReflectionMethod(BaseHandler::class, 'isAnswerLost');
        $method->setAccessible(true);
        $lost = ['cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received', 'cURL error 52: Empty reply from server', 'cURL error 56: Recv failure: Connection reset by peer', 'cURL error 55: Send failure: Broken pipe'];
        $safe = ['cURL error 28: Connection timed out after 10001 milliseconds', 'cURL error 28: Resolving timed out after 5000 milliseconds', 'cURL error 6: Could not resolve host: api.example.test', 'cURL error 7: Failed to connect to api.example.test port 443', 'Unauthorized', 'Maximum sending rate exceeded.'];
        foreach ($lost as $message) {
            FsmtpTest::assertSame(true, $method->invoke(null, $message, 422), $message);
        }
        foreach ($safe as $message) {
            FsmtpTest::assertSame(false, $method->invoke(null, $message, 422), $message);
        }
        FsmtpTest::assertSame(true, $method->invoke(null, 'Gateway Timeout', 504), '504');
    });

    // What a refusal at each stage says about trying again. The handler and its connection are real, the server is tests/fixtures/fake-smtp.php.
    $stages = [
        'a refused login'                                       => ['auth', [], ['auth' => 'yes', 'username' => 'u', 'password' => 'p'], [], ''],
        'a busy server (421 greeting)'                          => ['greet', [], [], [], ''],
        'a recipient refused for good (550)'                    => ['rcpt', [], [], [], BaseHandler::REFUSED],
        'a recipient refused for now (450)'                     => ['custom', ['450 4.2.0 Greylisted, try again later', 'rcpt'], [], [], ''],
        'a message refused for good (554)'                      => ['data', [], [], [], BaseHandler::REFUSED],
        'a message refused for now (451)'                       => ['custom', ['451 4.3.0 Error: queue file write error', 'eod'], [], [], ''],
        'a connection that closes after the message, no answer' => ['custom', ['', 'eod', '1'], [], [], BaseHandler::MAYBE_ACCEPTED],
        'one of two recipients refused, the other delivered'    => ['busy', [], [], ['second@example.test'], BaseHandler::MAYBE_ACCEPTED],
    ];
    foreach ($stages as $label => $case) {
        FsmtpTest::case('SMTP, ' . $label . ': ' . ($case[4] ? 'not tried again (' . $case[4] . ')' : 'tried again'), function () use ($case) {
            list($mode, $custom, $settings, $bcc, $expected) = $case;
            global $phpmailer;
            require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
            $before = $phpmailer;
            $environment = array_merge((array) getenv(), ['FAKE_SMTP_REPLY' => base64_encode($custom[0] ?? ''), 'FAKE_SMTP_AT' => $custom[1] ?? '', 'FAKE_SMTP_CLOSE' => $custom[2] ?? '']);
            $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/fake-smtp.php', $mode], [1 => ['pipe', 'w']], $pipes, null, $environment);
            $phpmailer = new \PHPMailer\PHPMailer\PHPMailer(true);
            $phpmailer->setFrom('sender@example.test', 'Suite Sender');
            $phpmailer->addAddress('to@example.test');
            foreach ($bcc as $address) {
                $phpmailer->addBCC($address);
            }
            $phpmailer->Subject = 'auto retry suite';
            $phpmailer->Body = 'body';
            $failed = false;

            try {
                $handler = (new SmtpHandler())->setSettings(array_merge([
                    'provider' => 'smtp', 'key_store' => 'db', 'host' => '127.0.0.1', 'port' => (int) trim((string) fgets($pipes[1])), 'auth' => 'no', 'username' => '', 'password' => '',
                    'encryption' => 'none', 'auto_tls' => 'no', 'sender_email' => 'sender@example.test', 'sender_name' => '', 'force_from_name' => 'no', 'force_from_email' => 'no', 'return_path' => 'no',
                ], $settings))->setPhpMailer($phpmailer);
                // No log row, fallback or alert for these.
                BaseHandler::withoutLogging([$handler, 'send']);
            } catch (\PHPMailer\PHPMailer\Exception $e) {
                $failed = true;
            } finally {
                proc_terminate($process);
                fclose($pipes[1]);
                proc_close($process);
                $phpmailer = $before;
            }

            FsmtpTest::assertSame(true, $failed, 'the send failed');
            FsmtpTest::assertSame($expected, BaseHandler::lastNoRetryReason(), 'reason not to try again');
        });
    }
};
