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
 *
 * One cron event serves every waiting row. One event for each email would fill
 * the cron option, which every page load reads, whenever a service is down.
 */
class AutoRetry
{
    const EVENT = 'fluentsmtp_retry_failed_emails';

    /**
     * Seconds after the failure, then after each failed try. As many tries as entries.
     */
    const DELAYS = [2 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS];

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
     * @var Logger
     */
    protected $logger;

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
     * @param int $logId
     * @return bool False when it will not be tried again, so its alert must go out now.
     */
    public function queue($logId)
    {
        $delays = self::isOn() ? self::delays() : [];
        $row = $delays && $logId ? $this->logger->find((int) $logId) : null;

        if (!$row || $row['status'] !== Logger::STATUS_FAILED || !is_array($row['extra'])) {
            return false;
        }

        $extra = $row['extra'];

        if (!empty($extra['no_retry']) || !empty($extra['body_not_logged']) || isset($extra['auto_retry']) || !$this->hasAllAttachments($row)) {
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

        if (!$this->save($row, ['tries' => 0], $dueAt)) {
            return false;
        }

        $this->arm($dueAt);

        return true;
    }

    /**
     * Cron: make every try that is due, and plan the next run.
     *
     * Also run by the daily task, in case the event was lost.
     *
     * @return void
     */
    public function run()
    {
        // A simulated send would mark the email as sent.
        if ($this->isSimulating()) {
            return;
        }

        $startedAt = time();
        $failuresInRow = 0;
        $nextRun = 0;
        $lastId = 0;

        while ($waiting = $this->logger->waitingForRetry($lastId)) {
            foreach ($waiting as $id => $dueAt) {
                $lastId = $id;

                if ($dueAt <= time()) {
                    if ($failuresInRow >= self::PAUSE_AFTER_FAILURES) {
                        $this->arm(time() + 5 * MINUTE_IN_SECONDS);
                        return;
                    }

                    if (time() - $startedAt >= self::RUN_TIME) {
                        $this->arm(time() + MINUTE_IN_SECONDS);
                        return;
                    }

                    try {
                        $dueAt = $this->retry($id);
                    } catch (\Throwable $e) {
                        // One broken row must not keep the others waiting. It is picked up again as interrupted.
                        fluentMailDebugLog('Automatic retry failed - ' . $e->getMessage());
                        $dueAt = time() + self::INTERRUPTED_AFTER;
                    }

                    $failuresInRow = $dueAt ? $failuresInRow + 1 : 0;
                }

                if ($dueAt && (!$nextRun || $dueAt < $nextRun)) {
                    $nextRun = $dueAt;
                }
            }
        }

        if ($nextRun) {
            $this->arm($nextRun);
        }
    }

    /**
     * Make the due try of one email.
     *
     * @param int $id
     * @return int When its next try is due, 0 when there is none.
     */
    protected function retry($id)
    {
        $row = $this->logger->find($id);

        // Sent by hand, deleted, or taken by another run since the list was read.
        if (!$row || $row['status'] !== Logger::STATUS_FAILED || empty($row['extra']['retry_at']) || $row['extra']['retry_at'] > time()) {
            return 0;
        }

        $state = (array) Arr::get($row, 'extra.auto_retry', []);
        $delays = self::delays();
        $tries = (int) Arr::get($state, 'tries', 0);

        if (!empty($state['running'])) {
            return $this->giveUp($row, $state, __('The last automatic retry was interrupted, so FluentSMTP cannot tell if the email was sent. It will not try again.', 'fluent-smtp'));
        }

        if (!self::isOn() || $tries >= count($delays)) {
            return $this->giveUp($row, $state, __('Automatic retry was turned off before this email was sent.', 'fluent-smtp'));
        }

        if ($row['created_at'] < wp_date('Y-m-d H:i:s', time() - self::MAX_AGE)) {
            return $this->giveUp($row, $state, __('The automatic retries did not run in time, so this email was not tried again.', 'fluent-smtp'));
        }

        if (!$this->hasAllAttachments($row)) {
            return $this->giveUp($row, $state, __('FluentSMTP did not try again, because an attachment of this email is no longer on the server.', 'fluent-smtp'));
        }

        // Taking the row and noting the try is one step, so two runs at the same time cannot both send it.
        $state['tries'] = ++$tries;
        $state['running'] = 1;

        if (!$this->save($row, $state, time() + self::INTERRUPTED_AFTER)) {
            return time() + self::INTERRUPTED_AFTER;
        }

        $result = $this->send($row);
        unset($state['running']);

        if ($result['sent']) {
            $row = $this->logger->find($id);

            if ($row) {
                $this->logger->updateLog(['extra' => serialize($this->withState($row['extra'], $state))], ['id' => $id]);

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
        $alertNow = empty($state['alerted']);
        $state['alerted'] = 1;
        $dueAt = time() + $delays[$tries];

        if (!$this->save($row, $state, $dueAt)) {
            return time() + self::INTERRUPTED_AFTER;
        }

        if ($alertNow) {
            $this->alert($row, sprintf(
                /* translators: %d: number of tries */
                _n('The automatic retry failed too. FluentSMTP will try %d more time.', 'The automatic retry failed too. FluentSMTP will try %d more times.', $left, 'fluent-smtp'),
                $left
            ) . ' ' . $result['error']);
        }

        return $dueAt;
    }

    /**
     * Send the email the way a new one goes: its own connection first, then the fallback connection.
     *
     * @param array $row
     * @return array{sent: bool, via_fallback: bool, no_retry: string, error: string}
     */
    protected function send($row)
    {
        // After a failed fallback, the row holds the fallback connection's sender.
        $from = Arr::get($row, 'extra.first_from') ?: $row['from'];
        $senders = array_values(array_filter([$from, $this->fallbackSender($from)]));
        $result = ['sent' => false, 'via_fallback' => false, 'no_retry' => '', 'error' => ''];

        $noteError = function ($wpError) use (&$result) {
            $result['error'] = $wpError->get_error_message();
        };

        add_action('wp_mail_failed', $noteError, -PHP_INT_MAX);

        try {
            foreach ($senders as $index => $sender) {
                BaseHandler::forgetLastFailure();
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

                $result['no_retry'] = BaseHandler::lastNoRetryReason();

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

        $name = preg_match('/^(.*?)\s*<([^<>]+)>\s*$/', $from, $match) ? $match[1] : '';
        $handler = fluentMailGetProvider($match ? $match[2] : trim($from));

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
        $alertNow = empty($state['alerted']);
        unset($state['running']);
        $state['alerted'] = 1;

        if ($this->save($row, $state) && $alertNow) {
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
     * @return void
     */
    protected function alert($row, $message, $viaFallback = false)
    {
        $from = Arr::get($row, 'extra.first_from') ?: $row['from'];
        $handler = fluentMailGetProvider(preg_match('/<([^<>]+)>\s*$/', $from, $match) ? $match[1] : trim($from));

        if (!$handler) {
            return;
        }

        $row['response'] = serialize(['message' => trim($message)]);

        (new SchedulerHandler())->sendChannelNotifications($handler, $row, $viaFallback);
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
     * Whether every attachment can go out again. A retry must not send half an email.
     *
     * @param array $row
     * @return bool
     */
    protected function hasAllAttachments($row)
    {
        $attachments = is_serialized($row['attachments'])
            ? unserialize($row['attachments'], ['allowed_classes' => false])
            : $row['attachments'];

        foreach (Logger::describeAttachments($attachments, true) as $attachment) {
            if ($attachment['status'] !== 'ok') {
                return false;
            }
        }

        return true;
    }

    /**
     * Make sure a run is planned no later than this.
     *
     * @param int $timestamp
     * @return void
     */
    protected function arm($timestamp)
    {
        $planned = wp_next_scheduled(self::EVENT);

        if ($planned && $planned <= $timestamp) {
            return;
        }

        if ($planned) {
            wp_unschedule_event($planned, self::EVENT);
        }

        wp_schedule_single_event($timestamp, self::EVENT);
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
