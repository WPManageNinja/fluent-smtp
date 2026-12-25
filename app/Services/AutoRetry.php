<?php

namespace FluentMail\App\Services;

use FluentMail\App\Hooks\Handlers\BulkSendSessionHandler;
use FluentMail\App\Hooks\Handlers\SchedulerHandler;
use FluentMail\App\Models\Logger;
use FluentMail\App\Services\Mailer\BaseHandler;
use FluentMail\Includes\Support\Arr;

/**
 * Tries a failed email again later, from its row in the email log.
 *
 * An email is only tried again when the service is known not to have accepted
 * it, so nobody receives it twice. When that cannot be told (a lost reply, an
 * interrupted retry), the email stays failed and the alert goes out.
 *
 * The state is kept in the row's `extra`:
 * - `retry_at`   when the next try is due. Only present while the row waits.
 * - `auto_retry` tries: how many were made. alerted: the failure alert went out.
 *                running: a try was started and has not reported back.
 *                files: what was in the attachments, see Logger::hashAttachments().
 *
 * A retry by hand takes the row over and ends the automatic ones, see
 * Logger::resendEmailFromLog().
 *
 * One cron event serves every waiting row. One event for each email would fill
 * the cron option, which every page load reads, whenever a service is down.
 *
 * The first due email shows whether the service works again. When it goes out,
 * the others from its sender go out in the same run. When it fails, they keep
 * their own time, so a service that is still down does not use up their try.
 */
class AutoRetry
{
    const EVENT = 'fluentsmtp_retry_failed_emails';

    /**
     * Seconds after the failure, then after each failed try. As many tries as entries:
     * one by default, and the fluentsmtp_auto_retry_delays filter can add more.
     */
    const DELAYS = [5 * MINUTE_IN_SECONDS];

    /**
     * An email older than this is not sent any more, for example when cron did not run for days.
     */
    const MAX_AGE = DAY_IN_SECONDS;

    /**
     * Seconds after which a try that has not reported back counts as interrupted.
     * Longer than a server may take to accept a message, for two connections.
     */
    const INTERRUPTED_AFTER = 15 * MINUTE_IN_SECONDS;

    /**
     * Seconds one run may start new tries for.
     */
    const RUN_TIME = 40;

    /**
     * After this many failures in a row the service is probably down, so the rest waits.
     */
    const PAUSE_AFTER_FAILURES = 3;

    /**
     * The option that holds the ID to look for waiting rows from. 0 or missing when no email was ever queued.
     *
     * No index finds the waiting rows, and a log can hold every email of the last year. Only the
     * daily task moves it up: two runs at the same time could move it past a row that still waits.
     */
    const FROM_OPTION = '_fluentsmtp_retry_from';

    /**
     * Rows to look back from there, for emails that other requests queue at the same moment.
     */
    const LOOK_BACK = 100;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * Whether the last try failed in a way that can hit the next email too. Null when nothing was sent.
     *
     * @var bool|null
     */
    protected $serviceFailed = null;

    /**
     * Sender addresses whose last try in this run went out.
     *
     * @var array<string, bool>
     */
    protected $working = [];

    public function __construct()
    {
        $this->logger = new Logger();
    }

    public static function isOn()
    {
        return Arr::get(fluentMailGetSettings(), 'misc.auto_retry') === 'yes';
    }

    /**
     * Seconds to wait before each try.
     *
     * @return int[]
     */
    public static function delays()
    {
        /**
         * Filters when a failed email is tried again.
         *
         * @param int[] $delays Seconds after the failure, then after each failed try. As many tries as entries.
         */
        $delays = apply_filters('fluentsmtp_auto_retry_delays', self::DELAYS);

        // A minute is the least that cron can do.
        return array_map(function ($delay) {
            return max(MINUTE_IN_SECONDS, (int) $delay);
        }, array_values(array_filter((array) $delays, 'is_numeric')));
    }

