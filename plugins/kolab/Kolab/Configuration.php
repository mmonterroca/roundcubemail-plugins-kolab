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
        $this->plugin->add_hook('ready', [$this, 'readyHook']);
    }

    /**
     * Apply configuration overlay
     */
    private function applyConfigurationOverlays($overlays): void
    {
        $overlaySettings = (array) $this->rc->config->get('configuration-overlays');

        foreach ($overlays as $overlay) {
            if (!array_key_exists($overlay, $overlaySettings)) {
                \rcube::raise_error("Can't find configuration overlay: $overlay", true);
                continue;
            }

            $this->applyConfiguration($overlaySettings[$overlay]);
        }
    }

    /**
     * Apply configuration
     */
    private function applyConfiguration($config): void
    {
        foreach ($config as $key => $value) {
            $mode = null;
            if (preg_match('/^merge:/', $key)) {
                $mode = 'merge';
                $key = substr($key, 6);
            }

            switch ($key) {
                case 'kolab-configuration-overlays':
                    $this->applyConfigurationOverlays($value);
                    continue 2;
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

                case 'skin':
                    if ($this->rc->output->type == 'html') {
                        $this->rc->output->set_skin($value);
                        $this->rc->output->set_env('skin', $value);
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
        }
    }

    /**
     * Startup hook handler
     */
    public function startupHook($args): array
    {
        // For Kolab Syncroton we have to use the 'ready' hook.
        if ($args['task'] != 'syncroton') {
            $this->applyConfiguration(Client::getMyConfig());
        }

        return $args;
    }

    /**
     * Ready hook handler
     */
    public function readyHook($args): array
    {
        // For Kolab Syncroton we have to use the 'ready' hook. In 'startup' hook
        // user is not yet authenticated.
        if ($args['task'] == 'syncroton') {
            $this->applyConfiguration(Client::getMyConfig());
        }

        return $args;
    }
}
