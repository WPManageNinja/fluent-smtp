<?php

namespace FluentMail\App\Services\Mailer\Providers\Simulator;

use FluentMail\App\Services\Mailer\BaseHandler;

class Handler extends BaseHandler
{
    protected $logFallback = false;

    /*
     * A simulated email is logged exactly as a real send would log it, through
     * the same preSend() and writeLog() path, so that resending it from the log
     * once simulation is turned off delivers the message that was asked for:
     * the From name, Cc, Bcc, Reply-To and custom headers included.
     */
    public function send()
    {
        $this->preSend();

        /*
         * A fallback hands over the failed primary's row. The Simulator has
         * always logged a row of its own for it, whatever the log setting,
         * rather than updating that one; keep doing so.
         */
        if ($this->existing_row_id) {
            $this->existing_row_id = null;
            $this->logFallback = true;
        }

        return $this->processResponse([
            'status' => __('Sending was simulated. No email was actually sent.', 'fluent-smtp')
        ], true);
    }

    protected function shouldBeLogged($status)
    {
        return $this->logFallback || parent::shouldBeLogged($status);
    }

    /*
     * The Simulator has no connection settings, so there is no sender to force:
     * log the From address the message was given.
     */
    protected function getSenderEmail()
    {
        return $this->phpMailer->From;
    }

    /*
     * The test screen compares this with the sender the admin picked. A
     * simulated send goes through no connection, so there is none to compare.
     */
    public function getSenderEmailFor($phpMailer)
    {
        return '';
    }

    protected function getExtraParams()
    {
        $extra = parent::getExtraParams();
        $extra['provider'] = 'Simulator';

        return $extra;
    }

    protected function postSend()
    {
        $returnResponse = [
            'response' => 'OK'
        ];

        $this->response = $returnResponse;
        return $this->handleResponse($this->response);
    }

    public function setSettings($settings)
    {
        $this->settings = $settings;
        return $this;
    }
}
