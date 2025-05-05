<?php

namespace Kolab;

/**
 * This feature sets configuration options specific to logged in user.
 */
class Configuration extends Feature
{
    /**
     * Feature initialization
     */
    public function init()
    {
        $this->plugin->add_hook('startup', [$this, 'startupHook']);
    }

    /**
     * Startup hook handler
     */
    public function startupHook($args): array
    {
        $config = Client::getMyConfig();

        foreach ($config as $key => $value) {
            $mode = null;
            if (preg_match('/^merge:/', $key)) {
                $mode = 'merge';
                $key = substr($key, 6);
            }

            switch ($key) {
                case 'plugins':
                    foreach ($value as $plugin) {
                        // Note that kolab_2fa plugin does not work when kolab_auth plugin is disabled,
                        // it does not inject itself into authentication process. We may be able to fix
                        // that, but since in Kolab4 we use SSO this should not be an issue.
                        // The 2FA UI should still work.
                        // In the future we might move this UI into Cockpit or use companion app
                        // and drop the plugin completely.

                        if (!$this->rc->plugins->get_plugin($plugin)) {
                            $this->rc->plugins->load_plugin($plugin);
                        }
                    }

                    break;

                default:
                    if ($mode == 'merge') {
                        $orig_setting = $this->rc->config->get($key);

                        if (!empty($orig_setting) && is_array($orig_setting) && is_array($value)) {
                            $value = array_merge($orig_setting, $value);
                        }
                    }

                    $this->rc->config->set($key, $value);
            }

            switch ($key) {
                case 'skin':
                    if ($this->rc->output->type == 'html') {
                        $this->rc->output->set_skin($value);
                        $this->rc->output->set_env('skin', $value);
                    }
                    break;
            }
        }

        return $args;
    }
}
