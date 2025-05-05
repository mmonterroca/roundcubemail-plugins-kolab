<?php

namespace Kolab;

/**
 * Provides access to global addressbook for recipient autocompletion.
 */
class Contacts extends Feature
{
    public const GAL_ID = 'Kolab-GAL';

    private $recur = false;

    /**
     * Feature initialization
     */
    public function init()
    {
        $this->plugin->add_hook('config_get', [$this, 'configGetHook']);
        $this->plugin->add_hook('addressbook_get', [$this, 'addressbookGetHook']);
    }

    /**
     * Handler for 'config_get' hook
     */
    public function configGetHook($args): array
    {
        if ($args['name'] != 'autocomplete_addressbooks' || $this->recur) {
            return $args;
        }

        // Get the original setting, use a temp flag to prevent from an infinite recursion
        $this->recur = true;
        $sources = $this->rc->config->get('autocomplete_addressbooks');
        $this->recur = false;

        $sources[] = self::GAL_ID;
        $args['result'] = $sources;

        return $args;
    }

    /**
     * Handler for 'addressbook_get' hook
     */
    public function addressbookGetHook($args): array
    {
        if ($args['id'] == self::GAL_ID) {
            $args['instance'] = new Contacts\GAL();
        }

        return $args;
    }
}
