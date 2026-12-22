<?php

namespace FluentMail\App\Services\Mailer\Providers\Smtp;

use FluentMail\App\Services\Mailer\BaseHandler;
use PHPMailer\PHPMailer\SMTP;

/**
 * PHPMailer's SMTP connection, keeping what the server said when a send fails.
 *
 * PHPMailer reports SMTP failures with its own fixed sentences, such as
 * "Could not authenticate.", and the server's reply is lost on the way: after
 * a failed login PHPMailer sends QUIT, whose reply replaces the one that
 * explained the failure, and PHP's connection warnings (TLS, DNS) are
 * replaced by "Failed to connect to server". This class notes them as they
 * happen so the SMTP handler can add the server's words to its message.
 * A refusal in a 554 greeting is noted the same way, at the QUIT that follows,
 * and so is a refused recipient, which PHPMailer moves past to the next one:
 * a server that closes the connection after too many errors gives its 421
 * there, and the commands that follow overwrite it.
 *
 * Only what the server sends, PHPMailer's own errors and PHP's connection
 * warnings are kept. What we send, the login included, goes out through
 * client_send(), which is not touched here.
 *
 * It also stops waiting for a server that does not answer. PHPMailer waits up
 * to 300 seconds for the connection and again for the greeting, long enough for
 * the page to time out before the fallback connection gets its turn. A server
 * that has greeted works, and may be slow for a reason, such as checking the
 * recipient with another server. It gets as long as PHPMailer gives it. A site
 * that needs longer before that sets PHPMailer's Timeout from phpmailer_init to
 * anything but 300, and both waits follow it.
 *
 * Installed with PHPMailer::setSMTPInstance(). It relies on connect(),
 * recipient(), data() and quit() (public), errorHandler() and get_lines()
 * (protected) and $Timelimit, the same in PHPMailer 6.9.1 and 7.2.0; if they
 * change, nothing is recorded and the message stays PHPMailer's own.
 */
class ServerReplies extends SMTP
{
    /**
     * PHPMailer's own Timeout. One with this value was not chosen by the site.
     */
    const PHPMAILER_TIMEOUT = 300;

    /**
     * Seconds to wait for the connection to open, the TLS handshake included.
     */
    const CONNECT_TIMEOUT = 15;

    /**
     * Seconds to wait for the server's greeting, and for its answer to QUIT. Many web servers give up on a page after 60.
     */
    const GREETING_TIMEOUT = 45;

    /**
     * Seconds the server left a command unanswered before the connection was given up, 0 when it did not.
     *
     * @var int
     */
    protected $unansweredFor = 0;

    /**
     * Whether the server of the last connection attempt sent its greeting.
     *
     * @var bool
     */
    protected $greeted = false;

    /**
     * How the message itself ended: '' when it was not handed over or was refused for now,
     * else one of BaseHandler's MAYBE_ACCEPTED and REFUSED.
     *
     * @var string
     */
    protected $messageOutcome = '';

    /**
     * How many recipients the server refused, for now (4xx) and for good (5xx).
     *
     * @var array{now: int, good: int}
     */
    protected $refusedRecipients = ['now' => 0, 'good' => 0];

    /**
     * PHPMailer's error and the server's last reply, noted at a refused recipient or before QUIT, last three.
     *
     * @var array<int, array{error: array, reply: string}>
     */
    protected $refusals = [];

    /**
     * PHP warnings since the last connection attempt, last five.
     *
     * @var string[]
     */
    protected $connectionWarnings = [];

    /**
     * Start a connection attempt with no warnings from an earlier one (another host, an earlier send).
     *
     * @param string $host
     * @param int    $port
     * @param int    $timeout
     * @param array  $options
     * @return bool
     */
    public function connect($host, $port = null, $timeout = 30, $options = [])
    {
        $this->connectionWarnings = [];
        $this->unansweredFor = 0;

        $timeout = (int) $timeout;

        // PHPMailer raises a max_execution_time shorter than its timeout; the shorter wait must not take that away.
        $maxExecutionTime = (int) ini_get('max_execution_time');
        if ($maxExecutionTime > 0 && $timeout > $maxExecutionTime && function_exists('set_time_limit')) {
            @set_time_limit($timeout);
        }

        $timelimit = $this->Timelimit;

        if (self::PHPMAILER_TIMEOUT === $timeout) {
            $timeout = static::CONNECT_TIMEOUT;
            $this->Timelimit = min($timelimit, static::GREETING_TIMEOUT);
        } else {
            $this->Timelimit = min($timelimit, max($timeout, static::GREETING_TIMEOUT));
        }

        $this->greeted = false;

        try {
            return $this->greeted = parent::connect($host, $port, $timeout, $options);
        } finally {
            $this->Timelimit = $timelimit;
        }
    }