    /**
     * Let a failed email wait for its first retry.
     *
     * @param int   $logId
     * @param array $logData What was logged. The row can miss it when the log could not be updated.
     * @return bool False when it will not be tried again, so its alert must go out now.
     */
    public function queue($logId, $logData = [])
    {
        $delays = self::isOn() ? self::delays() : [];
        $row = $delays && $logId ? $this->logger->find((int) $logId) : null;

        if (!$row || $row['status'] !== Logger::STATUS_FAILED || !is_array($row['extra'])) {
            return false;
        }

        $extra = $row['extra'];
        $logged = (array) maybe_unserialize(Arr::get($logData, 'extra'));

        if (!empty($logged['no_retry']) || !empty($extra['no_retry']) || !empty($extra['body_not_logged']) || isset($extra['auto_retry'])) {
            return false;
        }

        $files = $this->logger->hashAttachments($row['attachments']);

        if ($files === null) {
            return false;
        }

        /**
         * Filters whether a failed email is tried again automatically.
         *
         * FluentCRM's campaign emails are not: it lists its failed emails and
         * sends them again itself, so they could go out twice.
         *
         * @param bool  $shouldRetry
         * @param array $row The email's row in the log.
         */
        if (!apply_filters('fluentsmtp_should_auto_retry', !$this->isFluentCrmSending(), $row)) {
            return false;
        }

        $dueAt = time() + $delays[0];

        $state = ['tries' => 0, 'files' => $files];

        if (!$this->save($row, $state, $dueAt)) {
            return false;
        }

        $from = (int) get_option(self::FROM_OPTION);

        if (!$from || $row['id'] < $from) {
            update_option(self::FROM_OPTION, max(1, $row['id'] - self::LOOK_BACK), false);
        }

        // Last, so that a run which starts now finds the row. Without a run, the email would wait and its alert too.
        if (!$this->arm($dueAt)) {
            $this->logger->replaceExtra($row['id'], $this->withState($extra, $state, $dueAt), $extra);
            return false;
        }

        return true;
    }

    /**
     * Cron: make every try that is due, then those whose sender works again, and plan the next run.
     *
     * @param bool $isDaily The daily task also runs this, in case the event was lost. It moves FROM_OPTION up.
     * @return void
     */
    public function run($isDaily = false)
    {
        $from = (int) get_option(self::FROM_OPTION);

        if (!$from) {
            return;
        }

        // A simulated send would mark the email as sent.
        if ($this->isSimulating()) {
            if ($this->logger->waitingForRetry($from - 1, 1)) {
                $this->arm(time() + HOUR_IN_SECONDS);
            }
            return;
        }

        $startedAt = time();
        $failuresInRow = 0;
        $nextRun = 0;
        $firstWaiting = 0;
        // An email that is failing at this moment is not in the queue yet. After an hour it is, or never will be.
        $settledId = $isDaily ? $this->logger->newestIdBefore(time() - HOUR_IN_SECONDS) : 0;
        $lastId = $from - 1;
        $this->working = [];

        while ($waiting = $this->logger->waitingForRetry($lastId)) {
            foreach ($waiting as $id => $dueAt) {
                $lastId = $id;

                if (time() - $startedAt >= self::RUN_TIME) {
                    $this->arm(time() + MINUTE_IN_SECONDS);
                    return;
                }

                if ($dueAt <= time() || $this->working) {
                    if ($failuresInRow >= self::PAUSE_AFTER_FAILURES) {
                        $this->arm(time() + 5 * MINUTE_IN_SECONDS);
                        return;
                    }

                    // PHP can stop in the middle of a send, and this run's own event is used up.
                    $this->arm(time() + self::INTERRUPTED_AFTER);
                    $this->serviceFailed = null;

                    try {
                        $dueAt = $this->retry($id);
                    } catch (\Throwable $e) {
                        // One broken row must not keep the others waiting. It is picked up again as interrupted.
                        fluentMailDebugLog('Automatic retry failed - ' . $e->getMessage());
                        $dueAt = time() + self::INTERRUPTED_AFTER;
                    }

                    if ($this->serviceFailed !== null) {
                        $failuresInRow = $this->serviceFailed ? $failuresInRow + 1 : 0;
                    }
                }

                if ($dueAt && !$firstWaiting) {
                    $firstWaiting = $id;
                }

                if ($dueAt && (!$nextRun || $dueAt < $nextRun)) {
                    $nextRun = $dueAt;
                }
            }
        }

        // The log could not be read, so there is no telling what waits.
        if ($waiting === null) {
            $this->arm(min($nextRun ?: PHP_INT_MAX, time() + HOUR_IN_SECONDS));
            return;
        }

        if ($isDaily) {
            $isInUse = self::isOn() || $firstWaiting;
            update_option(self::FROM_OPTION, $isInUse ? max(1, $firstWaiting ? min($firstWaiting, $settledId) : $settledId) : 0, false);
        }

        if ($nextRun) {
            $this->arm($nextRun);
        }
    }

