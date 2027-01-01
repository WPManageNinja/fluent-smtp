<?php

namespace FluentMail\App\Services\Mailer;

use Exception;
use InvalidArgumentException;
use FluentMail\App\Models\Logger;
use FluentMail\App\Models\Settings;
use FluentMail\App\Services\SecretMasker;
use FluentMail\Includes\Support\Arr;
use FluentMail\Includes\Core\Application;
use FluentMail\App\Services\Mailer\Manager;
use FluentMail\App\Services\Mailer\ValidatorTrait;

class BaseHandler
{
    /**
     * An img tag's quoted src="cid:...": 1 is the tag up to src, 2 the quote, 3 the cid.
     */
    const INLINE_IMAGE_SRC = '/(<img\b[^>]*?\s)src\s*=\s*(["\'])cid:([^"\']+)\2/i';

    use ValidatorTrait;

    protected $app = null;
    
    protected $params = [];

    protected $manager = null;
    
    protected $phpMailer = null;

    protected $settings = [];

    protected $attributes = [];

    protected $response = null;

    protected $existing_row_id = null;

    protected $is_fallback_attempt = false;

    protected $sendStartedAt = null;

    protected $sendDurationMs = null;

    /**
     * What the admin can check about the send that just failed. Set by a provider that can tell, before handleResponse().
     *
     * @var string
     */
    protected $hint = '';

    /**
     * The service may have accepted the email that failed: its answer was lost, or it took some of the recipients.
     */
    const MAYBE_ACCEPTED = 'accepted';

    /**
     * The service refused the email, and will refuse it again.
     */
    const REFUSED = 'refused';

    /**
     * Why the send that just failed must not be tried again, one of the two above. Set by a provider that can tell, before handleResponse().
     *
     * @var string
     */
    protected $noRetry = '';

    /**
     * The failure happened before anything was sent, so it is always safe to retry.
     *
     * @var bool
     */
    protected $retryable = false;

    /**
     * The same for the last send through any connection, '' when it succeeded or can be tried again.
     *
     * @var string
     */
    protected static $lastNoRetry = '';

    /**
     * Set while an email from the log is sent again. Its own row records the result.
     *
     * @var bool
     */
    protected static $loggingPaused = false;

    /**
     * The hint of the last send through any connection, '' when it succeeded or had none.
     *
     * @var string
     */
    protected static $lastHint = '';

    /**
     * What the admin can check about the last failed send, for the test screen and WP-CLI.
     *
     * wp_mail_failed carries only PHPMailer's exception, which has no place for it.
     *
     * @return string
     */
    public static function lastHint()
    {
        return self::$lastHint;
    }

    /**
     * Why the last failed send must not be tried again, '' when it can be.
     *
     * @return string
     */
    public static function lastNoRetryReason()
    {
        return self::$lastNoRetry;
    }

    /**
     * Forget the last failure, for a caller that asks about the send it makes next.
     *
     * @return void
     */
    public static function forgetLastFailure()
    {
        self::$lastHint = '';
        self::$lastNoRetry = '';
    }

    /**
     * Send without a new log row, alerts or the fallback connection.
     *
     * @param callable $send
     * @return mixed What the callback returns.
     */
    public static function withoutLogging(callable $send)
    {
        $wasPaused = self::$loggingPaused;
        self::$loggingPaused = true;

        try {
            return $send();
        } finally {
            self::$loggingPaused = $wasPaused;
        }
    }

    /**
     * Whether an API request ended without an answer after it was sent, so the
     * service may have accepted the email. A connection that was never made is
     * not one of these.
     *
     * @param string     $message
     * @param int|string $code An HTTP status, or a WP_Error code such as http_request_failed or curl_56.
     * @param mixed      $data The error's data. Amazon SES puts cURL's error number there.
     * @return bool
     */
    protected static function isAnswerLost($message, $code, $data = null)
    {
        $message = (string) $message;
        $status = is_numeric($code) ? (int) $code : 0;

        // A gateway that gave up on the service, or a success that came without the message ID.
        if (in_array($status, [502, 504, 520, 524], true) || ($status >= 200 && $status < 300)) {
            return true;
        }

        $curlError = 0;

        if (preg_match('/^curl_(\d+)$/', (string) $code, $match) || preg_match('/cURL error (\d+)/i', $message, $match)) {
            $curlError = (int) $match[1];
        } elseif (is_array($data) && !empty($data['curl'])) {
            $curlError = (int) Arr::get($data, 'code');
        }

        if ($curlError === 28) {
            // Any timeout. Only these say that there was no connection yet.
            return !preg_match('/(connection|resolving) timed out|connection timeout|failed to connect/i', $message);
        }

        if ($curlError) {
            // The errors from before the request goes out: URL, proxy, DNS, connection, TLS and its certificates.
            return !in_array($curlError, [1, 2, 3, 4, 5, 6, 7, 35, 51, 53, 54, 58, 59, 60, 66, 77, 80, 82, 83, 90, 91, 97, 98], true);
        }

        // Without cURL, WordPress uses fsockopen() and Google's library uses PHP streams.
        return (bool) preg_match('/could not be parsed|header\/body separator|while creating the response|unable to read from stream|timed out after .* bytes|fsocket timed out|empty reply|(recv|send) failure|SSL_(read|write)|transfer closed|HTTP\/2 stream|connection died/i', $message);
    }

    /**
     * Note a lost answer, for a provider that gives handleResponse() a code of its own.
     *
     * @param string     $message
     * @param int|string $code The code the service or the connection gave.
     * @return void
     */
    protected function noteLostAnswer($message, $code)
    {
        if (self::isAnswerLost($message, $code)) {
            $this->noRetry = self::MAYBE_ACCEPTED;
        }
    }

    /**
     * Note that the failure happened before the email was sent, so it can always be retried.
     *
     * @return void
     */
    protected function noteRetryable()
    {
        $this->retryable = true;
    }

    /**
     * Set once this plugin's SMTP provider has pointed the shared PHPMailer
     * instance at a relay, and cleared again at the start of the next send.
     *
     * The instance persists across sends now, so a PHP mail() send that follows
     * an SMTP one — a fallback, most of all — would otherwise inherit
     * Mailer='smtp' along with that relay's host and credentials. Only that
     * carry-over may be undone: a phpmailer_init listener selecting a transport
     * for the send in progress has to be honored, so the reset is not a blanket
     * one. @see Providers\DefaultMail\Handler::postSend()
     *
     * @var bool
     */
    protected static $smtpTransportClaimed = false;

    /**
     * Record that the SMTP provider has taken over the shared PHPMailer.
     *
     * @return void
     */
    public static function markSmtpTransportClaimed()
    {
        self::$smtpTransportClaimed = true;
    }

    /**
     * Forget any earlier claim, because the transport has just been reset.
     *
     * Called from the wp_mail() replacement alongside the isMail() reset, which
     * runs before phpmailer_init, so listeners get the final word again.
     *
     * @return void
     */
    public static function forgetSmtpTransportClaim()
    {
        self::$smtpTransportClaimed = false;
    }

    public function __construct(?Application $app = null, ?Manager $manager = null)
    {
        $this->app = $app ?: fluentMail();
        $this->manager = $manager ?: fluentMail(Manager::class);
    }

    public function setPhpMailer($phpMailer)
    {
        $this->phpMailer = $phpMailer;

        if(!$this->phpMailer->CharSet) {
            $this->phpMailer->CharSet = 'UTF-8';
        }

        return $this;
    }

    public function setSettings($settings)
    {

        $this->settings = $settings;

        return $this;
    }