    /**
     * Send the message, and note how that ended.
     *
     * @param string $msg_data
     * @return bool
     */
    public function data($msg_data)
    {
        $this->messageOutcome = BaseHandler::MAYBE_ACCEPTED;

        $accepted = parent::data($msg_data);
        $error = $this->getError();
        $code = (int) $error['smtp_code'];

        // Two things prove that the server did not take the message: it refused, or it never said that it is ready for it.
        if (!$accepted && ($code >= 400 || in_array($error['error'], ['DATA command failed', 'Called DATA without being connected'], true))) {
            $this->messageOutcome = $code >= 500 ? BaseHandler::REFUSED : '';
            // The recipients it took before did not get it either, and can later.
            $this->refusedRecipients['now']++;
        }

        return $accepted;
    }

    /**
     * Read a reply, and close the connection when none came in time.
     *
     * PHPMailer carries on after a missing reply: it tries HELO after EHLO, then
     * the login, then QUIT, and would wait the full time again for each.
     *
     * @return string
     */
    protected function get_lines()
    {
        $startedAt = time();
        $reply = parent::get_lines();

        if ('' === $reply && $this->Timelimit > 0 && time() - $startedAt >= $this->Timelimit) {
            $this->unansweredFor = (int) $this->Timelimit;
            $this->close();
        }

        return $reply;
    }

    /**
     * Note a recipient the server refused before the next command's reply replaces it.
     *
     * Only a refusal the server sent (4xx or 5xx) is noted: after a server hangs
     * up, PHPMailer still tries every remaining recipient, and those errors (an
     * empty reply, then "not connected") would push the server's closing reply
     * out of the list, or stand in for a refusal the server never sent.
     *
     * @param string $address
     * @param string $dsn
     * @return bool
     */
    public function recipient($address, $dsn = '')
    {
        $accepted = parent::recipient($address, $dsn);

        $code = (int) $this->getError()['smtp_code'];

        if (!$accepted && $code >= 400) {
            $this->noteState();
            $this->refusedRecipients[$code >= 500 ? 'good' : 'now']++;
        }

        return $accepted;
    }

    /**
     * Why a send that failed must not be tried again: '' when it can be, else
     * one of BaseHandler's MAYBE_ACCEPTED and REFUSED.
     *
     * A server can refuse some recipients and still deliver to the others. The
     * send then fails, and trying again would send those others a second copy.
     *
     * @return string
     */
    public function noRetryReason()
    {
        if ($this->messageOutcome) {
            return $this->messageOutcome;
        }

        return $this->refusedRecipients['good'] && !$this->refusedRecipients['now'] ? BaseHandler::REFUSED : '';
    }

    /**
     * Note PHPMailer's error and the server's reply before QUIT's own reply replaces them.
     *
     * @param bool $close_on_error
     * @return bool
     */
    public function quit($close_on_error = true)
    {
        $this->noteState();

        // An unanswered QUIT is not what failed the send, and nothing depends on its answer.
        $unansweredFor = $this->unansweredFor;
        $timelimit = $this->Timelimit;
        $this->Timelimit = min($timelimit, static::GREETING_TIMEOUT);
        $closed = parent::quit($close_on_error);
        $this->Timelimit = $timelimit;
        $this->unansweredFor = $unansweredFor;

        return $closed;
    }

    /**
     * Note a PHP warning PHPMailer catches, such as a TLS certificate failure while connecting.
     *
     * @param int    $errno
     * @param string $errmsg
     * @param string $errfile
     * @param int    $errline
     * @return void
     */
    protected function errorHandler($errno, $errmsg, $errfile = '', $errline = 0)
    {
        $this->connectionWarnings[] = (string) $errmsg;
        $this->connectionWarnings = array_slice($this->connectionWarnings, -5);

        parent::errorHandler($errno, $errmsg, $errfile, $errline);
    }

    /**
     * Note PHPMailer's error and the server's last reply.
     *
     * @return void
     */
    protected function noteState()
    {
        $this->refusals[] = ['error' => $this->getError(), 'reply' => (string) $this->getLastReply()];
        $this->refusals = array_slice($this->refusals, -3);
    }

    /**
     * Forget everything from earlier sends, PHPMailer's own last error and reply included.
     *
     * Not named reset(): that is PHPMailer's RSET command.
     *
     * @return void
     */
    public function clearRecorded()
    {
        $this->refusals = [];
        $this->connectionWarnings = [];
        $this->unansweredFor = 0;
        $this->messageOutcome = '';
        $this->refusedRecipients = ['now' => 0, 'good' => 0];
        $this->setError('');
        $this->last_reply = '';
    }

