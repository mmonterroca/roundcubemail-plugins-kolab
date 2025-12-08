<?php

namespace Kolab;

use html;
use rcube_cache;
use rcube_utils;

/**
 * Provides "Login as" feature.
 */
class Helpdesk extends Feature
{
    private $active = false;
    private $allowed_tasks = [];
    private $helpdesk_request = false;

    /**
     * Feature initialization
     */
    public function init()
    {
        // Handle the Login-as (OAuth) request from Cockpit
        if ($this->rc->task == 'login' && $this->rc->action == 'oauth' && !empty($_GET['helpdesk'])) {
            $this->oauthRequest();
        }

        $this->plugin->add_hook('startup', [$this, 'startupHook']);
        $this->plugin->add_hook('login_after', [$this, 'loginAfterHook']);
        $this->plugin->add_hook('render_page', [$this, 'renderPageHook']);
        $this->plugin->add_hook('oauth_login', [$this, 'oauthLoginHook']);

        $this->active = !empty($_SESSION['kolab_helpdesk']);
    }

    /**
     * Handler for 'login_after' hook
     */
    public function loginAfterHook($args): array
    {
        // If OAuth request is successful, save the helpdesk mode flag for the whole session.
        // We can't do this from 'oauth_login' because the session is reset after it.
        if ($this->active) {
            $_SESSION['kolab_helpdesk'] = true;
        }

        return $args;
    }

    /**
     * Handler for 'oauth_login' hook (triggered on a successful OAuth logon).
     */
    public function oauthLoginHook($args): array
    {
        $this->active = $this->helpdesk_request;

        return $args;
    }

    /**
     * Handle Login-as OAuth request initiated in the Cockpit
     */
    private function oauthRequest(): void
    {
        // Warning: Cockpit must use the same cache db and prefix
        $cache = rcube_cache::factory('db', null, 'kolab', 30, false);
        $code = rcube_utils::get_input_string('code', rcube_utils::INPUT_GET);
        $key = 'helpdesk.' . md5($_GET['code']);

        if ($data = $cache->get($key)) {
            $data = json_decode($data);

            $_SESSION['oauth_state'] = $data->state;
            $_SESSION['oauth_nonce'] = $data->nonce;

            $cache->remove($key);

            $this->helpdesk_request = true;
        }
    }

    /**
     * Handler for 'render_page' hook.
     */
    public function renderPageHook($args): array
    {
        // Add helpdesk mode marker to the page
        if ($this->active && $this->rc->task != 'login' && empty($_REQUEST['_framed'])) {
            $style = implode('; ', [
                'position: absolute',
                'top: 0',
                'right: 0',
                'background: rgba(255, 255, 0, 0.6)',
                'color: #444',
                'font-size: small',
                'padding: 0.2em',
            ]);

            $this->rc->output->add_footer(html::div(['style' => $style], $this->rc->Q($this->rc->get_user_email())));

            // Disable forbidden task buttons in taskbar
            if (!empty($this->allowed_tasks)) {
                $json = json_encode($this->allowed_tasks);
                $script = <<<END
                    \$('#taskmenu > a, #taskmenu .action-buttons > a').filter(function() {
                        var task = 'notask', ev = \$(this).attr('onclick');
                        if (ev && ev.match(/'switch-task','([a-z]+)'/)) {
                            // built-in commands
                            task = RegExp.\$1;
                        } else if (ev && ev.match(/rcmail.command\('([a-z]+)'/)) {
                            // plugin commands
                            task = RegExp.\$1;
                        }
                        return !{$json}.includes(task);
                    }).remove();
                    END;

                $this->rc->output->add_script($script, 'docready');
            }
        }

        return $args;
    }

    /**
     * Handler for 'startup' hook
     */
    public function startupHook($args): array
    {
        // Check task permissions when logged-in as another user
        if ($this->active && $args['task'] != 'login' && $args['task'] != 'logout') {
            $allowed = (array) $this->rc->config->get('kolab_helpdesk_allowed_tasks');
            if (!empty($allowed)) {
                $allowed[] = 'logout';

                // Access to the request task is forbidden, redirect to the first task on the list
                if (!in_array($args['task'], $allowed)) {
                    header('Location: ?_task=' . array_first($allowed));
                    die;
                }

                // Add script that will remove disabled taskbar buttons (via 'render_page' hook)
                $this->allowed_tasks = $allowed;
            }
        }

        return $args;
    }
}
