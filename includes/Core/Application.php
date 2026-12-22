<?php

namespace FluentMail\Includes\Core;

use ArrayAccess;
use FluentMail\App\Services\SecretMasker;
use FluentMail\Includes\View\View;
use FluentMail\Includes\Core\CoreTrait;
use FluentMail\Includes\Core\Container;
use FluentMail\Includes\Request\Request;
use FluentMail\Includes\Response\Response;
use FluentMail\Includes\Support\Arr;

final class Application extends Container
{
    use CoreTrait;

    private $policyNamespace = 'FluentMail\App\Http\Policies';

    private $handlerNamespace = 'FluentMail\App\Hooks\Handlers';

    private $controllerNamespace = 'FluentMail\App\Http\Controllers';

    public function __construct()
    {
        $this->setApplicationInstance();
        $this->registerPluginPathsAndUrls();
        $this->registerFrameworkComponents();
        $this->requireCommonFilesForRequest($this);

        load_plugin_textdomain('fluent-smtp', false, 'fluent-smtp/language/');

        /*
         * We are adding fluent-smtp/fluent-smtp.php at the top to load the wp_mail at the very first
         * There has no other way to load a specific plugin at the first.
         */
        add_filter('pre_update_option_active_plugins', function ($plugins) {
            $index = array_search('fluent-smtp/fluent-smtp.php', $plugins);
            if ($index !== false) {
                if ($index === 0) {
                    return $plugins;
                }
                unset($plugins[$index]);
                array_unshift($plugins, 'fluent-smtp/fluent-smtp.php');
            }
            return $plugins;
        });

        add_action('admin_notices', function () {
            if (!fluentMailCurrentUserCanManage()) {
                return;
            }

            $unreadable = [];

            foreach ((array) Arr::get(fluentMailGetSettings(), 'connections', []) as $connection) {
                $settings = (array) Arr::get($connection, 'provider_settings', []);

                if (SecretMasker::isUnreadable($settings)) {
                    $unreadable[] = Arr::get($connection, 'title') . ' (' . Arr::get($settings, 'sender_email') . ')';
                }
            }

            if (!$unreadable) {
                return;
            }

            ?>
            <div class="notice notice-warning fluentsmtp_urgent is-dismissible">
                <p>
                    <?php
                    /* translators: %s: the connections, for example "Other SMTP (hello@example.com)" */
                    echo esc_html(sprintf(__('FluentSMTP cannot read the saved password or API key of %s, because the security keys in wp-config.php changed.', 'fluent-smtp'), implode(', ', $unreadable)));
                    ?>
                    <a href="<?php echo esc_url(admin_url('options-general.php?page=fluent-mail#/connections')); ?>"><b><?php esc_html_e('Enter it again', 'fluent-smtp'); ?></b></a>
                </p>
                <?php if (!defined('FLUENTMAIL_ENCRYPT_KEY') || !defined('FLUENTMAIL_ENCRYPT_SALT')) : ?>
                    <p><?php esc_html_e('If this keeps happening, your host or a security plugin changes these keys. Add these two lines to wp-config.php before you enter the password again. FluentSMTP then uses its own keys, which do not change:', 'fluent-smtp'); ?></p>
                    <pre><?php
                        foreach (['FLUENTMAIL_ENCRYPT_KEY', 'FLUENTMAIL_ENCRYPT_SALT'] as $name) {
                            // New random values each time. They are not saved anywhere.
                            echo esc_html("define('" . $name . "', '" . wp_generate_password(64, false) . "');") . "\n";
                        }
                    ?></pre>
                <?php endif; ?>
            </div>
            <?php
        });
    }

    private function setApplicationInstance()
    {
        static::setInstance($this);
        $this->instance('app', $this);
        $this->instance(__CLASS__, $this);
    }
    private function registerPluginPathsAndUrls()
    {
        // Paths
        $this['path'] = FLUENTMAIL_PLUGIN_PATH;
        $this['path.app'] = FLUENTMAIL_PLUGIN_PATH . 'app/';
        $this['path.hooks'] = FLUENTMAIL_PLUGIN_PATH . 'app/Hooks/';
        $this['path.models'] = FLUENTMAIL_PLUGIN_PATH . 'app/models/';
        $this['path.includes'] = FLUENTMAIL_PLUGIN_PATH . 'includes/';
        $this['path.controllers'] = FLUENTMAIL_PLUGIN_PATH . 'app/Http/controllers/';
        $this['path.views'] = FLUENTMAIL_PLUGIN_PATH . 'app/views/';
        $this['path.admin.css'] = FLUENTMAIL_PLUGIN_PATH . 'assets/admin/css/';
        $this['path.admin.js'] = FLUENTMAIL_PLUGIN_PATH . 'assets/admin/js/';
        $this['path.public.css'] = FLUENTMAIL_PLUGIN_PATH . 'assets/public/css/';
        $this['path.public.js'] = FLUENTMAIL_PLUGIN_PATH . 'assets/public/js/';
        $this['path.assets'] = FLUENTMAIL_PLUGIN_PATH . 'assets/';

        // Urls
        $this['url'] = FLUENTMAIL_PLUGIN_URL;
        $this['url.app'] = FLUENTMAIL_PLUGIN_URL . 'app/';
        $this['url.assets'] = FLUENTMAIL_PLUGIN_URL . 'assets/';
        $this['url.public.css'] = FLUENTMAIL_PLUGIN_URL . 'assets/public/css/';
        $this['url.admin.css'] = FLUENTMAIL_PLUGIN_URL . 'assets/admin/css/';
        $this['url.public.js'] = FLUENTMAIL_PLUGIN_URL . 'assets/public/js/';
        $this['url.admin.js'] = FLUENTMAIL_PLUGIN_URL . 'assets/admin/js/';
        $this['url.assets.images'] = FLUENTMAIL_PLUGIN_URL . 'assets/images/';

    }

    private function registerFrameworkComponents()
    {
        $this->bind('FluentMail\Includes\View\View', function ($app) {
            return new View($app);
        });

        $this->alias('FluentMail\Includes\View\View', 'view');

        $this->singleton('FluentMail\Includes\Request\Request', function ($app) {
            return new Request($app, $_GET, $_POST, $_FILES);
        });

        $this->alias('FluentMail\Includes\Request\Request', 'request');

        $this->singleton('FluentMail\Includes\Response\Response', function ($app) {
            return new Response($app);
        });

        $this->alias('FluentMail\Includes\Response\Response', 'response');
    }

    /**
     * Require all the common files that needs to be loaded on each request
     *
     * @param Application $app [$app is being used inside required files]
     * @return void
     */
    private function requireCommonFilesForRequest($app)
    {
        // Require Application Bindings
        require_once($app['path.app'] . '/Bindings.php');

        // Require Global Functions
        require_once($app['path.app'] . '/Functions/helpers.php');

        // Require Action Hooks
        require_once($app['path.app'] . '/Hooks/actions.php');

        // Require Filter Hooks
        require_once($app['path.app'] . '/Hooks/filters.php');

        // Require Routes
        if (is_admin()) {
            require_once($app['path.app'] . '/Http/routes.php');
        }
    }
}