    protected function preSend()
    {
        /*
         * Every provider calls this first, so it is the one point that marks
         * the start of a send for all of them. What lands in the log is the
         * span from here to the provider's answer: assembling the MIME message
         * and then the round trip itself - connection, the API call or SMTP
         * conversation, and the response. It is not the time until the mail
         * reaches an inbox; that part is out of our hands.
         */
        $this->sendStartedAt = microtime(true);

        $this->attributes = [];
        
        if ($this->isForced('from_name')) {
            $this->phpMailer->FromName = $this->getSetting('sender_name');
        }

        /*
         * A display name is plain text — an entity in it has no meaning and
         * simply shows up as "Tom &amp; Jerry" in the recipient's inbox. Names
         * arrive escaped whenever they came from the site title, which
         * WordPress stores that way, whether that was our own sender_name
         * setting or a theme filtering wp_mail_from_name with the raw option.
         * Normalize once here, where the handler takes ownership of the
         * message and before any provider or the log reads the name.
         */
        if ($this->phpMailer->FromName) {
            $this->phpMailer->FromName = wp_specialchars_decode($this->phpMailer->FromName, ENT_QUOTES);
        }

        if ($this->getSetting('return_path') == 'yes') {
            $this->phpMailer->Sender = $this->phpMailer->From;
        }

        $this->attributes = $this->setAttributes();

        return true;
    }

    protected function isForced($key)
    {
        return $this->getSetting("force_{$key}") == 'yes';
    }

    public function isForcedEmail()
    {
        return $this->getSetting("force_from_email") != 'no';
    }

    /**
     * Whether an address sends as itself through this connection: the
     * connection's own sender, or one of the additional senders mapped to it
     * (Amazon SES and toSend verify a whole domain, so one connection can send
     * as several addresses). Forcing the sender applies to every other address.
     *
     * @param string $email
     * @return bool
     */
    public function isOwnSender($email)
    {
        $senderEmail = (string)$this->getSetting('sender_email');

        if (!$email || !$senderEmail) {
            return false;
        }

        if (strcasecmp($email, $senderEmail) === 0) {
            return true;
        }

        $connection = (new Settings)->getConnection($email);

        return strcasecmp((string)Arr::get($connection, 'provider_settings.sender_email'), $senderEmail) === 0;
    }

    /**
     * The address this connection sends from.
     *
     * Forcing the sender email means: a From that is not one of this
     * connection's senders goes out as the connection's sender. A listed From
     * - the primary or an additional sender - is always kept, and with forcing
     * off so is any other From. The same answer feeds the provider request,
     * the log, and so a resend from the log.
     *
     * @return string
     */
    protected function getSenderEmail()
    {
        $fromEmail = $this->phpMailer ? $this->phpMailer->From : '';

        if ($fromEmail && ($this->isOwnSender($fromEmail) || $this->allowsAnyFrom())) {
            return $fromEmail;
        }

        return $this->getSetting('sender_email');
    }

    /**
     * The address this connection sends the given message from, without taking the message over.
     *
     * @param \PHPMailer\PHPMailer\PHPMailer $phpMailer
     * @return string
     */
    public function getSenderEmailFor($phpMailer)
    {
        $handler = clone $this;
        $handler->phpMailer = $phpMailer;

        return (string)$handler->getSenderEmail();
    }

    /**
     * Whether this connection may send any From address it is given.
     *
     * Only providers that offer the "force sender email" option (SMTP, SES,
     * toSend, PHP mail) can turn forcing off. Every other provider always sends
     * from its own sender, even when a stale `force_from_email = no` is left in
     * its settings from a provider it was switched from.
     *
     * @return bool
     */
    protected function allowsAnyFrom()
    {
        if ($this->isForcedEmail()) {
            return false;
        }

        $providers = (array)fluentMail(Manager::class)->getConfig('providers');
        $options = (array)Arr::get($providers, $this->getSetting('provider') . '.options', []);

        return array_key_exists('force_from_email', $options);
    }

    public function isActive()
    {
        return $this->getSetting('is_active') == 'yes';
    }

    protected function getDefaultParams()
    {
        $timeout = (int)ini_get('max_execution_time');

        return [
            'timeout'     => $timeout ?: 30,
            'httpversion' => '1.1',
            'blocking'    => true,
        ];
    }

    protected function setAttributes()
    {
        $from = $this->setFrom();
        
        $replyTos = $this->setRecipientsArray(array_values(
            $this->phpMailer->getReplyToAddresses()
        ));
        
        /*
         * Expose the bare MIME type only. PHPMailer's ContentType can carry
         * parameters — a charset, or the multipart boundary that WP 6.9+ folds
         * into the Content-Type value instead of emitting a separate header.
         * Every provider and the logger compare this against bare types such as
         * 'text/html' and 'multipart/alternative', so a parameterized value would
         * silently fall through to the plain-text branch.
         */
        $contentType = trim(strtok((string)$this->phpMailer->ContentType, ';'));
        
        $customHeaders = $this->setFormattedCustomHeaders();

        $recipients = [
            'to' => $this->setRecipientsArray($this->phpMailer->getToAddresses()),
            'cc' => $this->setRecipientsArray($this->phpMailer->getCcAddresses()),
            'bcc' => $this->setRecipientsArray($this->phpMailer->getBccAddresses())
        ];

        return array_merge($this->attributes, [
            'from' => $from,
            'to' => $recipients['to'],
            'subject' => $this->phpMailer->Subject,
            'message' => $this->phpMailer->Body,
            'alt_body' => $this->phpMailer->AltBody,
            'attachments' => $this->phpMailer->getAttachments(),
            'custom_headers' => $customHeaders,
            'headers' => [
                'reply-to' => $replyTos,
                'cc' => $recipients['cc'],
                'bcc' => $recipients['bcc'],
                'content-type' => $contentType
            ]
        ]);
    }

    /**
     * Split a comma-separated address list, keeping a comma that sits inside a
     * quoted display name: `"Jewel, Shah" <jewel@example.com>` is one mailbox.
     *
     * A quote only opens a quoted name at the start of an entry, so a stray
     * `"` (an inch mark, a comment) never joins two entries. A list without a
     * double quote, or with an unclosed quoted name, is split on every comma
     * exactly as wp_mail() does.
     *
     * @param string $list
     * @return array
     */
    public static function splitAddressList($list)
    {
        $list = (string)$list;

        if (strpos($list, '"') === false) {
            return explode(',', $list);
        }

        $parts = [];
        $current = '';
        $inQuote = false;
        $length = strlen($list);

        for ($i = 0; $i < $length; $i++) {
            $char = $list[$i];

            if ($inQuote) {
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $char . $list[++$i];
                    continue;
                }
                if ($char === '"') {
                    $inQuote = false;
                }
            } elseif ($char === '"' && trim($current) === '') {
                $inQuote = true;
            } elseif ($char === ',') {
                $parts[] = $current;
                $current = '';
                continue;
            }

            $current .= $char;
        }

        if ($inQuote) {
            return explode(',', $list);
        }

        $parts[] = $current;