    /**
     * Try one email, if it is due or its sender works again.
     *
     * @param int $id
     * @return int When its next try is due, 0 when there is none.
     */
    protected function retry($id)
    {
        $row = $this->logger->find($id);

        // Sent by hand or deleted since the list was read.
        if (!$row || $row['status'] !== Logger::STATUS_FAILED || empty($row['extra']['retry_at'])) {
            return 0;
        }

        $state = (array) Arr::get($row, 'extra.auto_retry', []);
        $sender = strtolower($this->addressIn($this->firstFrom($row)));

        // Taken by another run, or not due yet.
        if ($row['extra']['retry_at'] > time() && (!empty($state['running']) || empty($this->working[$sender]))) {
            return (int) $row['extra']['retry_at'];
        }

        $delays = self::delays();
        $tries = (int) Arr::get($state, 'tries', 0);

        if (!empty($state['running'])) {
            return $this->giveUp($row, $state, __('The last automatic retry was interrupted, so FluentSMTP cannot tell if the email was sent. It will not try again.', 'fluent-smtp'));
        }

        if (!self::isOn() || $tries >= count($delays)) {
            return $this->giveUp($row, $state, __('Automatic retry was turned off before this email was sent.', 'fluent-smtp'));
        }

        if ($row['created_at'] < get_date_from_gmt(gmdate('Y-m-d H:i:s', time() - self::MAX_AGE))) {
            return $this->giveUp($row, $state, __('The automatic retries did not run in time, so this email was not tried again.', 'fluent-smtp'));
        }

        $files = $this->logger->hashAttachments($row['attachments']);

        if ($files === null || $files !== Arr::get($state, 'files', '')) {
            return $this->giveUp($row, $state, __('FluentSMTP did not try again, because an attachment of this email was changed or is no longer on the server.', 'fluent-smtp'));
        }

        // Taking the row and noting the try is one step, so two runs at the same time cannot both send it.
        $state['tries'] = ++$tries;
        $state['running'] = 1;

        if (!$this->save($row, $state, time() + self::INTERRUPTED_AFTER)) {
            return time() + self::INTERRUPTED_AFTER;
        }

        $result = $this->send($row);
        $this->serviceFailed = !$result['sent'] && $result['no_retry'] !== BaseHandler::REFUSED;

        // An email that was refused for good says nothing about the others.
        if ($result['sent']) {
            $this->working[$sender] = true;
        } elseif ($this->serviceFailed) {
            unset($this->working[$sender]);
        }

        unset($state['running']);

        if ($result['sent']) {
            $row = $this->logger->find($id);

            if ($row) {
                $extra = $this->withState($row['extra'], $state);

                // The first send can have ended at the fallback connection, and this one not.
                if ($handler = $this->handlerFor($row['from'])) {
                    $extra['provider'] = $handler->getSetting('provider');
                }

                $this->logger->updateLog(['extra' => serialize($extra)], ['id' => $id]);

                if ($result['via_fallback']) {
                    $this->alert($row, $result['error'], true);
                }
            }

            return 0;
        }

        $row = $this->logger->find($id);

        if (!$row || $row['status'] !== Logger::STATUS_FAILED) {
            return 0;
        }

        if ($result['no_retry'] === BaseHandler::MAYBE_ACCEPTED) {
            return $this->giveUp($row, $state, __('FluentSMTP will not try again, because the service may have accepted this email.', 'fluent-smtp'), $result['error']);
        }

        $left = count($delays) - $tries;

        if ($result['no_retry'] || !$left) {
            return $this->giveUp($row, $state, __('The automatic retry failed too.', 'fluent-smtp'), $result['error']);
        }

        // The alert waited for this. More waiting would hide a service that is really down.
        if (empty($state['alerted'])) {
            // One that did not go out, such as the second in a minute, is due again after the next try.
            $state['alerted'] = (int) $this->alert($row, sprintf(
                /* translators: %d: number of tries */
                _n('The automatic retry failed too. FluentSMTP will try %d more time.', 'The automatic retry failed too. FluentSMTP will try %d more times.', $left, 'fluent-smtp'),
                $left
            ) . ' ' . $result['error']);
        }

        $dueAt = time() + $delays[$tries];

        return $this->save($row, $state, $dueAt) ? $dueAt : time() + self::INTERRUPTED_AFTER;
    }

