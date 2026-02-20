<?php

namespace Kolab;

/**
 * Adds a link to the Kolab Cockpit in the task menu
 */
class CockpitLink extends Feature
{
    /**
     * Feature initialization.
     */
    public function init()
    {
        $this->plugin->add_hook('ready', [$this, 'readyHook']);
    }

    /**
     * Ready hook handler
     */
    public function readyHook($args): array
    {
        // Note: Under Syncroton output might not be set
        if ($this->rc->output?->type !== 'html' || !empty($this->rc->output?->env['framed'])) {
            return $args;
        }

        $url = $this->rc->config->get('kolab_cockpit_url');

        if (empty($url)) {
            return $args;
        }

        // Add the button
        $this->plugin->add_button([
            'command'    => 'cockpit',
            'class'      => 'button-cockpit',
            'classsel'   => 'button-cockpit button-selected',
            'innerclass' => 'button-inner',
            'label'      => 'kolab.account',
            'type'       => 'link',
        ], 'taskbar');

        // Register button image and action
        $this->rc->output->add_footer(
            "<style>#taskmenu a.button-cockpit:before { content: \"\\f007\"; }</style>"
            . "<script>rcmail.register_command('cockpit', () => location.href = '$url', true)</script>"
        );

        return $args;
    }
}
