<?php

return [
    'connections' => [],
    'mappings'    => [],
    'providers'   => [
        'tosend'      => [
            'key'      => 'tosend',
            'title'    => 'toSend',
            'image'    => fluentMailAssetUrl('images/provider-tosend.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your API key', 'fluent-smtp'),
                'doc'   => 'https://tosend.com/docs/guide/wordpress/',
                'steps' => [
                    sprintf(esc_html__('In the %s, add your sending domain and publish its DNS records. Wait until it shows Verified.', 'fluent-smtp'), '<a href="https://dash.tosend.com/" target="_blank" rel="noopener">' . esc_html__('toSend dashboard', 'fluent-smtp') . '</a>'),
                    sprintf(esc_html__('Open %s and create a sending key, not an Admin key. It is shown only once.', 'fluent-smtp'), '<a href="https://dash.tosend.com/app/api-keys" target="_blank" rel="noopener">' . esc_html__('API Keys', 'fluent-smtp') . '</a>'),
                    esc_html__('Paste it here and save.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'tosend',
            /*
             * toSend is made by the FluentSMTP team. It is listed first; the first-run
             * screen gives it its own row and the Add Connection grid a small
             * "Recommended" badge. Keep these facts in step with tosend.com/pricing:
             * a 30-day trial, not a free tier, and no deliverability claims.
             */
            'recommended'        => true,
            'recommended_text'   => __('Transactional and opt-in marketing email for WordPress sites.', 'fluent-smtp'),
            'recommended_points' => [
                __('30-day free trial', 'fluent-smtp'),
                __('5,000 emails, no card', 'fluent-smtp'),
                __('$5/month after', 'fluent-smtp'),
            ],
            /*
             * toSend and SES let one connection send as several From addresses, so the
             * Connections list offers to manage them from the row. The flag is static
             * because that list draws every row on load and must not call a provider's
             * API to find out whether a button belongs there; whether the account has a
             * verified domain to add senders on is still checked, but only once the
             * manager is opened for one connection.
             */
            'supports_additional_senders' => true,
            'options'  => [
                'sender_name'       => '',
                'sender_email'      => '',
                'force_from_name'   => 'no',
                'force_from_email'  => 'yes',
                'api_key'           => '',
                'key_store'         => 'db',
                'additional_senders' => []
            ],
            'note'     => '<a href="https://fluentsmtp.com/docs/set-up-tosend-in-fluent-smtp/" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to configure toSend with FluentSMTP.', 'fluent-smtp')
        ],
        'smtp'        => [
            'key'      => 'smtp',
            'title'    => __('SMTP Server', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-smtp.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Find your SMTP details', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/set-up-fluent-smtp-with-any-host-or-mailer/',
                'steps' => [
                    esc_html__('Look up the SMTP host, port and sign-in details in your email host\'s help pages or dashboard.', 'fluent-smtp'),
                    esc_html__('Use port 587 with TLS, or port 465 with SSL, unless your host says otherwise.', 'fluent-smtp'),
                    esc_html__('The username is often the full email address of the mailbox. Use an app password if your host uses 2-step sign-in.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'Smtp',
            'need_pro' => 'no',
            'is_smtp'  => true,
            'options'  => [
                'sender_name'      => '',
                'sender_email'     => '',
                'force_from_name'  => 'no',
                'force_from_email' => 'yes',
                'return_path'      => 'yes',
                'host'             => '',
                'port'             => '',
                'auth'             => 'yes',
                'username'         => '',
                'password'         => '',
                'auto_tls'         => 'yes',
                'encryption'       => 'none',
                'key_store'        => 'db'
            ],
            'note'     => '<a href="https://fluentsmtp.com/docs/set-up-fluent-smtp-with-any-host-or-mailer/" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to configure any SMTP with FluentSMTP.', 'fluent-smtp')
        ],
        'werkmail'    => [
            'key'      => 'werkmail',
            'title'    => 'Werkmail',
            'image'    => fluentMailAssetUrl('images/provider-werkmail.svg'),
            'provider' => 'werkmail',
            'need_pro' => 'no',
            'is_smtp'  => true,
            // Shown beside the form, as the steps to get the login it asks for.
            'help'     => [
                'title' => esc_html__('Create an SMTP login', 'fluent-smtp'),
                'doc'   => 'https://docs.werkmail.eu/smtp',
                'steps' => [
                    sprintf(esc_html__('In the %s, open the workspace that should send, then Settings and SMTP.', 'fluent-smtp'), '<a href="https://werkmail.eu/" target="_blank" rel="noopener">' . esc_html__('Werkmail dashboard', 'fluent-smtp') . '</a>'),
                    esc_html__('Add a login, pick the sending domain, and copy the password it shows once.', 'fluent-smtp'),
                    esc_html__('Paste the login and the password here and send a test mail. Werkmail refuses mail from a domain that is not verified in that workspace.', 'fluent-smtp'),
                ]
            ],
            /*
             * Werkmail takes mail on its submission port, so this is the plain
             * SMTP handler with the endpoint already filled in. Only the SMTP
             * login from the Werkmail dashboard has to be entered, which keeps
             * the suppression list, the content gate and the per-workspace
             * limits in force for everything WordPress sends.
             */
            'options'  => [
                'sender_name'      => '',
                'sender_email'     => '',
                'force_from_name'  => 'no',
                'force_from_email' => 'yes',
                'return_path'      => 'yes',
                'host'             => 'smtp.werkmail.eu',
                'port'             => '587',
                'auth'             => 'yes',
                'username'         => '',
                'password'         => '',
                'auto_tls'         => 'yes',
                'encryption'       => 'tls',
                'key_store'        => 'db'
            ],
            'note'     => '<a href="https://docs.werkmail.eu/smtp" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to create an SMTP login in Werkmail.', 'fluent-smtp')
        ],
        'ses'         => [
            'key'      => 'ses',
            'title'    => __('Amazon SES', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-aws-ses.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your AWS keys', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/set-up-amazon-ses-in-fluent-smtp/',
                'steps' => [
                    sprintf(esc_html__('In the %s, verify your sending domain or email address under Identities.', 'fluent-smtp'), '<a href="https://console.aws.amazon.com/ses/" target="_blank" rel="noopener">' . esc_html__('Amazon SES console', 'fluent-smtp') . '</a>'),
                    sprintf(esc_html__('In %s, create a user allowed ses:SendRawEmail. Add ses:ListIdentities and ses:GetSendQuota to show your senders and limits here.', 'fluent-smtp'), '<a href="https://console.aws.amazon.com/iam/" target="_blank" rel="noopener">' . esc_html__('IAM', 'fluent-smtp') . '</a>'),
                    esc_html__('Create an access key for that user (Application running outside AWS) and paste both keys here.', 'fluent-smtp'),
                    esc_html__('Pick the region where your identities are verified. A new SES account sends only to verified addresses until AWS moves it out of the sandbox in that region.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'AmazonSes',
            'supports_additional_senders' => true,
            'options'  => [
                'sender_name'      => '',
                'sender_email'     => '',
                'force_from_name'  => 'no',
                'force_from_email' => 'yes',
                'return_path'      => 'yes',
                'access_key'       => '',
                'secret_key'       => '',
                'region'           => 'us-east-1',
                'key_store'        => 'db'
            ],
            'regions'  => [
                'us-east-1'      => __('US East (N. Virginia)', 'fluent-smtp'),
                'us-east-2'      => __('US East (Ohio)', 'fluent-smtp'),
                'us-west-1'      => __('US West (N. California)', 'fluent-smtp'),
                'us-west-2'      => __('US West (Oregon)', 'fluent-smtp'),
                'ca-central-1'   => __('Canada (Central)', 'fluent-smtp'),
                'ca-west-1'      => __('Canada West (Calgary)', 'fluent-smtp'),
                'eu-west-1'      => __('EU (Ireland)', 'fluent-smtp'),
                'eu-west-2'      => __('EU (London)', 'fluent-smtp'),
                'eu-west-3'      => __('Europe (Paris)', 'fluent-smtp'),
                'eu-central-1'   => __('EU (Frankfurt)', 'fluent-smtp'),
                'eu-south-1'     => __('Europe (Milan)', 'fluent-smtp'),
                'eu-south-2'     => __('Europe (Spain)', 'fluent-smtp'),
                'eu-north-1'     => __('Europe (Stockholm)', 'fluent-smtp'),
                'eu-central-2'   => __('Europe (Zurich)', 'fluent-smtp'),
                'eusc-de-east-1' => __('EU Sovereign Cloud (Germany, Brandenburg)', 'fluent-smtp'),
                'ap-south-1'     => __('Asia Pacific (Mumbai)', 'fluent-smtp'),
                'ap-south-2'     => __('Asia Pacific (Hyderabad)', 'fluent-smtp'),
                'ap-southeast-3' => __('Asia Pacific (Jakarta)', 'fluent-smtp'),
                'ap-southeast-5' => __('Asia Pacific (Malaysia)', 'fluent-smtp'),
                'ap-northeast-2' => __('Asia Pacific (Seoul)', 'fluent-smtp'),
                'ap-southeast-1' => __('Asia Pacific (Singapore)', 'fluent-smtp'),
                'ap-southeast-2' => __('Asia Pacific (Sydney)', 'fluent-smtp'),
                'ap-southeast-4' => __('Asia Pacific (Melbourne)', 'fluent-smtp'),
                'ap-northeast-1' => __('Asia Pacific (Tokyo)', 'fluent-smtp'),
                'ap-northeast-3' => __('Asia Pacific (Osaka)', 'fluent-smtp'),
                'ap-east-2'      => __('Asia Pacific (Taipei)', 'fluent-smtp'),
                'ap-southeast-6' => __('Asia Pacific (New Zealand)', 'fluent-smtp'),
                'ap-southeast-7' => __('Asia Pacific (Thailand)', 'fluent-smtp'),
                'sa-east-1'      => __('South America (São Paulo)', 'fluent-smtp'),
                'mx-central-1'   => __('Mexico (Central)', 'fluent-smtp'),
                'me-south-1'     => __('Middle East (Bahrain)', 'fluent-smtp'),
                'me-central-1'   => __('Middle East (UAE)', 'fluent-smtp'),
                'il-central-1'   => __('Israel (Tel Aviv)', 'fluent-smtp'),
                'us-gov-west-1'  => __('AWS GovCloud (US-West)', 'fluent-smtp'),
                'us-gov-east-1'  => __('AWS GovCloud (US-East)', 'fluent-smtp'),
                'af-south-1'     => __('Africa (Cape Town)', 'fluent-smtp'),
                'cn-northwest-1' => __('China (Ningxia)', 'fluent-smtp')
            ],
            'note'     => '<a href="https://fluentsmtp.com/docs/set-up-amazon-ses-in-fluent-smtp/" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to configure Amazon SES with FluentSMTP.', 'fluent-smtp')
        ],
        'mailgun'     => [
            'key'      => 'mailgun',
            'title'    => __('Mailgun', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-mailgun.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your API key', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/configure-mailgun-in-fluent-smtp-to-send-emails/',
                'steps' => [
                    sprintf(esc_html__('Add and verify your sending domain under %s.', 'fluent-smtp'), '<a href="https://app.mailgun.com/mg/sending/domains" target="_blank" rel="noopener">' . esc_html__('Domains', 'fluent-smtp') . '</a>'),
                    esc_html__('Enter the domain exactly as Mailgun lists it, such as mg.example.com.', 'fluent-smtp'),
                    sprintf(esc_html__('Create a sending key for that domain (Domains → your domain → Sending keys), or an API key under %s.', 'fluent-smtp'), '<a href="https://app.mailgun.com/settings/api_security" target="_blank" rel="noopener">' . esc_html__('API Security', 'fluent-smtp') . '</a>'),
                    esc_html__('Pick the region, US or EU, that your domain is in.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'Mailgun',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'return_path'     => 'yes',
                'api_key'         => '',
                'domain_name'     => '',
                'key_store'       => 'db',
                'region'          => 'us'
            ],
            'note'     => '<a href="https://fluentsmtp.com/docs/configure-mailgun-in-fluent-smtp-to-send-emails/" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to configure Mailgun with FluentSMTP.', 'fluent-smtp')
        ],
        'sendgrid'    => [
            'key'      => 'sendgrid',
            'title'    => __('SendGrid', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-sendgrid.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your API key', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/set-up-the-sendgrid-driver-in-fluent-smtp/',
                'steps' => [
                    esc_html__('Authenticate your sending domain under Settings → Sender Authentication.', 'fluent-smtp'),
                    sprintf(esc_html__('Create an %s with Mail Send permission. It needs nothing else.', 'fluent-smtp'), '<a href="https://app.sendgrid.com/settings/api_keys" target="_blank" rel="noopener">' . esc_html__('API key', 'fluent-smtp') . '</a>'),
                    esc_html__('Pick EU as the API region only if your account uses EU data residency. Then paste the key and save.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'SendGrid',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'api_key'         => '',
                'key_store'       => 'db',
                'region'          => 'global'
            ],
            'note'     => '<a href="https://fluentsmtp.com/docs/set-up-the-sendgrid-driver-in-fluent-smtp/" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to configure SendGrid with FluentSMTP.', 'fluent-smtp')
        ],
        'sendinblue'  => [
            'key'      => 'sendinblue',
            'title'    => __('Sendinblue', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-sendinblue.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your API key', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/setting-up-sendinblue-mailer-in-fluent-smtp/',
                'steps' => [
                    esc_html__('Add and authenticate your sending domain in Brevo.', 'fluent-smtp'),
                    sprintf(esc_html__('Create an %s under Settings → SMTP & API. An SMTP key will not work here.', 'fluent-smtp'), '<a href="https://app.brevo.com/settings/keys/api" target="_blank" rel="noopener">' . esc_html__('API key', 'fluent-smtp') . '</a>'),
                    esc_html__('Paste it here and save. If Brevo blocks the request, add your server\'s IP under Settings → Security → Authorized IPs.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'SendInBlue',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'api_key'         => '',
                'key_store'       => 'db'
            ],
            'note'     => '<a href="https://fluentsmtp.com/docs/setting-up-sendinblue-mailer-in-fluent-smtp/" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to configure Sendinblue with FluentSMTP.', 'fluent-smtp')
        ],
        'sparkpost'   => [
            'key'      => 'sparkpost',
            'title'    => __('SparkPost', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-sparkpost.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your API key', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/configure-sparkpost-in-fluent-smtp-to-send-emails/',
                'steps' => [
                    esc_html__('Add and verify a sending domain in SparkPost.', 'fluent-smtp'),
                    esc_html__('Create an API key with Transmissions: Read/Write permission, at app.sparkpost.com, or app.eu.sparkpost.com for an EU account.', 'fluent-smtp'),
                    esc_html__('Pick the Account Region your SparkPost account was created in, US or EU, then paste the key and save.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'SparkPost',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'api_key'         => '',
                'mail_type'       => 'transactional',
                'region'          => 'us',
                'key_store'       => 'db'
            ],
            'note'     => '<a href="https://fluentsmtp.com/docs/configure-sparkpost-in-fluent-smtp-to-send-emails/" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to configure SparkPost with FluentSMTP.', 'fluent-smtp')
        ],
        'pepipost'    => [
            'key'      => 'pepipost',
            'title'    => __('Netcore Email API, formerly Pepipost', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-netcore.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your API key', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/set-up-the-pepipost-mailer-in-fluent-smtp/',
                'steps' => [
                    esc_html__('Add and verify your sending domain in Netcore Email.', 'fluent-smtp'),
                    esc_html__('Go to Settings → Integrations → API and generate a key with Send email permission. It is shown only once.', 'fluent-smtp'),
                    esc_html__('Paste it here and save. A new key can take 20 minutes to work.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'PepiPost',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'api_key'         => '',
                'key_store'       => 'db'
            ],
            'note'     => '<a href="https://fluentsmtp.com/docs/set-up-the-pepipost-mailer-in-fluent-smtp/" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to configure Netcore (formerly Pepipost) with FluentSMTP.', 'fluent-smtp')
        ],
        'postmark'    => [
            'key'      => 'postmark',
            'title'    => __('Postmark', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-postmark.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your API token', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/configure-postmark-in-fluent-smtp-to-send-emails/',
                'steps' => [
                    esc_html__('Add a sender signature, or verify your domain, in Postmark.', 'fluent-smtp'),
                    sprintf(esc_html__('Open your server in %s, then its API Tokens tab.', 'fluent-smtp'), '<a href="https://account.postmarkapp.com/servers" target="_blank" rel="noopener">' . esc_html__('Servers', 'fluent-smtp') . '</a>'),
                    esc_html__('Copy the Server API token, not the Account token, and paste it here.', 'fluent-smtp'),
                    esc_html__('Leave Message Stream as outbound unless you made another stream.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'Postmark',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'track_opens'     => 'no',
                'track_links'     => 'no',
                'api_key'         => '',
                'message_stream'  => 'outbound',
                'key_store'       => 'db'
            ],
            'note'     => '<a href="https://fluentsmtp.com/docs/configure-postmark-in-fluent-smtp-to-send-emails/" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to configure Postmark with FluentSMTP.', 'fluent-smtp')
        ],
        'elasticmail' => [
            'key'      => 'elasticmail',
            'title'    => __('Elastic Email', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-elastic-email.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your API key', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/configure-elastic-email-in-fluent-smtp/',
                'steps' => [
                    esc_html__('Add and verify your sending domain in Elastic Email.', 'fluent-smtp'),
                    sprintf(esc_html__('In %s, create a key with custom permissions to send email (Send Http) and to view the account. It is shown only once.', 'fluent-smtp'), '<a href="https://app.elasticemail.com/" target="_blank" rel="noopener">' . esc_html__('Settings → API', 'fluent-smtp') . '</a>'),
                    esc_html__('Paste it here and save.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'ElasticMail',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'api_key'         => '',
                'mail_type'       => 'transactional',
                'key_store'       => 'db'
            ],
            'note'     => '<a href="https://fluentsmtp.com/docs/configure-elastic-email-in-fluent-smtp/" target="_blank" rel="noopener">' . __('Read the documentation', 'fluent-smtp') . '</a>' . __(' for how to configure Elastic Email with FluentSMTP.', 'fluent-smtp')
        ],
        'smtp2go'     => [
            'key'      => 'smtp2go',
            'title'    => __('SMTP2GO', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-smtp2go.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your API key', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/configure-smtp2go-in-fluentsmtp-to-send-emails/',
                'steps' => [
                    esc_html__('Add and verify your sender domain in SMTP2GO.', 'fluent-smtp'),
                    sprintf(esc_html__('Create a key under %s.', 'fluent-smtp'), '<a href="https://app.smtp2go.com/sending/apikeys/" target="_blank" rel="noopener">' . esc_html__('Sending → API Keys', 'fluent-smtp') . '</a>'),
                    esc_html__('Paste it here. Keep API Region on Global, or pick the region nearest your server.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'Smtp2Go',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'api_key'         => '',
                'key_store'       => 'db',
                'region'          => 'global'
            ]
        ],
        'gmail'       => [
            'key'      => 'gmail',
            'title'    => __('Gmail or Google Workspace', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-gmail-google-workspace.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your Google API keys', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/connect-gmail-or-google-workspace-emails-with-fluentsmtp/',
                'steps' => [
                    sprintf(esc_html__('Create a project in the %s and enable the Gmail API.', 'fluent-smtp'), '<a href="https://console.cloud.google.com/" target="_blank" rel="noopener">' . esc_html__('Google Cloud Console', 'fluent-smtp') . '</a>'),
                    esc_html__('Set up Google Auth Platform (OAuth consent screen). For an External app, publish it: in Testing, access expires after 7 days.', 'fluent-smtp'),
                    esc_html__('Create an OAuth client of type Web application, and add the Authorized Redirect URI shown here to it.', 'fluent-smtp'),
                    esc_html__('Paste the client ID and secret, click Authenticate with Google, then paste the code into Access Token and save.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'Gmail',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'return_path'     => 'yes',
                'key_store'       => 'db',
                'client_id'       => '',
                'client_secret'   => '',
                'auth_token'      => '',
                'access_token'    => '',
                'refresh_token'   => ''
            ],
            'note'     => __('Gmail/Google Workspace is not recommended for sending mass marketing emails.', 'fluent-smtp')
        ],
        'outlook'     => [
            'key'      => 'outlook',
            'title'    => __('Outlook or Office 365', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-microsoft.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your Microsoft app keys', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/setup-outlook-with-fluentsmtp/',
                'steps' => [
                    sprintf(esc_html__('In the %s, open Entra ID → App registrations → New registration. Pick any Entra ID tenant plus personal Microsoft accounts; for Single tenant, enter its Directory (tenant) ID here.', 'fluent-smtp'), '<a href="https://entra.microsoft.com/" target="_blank" rel="noopener">' . esc_html__('Microsoft Entra admin center', 'fluent-smtp') . '</a>'),
                    esc_html__('Add the App Callback URL shown here as a Web redirect URI.', 'fluent-smtp'),
                    esc_html__('Under API permissions, add Microsoft Graph delegated permissions Mail.Send and Mail.Send.Shared. Under Certificates & secrets, create a client secret and copy its Value, not the Secret ID.', 'fluent-smtp'),
                    esc_html__('Paste the client ID and secret Value, click Authenticate with Office365, then paste the code into Access Token and save.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'Outlook',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'return_path'     => 'yes',
                'key_store'       => 'db',
                'client_id'       => '',
                'client_secret'   => '',
                'tenant_id'       => '',
                'auth_token'      => '',
                'access_token'    => '',
                'refresh_token'   => ''
            ],
            'note'     => __('Outlook/Office365 is not recommended for sending mass marketing emails.', 'fluent-smtp')
        ],
        /*
         * The token link pre-fills Cloudflare's token form (account-token template URL,
         * developers.cloudflare.com/fundamentals/api/how-to/account-owned-token-template/).
         * 5df633d6b41c42bcaf5b4a62b9d14b64 is the public ID of the "Email Sending Write"
         * permission group, the same for every account; not a secret. An ID Cloudflare
         * does not know shows a notice in the form, and the user picks it by hand.
         */
        'cloudflare'  => [
            'key'      => 'cloudflare',
            'title'    => __('Cloudflare Email', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-cloudflare.svg'),
            // Shown beside the form, as the steps to get the keys it asks for.
            'help'     => [
                'title' => esc_html__('Get your API token', 'fluent-smtp'),
                'doc'   => 'https://fluentsmtp.com/docs/configure-cloudflare-email-in-fluent-smtp/',
                'steps' => [
                    esc_html__('In Compute → Email Service → Email Sending, onboard your sending domain. It must use Cloudflare DNS.', 'fluent-smtp'),
                    sprintf(esc_html__('Open %s. It opens the token form with Email Sending Write filled in: pick the account, keep Entire Account, and create it.', 'fluent-smtp'), '<a href="https://dash.cloudflare.com/?to=/:account/api-tokens&permissionGroupKeys=%5B%7B%22key%22%3A%225df633d6b41c42bcaf5b4a62b9d14b64%22%2C%22type%22%3A%22edit%22%7D%5D&name=FluentSMTP" target="_blank" rel="noopener">' . esc_html__('Create a Cloudflare API token', 'fluent-smtp') . '</a>'),
                    esc_html__('Paste the token and the Account ID of the same account. In the dashboard, press Ctrl/Cmd+K and search Copy account ID.', 'fluent-smtp'),
                ]
            ],
            'provider' => 'Cloudflare',
            'options'  => [
                'sender_name'     => '',
                'sender_email'    => '',
                'force_from_name' => 'no',
                'api_key'         => '',
                'account_id'      => '',
                'key_store'       => 'db'
            ]
        ],
        'default'     => [
            'key'      => 'default',
            'title'    => __('PHP mail()', 'fluent-smtp'),
            'image'    => fluentMailAssetUrl('images/provider-php.svg'),
            'provider' => 'DefaultMail',
            'options'  => [
                'sender_name'      => '',
                'sender_email'     => '',
                'force_from_name'  => 'no',
                'force_from_email' => 'yes',
                'return_path'      => 'yes',
                'key_store'        => 'db'
            ],
            'note'     => __('The Default option does not use SMTP or an email service, so it will not improve email delivery on your site.', 'fluent-smtp')
        ],
    ],
    /*
     * Every key the General Settings form binds a control to has to be here, whether or
     * not it has ever been saved. The form's switches are 'yes'/'no' switches, and an
     * absent key reaches them as undefined, which Element Plus rejects at render time
     * ("model-value must be active-value or inactive-value") and which the form then
     * writes back over the setting.
     */
    'misc'        => [
        'log_emails'              => 'yes',
        'log_saved_interval_days' => '14',
        'disable_fluentcrm_logs'  => 'no',
        'simulate_emails'         => 'no',
        'send_as_text'            => 'no',
        'default_connection'      => '',
        'fallback_connection'     => ''
    ]
];