    /**
     * The failure message with the server's reason added, unless it already holds it.
     *
     * @param string   $message PHPMailer's message.
     * @param string[] $secrets Values that must not appear in a log or an alert (the login as sent, base64).
     * @return string
     */
    public function withReason($message, array $secrets = [])
    {
        list($code, $detail) = $this->failureReason();

        // A server that echoes its input could put the login, as sent, in its reply.
        foreach ($secrets as $secret) {
            if ('' !== (string) $secret && false !== strpos((string) $detail, (string) $secret)) {
                return $message;
            }
        }

        // A reply that is not valid UTF-8 is left out (stripping it raises a notice before WordPress 6.9).
        $detail = trim(preg_replace('/\s+/', ' ', (string) wp_check_invalid_utf8((string) $detail)));

        if ('' === $detail) {
            return $message;
        }

        // PHPMailer's own message already carries the detail for some replies (550, 553).
        if (false !== stripos(preg_replace('/\s+/', ' ', $message), $detail)) {
            return $message;
        }

        return trim($message . ' ' . trim($code . ' ' . $detail));
    }

    /**
     * What the admin can check after the last failure, or '' when it is not one we recognize.
     *
     * Read from PHPMailer's names for its commands, the reply code and the words
     * servers use. PHPMailer's own messages are translated, so they are not read.
     *
     * @param bool $usesLogin Whether the connection logs in.
     * @return string
     */
    public function hint($usesLogin)
    {
        if (BaseHandler::MAYBE_ACCEPTED === $this->messageOutcome) {
            if (array_sum($this->refusedRecipients) && !$this->unansweredFor) {
                return __('The server refused some of the recipients. The others got the email. Check the refused addresses, and send it again only to those.', 'fluent-smtp');
            }

            return __('The server got the message but did not confirm it, so the email may have been delivered. Ask the recipient before you send it again.', 'fluent-smtp');
        }

        if ($this->unansweredFor) {
            return $this->greeted
                ? __('The server stopped answering. It may be overloaded. Send again in a few minutes, and ask your email service if it keeps happening.', 'fluent-smtp')
                : __('The server accepted the connection but said nothing. The Encryption setting may not match the port: port 465 needs SSL, port 587 needs TLS.', 'fluent-smtp');
        }

        list($code, $detail, $failed) = $this->failureReason();
        $status = (int) $code;

        // "Connection failed." is PHPMailer's name for any PHP warning, a failed STARTTLS handshake included.
        if (in_array($failed, ['Failed to connect to server', 'Connection failed.'], true) || (!$status && '' === $failed && $this->connectionWarnings)) {
            $warnings = $detail . ' ' . implode(' ', $this->connectionWarnings);

            if (preg_match('/getaddrinfo|getaddresses|name or service not known|nodename/i', $warnings)) {
                return __('The SMTP Host was not found. Check it for typing mistakes.', 'fluent-smtp');
            }

            if (preg_match('/SSL operation failed|enable crypto|certificate|handshake/i', $warnings)) {
                return __('The encrypted connection could not be set up. Port 465 needs SSL and port 587 needs TLS. If they match, check that the SMTP Host is the name on the server\'s certificate.', 'fluent-smtp');
            }

            // A connection that broke later says nothing about the host or the port.
            return $this->greeted ? '' : __('The server could not be reached. Check the SMTP Host and SMTP Port. If they are correct, your hosting company may be blocking the port. Ask them, or use an email service that connects through an API.', 'fluent-smtp');
        }

        if (0 === strpos($failed, 'Authentication is not allowed') || 'No supported authentication methods found' === $failed) {
            return __('The server offers no login on this connection. Set Encryption to TLS for port 587 or SSL for port 465. If the server needs no login, turn off Authentication.', 'fluent-smtp');
        }

        if ($status < 400) {
            return '';
        }

        if (538 === $status || ('STARTTLS command failed' !== $failed && preg_match('/STARTTLS|encryption required/i', $detail))) {
            return __('The server only accepts email over an encrypted connection. Set Encryption to TLS for port 587 or SSL for port 465.', 'fluent-smtp');
        }

        if ($status < 500) {
            return __('The server refused for now. This is often a sending limit or a temporary block. Send again later, and ask your email service if it keeps happening.', 'fluent-smtp');
        }

        if ('STARTTLS command failed' === $failed) {
            return __('The server does not offer TLS on this port. Port 587 needs TLS and port 465 needs SSL.', 'fluent-smtp');
        }

        if (preg_match('/^(AUTH|Username|Password|User & Password|OAuth TOKEN)\b/', $failed)) {
            return __('The server refused the login. Check the SMTP Username and SMTP Password. Many services need an app password or a separate SMTP password, and some need SMTP turned on for the account first.', 'fluent-smtp');
        }

        $relayRefused = (bool) preg_match('/\brelay/i', $detail);

        if (!$usesLogin && (530 === $status || $relayRefused)) {
            return __('The server needs a login. Turn on Authentication and enter your SMTP Username and SMTP Password.', 'fluent-smtp');
        }

        // Postfix refuses the sender at the recipient, and some services only after the message. With a login, a refused relay is a From address the account may not use.
        if ('MAIL FROM command failed' === $failed || $relayRefused || preg_match('/sender address|send ?as|address is not verified/i', $detail)) {
            return __('The server does not accept the From address. Use an address this account may send from, or verify its domain with your email service. "Force From Email" in the connection settings replaces addresses set by other plugins.', 'fluent-smtp');
        }

        if ('RCPT TO command failed' === $failed) {
            return __('The server refused the recipient. Check the address. On a trial account, some services only send to addresses you have verified.', 'fluent-smtp');
        }

        if (0 === strpos($failed, 'DATA')) {
            return 552 === $status
                ? __('The message is larger than the server accepts. Send smaller or fewer attachments.', 'fluent-smtp')
                : __('The server refused the message itself. The log of your email service usually shows why, for example spam filtering or a sending limit.', 'fluent-smtp');
        }

        return $this->greeted ? '' : __('The server refuses connections from this website. Check the SMTP Host, or ask your email service whether the IP address of your website is blocked.', 'fluent-smtp');
    }

