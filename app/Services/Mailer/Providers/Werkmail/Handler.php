<?php

namespace FluentMail\App\Services\Mailer\Providers\Werkmail;

use FluentMail\App\Services\Mailer\Providers\Smtp\Handler as SmtpHandler;
use FluentMail\App\Services\SecretMasker;

/**
 * Werkmail is plain SMTP, so sending is the SMTP handler unchanged.
 *
 * The one thing it adds is a check on save: the wizard used to report "saved"
 * for credentials that were never tried, and the first mail then failed to
 * authenticate. Connecting once costs a fraction of a second and turns that
 * into an error where the admin can still fix it.
 */
class Handler extends SmtpHandler
{
    public function checkConnection($connection)
    {
        $password = (string) self::get($connection, 'password', '');

        // A save that keeps the stored password sends the mask, not the secret. There is
        // nothing to authenticate with, so the probe would report a failure that is not one.
        if ($password === '' || $password === SecretMasker::MASK) {
            return true;
        }

        if (!class_exists('\PHPMailer\PHPMailer\SMTP')) {
            return true;
        }

        $host = (string) self::get($connection, 'host', '');
        $port = (int) self::get($connection, 'port', 587);

        if ($host === '') {
            return true;
        }

        $smtp = new \PHPMailer\PHPMailer\SMTP();

        // phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
        $smtp->Timeout = 10;
        $smtp->Timelimit = 10;
        // phpcs:enable

        $encryption = (string) self::get($connection, 'encryption', 'tls');
        $address = $encryption === 'ssl' ? 'ssl://' . $host : $host;

        if (!$smtp->connect($address, $port, 10)) {
            return new \WP_Error(
                422,
                sprintf(
                    /* translators: %s is the SMTP reply. */
                    __('Werkmail did not answer on %1$s:%2$d. %3$s', 'fluent-smtp'),
                    $host,
                    $port,
                    trim((string) ($smtp->getError()['detail'] ?? ''))
                ),
                []
            );
        }

        if (!$smtp->hello(gethostname() ?: 'localhost')) {
            $smtp->close();
            return new \WP_Error(422, __('Werkmail refused the SMTP greeting.', 'fluent-smtp'), []);
        }

        if ($encryption === 'tls') {
            if (!$smtp->startTLS()) {
                $smtp->close();
                return new \WP_Error(422, __('STARTTLS failed on the Werkmail relay.', 'fluent-smtp'), []);
            }

            // The capability list is re-read after the handshake: AUTH appears only now, and
            // PHPMailer refuses to authenticate until the session was greeted again.
            $smtp->hello(gethostname() ?: 'localhost');
        }

        if (self::get($connection, 'auth', 'yes') === 'yes' && !$smtp->authenticate(
            (string) self::get($connection, 'username', ''),
            $password
        )) {
            $detail = trim((string) ($smtp->getError()['detail'] ?? ''));

            if ($detail === '') {
                $detail = __('The relay rejected the login.', 'fluent-smtp');
            }
            $smtp->close();

            return new \WP_Error(422, $detail, []);
        }

        $smtp->quit();

        return true;
    }

    /**
     * Reads one key from the submitted connection array without assuming it is an array.
     *
     * @param mixed  $array
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    private static function get($array, $key, $default = null)
    {
        if (!is_array($array) || !array_key_exists($key, $array)) {
            return $default;
        }

        return $array[$key];
    }
}
