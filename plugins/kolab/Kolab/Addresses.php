<?php

namespace Kolab;

/**
 * This feature replaces text input field with a select in the identity form.
 * The select will contain all email addresses available to the user
 * (including delegated ones).
 */
class Addresses extends Feature
{
    /**
     * Feature initialization
     */
    public function init()
    {
        if ($this->rc->task == 'settings') {
            $this->plugin->add_hook('identity_form', [$this, 'identityFormHook']);
        }
    }

    /**
     * Identity-form action handler
     */
    public function identityFormHook($args): array
    {
        // Hook to replace the plain text input field for email address by a drop-down list
        // with all email addresses (including aliases) available to the user

        $ident_level = intval($this->rc->config->get('identities_level', 0));

        // do nothing if email address modification is disabled
        if ($ident_level == 1 || $ident_level == 3) {
            return $args;
        }

        $emails = $this->getMyAddresses();

        // TODO: Use <optgroup> in the select to separate delegator's addresses

        if (!empty($emails)) {
            // Pre-select the main email address if not provided (new identity)
            if (empty($args['record']['email']) && !isset($_POST['_email'])) {
                $_POST['_email'] = $this->rc->get_user_email();
            }

            $args['form']['addressing']['content']['email'] = [
                'type' => 'select',
                'skip-empty' => true,
                'options' => array_combine($emails, $emails),
            ];
        }

        return $args;
    }

    /**
     * Get list of user email addresses, including delegated ones.
     *
     * @return array List of email addresses
     */
    protected function getMyAddresses(): array
    {
        $emails = Client::getMyAddresses();

        // Delegators' addresses
        foreach (Client::getDelegators() as $delegator) {
            $emails[] = $delegator->email;
            if (!empty($delegator->aliases)) {
                $emails = array_merge($emails, $delegator->aliases);
            }
        }

        $emails = array_unique($emails);
        sort($emails);

        return $emails;
    }
}
