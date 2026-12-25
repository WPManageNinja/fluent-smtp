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
            public $alertsGoOut = true;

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
                return $this->alertsGoOut;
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
            AutoRetry::FROM_OPTION          => 0,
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

    /** $with, on a site whose filter asks for these tries. */
    $withDelays = function (array $delays, $callback) use ($with) {
        $filter = function () use ($delays) {
            return $delays;
        };
        add_filter('fluentsmtp_auto_retry_delays', $filter);
        try {
            $with($callback);
        } finally {
            remove_filter('fluentsmtp_auto_retry_delays', $filter);
        }
    };

    FsmtpTest::case('a failed email is not queued while the setting is off', function () use ($with, $insert, $retrier, $row, $planned) {
        $with(function ($table, &$options) use ($insert, $retrier, $row, $planned) {
            $id = $insert($table);
            FsmtpTest::assertSame(false, $retrier()->queue($id), 'queued');
            FsmtpTest::assertSame(['provider' => 'sendgrid'], $row($id)['extra'], 'the row changed');
            FsmtpTest::assertSame([], $planned($options), 'planned runs');
        }, ['auto_retry' => 'no']);
    });

    FsmtpTest::case('a failed email waits five minutes, and one cron event serves them all', function () use ($with, $insert, $retrier, $row, $near, $planned) {
        $with(function ($table, &$options) use ($insert, $retrier, $row, $near, $planned) {
            $first = $insert($table);
            FsmtpTest::assertSame(true, $retrier()->queue($first), 'queued');
            FsmtpTest::assertSame(true, $retrier()->queue($insert($table)), 'second email queued');
            FsmtpTest::assertSame(false, $retrier()->queue($first), 'an email that waits was queued again');

            $near(time() + 300, $row($first)['extra']['retry_at'], 'due');
            $times = $planned($options);
            FsmtpTest::assertSame(1, count($times), 'number of cron events');
            $near(time() + 300, $times[0], 'planned run');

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
            $near(time() + 300, $times[0], 'planned run');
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

    FsmtpTest::case('one try is made, and its failure gives the alert', function () use ($with, $insert, $retrier, $row, $makeDue) {
        $with(function ($table) use ($insert, $retrier, $row, $makeDue) {
            $service = $retrier();
            $service->queue($id = $insert($table));
            $makeDue($id);
            $service->run();
            $service->run();
            FsmtpTest::assertSame([$id], $service->sent, 'tries');
            FsmtpTest::assertSame(false, isset($row($id)['extra']['retry_at']), 'the row still waits');
            FsmtpTest::assertSame(['The automatic retry failed too. suite: refused again'], $service->alerts, 'alerts');
        });
    });

    FsmtpTest::case('a filter can ask for three tries at growing gaps, with one alert after the first', function () use ($withDelays, $insert, $retrier, $row, $makeDue, $near, $planned) {
        $withDelays([120, 900, 3600], function ($table, &$options) use ($insert, $retrier, $row, $makeDue, $near, $planned) {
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
                // Never later than the check for a try that stopped in the middle.
                $near(time() + min($gap, AutoRetry::INTERRUPTED_AFTER), $planned($options)[0], 'planned run after try ' . ($index + 1));
            }

            $makeDue($id);
            $options['cron'] = ['version' => 2];
            $service->run();

            FsmtpTest::assertSame([$id, $id, $id], $service->sent, 'tries');
            FsmtpTest::assertSame(false, isset($row($id)['extra']['retry_at']), 'the row still waits');
            FsmtpTest::assertSame(3, $row($id)['extra']['auto_retry']['tries'], 'recorded tries');
            FsmtpTest::assertSame('sendgrid', $row($id)['extra']['provider'], 'the rest of extra');
            $near(time() + AutoRetry::INTERRUPTED_AFTER, $planned($options)[0], 'the run in case this one had stopped in the middle');
            FsmtpTest::assertSame(1, count($service->alerts), 'alerts');
            FsmtpTest::assert(strpos($service->alerts[0], '2 more times. suite: refused again') !== false, 'alert: ' . $service->alerts[0]);
        });
    });

    FsmtpTest::case('when a retry goes out, the other waiting emails of its sender follow in the same run', function () use ($with, $insert, $retrier, $row, $makeDue, $planned) {
        $with(function ($table, &$options) use ($insert, $retrier, $row, $makeDue, $planned) {
            $service = $retrier([['sent' => true], ['sent' => true], ['sent' => true]]);
            $queue = function ($columns = [], $extra = []) use ($service, $insert, $table) {
                $service->queue($id = $insert($table, $extra, $columns));
                return $id;
            };
            $due = $queue();
            $sameSender = $queue(['from' => 'A@example.test']);
            $otherSender = $queue(['from' => 'Shop <b@example.test>']);
            $afterFallback = $queue(['from' => 'Suite Sender <b@example.test>'], ['first_from' => 'Suite Sender <a@example.test>']);
            $beingSent = $insert($table, ['auto_retry' => ['tries' => 1, 'running' => 1], 'retry_at' => time() + 600]);
            $makeDue($due);
            $options['cron'] = ['version' => 2];
            $service->run();

            FsmtpTest::assertSame([$due, $sameSender, $afterFallback], $service->sent, 'sends');
            FsmtpTest::assertSame(0, $row($otherSender)['extra']['auto_retry']['tries'], 'tries of the other sender');
            FsmtpTest::assertSame([$row($otherSender)['extra']['retry_at']], $planned($options), 'planned run');
            FsmtpTest::assertSame(1, $row($beingSent)['extra']['auto_retry']['running'] ?? 0, 'the email that another run is sending');
            FsmtpTest::assertSame([], $service->alerts, 'alerts');
        });
    });

    FsmtpTest::case('when a retry fails, the other waiting emails keep their own time', function () use ($with, $insert, $retrier, $row, $makeDue) {
        $with(function ($table) use ($insert, $retrier, $row, $makeDue) {
            foreach ([[[]], [['sent' => true], []], [['sent' => true], ['no_retry' => BaseHandler::REFUSED], []]] as $results) {
                $service = $retrier($results);
                $ids = [];
                foreach (range(1, count($results) + 1) as $number) {
                    $service->queue($ids[] = $insert($table));
                }
                $makeDue($ids[0]);
                $service->run();
                FsmtpTest::assertSame(array_slice($ids, 0, -1), $service->sent, 'sends');
                FsmtpTest::assertSame(0, $row(end($ids))['extra']['auto_retry']['tries'], 'tries of the last email');
                (new Logger())->updateLog(['status' => 'sent'], ['id' => end($ids)]);
            }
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
            FsmtpTest::assertSame(['tries' => 1, 'files' => ''], $row($id)['extra']['auto_retry'], 'recorded state');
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
        'from five days ago, when cron did not run since' => [['auto_retry' => ['tries' => 0]], ['created_at' => wp_date('Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS)], [], 'did not run in time'],
        'from more than a day ago'       => [['auto_retry' => ['tries' => 0]], ['created_at' => wp_date('Y-m-d H:i:s', time() - 25 * HOUR_IN_SECONDS)], [], 'did not run in time'],
        'whose attachment is gone'       => [['auto_retry' => ['tries' => 0]], ['attachments' => serialize([[$missing, 'a.pdf', 'a.pdf', 'base64', 'application/pdf', false, 'attachment', 0]])], [], 'no longer on the server'],
        'after the setting was turned off' => [['auto_retry' => ['tries' => 0]], [], ['auto_retry' => 'no'], 'was turned off'],
    ];
    foreach ($stopped as $label => $case) {
        FsmtpTest::case('an email ' . $label . ' is not sent, and its alert goes out', function () use ($with, $insert, $retrier, $row, $case) {
            list($extra, $columns, $misc, $text) = $case;
            $with(function ($table, &$options) use ($insert, $retrier, $row, $extra, $columns, $text) {
                $id = $insert($table, array_merge($extra, ['retry_at' => time() - 1]), $columns);
                $options[AutoRetry::FROM_OPTION] = 1;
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

    FsmtpTest::case('three last tries that fail also leave the other emails for a later run, refused emails do not', function () use ($with, $insert, $retrier, $makeDue) {
        $oneTry = function () {
            return [60];
        };
        add_filter('fluentsmtp_auto_retry_delays', $oneTry);
        try {
            foreach (['' => 3, BaseHandler::REFUSED => 5] as $reason => $expected) {
                $with(function ($table) use ($insert, $retrier, $makeDue, $reason, $expected) {
                    $service = $retrier(array_fill(0, 5, ['no_retry' => $reason]));
                    for ($i = 0; $i < 5; $i++) {
                        $service->queue($id = $insert($table));
                        $makeDue($id);
                    }
                    $service->run();
                    FsmtpTest::assertSame($expected, count($service->sent), 'tries with reason "' . $reason . '"');
                });
            }
        } finally {
            remove_filter('fluentsmtp_auto_retry_delays', $oneTry);
        }
    });

    FsmtpTest::case('an alert that did not go out is sent after the next failure', function () use ($withDelays, $insert, $retrier, $makeDue) {
        $withDelays([120, 900, 3600], function ($table) use ($insert, $retrier, $makeDue) {
            $service = $retrier();
            $service->queue($id = $insert($table));
            $service->alertsGoOut = false;
            $makeDue($id);
            $service->run();
            $service->alertsGoOut = true;
            $makeDue($id);
            $service->run();
            $makeDue($id);
            $service->run();
            FsmtpTest::assertSame(2, count($service->alerts), 'alerts: one that was held back, one that went out');
        });
    });

    FsmtpTest::case('an email is not queued when its run cannot be planned, so its alert goes out', function () use ($with, $insert, $retrier, $row) {
        $with(function ($table) use ($insert, $retrier, $row) {
            add_filter('pre_schedule_event', '__return_false', PHP_INT_MAX);
            try {
                $id = $insert($table);
                FsmtpTest::assertSame(false, $retrier()->queue($id), 'queued');
                FsmtpTest::assertSame(false, isset($row($id)['extra']['retry_at']), 'the row waits');
            } finally {
                remove_filter('pre_schedule_event', '__return_false', PHP_INT_MAX);
            }
        });
    });

    FsmtpTest::case('a possible delivery that only the send knows of keeps the email out of the queue', function () use ($with, $insert, $retrier) {
        $with(function ($table) use ($insert, $retrier) {
            FsmtpTest::assertSame(false, $retrier()->queue($insert($table), ['extra' => serialize(['no_retry' => BaseHandler::MAYBE_ACCEPTED])]), 'queued');
        });
    });

    FsmtpTest::case('a run does not touch the log until an email was queued, then reads from there', function () use ($with, $insert, $retrier) {
        $with(function ($table, &$options) use ($insert, $retrier) {
            $queries = [];
            $note = function ($query) use (&$queries) {
                if (strpos($query, 'email_logs') !== false || strpos($query, 'retry_at') !== false) {
                    $queries[] = $query;
                }
                return $query;
            };
            add_filter('query', $note);
            try {
                $retrier()->run();
                FsmtpTest::assertSame([], $queries, 'queries before any email was queued');
            } finally {
                remove_filter('query', $note);
            }

            $id = $insert($table, [], ['id' => 5000]);
            $retrier()->queue($id);
            FsmtpTest::assertSame(5000 - AutoRetry::LOOK_BACK, $options[AutoRetry::FROM_OPTION], 'where the next run starts');
            $retrier()->queue($insert($table, [], ['id' => 5001]));
            FsmtpTest::assertSame(5000 - AutoRetry::LOOK_BACK, $options[AutoRetry::FROM_OPTION], 'a later email does not move it');
        });
    });

    FsmtpTest::case('only the daily task moves the start of the search up, and never past an email that waits or can still fail', function () use ($with, $insert, $retrier) {
        $with(function ($table, &$options) use ($insert, $retrier) {
            $options[AutoRetry::FROM_OPTION] = 1;
            $ago = function ($hours) {
                return get_date_from_gmt(gmdate('Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS));
            };
            // Another run is sending the first one at this moment.
            $id = $insert($table, ['auto_retry' => ['tries' => 1, 'running' => 1], 'retry_at' => time() + 600], ['id' => 1000, 'created_at' => $ago(3)]);
            $insert($table, [], ['id' => 5000, 'created_at' => $ago(2)]);
            // Its fallback connection has not answered yet, so it is not in the queue, while others were logged.
            $slow = $insert($table, [], ['id' => 5001]);
            $insert($table, [], ['id' => 9000]);

            $retrier()->run();
            FsmtpTest::assertSame(1, $options[AutoRetry::FROM_OPTION], 'after a normal run');
            $retrier()->run(true);
            FsmtpTest::assertSame(1000, $options[AutoRetry::FROM_OPTION], 'after a daily run while an email waits');

            (new Logger())->updateLog(['status' => 'sent'], ['id' => $id]);
            $retrier()->run(true);
            FsmtpTest::assertSame(5000, $options[AutoRetry::FROM_OPTION], 'after a daily run while none waits');

            $retrier()->queue($slow);
            FsmtpTest::assert($options[AutoRetry::FROM_OPTION] <= $slow, 'the slow one is searched for');
        });
    });

    FsmtpTest::case('a daily run that cannot read the log does not move the start of the search, and tries again', function () use ($with, $insert, $retrier, $planned, $near) {
        $with(function ($table, &$options) use ($insert, $retrier, $planned, $near) {
            global $wpdb;
            $options[AutoRetry::FROM_OPTION] = 1;
            $id = $insert($table, ['auto_retry' => ['tries' => 0], 'retry_at' => time() + 600], ['id' => 1000]);
            $insert($table, [], ['id' => 5000, 'created_at' => '2020-01-01 00:00:00']);
            $failures = 0;
            $fail = function ($query) use (&$failures) {
                if (!preg_match('/^\s*SELECT.*LIKE.*retry/is', $query)) {
                    return $query;
                }
                $failures++;
                return 'SELECT suite_no_such_column FROM (SELECT 1) t';
            };
            $wasSuppressed = $wpdb->suppress_errors(true);
            add_filter('query', $fail);
            try {
                $retrier()->run(true);
            } finally {
                remove_filter('query', $fail);
                $wpdb->suppress_errors($wasSuppressed);
            }
            FsmtpTest::assertSame(1, $failures, 'failed searches');
            FsmtpTest::assertSame(1, $options[AutoRetry::FROM_OPTION], 'where the next run starts');
            $near(time() + HOUR_IN_SECONDS, $planned($options)[0] ?? 0, 'next run');
            $retrier()->run(true);
            FsmtpTest::assertSame($id, $options[AutoRetry::FROM_OPTION], 'after a run that could read it');
        });
    });

    FsmtpTest::case('a try that another run has taken since the list was read still counts as waiting', function () use ($with, $insert) {
        $with(function ($table) use ($insert) {
            $service = new class extends AutoRetry {
                public function retryNow($id)
                {
                    return $this->retry($id);
                }
            };
            $dueAt = time() + 600;
            FsmtpTest::assertSame($dueAt, $service->retryNow($insert($table, ['auto_retry' => ['tries' => 1, 'running' => 1], 'retry_at' => $dueAt])), 'when it is due');
        });
    });

    FsmtpTest::case('a logged header with the word retry_at is not taken for a waiting email', function () use ($with, $insert) {
        $with(function ($table) use ($insert) {
            $insert($table, ['custom_headers' => [['key' => 'X-Job', 'value' => 'retry_at'], ['key' => 'X-Other', 'value' => 's:8:"retry_at";i:5;']]]);
            $waits = $insert($table, ['retry_at' => 123]);
            FsmtpTest::assertSame([$waits => 123], (new Logger())->waitingForRetry(0), 'waiting');
        });
    });

    FsmtpTest::case('a row that the web server wrote can be taken by cron with another number format in php.ini', function () use ($with, $insert, $retrier, $makeDue) {
        $with(function ($table) use ($insert, $retrier, $makeDue) {
            $service = $retrier([['sent' => true]]);
            $precision = ini_get('serialize_precision');
            try {
                ini_set('serialize_precision', '17');
                FsmtpTest::assertSame(true, $service->queue($id = $insert($table, ['send_time_ms' => 1234.6])), 'queued');
                ini_set('serialize_precision', '-1');
                $makeDue($id);
                $service->run();
            } finally {
                ini_set('serialize_precision', $precision);
            }
            FsmtpTest::assertSame([$id], $service->sent, 'sends');
        });
    });

    FsmtpTest::case('an email is not too old because a plugin writes dates in another calendar', function () use ($with, $insert, $retrier, $makeDue, $row) {
        $with(function ($table) use ($insert, $retrier, $makeDue, $row) {
            $calendar = function () {
                return '۱۴۰۵-۱۰-۰۱ ۱۲:۰۰:۰۰';
            };
            add_filter('wp_date', $calendar);
            try {
                $service = $retrier([['sent' => true]]);
                $service->queue($id = $insert($table));
                $format = new ReflectionMethod(Logger::class, 'formatResult');
                $format->setAccessible(true);
                $nextRetry = function ($id) use ($format, $table) {
                    global $wpdb;
                    return $format->invoke(new Logger(), [$wpdb->get_row($wpdb->prepare("SELECT * FROM `{$table}` WHERE id = %d", $id), ARRAY_A)])[0]['next_retry'];
                };
                $shown = $nextRetry($id);
                FsmtpTest::assertSame(1, preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $shown), 'shown time: ' . $shown);
                $running = $insert($table, ['auto_retry' => ['tries' => 1, 'running' => 1], 'retry_at' => time() + 600]);
                FsmtpTest::assertSame('', $nextRetry($running), 'shown time while a try is running');
                $makeDue($id);
                $service->run();
            } finally {
                remove_filter('wp_date', $calendar);
            }
            FsmtpTest::assertSame([$id], $service->sent, 'sends');
        });
    });

    FsmtpTest::case('an email that only the fallback connection refused for good is tried again', function () use ($with, $insert, $row) {
        $extraAfter = new ReflectionMethod(BaseHandler::class, 'extraAfterFailedFallback');
        $extraAfter->setAccessible(true);
        $noRetry = new ReflectionProperty(BaseHandler::class, 'lastNoRetry');
        $noRetry->setAccessible(true);

        foreach ([['', 'refused', ''], ['refused', 'refused', 'refused'], ['refused', '', ''], ['accepted', 'refused', 'accepted'], ['', 'accepted', 'accepted']] as $case) {
            list($first, $second, $expected) = $case;
            $label = 'first "' . $first . '", fallback "' . $second . '"';

            $extra = maybe_unserialize($extraAfter->invoke(null, serialize(array_filter(['no_retry' => $second])), ['from' => 'a@example.test', 'extra' => array_filter(['no_retry' => $first])]));
            FsmtpTest::assertSame($expected, $extra['no_retry'] ?? '', 'the first send: ' . $label);

            $with(function ($table) use ($insert, $row, $noRetry, $first, $second, $expected, $label) {
                $service = new class extends AutoRetry {
                    public function sendNow($row)
                    {
                        return $this->send($row);
                    }
                };
                $reasons = [$first, $second];
                $fail = function () use ($noRetry, &$reasons) {
                    $noRetry->setValue(null, array_shift($reasons));
                    do_action('wp_mail_failed', new WP_Error('wp_mail_failed', 'suite'));
                    return false;
                };
                add_filter('pre_wp_mail', $fail, PHP_INT_MAX);
                try {
                    $result = $service->sendNow($row($insert($table)));
                } finally {
                    remove_filter('pre_wp_mail', $fail, PHP_INT_MAX);
                }
                FsmtpTest::assertSame($expected, $result['no_retry'], 'a retry: ' . $label);
            }, ['fallback_connection' => 'b']);
        }
    });

    FsmtpTest::case('a listener that breaks the alert does not break the retries', function () use ($with, $insert, $row) {
        $with(function ($table, &$options) use ($insert, $row) {
            $options['_fluent_smtp_notify_settings'] = ['active_channel' => ['webhook'], 'webhook' => ['status' => 'yes', 'webhook_url' => 'https://93.184.216.34/webhook']];
            $service = new class extends AutoRetry {
                public function alertNow($row)
                {
                    return $this->alert($row, 'suite');
                }
            };
            $calls = 0;
            $throw = function () use (&$calls) {
                $calls++;
                throw new \Exception('suite: broken payload filter');
            };
            add_filter('fluentsmtp_webhook_payload', $throw);
            try {
                FsmtpTest::assertSame(false, $service->alertNow($row($insert($table))), 'the alert went out');
            } finally {
                remove_filter('fluentsmtp_webhook_payload', $throw);
            }
            FsmtpTest::assertSame(1, $calls, 'calls of the filter');
        });
    });

    FsmtpTest::case('an attachment that was replaced since is not sent to the wrong customer', function () use ($with, $insert, $retrier, $makeDue) {
        $path = get_temp_dir() . FsmtpTest::uniq('suite-invoice') . '.txt';
        try {
            foreach (['invoice of customer A' => 1, 'invoice of customer B' => 0] as $laterContent => $sends) {
                file_put_contents($path, 'invoice of customer A');
                $with(function ($table) use ($insert, $retrier, $makeDue, $path, $laterContent, $sends) {
                    $id = $insert($table, [], ['attachments' => serialize([[$path, 'invoice.txt', 'invoice.txt', 'base64', 'text/plain', false, 'attachment', 0]])]);
                    $service = $retrier([['sent' => true]]);
                    FsmtpTest::assertSame(true, $service->queue($id), 'queued');
                    file_put_contents($path, $laterContent);
                    $makeDue($id);
                    $service->run();
                    FsmtpTest::assertSame($sends, count($service->sent), 'sends with "' . $laterContent . '" in the file');
                    FsmtpTest::assertSame(1 - $sends, count($service->alerts), 'alerts');
                });
            }
        } finally {
            @unlink($path);
        }
    });

    FsmtpTest::case('a retry by hand ends the automatic ones, and waits when one of them is sending', function () use ($with, $insert, $retrier, $row) {
        FsmtpTest::assertMailSimulationActive();
        $with(function ($table) use ($insert, $retrier, $row) {
            $id = $insert($table);
            $retrier()->queue($id);
            $during = null;
            $look = function () use (&$during, $row, $id) {
                $during = $row($id)['extra'];
            };
            // Stopped without an error, as a plugin can.
            add_filter('pre_wp_mail', $stop = function () use ($look) {
                $look();
                return false;
            }, PHP_INT_MAX);
            try {
                $email = (new Logger())->resendEmailFromLog($id, 'retry');
            } finally {
                remove_filter('pre_wp_mail', $stop, PHP_INT_MAX);
            }
            FsmtpTest::assertSame(false, isset($during['retry_at']), 'the row still waited while the email was sent by hand');
            FsmtpTest::assertSame(false, $email['resend_succeeded'], 'succeeded');
            FsmtpTest::assertSame('failed', $row($id)['status'], 'status after a retry that sent nothing');

            $state = ['auto_retry' => ['tries' => 1, 'running' => 1], 'retry_at' => time() + 600];
            $sending = $insert($table, $state);
            $refused = '';
            try {
                (new Logger())->resendEmailFromLog($sending, 'check_realtime');
            } catch (\Exception $e) {
                $refused = $e->getCode();
            }
            FsmtpTest::assertSame(409, $refused, 'a retry by hand while the automatic one is sending');
            FsmtpTest::assertSame('failed', $row($sending)['status'], 'status');

            // An automatic retry that never came back does not block it.
            $interrupted = $insert($table, array_merge($state, ['retry_at' => time() - 1]));
            (new Logger())->resendEmailFromLog($interrupted, 'retry');
            FsmtpTest::assertSame('sent', $row($interrupted)['status'], 'status after an interrupted automatic retry');
        });
    });

    FsmtpTest::case('an attachment that changes while the first connection fails does not go out through the fallback', function () use ($with, $insert, $retrier, $row) {
        $path = get_temp_dir() . FsmtpTest::uniq('suite-invoice') . '.txt';
        file_put_contents($path, 'invoice of customer A');
        try {
            $with(function ($table) use ($insert, $retrier, $row, $path) {
                $id = $insert($table, [], ['attachments' => serialize([[$path, 'invoice.txt', 'invoice.txt', 'base64', 'text/plain', false, 'attachment', 0]])]);
                FsmtpTest::assertSame(true, $retrier()->queue($id), 'queued');
                $service = new class extends AutoRetry {
                    public function sendNow($row)
                    {
                        return $this->send($row);
                    }
                };
                foreach (['invoice of customer A' => 2, 'invoice of customer B' => 1] as $laterContent => $expected) {
                    $sends = 0;
                    $fail = function () use (&$sends, $path, $laterContent) {
                        $sends++;
                        file_put_contents($path, $laterContent);
                        return false;
                    };
                    add_filter('pre_wp_mail', $fail, PHP_INT_MAX);
                    try {
                        $result = $service->sendNow($row($id));
                    } finally {
                        remove_filter('pre_wp_mail', $fail, PHP_INT_MAX);
                    }
                    FsmtpTest::assertSame($expected, $sends, 'connections tried with "' . $laterContent . '" in the file');
                    FsmtpTest::assertSame(false, $result['sent'], 'sent');
                }
            }, ['fallback_connection' => 'b']);
        } finally {
            @unlink($path);
        }
    });

    FsmtpTest::case('an email that a listener sends does not hide a possible delivery', function () use ($with, $insert, $row) {
        $with(function ($table) use ($insert, $row) {
            $service = new class extends AutoRetry {
                public $senders = 0;

                public function sendNow($row)
                {
                    return $this->send($row);
                }
            };
            $noRetry = new ReflectionProperty(BaseHandler::class, 'lastNoRetry');
            $noRetry->setAccessible(true);
            $fail = function () use ($noRetry, $service) {
                $service->senders++;
                // Another email fails first, sent by a wp_mail filter.
                $noRetry->setValue(null, '');
                do_action('wp_mail_failed', new WP_Error('wp_mail_failed', 'suite: the other email'));
                $noRetry->setValue(null, BaseHandler::MAYBE_ACCEPTED);
                do_action('wp_mail_failed', new WP_Error('wp_mail_failed', 'suite: no answer'));
                return false;
            };
            // What a successful email of another plugin does to the last result.
            $listener = function () {
                BaseHandler::forgetLastFailure();
            };
            add_filter('pre_wp_mail', $fail, PHP_INT_MAX);
            add_action('wp_mail_failed', $listener);
            try {
                $result = $service->sendNow($row($insert($table)));
            } finally {
                remove_filter('pre_wp_mail', $fail, PHP_INT_MAX);
                remove_action('wp_mail_failed', $listener);
            }
            FsmtpTest::assertSame(1, $service->senders, 'the fallback connection was tried too');
            FsmtpTest::assertSame(['sent' => false, 'via_fallback' => false, 'no_retry' => BaseHandler::MAYBE_ACCEPTED, 'error' => 'suite: no answer'], $result, 'result');
        }, ['fallback_connection' => 'b']);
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

        // The codes and data the providers give instead of WordPress's own message.
        $codes = [
            'a success without the message ID'      => [true, 'Mailgun API Error', 200, null],
            'toSend, connection reset'              => [true, 'cURL request failed', 'curl_56', null],
            'toSend, no connection in time'         => [false, 'Connection timed out after 10001 milliseconds', 'curl_28', null],
            'toSend, host not found'                => [false, 'Could not resolve host: api.example.test', 'curl_6', null],
            'Amazon SES, connection reset'          => [true, 'SimpleEmailService::sendRawEmail(): 56 Failure when receiving data from the peer', 'ses_transport_error', ['curl' => true, 'code' => 56]],
            'Amazon SES, connection refused'        => [false, 'SimpleEmailService::sendRawEmail(): 7 refused', 'ses_transport_error', ['curl' => true, 'code' => 7]],
            'a certificate that is not trusted'     => [false, 'cURL error 60: SSL certificate problem: unable to get local issuer certificate', 'http_request_failed', null],
            'a server error with an answer'         => [false, 'Internal error', 500, null],
            'no cURL, closed before the answer'     => [true, 'Response could not be parsed', 'http_request_failed', null],
            'Gmail without cURL, half an answer'    => [true, 'Unable to read from stream', 0, null],
            'Gmail without cURL, broken answer'     => [true, 'An error was encountered while creating the response', 0, null],
        ];
        foreach ($codes as $label => $case) {
            FsmtpTest::assertSame($case[0], $method->invoke(null, $case[1], $case[2], $case[3]), $label);
        }
    });

    $gateway = [
        'Elastic Email'   => [\FluentMail\App\Services\Mailer\Providers\ElasticMail\Handler::class, ['provider' => 'elasticmail', 'api_key' => 'suite-key', 'mail_type' => 'transactional']],
        'Microsoft'       => [\FluentMail\App\Services\Mailer\Providers\Outlook\Handler::class, ['provider' => 'outlook', 'client_id' => 'suite', 'client_secret' => 'suite', 'access_token' => 'suite', 'refresh_token' => 'suite', 'expire_stamp' => time() + 3600]],
        'SendGrid'        => [\FluentMail\App\Services\Mailer\Providers\SendGrid\Handler::class, ['provider' => 'sendgrid', 'api_key' => 'suite-key']],
    ];
    foreach ($gateway as $label => $case) {
        FsmtpTest::case($label . ': a gateway timeout (504) may be a delivery, a refusal (401) is not', function () use ($case) {
            foreach ([504 => BaseHandler::MAYBE_ACCEPTED, 401 => ''] as $status => $expected) {
                FsmtpTest::interceptHttp(function () use ($status) {
                    return ['headers' => [], 'cookies' => [], 'response' => ['code' => $status, 'message' => 'suite'], 'body' => ''];
                });
                $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
                $mailer->setFrom('sender@example.test', 'Suite');
                $mailer->addAddress('to@example.test');
                $mailer->Subject = 'auto retry suite';
                $mailer->Body = 'body';
                $failed = false;
                try {
                    $handler = (new $case[0]())->setSettings(array_merge(['key_store' => 'db', 'sender_email' => 'sender@example.test', 'sender_name' => '', 'force_from_name' => 'no', 'force_from_email' => 'no', 'return_path' => 'no'], $case[1]))->setPhpMailer($mailer);
                    BaseHandler::withoutLogging([$handler, 'send']);
                } catch (\PHPMailer\PHPMailer\Exception $e) {
                    $failed = true;
                } finally {
                    $requests = FsmtpTest::httpRequests();
                    FsmtpTest::interceptHttp();
                }
                FsmtpTest::assertSame(1, count($requests), 'requests');
                FsmtpTest::assertSame(true, $failed, 'the send failed');
                FsmtpTest::assertSame($expected, BaseHandler::lastNoRetryReason(), 'after HTTP ' . $status);
            }
        });
    }

    FsmtpTest::case('an email that an automatic retry sent is not sent again from a page that still shows it as failed', function () use ($with, $insert, $row) {
        FsmtpTest::assertMailSimulationActive();
        $with(function ($table) use ($insert, $row) {
            $sent = $insert($table, [], ['status' => 'sent']);
            $response = FsmtpTest::ajax('POST', '/logs/retry', ['id' => $sent, 'type' => 'retry']);
            FsmtpTest::assertSame(409, $response['status'], 'answer to a single retry: ' . FsmtpTest::ajaxMessage($response));
            FsmtpTest::assertSame(0, (int) $row($sent)['retries'], 'retries');

            // The second one is sent while the first one of the list goes out. The third was sent before, and is resent on purpose.
            list($first, $second) = [$insert($table), $insert($table)];
            $meanwhile = function ($args) use ($second) {
                (new Logger())->updateLog(['status' => 'sent'], ['id' => $second]);
                return $args;
            };
            add_filter('wp_mail', $meanwhile);
            try {
                FsmtpTest::ajax('POST', '/logs/retry-bulk', ['log_ids' => [$first, $second, $sent]]);
            } finally {
                remove_filter('wp_mail', $meanwhile);
            }
            FsmtpTest::assertSame([1, 0, 1], [(int) $row($first)['retries'], (int) $row($second)['retries'], (int) $row($sent)['retries']], 'retries of the list');

            // Sent after the page was loaded, before the list was sent.
            $response = FsmtpTest::ajax('POST', '/logs/retry-bulk', ['log_ids' => [$second, $sent], 'failed_ids' => [$second]]);
            FsmtpTest::assertSame([0, 2], [(int) $row($second)['retries'], (int) $row($sent)['retries']], 'retries of a list from an old page');
            FsmtpTest::assert(false !== strpos(FsmtpTest::ajaxMessage($response), '1 had been sent in the meantime'), 'message: ' . FsmtpTest::ajaxMessage($response));

            $response = FsmtpTest::ajax('POST', '/logs/retry-bulk', ['log_ids' => [$second], 'failed_ids' => [$second]]);
            FsmtpTest::assertSame('1 had been sent in the meantime, and did not go out again.', FsmtpTest::ajaxMessage($response), 'message when nothing was sent');
        });
    });

    FsmtpTest::case('a retry by hand that a plugin stopped tells the page that no automatic one follows', function () use ($with, $insert) {
        $with(function ($table) use ($insert) {
            add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
            try {
                $response = FsmtpTest::ajax('POST', '/logs/retry', ['id' => $insert($table), 'type' => 'retry']);
            } finally {
                remove_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
            }
            FsmtpTest::assertSame(400, $response['status'], 'status');
            FsmtpTest::assert(false !== strpos(wp_json_encode($response), 'next_retry'), 'answer: ' . wp_json_encode($response));
        });
    });

    FsmtpTest::case('PHP mail() that sends to each recipient on its own may have reached some of them', function () {
        foreach ([[false, 2, ''], [true, 1, ''], [true, 2, BaseHandler::MAYBE_ACCEPTED]] as $case) {
            $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mailer->setFrom('sender@example.test', 'Suite');
            foreach (range(1, $case[1]) as $number) {
                $mailer->addAddress('to' . $number . '@example.test');
            }
            $mailer->SingleTo = $case[0];
            $handler = (new \FluentMail\App\Services\Mailer\Providers\DefaultMail\Handler())->setSettings(['provider' => 'default', 'sender_email' => 'sender@example.test'])->setPhpMailer($mailer);
            $fail = new ReflectionMethod($handler, 'handleFailure');
            $fail->setAccessible(true);
            try {
                BaseHandler::withoutLogging(function () use ($fail, $handler) {
                    $fail->invoke($handler, new Exception('Could not instantiate mail function.'));
                });
            } catch (\PHPMailer\PHPMailer\Exception $e) {
                // How a handler reports a failed send.
            }
            FsmtpTest::assertSame($case[2], BaseHandler::lastNoRetryReason(), 'SingleTo ' . var_export($case[0], true) . ', recipients ' . $case[1]);
        }
    });

    FsmtpTest::case('a list of retries counts the emails that a plugin stopped', function () use ($with, $insert) {
        $with(function ($table) use ($insert) {
            add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
            try {
                $response = FsmtpTest::ajax('POST', '/logs/retry-bulk', ['log_ids' => [$insert($table), $insert($table)]]);
            } finally {
                remove_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
            }
            FsmtpTest::assert(strpos(FsmtpTest::ajaxMessage($response), '2 of them failed') !== false, 'message: ' . FsmtpTest::ajaxMessage($response));
        });
    });

    // What a refusal at each stage says about trying again. The handler and its connection are real, the server is tests/fixtures/fake-smtp.php.
    $stages = [
        'a refused login'                                       => ['auth', [], ['auth' => 'yes', 'username' => 'u', 'password' => 'p'], [], ''],
        'a busy server (421 greeting)'                          => ['greet', [], [], [], ''],
        'a recipient refused for good (550)'                    => ['rcpt', [], [], [], BaseHandler::REFUSED],
        'a recipient refused for now (450)'                     => ['custom', ['450 4.2.0 Greylisted, try again later', 'rcpt'], [], [], ''],
        'a message refused for good (554)'                      => ['data', [], [], [], BaseHandler::REFUSED],
        'a message refused for now (451)'                       => ['custom', ['451 4.3.0 Error: queue file write error', 'eod'], [], [], ''],
        'one recipient refused for good, then the message for now' => ['custom', ['451 4.3.0 Error: queue file write error', 'eod'], [], ['refused@example.test'], ''],
        'a connection that closes before it takes the message'   => ['custom', ['', 'data', '1'], [], [], ''],
        'one recipient refused for good, then closes before the message' => ['custom', ['', 'data', '1'], [], ['refused@example.test'], ''],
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
