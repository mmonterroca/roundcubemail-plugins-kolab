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

                case 'debug':
                    $this->setDebug($value);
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
     * Enable debug logging for the current user
     */
    private function setDebug($mode = ''): void
    {
        if (!$mode) {
            return;
        }

        if (defined('KOLAB_SYNC_START') && !str_contains($mode, 'syncroton')) {
            return;
        }

        if (defined('RCMAIL_VERSION') && !str_contains($mode, 'roundcube')) {
            return;
        }

        if (defined('FILE_API_START') && !str_contains($mode, 'chwala')) {
            return;
        }

        $opts = [
            'activesync_debug',
            'dav_debug',
            'imap_debug',
            'kolab_debug',
            'ldap_debug',
            'oauth_debug',
            'redis_debug',
            'smtp_debug',
            'sql_debug',
            'performance_stats',
        ];

        foreach ($opts as $key) {
            $this->rc->config->set($key, true);
        }

        if (class_exists('kolab_sync_logger')) {
            // We have to set activesync_debug mode directly on the logger, as the framework is already initialized
            if ($this->rc->logger) {
                $this->rc->logger->mode = \kolab_sync_logger::DEBUG;
            }
            // Same goes for the storage debug mode (IMAP)
            if ($this->rc->storage) {
                $this->rc->storage->set_debug(true);
            }
        }

        // SQL debug need to be set directly on DB object. Setting config variable will not work here
        // because the object is already initialized/configured
        if ($db = $this->rc->get_dbh()) {
            $db->set_debug(true);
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
