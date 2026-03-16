<?php

namespace Kolab;

/**
 * Provides user autocompletion for some inputs that expect a user identifier (email).
 * For example folder sharing forms
 */
class Users extends Feature
{
    /**
     * Feature initialization
     */
    public function init()
    {
        if (in_array($this->rc->task, ['settings', 'calendar', 'tasks', 'addressbook'])) {
            $this->plugin->add_hook('ready', [$this, 'readyHook']);
            $this->plugin->add_hook('render_page', [$this, 'renderPageHook']);
        }
    }

    /**
     * Handler for 'ready' hook
     */
    public function readyHook($args): array
    {
        if (in_array('user-search', (array) $this->rc->config->get('kolab-disabled-apis'))) {
            return $args;
        }

        $action = $args['task'] . '/' . $args['action'];

        // Intercept the user autocompletion request
        $autocomplete_actions = [
            'settings/plugin.acl-autocomplete',
        ];

        if (in_array($action, $autocomplete_actions)) {
            $this->autocompleteHandler();
        }

        return $args;
    }

    /**
     * Handler for 'render_page' hook
     */
    public function renderPageHook($args): array
    {
        if (
            $args['write'] === false // rendering of sub-pages
            || !in_array($this->rc->task, ['settings', 'calendar', 'tasks', 'addressbook'])
            || in_array('user-search', (array) $this->rc->config->get('kolab-disabled-apis'))
        ) {
            return $args;
        }

        // In some places the autocompletion is initialized only when a specific env variable is set
        // 'acl' plugin
        $this->rc->output->set_env('acl_users_source', 'kolab4');
        // 'libkolab' plugin: Sharing tab for DAV folders
        $this->rc->output->set_env('kolab_autocomplete', 'kolab4');

        // Register some extra info for the client side
        $this->rc->output->set_env('autocomplete_max', (int) $this->rc->config->get('autocomplete_max', 15));
        $this->rc->output->set_env('autocomplete_min_length', $this->rc->config->get('autocomplete_min_length'));
        $this->rc->output->add_label('autocompletechars', 'autocompletemore');

        return $args;
    }

    /**
     * User autocompletion request handler
     */
    public function autocompleteHandler(): void
    {
        $search = \rcube_utils::get_input_string('_search', \rcube_utils::INPUT_GPC, true);
        $reqid = \rcube_utils::get_input_string('_reqid', \rcube_utils::INPUT_GPC);

        $max = (int) $this->rc->config->get('autocomplete_max', 15);
        $email = $this->rc->get_user_email();
        $users = [];

        foreach (Client::getUsers($search, $max) as $user) {
            if ($user->email == $email) {
                continue;
            }

            $users[] = [
                'name' => $user->email,
                'display' => \format_email_recipient($user->email, $user->name),
                'type' => null, // or 'group'
            ];
        }

        $this->rc->output->command('ksearch_query_results', $users, $search, $reqid);
        $this->rc->output->send();
    }
}