    /**
     * The reason for the last failure, as [code, detail, what failed].
     *
     * The last one is PHPMailer's untranslated error, such as "MAIL FROM command
     * failed", or '' when it named none.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    protected function failureReason()
    {
        // What PHPMailer notes after this only says that the connection is closed.
        if ($this->unansweredFor) {
            /* translators: %d: number of seconds */
            return ['', sprintf(_n('The server did not reply within %d second.', 'The server did not reply within %d seconds.', $this->unansweredFor, 'fluent-smtp'), $this->unansweredFor), ''];
        }

        $error = $this->getError();

        // The latest refusal, still current: sender, message after DATA.
        if ('Failed to connect to server' !== $error['error'] && (int) $error['smtp_code'] >= 400) {
            return [trim($error['smtp_code'] . ' ' . $error['smtp_code_ex']), $error['detail'], (string) $error['error']];
        }

        // A refusal noted earlier: login and STARTTLS (before QUIT), a 554 greeting, a refused recipient, a closing 421.
        foreach (array_reverse($this->refusals) as $noted) {
            if ((int) $noted['error']['smtp_code'] >= 400) {
                return [trim($noted['error']['smtp_code'] . ' ' . $noted['error']['smtp_code_ex']), $noted['error']['detail'], (string) $noted['error']['error']];
            }
            if ('' === $noted['error']['error'] && $refusal = self::refusalIn($noted['reply'])) {
                return $refusal;
            }
        }

        // No server refusal: PHPMailer's detail (a STARTTLS certificate failure) or its own reason.
        $last = end($this->refusals);
        if ($last && ('' !== trim((string) $last['error']['detail']) || '' !== trim((string) $last['error']['error']))) {
            return ['', '' !== trim((string) $last['error']['detail']) ? $last['error']['detail'] : $last['error']['error'], (string) $last['error']['error']];
        }

        // The connection itself failed: refused, DNS, timed out.
        if ('Failed to connect to server' === $error['error'] && '' !== trim((string) $error['smtp_code_ex'])) {
            return ['', $error['smtp_code_ex'], $error['error']];
        }

        // A 421 greeting, which PHPMailer closes on without QUIT or an error.
        if ($refusal = self::refusalIn((string) $this->getLastReply())) {
            return $refusal;
        }

        // PHP's own warning from the last connection attempt: TLS on a plain port, an untrusted certificate on implicit SSL.
        return ['', $this->connectionWarnings ? $this->connectionWarnings[0] : '', ''];
    }

    /**
     * A server reply split the way PHPMailer splits one, when it is a refusal (4xx or 5xx).
     *
     * @param string $reply
     * @return array{0: string, 1: string, 2: string}|null [code with enhanced code, text, ''], or null.
     */
    protected static function refusalIn($reply)
    {
        if (!preg_match('/^([45]\d\d)[ -](?:(\d\.\d{1,3}\.\d{1,3}) )?/', $reply, $match)) {
            return null;
        }

        $codeEx = isset($match[2]) ? $match[2] : '';
        $text = preg_replace('/^' . $match[1] . '[ -]' . ('' !== $codeEx ? preg_quote($codeEx, '/') . ' ' : '') . '/m', '', $reply);

        return [trim($match[1] . ' ' . $codeEx), $text, ''];
    }
}