        return $parts;
    }

    /**
     * Strip the quotes from a quoted display name that holds a comma:
     * `"Jewel, Shah"` → `Jewel, Shah`. PHPMailer quotes it again when it
     * writes the header.
     *
     * Any other name, quoted or not, is returned unchanged.
     *
     * @param string $name
     * @return string
     */
    public static function unquoteName($name)
    {
        $trimmed = trim((string)$name);

        if (!self::isQuotedString($trimmed) || strpos($trimmed, ',') === false) {
            return $name;
        }

        return preg_replace('/\\\\(.)/s', '$1', substr($trimmed, 1, -1));
    }

    /**
     * Build `name <email>`, quoting a name that holds a comma so a provider
     * that takes a comma-separated list reads it as one mailbox.
     *
     * A name without a comma, or one that is already quoted, is written
     * exactly as before.
     *
     * @param string $email
     * @param string $name
     * @return string
     */
    public static function formatAddress($email, $name = '')
    {
        $name = (string)$name;

        if ($name === '') {
            return $email;
        }

        if (strpos($name, ',') !== false && !self::isQuotedString(trim($name))) {
            $name = '"' . addcslashes($name, '"\\') . '"';
        }

        return $name . ' <' . $email . '>';
    }

    protected static function formatQuotedAddress($email, $name = '')
    {
        $name = (string)$name;

        if ($name === '') {
            return $email;
        }

        if (preg_match('/[^A-Za-z0-9!#$%&\'*+\/=?^_`{|}~ \x80-\xFF-]/', $name) && !self::isQuotedString(trim($name))) {
            $name = '"' . addcslashes($name, '"\\') . '"';
        }

        return $name . ' <' . $email . '>';
    }

    /**
     * Whether a value is one RFC 5322 quoted string: `"..."` with every inner
     * quote escaped.
     *
     * @param string $value
     * @return bool
     */
    private static function isQuotedString($value)
    {
        if (strlen($value) < 2 || $value[0] !== '"' || substr($value, -1) !== '"') {
            return false;
        }

        $inner = preg_replace('/\\\\./s', '', substr($value, 1, -1));

        return strpos($inner, '"') === false && substr($inner, -1) !== '\\';
    }

    /**
     * The `from` param for a provider that sends it as one `name <email>`
     * string. A sender name with a comma is quoted; any other From is the
     * logged `from` value, unchanged.
     *
     * @return string
     */
    protected function getFormattedFrom()
    {
        $name = (string)$this->getParam('sender_name');

        if (strpos($name, ',') === false) {
            return $this->getParam('from');
        }

        return self::formatAddress($this->getParam('sender_email'), $name);
    }

    protected function setFrom()
    {
        $name = $this->getSetting('sender_name');
        $email = $this->getSenderEmail();
        $overrideName = $this->getSetting('force_from_name');

        if ($name && ($overrideName == 'yes' || $this->phpMailer->FromName == 'WordPress')) {
            $this->attributes['sender_name'] = $name;
            $this->attributes['sender_email'] = $email;
            $from = $name . ' <' . $email . '>';
        } elseif ($this->phpMailer->FromName) {
            $this->attributes['sender_email'] = $email;
            $this->attributes['sender_name'] = $this->phpMailer->FromName;
            $from = $this->phpMailer->FromName . ' <' . $email . '>';
        } else {
            $from = $this->attributes['sender_email'] = $email;
        }

        return $from;
    }

    protected function setRecipientsArray($array)
    {
        $recipients = [];

        foreach ($array as $key => $recipient) {
            $recipient = array_filter($recipient);

            if (!$recipient) continue;
            
            $recipients[$key] = [
                'email' => array_shift($recipient)
            ];

            if ($recipient) {
                $recipients[$key]['name'] = array_shift($recipient);
            }
        }

        return $recipients;
    }

    protected function setFormattedCustomHeaders()
    {
        $headers = [];

        $customHeaders = $this->phpMailer->getCustomHeaders();

        foreach ($customHeaders as $key => $header) {
            if ($header[0] == 'Return-Path') {
                if ($this->getSetting('options.return_path') == 'no') {
                    if (!empty($header[1])) {
                        $this->phpMailer->Sender = $header[1];
                    }
                }
                unset($customHeaders[$key]);
            } else {
                $headers[] = [
                    'key' => $header[0],
                    'value' => $header[1]
                ];
            }
        }

        $this->phpMailer->clearCustomHeaders();

        foreach ($customHeaders as $customHeader) {
            $this->phpMailer->addCustomHeader($customHeader[0], $customHeader[1]);
        }

        return $headers;
    }

    /**
     * Repair List-Unsubscribe / List-Unsubscribe-Post headers in a raw MIME message.
     *
     * PHPMailer RFC-2047-encodes a custom header whose value is longer than it
     * can fit on one line. Our wp_mail() replacement leaves PHPMailer in mail()
     * mode, so that limit is MAIL_MAX_LINE_LENGTH (63) minus the encoded-word
     * overhead — only 47 characters. Every realistic unsubscribe URL is longer
     * than that and therefore ships encoded.
     *
     * Encoded-words are not valid inside structured headers such as
     * List-Unsubscribe, so Gmail ignores the header entirely when it arrives
     * encoded, silently breaking RFC 8058 one-click unsubscribe that Gmail and
     * Yahoo require from bulk senders.
     *
     * Providers that hand the fully built message to the API can repair the
     * headers here: unfold each target header, decode any encoded-words, and
     * re-emit it as a plain single line (re-folded at a URI boundary only if it
     * would otherwise exceed the RFC 5322 line limit).
     *
     * Any header we cannot rewrite safely is left exactly as PHPMailer built
     * it — a missing unsubscribe button is a far better outcome than a message
     * the provider rejects.
     *
     * @param string $rawMessage The message from PHPMailer::getSentMIMEMessage()
     * @return string
     */
    protected function normalizeListHeaders($rawMessage)
    {
        if (stripos($rawMessage, 'List-Unsubscribe') === false) {
            return $rawMessage;
        }

        // Work on the top-level header block only.
        $breakPos = strpos($rawMessage, "\r\n\r\n");

        if ($breakPos === false) {
            $breakPos = strpos($rawMessage, "\n\n");
        }

        if ($breakPos === false) {
            return $rawMessage;
        }

        $headerBlock = substr($rawMessage, 0, $breakPos);
        $rest = substr($rawMessage, $breakPos);

        $lineEnding = (strpos($headerBlock, "\r\n") !== false) ? "\r\n" : "\n";

        $fixedHeaderBlock = preg_replace_callback(
            '/^(List-Unsubscribe(?:-Post)?)[ \t]*:[ \t]*([^\r\n]*(?:\r?\n[ \t][^\r\n]*)*)/mi',
            function ($matches) use ($lineEnding) {
                $name = $matches[1];

                // Unfold continuation lines.
                $value = preg_replace('/\r?\n[ \t]+/', ' ', $matches[2]);

                // Decode RFC 2047 encoded-words if present.
                if (strpos($value, '=?') !== false) {
                    $decoded = false;

                    if (function_exists('iconv_mime_decode')) {
                        $decoded = @iconv_mime_decode(
                            $value,
                            ICONV_MIME_DECODE_CONTINUE_ON_ERROR,
                            'UTF-8'
                        );
                    }

                    if (($decoded === false || $decoded === null) && function_exists('mb_decode_mimeheader')) {
                        $decoded = mb_decode_mimeheader($value);
                    }

                    if ($decoded !== false && $decoded !== null && $decoded !== '') {
                        $value = $decoded;
                    }
                }

                $value = preg_replace('/[ \t]+/', ' ', trim($value));

                // Decoding is what makes an encoded-word unnecessary in the
                // first place, so it must produce a header that is legal
                // unencoded: printable US-ASCII, no control characters and no
                // line breaks. A percent-escaped URL always is. Anything else
                // (an IDN host, a unicode query value, a decode that went
                // wrong) has to stay encoded or we would emit raw 8-bit bytes
                // into the header block and risk the provider rejecting the
                // whole message.
                if (preg_match('/[^\x20-\x7E]/', $value)) {
                    return $matches[0];
                }

                $headerLine = $name . ': ' . $value;

                // RFC 5322 caps a line at 998 characters. Fold at the comma
                // between URIs, which is a legal fold point.
                if (strlen($headerLine) > 990) {
                    $headerLine = $name . ': ' . preg_replace(
                        '/>,\s*</',
                        '>,' . $lineEnding . ' <',
                        $value
                    );
                }

                // A single URI longer than the limit has no fold point, so the
                // rewrite would produce an over-long line. Keep the original.
                foreach (explode($lineEnding, $headerLine) as $line) {
                    if (strlen($line) > 998) {
                        return $matches[0];
                    }
                }

                return $headerLine;
            },
            $headerBlock
        );

        if ($fixedHeaderBlock === null) {
            return $rawMessage; // regex failure — send untouched
        }

        return $fixedHeaderBlock . $rest;
    }

    public function getSetting($key = null, $default = null)
    {
        try {
            return $key ? Arr::get($this->settings, $key, $default) : $this->settings;
        } catch (Exception $e) {
            return $default;
        }
    }

    protected function getParam($key = null, $default = null)
    {
        try {
            return $key ? Arr::get($this->attributes, $key, $default) : $this->attributes;
        } catch (Exception $e) {
            return $default;
        }
    }

    protected function getHeader($key, $default = null)
    {
        try {
            return Arr::get(
                $this->attributes['headers'], $key, $default
            );
        } catch (Exception $e) {
            return $default;
        }
    }

    public function getSubject()
    {
        $subject = '';

        if (isset($this->attributes['subject'])) {
            $subject = $this->attributes['subject'];
        }

        return $subject;
    }

    /**
     * The email's custom headers, for handlers that send them through an API field.
     *
     * A list of ['key' => name, 'value' => value] in the order they were added.
     * A name can repeat when a phpmailer_init listener adds it twice. A header
     * named exactly Return-Path is removed. Values are raw UTF-8: not RFC 2047
     * encoded, not folded, and never holding CR or LF (PHPMailer refuses them).
     * Nothing is filtered: the handler puts each header in its API's field with
     * any encoding that API documents, and the provider decides what it accepts.
     * A handler with its own Reply-To field skips a custom Reply-To: a Reply-To
     * belongs in PHPMailer's reply-to list, which the handler sends in that field.
     *
     * @return array<int, array{key: string, value: string}>
     */
    protected function getCustomHeaderList()
    {
        return (array) $this->getParam('custom_headers', []);
    }

    /**
     * Converts the strings in a request payload from the email's charset to UTF-8,
     * for providers that take JSON, which must be UTF-8. A site whose mail charset
     * is ISO-8859-1, say, would otherwise lose its accented letters.
     *
     * Text is converted from the charset it is known to be in, whatever its bytes
     * look like: ISO-2022-JP, for one, is plain ASCII bytes that also read as valid
     * UTF-8, so guessing from the bytes is wrong. The caller passes the charset of
     * the text's origin (the message's, or the site's for text from settings).
     *
     * @param mixed $value
     * @param string $charset The charset the text is in.
     * @param string[] $skip Keys left alone (base64 file contents, or fields handled separately).
     * @return mixed
     */
    protected static function toUtf8($value, $charset, array $skip = [])
    {
        if (is_string($value)) {
            $charset = strtoupper(trim((string) $charset));
            if ($charset === '' || $charset === 'UTF-8' || $charset === 'UTF8' || $charset === 'US-ASCII') {
                return $value;
            }

            /*
             * mbstring does not know every charset a site may use (Windows-1250, say),
             * and on PHP 8 it throws a ValueError for one it does not know, which the
             * @ does not catch. That case falls through to iconv.
             */
            if (function_exists('mb_convert_encoding')) {
                try {
                    $converted = @mb_convert_encoding($value, 'UTF-8', $charset);
                    if (is_string($converted)) {
                        return $converted;
                    }
                } catch (\Throwable $e) {
                    // Not a charset mbstring knows: try iconv.
                }
            }
            if (function_exists('iconv')) {
                $converted = @iconv($charset, 'UTF-8//IGNORE', $value);
                if (is_string($converted) && ($converted !== '' || $value === '')) {
                    return $converted;
                }
            }

            // Neither knows the charset: JSON encoding replaces any invalid bytes.
            return $value;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (!in_array($key, $skip, true)) {
                    $value[$key] = self::toUtf8($item, $charset, $skip);
                }
            }
        }

        return $value;
    }

    /**
     * Whether the email carries its own List-Unsubscribe header, which marks it as
     * bulk mail such as a newsletter. Providers that split transactional from
     * marketing mail (SparkPost, Elastic Email) send such an email as marketing,
     * whatever the connection's Email Type says.
     *
     * @return bool
     */
    protected function hasListUnsubscribe()
    {
        foreach ($this->getCustomHeaderList() as $header) {
            if (isset($header['key']) && strtolower(trim((string) $header['key'])) === 'list-unsubscribe') {
                return true;
            }
        }

        return false;
    }

    /**
     * The log row's `extra` column.
     *
     * The custom headers are added after the sanitiser on purpose: it erases
     * `<https://...>` values such as List-Unsubscribe and References, and throws
     * on a value that looks serialized, which loses the row. They are replayed
     * only into wp_mail(), where they came from, and shown as text in the log
     * viewer's Email Headers panel.
     *
     * @return string
     */
    protected function extraForLog()
    {
        $extra = $this->recursiveSanitize($this->getExtraParams());

        foreach ($this->getCustomHeaderList() as $header) {
            $extra['custom_headers'][] = [
                'key'   => (string) wp_check_invalid_utf8((string) $header['key'], true),
                'value' => (string) wp_check_invalid_utf8((string) $header['value'], true),
            ];
        }

        return serialize($extra);
    }

    protected function getExtraParams()
    {
        $this->attributes['extra']['provider'] = $this->getSetting('provider');

        if ($this->sendDurationMs !== null) {
            $this->attributes['extra']['send_time_ms'] = $this->sendDurationMs;
        }

        return $this->attributes['extra'];
    }

    public function handleResponse($response)
    {
        // Stopped here rather than in writeLog() so the figure is the provider
        // round trip, not the round trip plus however long the database took.
        // Failed sends are timed too — a send that takes ten seconds to fail is
        // worth seeing.
        if ($this->sendStartedAt) {
            $this->sendDurationMs = round((microtime(true) - $this->sendStartedAt) * 1000, 1);
        }

        if ( is_wp_error($response) ) {
            $code = $response->get_error_code();

            if (!is_numeric($code)) {
                $code = 400;
            }

            $message = $response->get_error_message();

            $errorResponse = [
                'code'    => $code,
                'message' => $message,
                'errors'  => $response->get_error_data()
            ];

            // The handler can serve the next send too, so the hint is taken, not read.
            $hint = $this->hint;
            $this->hint = '';

            // The service only says that the login is wrong.
            if (SecretMasker::isUnreadable($this->settings)) {
                $hint = __('The saved password or API key cannot be read, because the security keys in wp-config.php changed. Enter it again in this connection.', 'fluent-smtp');
            }

            if ($hint) {
                $errorResponse['hint'] = $hint;
            }

            $noRetry = $this->noRetry ?: (!$this->retryable && self::isAnswerLost($message, $response->get_error_code(), $response->get_error_data()) ? self::MAYBE_ACCEPTED : '');
            $this->noRetry = '';
            $this->retryable = false;

            if ($noRetry) {
                $this->attributes['extra']['no_retry'] = $noRetry;
            }

            $status = $this->processResponse($errorResponse, false);

            // After processResponse(), which may have sent through the fallback connection.
            self::$lastHint = $status ? '' : $hint;
            self::$lastNoRetry = $status ? '' : $noRetry;

            if ( !$status ) {
                throw new \PHPMailer\PHPMailer\Exception($message, $code); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            } else {
                return $status;
            }

        } else {
            // Set by a first attempt that failed before the retry went through.
            $this->hint = '';
            $this->noRetry = '';
            $this->retryable = false;
            self::forgetLastFailure();

            return $this->processResponse($response, true);
        }
    }

    public function processResponse($response, $status)
    {
        if ($this->shouldBeLogged($status)) {
            try {
                return $this->writeLog($response, $status);
            } catch (\Throwable $e) {
                /*
                 * Logging runs after the provider has already accepted (or
                 * rejected) the message, so a failure here must never change the
                 * outcome of a send that already happened. Throwable rather than
                 * Exception: the database layer can raise engine-level \Errors —
                 * a missing PHP extension, for instance — which would otherwise
                 * escape and kill the request after the email had gone out,
                 * leaving the caller with no response at all.
                 */
                fluentMailDebugLog('Failed to write email log - ' . $e->getMessage());
            }
        }

        return $status;
    }

    /**
     * Persist the email log row for a completed send.
     *
     * @param mixed $response Provider response or error payload.
     * @param bool $status Whether the send succeeded.
     * @return bool
     */
    protected function writeLog($response, $status)
    {
        $data = [
            'to' => $this->serialize($this->attributes['to']),
            'from' => $this->attributes['from'],
            'subject' => sanitize_text_field($this->attributes['subject']),
            'body' => $this->attributes['message'],
            'attachments' => $this->serialize(self::attachmentsForLog($this->attributes['attachments'])),
            'status'   => $status ? 'sent' : 'failed',
            'response' => $this->serialize($response),
            'headers'  => $this->serialize($this->getParam('headers')),
            'extra'    => $this->extraForLog()
        ];

        if($this->existing_row_id) {
            $row = (new Logger())->find($this->existing_row_id);
            if($row) {
                $row['response'] = (array) $row['response'];
                if($status) {
                    $row['response']['fallback'] = __('Sent using fallback connection ', 'fluent-smtp') . $this->attributes['from'];
                    $row['response']['fallback_response'] = $response;
                } else {
                    $row['response']['fallback'] = __('Tried to send using fallback but failed. ', 'fluent-smtp') . $this->attributes['from'];
                    $row['response']['fallback_response'] = $response;
                    $data['extra'] = self::extraAfterFailedFallback($data['extra'], $row);
                }

                $data['response'] = $this->serialize( $row['response']);
                $data['retries'] = $row['retries'] + 1;
                $updated = (new Logger())->updateLog($data, ['id' => $row['id']]);

                if ($updated === false) {
                    global $wpdb;
                    fluentMailDebugLog('Failed to update email log after the fallback attempt - ' . $wpdb->last_error);
                    $fallbackNote = $row['response'];
                    unset($fallbackNote['fallback_response']);
                    $updated = (new Logger())->updateLog([
                        'status'   => $data['status'],
                        'retries'  => $data['retries'],
                        'response' => $this->serialize($fallbackNote)
                    ], ['id' => $row['id']]);
                }

                if ($updated === false) {
                    fluentMailDebugLog('Failed to update email log status after the fallback attempt - ' . $wpdb->last_error);
                }

                if(!$status) {
                    // A failed send must still alert when its log row could not be updated.
                    do_action('fluentmail_email_sending_failed_no_fallback', $row['id'], $this, $updated === false ? self::withUnsavedLogNote($data) : $data);
                }
            }
        } else {
            try {
                $logId = $this->insertLog($data);
            } catch (\Throwable $e) {
                if ($status || $this->is_fallback_attempt) {
                    throw $e;
                }

                fluentMailDebugLog('Failed to write email log - ' . $e->getMessage());
                try {
                    $logId = $this->logFailedSendWithoutContent($response, $e->getMessage());
                } catch (\Throwable $retryError) {
                    fluentMailDebugLog('Failed to write email log without its content - ' . $retryError->getMessage());
                    $logId = 0;
                }
            }

            if(!$status) {
                if ($this->is_fallback_attempt) {
                    do_action('fluentmail_email_sending_failed_no_fallback', $logId, $this, $logId ? $data : self::withUnsavedLogNote($data));
                } else {
                    // We have to fire an action for this failed job
                    $status = apply_filters('fluentmail_email_sending_failed', $status, $logId, $this, $data);
                }
            }
        }

        return $status;
    }

    /**
     * The row's `extra` after the fallback connection failed too. The row now
     * describes that second send, and an automatic retry needs two facts of the first.
     *
     * @param string $extra
     * @param array  $row The row as the first send left it.
     * @return string
     */
    protected static function extraAfterFailedFallback($extra, $row)
    {
        $extra = (array) maybe_unserialize($extra);
        $extra['first_from'] = $row['from'];

        $firstReason = Arr::get((array) $row['extra'], 'no_retry');

        if ($firstReason === self::MAYBE_ACCEPTED) {
            $extra['no_retry'] = self::MAYBE_ACCEPTED;
        } elseif ($firstReason !== self::REFUSED && Arr::get($extra, 'no_retry') === self::REFUSED) {
            // Refused by the fallback connection only. The first one can still take it later.
            unset($extra['no_retry']);
        }

        return serialize($extra);
    }

    /**
     * Insert a completed-send log and return its durable row ID.
     *
     * @param array $data
     * @return int
     */
    protected function insertLog($data)
    {
        $logId = (new Logger)->add($data);

        if ((int) $logId < 1) {
            throw new \RuntimeException('Failed to insert the email log.');
        }

        return (int) $logId;
    }

    protected function logFailedSendWithoutContent($response, $fallbackReason = '')
    {
        global $wpdb;

        $reason = $wpdb->last_error ? $wpdb->last_error : ($fallbackReason ? $fallbackReason : 'unknown database error');
        fluentMailDebugLog('Failed to write email log, storing it without its content - ' . $reason);

        $extra = (array) $this->getExtraParams();
        $extra['body_not_logged'] = true;
        $extra['log_error'] = substr($reason, 0, 500);

        $errorMessage = is_array($response) && isset($response['message']) && is_scalar($response['message']) ? (string) $response['message'] : '';

        return (int) (new Logger)->add([
            'to'          => $this->serialize(self::storableText($this->attributes['to'])),
            'from'        => self::storableText($this->attributes['from']),
            'subject'     => trim(self::storableText(sanitize_text_field($this->attributes['subject']))),
            'body'        => '',
            'attachments' => $this->serialize([]),
            'status'      => 'failed',
            'response'    => $this->serialize(['message' => self::storableText(substr($errorMessage, 0, 500))]),
            'headers'     => $this->serialize([]),
            'extra'       => $this->serialize($extra)
        ]);
    }

    /**
     * Mark an alert's log data when its log row could not be saved, so the
     * alert still goes out and says why the log link may show nothing.
     *
     * @param array $data
     * @return array
     */
    public static function withUnsavedLogNote($data)
    {
        $note = __('The email log could not be saved.', 'fluent-smtp');
        $response = isset($data['response']) ? maybe_unserialize($data['response']) : [];

        if (!is_array($response)) {
            $response = [];
        }

        if (!empty($response['fallback_response']['message']) && is_string($response['fallback_response']['message'])) {
            $response['fallback_response']['message'] = $note . ' ' . $response['fallback_response']['message'];
        } else {
            $message = isset($response['message']) && is_string($response['message']) ? $response['message'] : '';
            $response['message'] = trim($note . ' ' . $message);
        }

        $data['response'] = serialize($response);

        return $data;
    }

    protected static function storableText($value)
    {
        if (is_array($value)) {
            return array_map([static::class, 'storableText'], $value);
        }

        if (!is_string($value)) {
            return $value;
        }

        $value = wp_check_invalid_utf8($value, true);
        $stripped = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $value);

        return is_string($stripped) ? $stripped : $value;
    }

    protected function shouldBeLogged($status)
    {
        if($this->existing_row_id) {
            return true;
        }
        if (self::$loggingPaused || (defined('FLUENTMAIL_LOG_OFF') && FLUENTMAIL_LOG_OFF)) {
            return false;
        }

        if (!$status) {
            return true;
        }

        $miscSettings = $this->manager->getConfig('misc');
        $isLogOn = $miscSettings['log_emails'] == 'yes';

        return apply_filters('fluentmail_will_log_email', $isLogOn, $miscSettings, $this);
    }

    protected function serialize(array $data)
    {
        return serialize($this->recursiveSanitize($data));
    }

    protected function recursiveSanitize(array $data)
    {
        foreach ($data as $key => $item) {

            if (is_array($item)) {
                // Reassign the sanitized array back; without this, nested values
                // (e.g. recipient display names in `to`) bypass sanitization.
                $data[$key] = $this->recursiveSanitize($item);
                continue;
            }

            if (is_object($item) || is_resource($item)) {
                throw new InvalidArgumentException(
                    esc_html__('Invalid Data: Array cannot contain an object or resource.', 'fluent-smtp')
                );
            }

            if (is_string($item)) {
                if (is_serialized($item)) {
                    throw new InvalidArgumentException(
                        esc_html__('Invalid Data: Array cannot contain serialized data.', 'fluent-smtp')
                    );
                }

                /*
                 * Provider message IDs come in RFC 5322 angle brackets, for
                 * example Brevo's `<2026...@smtp-relay.mailin.fr>`.
                 * sanitize_text_field() reads `<...>` as an HTML tag and erases
                 * the whole value, so drop only the enclosing pair. The pattern
                 * allows no whitespace or inner brackets, so `Name <email>`
                 * values are not touched. A message ID is not a mailbox, so it
                 * skips sanitize_email(), which would mangle valid IDs such
                 * as `<x@a.b>`.
                 */
                if (preg_match('/^<([^<>\s]+@[^<>\s]+)>\z/', $item, $matches)) {
                    $data[$key] = sanitize_text_field($matches[1]);
                    continue;
                }

                if (filter_var($item, FILTER_VALIDATE_EMAIL)) {
                    $data[$key] = sanitize_email($item);
                } elseif (filter_var($item, FILTER_VALIDATE_URL)) {
                    $data[$key] = esc_url_raw($item);
                } else {
                    $data[$key] = sanitize_text_field($item);
                }
            }
        }

        return $data;
    }

    public function getValidSenders($connection)
    {
        return [$connection['sender_email']];
    }

    public function checkConnection($connection)
    {
        return true;
    }

    public function getConnectionInfo($connection)
    {
        return [
            'info' => (string) fluentMail('view')->make('admin.general_connection_info', [
                'connection' => $connection
            ])
        ];
    }

    public function getPhpMailer()
    {
        return $this->phpMailer;
    }

    public function setRowId($id)
    {
        $this->existing_row_id = $id;
        $this->is_fallback_attempt = true;
    }

    public function addNewSenderEmail($connection, $email)
    {
        return new \WP_Error('not_implemented', __('Not implemented', 'fluent-smtp'));
    }

    public function removeSenderEmail($connection, $email)
    {
        return new \WP_Error('not_implemented', __('Not implemented', 'fluent-smtp'));
    }

    /**
     * The 2.4.1 instance form of attachmentName(), kept so a custom provider that
     * extends this class and overrides or calls it keeps working.
     *
     * @param array $attachment One row of PHPMailer::getAttachments()
     * @return string
     */
    protected function getAttachmentName($attachment)
    {
        return self::attachmentName($attachment);
    }

    /**
     * The 2.4.1 instance form of readAttachmentFile(), kept so a custom provider
     * that extends this class and overrides or calls it keeps working.
     *
     * @param string $filePath
     * @return string
     * @throws Exception
     */
    protected function secureFileRead($filePath)
    {
        return self::readAttachmentFile($filePath);
    }

    /**
     * Record an attachment that could not be read, then let the send continue.
     *
     * @param string     $provider Provider label used in the log line.
     * @param \Exception $e        The failure from readAttachmentFile().
     * @return void
     */
    protected function logAttachmentFailure($provider, $e)
    {
        fluentMailDebugLog(sprintf(
            '%s: Failed to read attachment - %s',
            $provider,
            $e->getMessage()
        ));
    }

    /**
     * Resolve the file name an attachment should be delivered under.
     *
     * PHPMailer keeps the caller supplied name at index 2 — wp_mail() puts the
     * attachments array key there — and the file's own base name at index 1, so
     * a site that stores uploads under randomised names can still send a
     * readable one. The name is caller controlled, so it is reduced to a bare
     * file name before it reaches a Content-Disposition header or a provider
     * payload.
     *
     * An in-memory attachment (addStringAttachment()) holds its data at index 0,
     * so the path fallback never applies to it; without a name it is called
     * "attachment", with an extension that matches its type where one is known.
     *
     * @param array $attachment One row of PHPMailer::getAttachments()
     * @return string Empty only when a file row carries neither a name nor a path.
     */
    public static function attachmentName($attachment)
    {
        $isInMemory = !empty($attachment[5]);

        $candidates = [
            isset($attachment[2]) ? $attachment[2] : '',
            !$isInMemory && isset($attachment[0]) ? $attachment[0] : ''
        ];

        foreach ($candidates as $candidate) {
            if (!is_string($candidate) || $candidate === '') {
                continue;
            }

            // wp_basename() drops any directory part for both separators;
            // the rest cannot be allowed to break out of a quoted header.
            $name = str_replace(["\r", "\n", "\0", '"'], '', wp_basename($candidate));
            $name = trim($name);

            if ($name !== '') {
                return $name;
            }
        }

        if ($isInMemory) {
            return 'attachment' . self::extensionForType(isset($attachment[4]) ? $attachment[4] : '');
        }

        return '';
    }

    /**
     * The contents of an attachment, however it was added.
     *
     * @param array $attachment One row of PHPMailer::getAttachments()
     * @return string
     * @throws Exception When a file row's path cannot be read safely.
     */
    public static function attachmentContent($attachment)
    {
        if (!empty($attachment[5])) {
            return (string) $attachment[0];
        }

        return self::readAttachmentFile($attachment[0]);
    }

    /**
     * The MIME type an attachment should be delivered with.
     *
     * PHPMailer records a type for every attachment, from the caller or from
     * the path's extension, and uses it in the messages it builds; API
     * providers send the same type. Where the record holds only the generic
     * type (a path with no extension, or declared by the caller), the
     * delivered name's extension decides, so such an attachment can arrive
     * with a more specific type than over SMTP. Needs no fileinfo extension.
     *
     * @param array $attachment One row of PHPMailer::getAttachments()
     * @return string
     */
    public static function attachmentType($attachment)
    {
        $type = isset($attachment[4]) ? trim((string) $attachment[4]) : '';

        if (($type === '' || $type === 'application/octet-stream') && class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
            $byName = \PHPMailer\PHPMailer\PHPMailer::filenameToType(self::attachmentName($attachment));

            if ($byName !== 'application/octet-stream') {
                return $byName;
            }
        }

        // A file on disk whose name gives no type (data.json, logo.svg, README):
        // detect it from the content, as the providers did before this helper.
        if (($type === '' || $type === 'application/octet-stream') && empty($attachment[5]) && isset($attachment[0]) && is_string($attachment[0])) {
            $detected = self::detectFileType($attachment[0]);

            if ($detected !== '') {
                return $detected;
            }
        }

        return $type === '' ? 'application/octet-stream' : $type;
    }

    /**
     * The Content-ID of an inline (embedded) attachment, or '' for a normal one.
     *
     * PHPMailer marks an embedded image (addEmbeddedImage(), addStringEmbeddedImage(),
     * wp_mail()'s $embeds) with disposition "inline" at index 6 and its cid at
     * index 7. The HTML refers to it as "cid:<value>", so the value is returned
     * as is, without the "cid:" prefix. Line breaks, NUL bytes, quotes and angle
     * brackets are removed so it cannot break out of a header or payload field.
     *
     * @param array $attachment One row of PHPMailer::getAttachments()
     * @return string
     */
    public static function inlineContentId($attachment)
    {
        if (!isset($attachment[6]) || $attachment[6] !== 'inline' || !isset($attachment[7]) || !is_scalar($attachment[7])) {
            return '';
        }

        return trim(str_replace(["\r", "\n", "\0", '"', '<', '>'], '', (string) $attachment[7]));
    }

    /**
     * inlineContentId() for every attachment of one email, with each cid used once.
     *
     * Providers that turn the cid into the inline part's name (SparkPost, SMTP2GO,
     * Mailgun) need it unique: SparkPost refuses a transmission with two inline
     * images of the same name. PHPMailer stores 0 when an inline attachment has
     * no cid, and WordPress's list-keyed $embeds use 0, 1, ... as well, so a
     * repeat is possible. A later attachment that repeats a cid gets '' and goes
     * out as a normal attachment, so it is never lost.
     *
     * @param array $attachments PHPMailer::getAttachments() rows
     * @return array The same keys, each mapped to its cid or ''.
     */
    public static function inlineContentIds($attachments)
    {
        $ids = [];
        $seen = [];

        foreach ((array) $attachments as $key => $attachment) {
            $contentId = self::inlineContentId($attachment);

            if ($contentId !== '' && isset($seen[$contentId])) {
                $contentId = '';
            }

            if ($contentId !== '') {
                $seen[$contentId] = true;
            }

            $ids[$key] = $contentId;
        }

        return $ids;
    }

    /**
     * Whether a cid can safely be an embedded image's file name, for providers that
     * tie the two together. It must be an image, and the cid must not say it is
     * some other kind of file: as a name, "abc@example.com" reads as a DOS program.
     * A space does not embed; a backslash would escape a header's quote; a slash or
     * trailing dot would hide what the name says.
     *
     * @param string $cid
     * @param array  $attachment One row of PHPMailer::getAttachments()
     * @param string $name       Its delivered name.
     * @return bool
     */
    protected static function canNameByCid($cid, $attachment, $name)
    {
        if ($cid === '' || preg_match('/[\s\\\\\/]|\.$/', $cid) || !self::isImageAttachment($attachment, $name)) {
            return false;
        }

        $suffix = pathinfo($cid, PATHINFO_EXTENSION);

        return $suffix === '' || \PHPMailer\PHPMailer\PHPMailer::_mime_types($suffix) === self::attachmentType($attachment);
    }

    /**
     * The cids an HTML body shows with an img tag's quoted src, each with whether
     * every use is written exactly src="cid:<cid>".
     *
     * @param string $html
     * @return array cid => bool
     */
    protected static function inlineImageSources($html)
    {
        if (!preg_match_all(self::INLINE_IMAGE_SRC, (string) $html, $matches)) {
            return [];
        }

        $sources = [];

        foreach ($matches[3] as $i => $cid) {
            $doubleQuoted = 'src="cid:' . $cid . '"';
            $isPlain = substr($matches[0][$i], -strlen($doubleQuoted)) === $doubleQuoted;
            $sources[$cid] = $isPlain && (!isset($sources[$cid]) || $sources[$cid]);
        }

        return $sources;
    }

    /**
     * Generated file names (inline-1.png and so on) for the embedded images an HTML
     * body shows, for providers that embed an image by its file name. Only images
     * are named, with their own extension or one from their type; $keep decides
     * which keep the name they have.
     *
     * @param array    $attachments PHPMailer::getAttachments()
     * @param string   $html
     * @param callable $keep  fn(string $cid, array $attachment, string $name, bool $plainSrc): bool
     * @param array    $taken Names a generated name must not take.
     * @return array Attachment key => ['cid' => string, 'name' => string].
     */
    protected static function inlineImageNames($attachments, $html, $keep, $taken)
    {
        $sources = self::inlineImageSources($html);

        if (!$sources) {
            return [];
        }

        $taken = array_flip($taken);
        $names = [];
        $number = 0;

        foreach (self::inlineContentIds($attachments) as $key => $cid) {
            if (!isset($sources[$cid])) {
                continue;
            }

            $name = self::attachmentName($attachments[$key]);

            if (!self::isImageAttachment($attachments[$key], $name) || $keep($cid, $attachments[$key], $name, $sources[$cid])) {
                continue;
            }

            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if ($extension === '') {
                $extension = ltrim(self::extensionForType(self::attachmentType($attachments[$key])), '.');
            }

            if ($extension === '') {
                continue;
            }

            do {
                $number++;
                $generated = 'inline-' . $number . '.' . $extension;
            } while (isset($taken[$generated]));

            $names[$key] = ['cid' => $cid, 'name' => $generated];
        }

        return $names;
    }

    /**
     * Generated names for the embedded images whose cid cannot be a file name, for
     * providers that otherwise send an image under its cid. Every real name and cid
     * is reserved, so a generated name never clashes with one kept as it is.
     *
     * @param array  $attachments PHPMailer::getAttachments()
     * @param string $html        The HTML being sent, '' for a plain-text email.
     * @return array Attachment key => ['cid' => string, 'name' => string].
     */
    protected static function inlineNamesForUnsafeCids($attachments, $html)
    {
        if ($html === '') {
            return [];
        }

        $taken = array_merge(array_map(function ($attachment) {
            return self::attachmentName($attachment);
        }, $attachments), array_values(array_filter(self::inlineContentIds($attachments), 'strlen')));

        return self::inlineImageNames($attachments, $html, function ($cid, $attachment, $name) {
            return self::canNameByCid($cid, $attachment, $name);
        }, $taken);
    }

    /**
     * The HTML with each generated name's src pointed at it, for images really in
     * the request, always written src="...". Only the request is edited: the log,
     * a fallback connection and a resend all keep the original.
     *
     * @param string $html
     * @param array  $inlineNames From inlineImageNames().
     * @param array  $sentNames   File names going to the provider.
     * @return string
     */
    protected static function pointHtmlAtInlineNames($html, $inlineNames, $sentNames)
    {
        $sent = array_flip($sentNames);
        $map = [];

        foreach ($inlineNames as $inline) {
            if (isset($sent[$inline['name']])) {
                $map[$inline['cid']] = $inline['name'];
            }
        }

        if (!$map) {
            return $html;
        }

        $edited = preg_replace_callback(self::INLINE_IMAGE_SRC, function ($match) use ($map) {
            if (!isset($map[$match[3]])) {
                return $match[0];
            }

            return $match[1] . 'src="cid:' . $map[$match[3]] . '"';
        }, $html);

        return is_string($edited) ? $edited : $html;
    }

    /**
     * Whether everything an attachment says about itself says image: its type,
     * its name and, for a file on disk, its path. For handlers that choose a
     * name for an embedded image, which must never make another file look like one.
     *
     * @param array  $attachment One row of PHPMailer::getAttachments()
     * @param string $name       Its delivered name.
     * @return bool
     */
    protected static function isImageAttachment($attachment, $name)
    {
        $types = [self::attachmentType($attachment)];

        foreach ([$name, empty($attachment[5]) ? (string) $attachment[0] : ''] as $file) {
            $extension = pathinfo($file, PATHINFO_EXTENSION);

            if ($extension !== '') {
                $types[] = \PHPMailer\PHPMailer\PHPMailer::_mime_types($extension);
            }
        }

        foreach ($types as $type) {
            if (strpos($type, 'image/') !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * The MIME type of a file on disk from its content, or '' when it cannot be told.
     *
     * Runs only for a path that passes readAttachmentFile()'s checks, and only reports a
     * type: it never returns file content.
     *
     * @param string $filePath
     * @return string
     */
    protected static function detectFileType($filePath)
    {
        try {
            self::assertReadableAttachmentPath($filePath);
        } catch (\Exception $e) {
            return '';
        }

        $realPath = @realpath($filePath);
        $type = '';

        if (function_exists('mime_content_type')) {
            $type = (string) @mime_content_type($realPath);
        } elseif (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $type = (string) finfo_file($finfo, $realPath);
                finfo_close($finfo);
            }
        }

        $type = strtolower(trim(str_replace(';', '', $type)));

        /*
         * Content detection is trusted only where it is reliable: text formats the
         * name table does not know (JSON, SVG, XML, extensionless text) and formats
         * with a clear signature. For other bytes libmagic guesses (random binary
         * reads as image/x-tga), so those stay application/octet-stream.
         */
        $reliable = ['application/json', 'image/svg+xml', 'application/xml', 'text/xml', 'application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/zip'];

        if (strpos($type, 'text/') === 0 || in_array($type, $reliable, true)) {
            return $type;
        }

        return '';
    }

    /**
     * A file extension (with its dot) for a MIME type, from PHPMailer's own table.
     *
     * @param string $type
     * @return string Empty when the type is not one of the common ones below.
     */
    protected static function extensionForType($type)
    {
        // PHPMailer answers application/octet-stream for extensions it does not know.
        if (!$type || $type === 'application/octet-stream' || !class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
            return '';
        }

        // Covers the file types API providers allow-list (Brevo's included), so an
        // unnamed attachment of one of them is named with an extension they accept.
        $extensions = [
            'pdf', 'png', 'jpg', 'gif', 'webp', 'txt', 'csv', 'ics', 'html', 'xml', 'zip', 'doc', 'docx', 'xls', 'xlsx', 'rtf',
            'tif', 'bmp', 'css', 'ppt', 'pptx', 'tar', 'eps', 'mp3', 'm4a', 'wav', 'aif', 'mp4', 'mov', 'avi', 'mpeg', 'wmv', 'mkv'
        ];

        foreach ($extensions as $extension) {
            if (\PHPMailer\PHPMailer\PHPMailer::_mime_types($extension) === $type) {
                return '.' . $extension;
            }
        }

        return '';
    }

    /**
     * The attachment records as the email log stores them.
     *
     * An attachment added in memory (addStringAttachment()) carries its data at
     * index 0. That data is not kept: the log has no use for it (it cannot be
     * resent from a sanitized copy) and it would bloat the log table. Index 0 is
     * emptied and the size is kept at index 8 so the log can still describe it.
     * File attachments keep their path, which is what a resend reads.
     *
     * @param mixed $attachments PHPMailer::getAttachments() records.
     * @return array
     */
    public static function attachmentsForLog($attachments)
    {
        if (!is_array($attachments)) {
            return [];
        }

        foreach ($attachments as $key => $attachment) {
            if (is_array($attachment) && !empty($attachment[5])) {
                $data = isset($attachment[0]) && is_string($attachment[0]) ? $attachment[0] : '';
                // Already stripped (a stored row formatted again): keep the stored size.
                if ($data !== '' || !isset($attachment[8])) {
                    $attachment[8] = strlen($data);
                }
                $attachment[0] = '';
                $attachments[$key] = $attachment;
            }
        }

        return $attachments;
    }

    /**
     * Whether a file path can be attached again: a readable file outside the
     * blocked locations, judged by the same checks as readAttachmentFile().
     *
     * @param mixed $filePath
     * @return bool
     */
    public static function isReadableAttachmentPath($filePath)
    {
        try {
            self::assertReadableAttachmentPath($filePath);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Throws unless the path is a readable file outside the blocked locations.
     *
     * @param mixed $filePath
     * @return void
     * @throws Exception
     */
    protected static function assertReadableAttachmentPath($filePath)
    {
        // realpath() throws a ValueError (not an Exception) on a NUL byte in PHP 8,
        // which escaped every provider's catch: a path never contains one.
        if (!is_string($filePath) || strpos($filePath, "\0") !== false) {
            throw new Exception(__('Invalid file path', 'fluent-smtp'));
        }

        // Resolve the real path to prevent path traversal attacks. A path outside
        // open_basedir (an old log row after a host move) makes realpath() warn
        // and return false; the false is handled below, and the warning would
        // otherwise reach the Logs page's AJAX response when errors are displayed.
        $realPath = @realpath($filePath);

        // Validate that realpath returned a valid path
        if ($realPath === false) {
            throw new Exception(
                sprintf(__('Invalid file path: %s', 'fluent-smtp'), esc_html($filePath))
            );
        }

        // Verify it's actually a file (not a directory)
        if (!is_file($realPath)) {
            throw new Exception(
                sprintf(__('Path is not a file: %s', 'fluent-smtp'), esc_html($realPath))
            );
        }

        // Verify the file is readable
        if (!is_readable($realPath)) {
            throw new Exception(
                sprintf(__('File is not readable: %s', 'fluent-smtp'), esc_html($realPath))
            );
        }

        // Security check: Block access to sensitive system directories
        // This prevents reading sensitive files while allowing plugin/theme attachments
        $blockedPaths = [
            '/etc/',
            '/proc/',
            '/sys/',
            '/dev/',
            '/root/',
            ABSPATH . 'wp-config.php',
            dirname(ABSPATH) . '/wp-config.php',  // WordPress often stores wp-config.php one level up
            ABSPATH . '.htaccess',
        ];

        // Allow developers to customize blocked paths via filter
        $blockedPaths = apply_filters('fluentsmtp_attachment_blocked_paths', $blockedPaths);

        // Validate filter return to prevent fatal errors
        if (!is_array($blockedPaths)) {
            $blockedPaths = [];
        } else {
            // Ensure all entries are strings
            $blockedPaths = array_values(array_filter($blockedPaths, 'is_string'));
        }

        foreach ($blockedPaths as $blockedPath) {
            // Under open_basedir the blocked system folders usually lie outside the
            // allowed paths: realpath() warns and returns false, and the folder is
            // already unreadable, so the check is skipped without the warning.
            $blockedRealPath = @realpath($blockedPath);
            // Match the location itself or anything under it, so /etc does not
            // also block /etcetera/ or /dev block /devel/.
            if ($blockedRealPath && ($realPath === $blockedRealPath || strpos($realPath, rtrim($blockedRealPath, '/') . '/') === 0)) {
                throw new Exception(
                    __('Access to this file location is restricted for security reasons', 'fluent-smtp')
                );
            }
        }
    }

    /**
     * Securely read file contents with path traversal protection
     *
     * @param string $filePath The file path to read
     * @return string File contents on success
     * @throws Exception If path validation fails or file cannot be read
     */
    public static function readAttachmentFile($filePath)
    {
        self::assertReadableAttachmentPath($filePath);

        $realPath = realpath($filePath);

        // Read and return file contents
        $contents = file_get_contents($realPath);

        if ($contents === false) {
            throw new Exception(
                sprintf(__('Failed to read file: %s', 'fluent-smtp'), esc_html($realPath))
            );
        }

        return $contents;
    }

}