    /**
     * Send the email the way a new one goes: its own connection first, then the fallback connection.
     *
     * @param array $row
     * @return array{sent: bool, via_fallback: bool, no_retry: string, error: string}
     */
    protected function send($row)
    {
        $from = $this->firstFrom($row);
        $senders = array_values(array_filter([$from, $this->fallbackSender($from)]));
        $result = ['sent' => false, 'via_fallback' => false, 'no_retry' => '', 'error' => ''];

        // Runs before every other listener. One of those can send an email of its own, and its failure must not hide a possible delivery.
        $failure = null;
        $noteError = function ($wpError) use (&$failure) {
            $noRetry = BaseHandler::lastNoRetryReason();

            if (!$failure || $noRetry === BaseHandler::MAYBE_ACCEPTED) {
                $failure = ['error' => $wpError->get_error_message(), 'no_retry' => $noRetry];
            }
        };

        add_action('wp_mail_failed', $noteError, -PHP_INT_MAX);

        try {
            foreach ($senders as $index => $sender) {
                // The first connection can take a while to fail. The next try finds the changed file, and gives up.
                if ($index && $this->logger->hashAttachments($row['attachments']) !== Arr::get($row, 'extra.auto_retry.files', '')) {
                    break;
                }

                BaseHandler::forgetLastFailure();
                $failure = null;
                $email = $this->logger->resendEmailFromLog($row['id'], 'check_realtime', [], $sender);

                // No answer: the log could not be updated, so the outcome is not known.
                if (!$email) {
                    $result['no_retry'] = BaseHandler::MAYBE_ACCEPTED;
                    break;
                }

                if ($email['resend_succeeded']) {
                    $result['sent'] = true;
                    $result['via_fallback'] = $index > 0;
                    break;
                }

                $failure = $failure ?: ['no_retry' => ''];

                // Refused by the fallback connection only. The first one can still take it later.
                if ($index && $failure['no_retry'] === BaseHandler::REFUSED && $result['no_retry'] !== BaseHandler::REFUSED) {
                    $failure['no_retry'] = '';
                }

                $result = array_merge($result, $failure);

                if ($result['no_retry'] === BaseHandler::MAYBE_ACCEPTED) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            // wp_mail() reports a failed send without throwing. This came from elsewhere, perhaps after the email went out.
            $result['error'] = $e->getMessage();
            $result['no_retry'] = BaseHandler::MAYBE_ACCEPTED;
        } finally {
            remove_action('wp_mail_failed', $noteError, -PHP_INT_MAX);
        }

        return $result;
    }

    /**
     * The From for the fallback connection, with the name of the email's own From.
     *
     * @param string $from
     * @return string Empty when there is no fallback connection, or the email goes through it anyway.
     */
    protected function fallbackSender($from)
    {
        $settings = fluentMailGetSettings();
        $fallback = Arr::get($settings, 'connections.' . Arr::get($settings, 'misc.fallback_connection') . '.provider_settings.sender_email');

        $name = preg_match('/^(.*?)\s*<[^<>]+>\s*$/', $from, $match) ? $match[1] : '';
        $handler = $this->handlerFor($from);

        if (!$fallback || ($handler && strcasecmp((string) $handler->getSetting('sender_email'), $fallback) === 0)) {
            return '';
        }

        return $name !== '' ? $name . ' <' . $fallback . '>' : $fallback;
    }

    /**
     * Stop trying, and send the alert if it has not gone out yet.
     *
     * @param array  $row
     * @param array  $state
     * @param string $reason
     * @param string $error The last error, when it is not the logged one.
     * @return int Always 0: no next try.
     */
    protected function giveUp($row, $state, $reason, $error = '')
    {
        unset($state['running']);

        if ($this->save($row, $state) && empty($state['alerted'])) {
            $this->alert($row, $reason . ' ' . ($error ?: (string) Arr::get((array) $row['response'], 'message')));
        }

        return 0;
    }

    /**
     * Send the failure alert to the active channels.
     *
     * @param array  $row
     * @param string $message
     * @param bool   $viaFallback The email was delivered by the fallback connection.
     * @return bool False when it did not go out.
     */
    protected function alert($row, $message, $viaFallback = false)
    {
        $handler = $this->handlerFor($this->firstFrom($row));

        if (!$handler) {
            return false;
        }

        $row['response'] = serialize(['message' => trim($message)]);

        try {
            return (bool) (new SchedulerHandler())->sendChannelNotifications($handler, $row, $viaFallback);
        } catch (\Throwable $e) {
            // A broken listener must not stop the retries.
            fluentMailDebugLog('Alert about an automatic retry failed - ' . $e->getMessage());
            return false;
        }
    }

    /**
     * The connection an email with this From goes through.
     *
     * @param string $from
     * @return BaseHandler|false|null
     */
    protected function handlerFor($from)
    {
        return fluentMailGetProvider($this->addressIn($from));
    }

    protected function addressIn($from)
    {
        return preg_match('/<([^<>]+)>\s*$/', $from, $match) ? $match[1] : trim($from);
    }

    /**
     * The sender the email had at first. After a failed fallback, the row holds the fallback connection's sender.
     */
    protected function firstFrom($row)
    {
        return Arr::get($row, 'extra.first_from') ?: $row['from'];
    }

    /**
     * Save the retry state, unless the row changed since it was read.
     *
     * @param array $row
     * @param array $state
     * @param int   $dueAt 0 when the email no longer waits.
     * @return bool
     */
    protected function save($row, $state, $dueAt = 0)
    {
        return $this->logger->replaceExtra($row['id'], $row['extra'], $this->withState($row['extra'], $state, $dueAt));
    }

    protected function withState($extra, $state, $dueAt = 0)
    {
        $extra = (array) $extra;
        $extra['auto_retry'] = $state;
        unset($extra['retry_at']);

        if ($dueAt) {
            $extra['retry_at'] = $dueAt;
        }

        return $extra;
    }

    /**
     * Make sure a run is planned no later than this.
     *
     * @param int $timestamp
     * @return bool
     */
    protected function arm($timestamp)
    {
        // Another request can have run the event since this one read the options.
        wp_cache_delete('alloptions', 'options');

        $planned = wp_next_scheduled(self::EVENT);

        if ($planned && $planned <= $timestamp) {
            return true;
        }

        if ($planned) {
            wp_unschedule_event($planned, self::EVENT);
        }

        wp_schedule_single_event($timestamp, self::EVENT);

        return (bool) wp_next_scheduled(self::EVENT);
    }

    protected function isFluentCrmSending()
    {
        // FluentCRM adds this filter for as long as it works through its email queue.
        return BulkSendSessionHandler::isActive() || has_filter('fluentmail_will_log_email', 'fluentcrm_maybe_disable_fsmtp_log') !== false;
    }

    protected function isSimulating()
    {
        return (defined('FLUENTMAIL_SIMULATE_EMAILS') && FLUENTMAIL_SIMULATE_EMAILS)
            || Arr::get(fluentMailGetSettings(), 'misc.simulate_emails') === 'yes';
    }
}
