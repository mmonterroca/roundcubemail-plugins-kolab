<?php

namespace Kolab;

/**
 * This feature is responsible for handling delegation
 */
class Delegation extends Feature
{
    protected $context;
    protected $delegators;

    /**
     * Feature initialization
     */
    public function init()
    {
        if ($this->rc->task == 'login' || $this->rc->task == 'logout' || $this->rc->task == 'syncroton') {
            return;
        }

        // Check-recent action
        $this->plugin->add_hook('check_recent', [$this, 'checkRecentHook']);

        // Message-send action
        // Commented out because adding Sender/X-Sender header should be rather done in SMTP policy controller
        // $this->plugin->add_hook('message_before_send', [$this, 'messageBeforeSendHook']);

        // Calendar and Tasklist plugins
        $this->plugin->add_hook('message_load', [$this, 'messageLoadHook']);
        $this->plugin->add_hook('calendar_user_emails', [$this, 'calendarUserEmailsHook']);
        $this->plugin->add_hook('calendar_list_filter', [$this, 'calendarListFilterHook']);
        $this->plugin->add_hook('calendar_load_itip', [$this, 'calendarLoadItipHook']);
        $this->plugin->add_hook('tasklist_list_filter', [$this, 'tasklistListFilterHook']);

        // Enigma plugin
        $this->plugin->add_hook('enigma_user_identities', [$this, 'enigmaUserIdentitiesHook']);

        // Calendar/Tasklist plugin UI bindings
        $this->plugin->add_hook('ready', [$this, 'readyHook']);
    }

    /**
     * Check-recent action handler
     */
    public function checkRecentHook($args): array
    {
        // Checking for new messages shall be extended to Inbox folders of all
        // delegators if 'check_all_folders' is set to false.

        if ($this->rc->task != 'mail') {
            return $args;
        }

        if (!empty($args['all'])) {
            return $args;
        }

        $storage  = $this->rc->get_storage();
        $other_ns = $storage->get_namespace('other');
        $folders  = $storage->list_folders_subscribed('', '*', 'mail');

        foreach (array_keys($this->getDelegators()) as $email) {
            foreach ($other_ns as $ns) {
                $folder = $ns[0] . $email;
                if (in_array($folder, $folders) && !in_array($folder, $args['folders'])) {
                    $args['folders'][] = $folder;
                }
            }
        }

        return $args;
    }

    /**
     * Mail send action handler
     */
    public function messageBeforeSendHook($args)
    {
        // Checking headers of email being send, we'll add Sender: header
        // if mail is being sent on behalf of someone else

        /** @var \Mail_mime $msg */
        $msg = $args['message'];

        // Get sender's email address from the From: header
        $from = \rcube_mime::decode_address_list($msg->headers()['From'], 1, false, null, true);
        $from = $from[array_key_first($from)];

        // Add Sender: header with current user default identity
        foreach ($this->getDelegators() as $delegator) {
            if (in_array($from, $delegator['emails'])) {
                $identity = $this->rc->user->get_identity();
                $sender = format_email_recipient($identity['email'], $identity['name']);

                $msg->headers(['Sender' => $sender], false, true);
                break;
            }
        }

        return $args;
    }

    /**
     * E-mail message loading action
     */
    public function messageLoadHook($args): array
    {
        // This is a place where we detect delegate context.
        // So we can handle event invitations on behalf of a delegator

        /** @var \rcube_message $msg */
        $msg = $args['object'];

        // Skip invalid messages
        if (empty($msg->headers)) {
            return $args;
        }

        // Match delegators' addresses with the recipient address.
        // Roundcube sends invitations to every attendee separately,
        // but maybe there's a software which sends with CC header or many addresses in To:
        // TODO: We should probably do this only in delegators' folders

        $emails = \rcube_mime::decode_address_list($msg->get_header('to'), null, false, null, true);
        $delegators = $this->getDelegators();

        foreach ($emails as $email) {
            foreach ($delegators as $delegator_email => $delegator) {
                if (in_array($email, $delegator['emails'])) {
                    $this->rc->output->set_env('delegator_context', $delegator_email);
                    $this->plugin->include_script('js/delegation.js');
                    break;
                }
            }
        }

        return $args;
    }

    /**
     * calendar::get_user_emails() handler
     */
    public function calendarUserEmailsHook($args)
    {
        // In delegator context we'll use delegator's addresses instead of the current user addresses

        $this->filterEmails($args);
        return $args;
    }

    /**
     * calendar_driver::list_calendars() handler
     */
    public function calendarListFilterHook($args)
    {
        // In delegator context we'll use delegator's folders instead of the current user folders

        $this->filterFolders($args, 'calendars');
        return $args;
    }

    /**
     * tasklist_driver::get_lists() handler
     */
    public function tasklistListFilterHook($args)
    {
        // In delegator context we'll use delegator's folders instead of the current user folders

        $this->filterFolders($args, 'tasklists');
        return $args;
    }

    /**
     * calendar::load_itip() handler
     */
    public function calendarLoadItipHook($args)
    {
        // In delegator context we'll use delegator's address/name
        // for invitation responses

        $this->filterIdentities($args);
        return $args;
    }

    /**
     * Delegation support in Enigma plugin
     */
    public function enigmaUserIdentitiesHook($args): array
    {
        // Remove delegators' identities from the key generation form
        // TODO: Should we rather fetch email and aliases of the user?

        $delegators = $this->getDelegators();

        $args['identities'] = array_filter($args['identities'], function ($ident) use ($delegators) {
            foreach ($delegators as $delegator) {
                if (in_array($ident['email'], $delegator['emails'])) {
                    return false;
                }
            }

            return true;
        });

        return $args;
    }

    /**
     * Delegation support in Calendar/Tasks plugin UI
     */
    public function readyHook($args)
    {
        $this->plugin->require_plugin('libkolab');

        // Initialize handling of delegators' identities in event/task form

        if (
            $this->rc->output?->type == 'html'
            && ($this->rc->task == 'calendar' || $this->rc->task == 'tasks')
            && empty($_REQUEST['_framed'])
        ) {
            // $this->rc->output->set_env('namespace', $this->namespaceJS());
            $this->rc->output->set_env('delegators', $this->jsDelegatorsList());
            $this->plugin->include_script('js/delegation.js');
        }
    }

    /**
     * Set user identity according to delegator delegator
     *
     * @param array $args Reference to plugin hook arguments
     */
    protected function filterIdentities(&$args): void
    {
        $context = $this->getContext();

        if (!$context) {
            return;
        }

        $delegators = $this->getDelegators();
        $identities = $this->rc->user->list_emails();
        $emails = $delegators[$context]['emails'] ?? [];

        foreach ($identities as $ident) {
            if (in_array($ident['email'], $emails)) {
                $args['identity'] = $ident;
                return;
            }
        }

        // fallback to default identity
        $args['identity'] = array_shift($identities);
    }

    /**
     * Filter user emails according to delegator context
     *
     * @param array $args Reference to plugin hook arguments
     */
    protected function filterEmails(&$args): void
    {
        $context = $this->getContext();
        $delegators = $this->getDelegators();

        // try to derive context from the given user email
        if (!$context && !empty($args['emails'])) {
            if (($email = $args['emails'][0]) && isset($delegators[$email])) {
                $context = $email;
            }
        }

        // return delegator's addresses
        if ($context) {
            $args['emails'] = $delegators[$context]['emails'] ?? [];
            $args['abort']  = true;
        }
        // return only user addresses (exclude all delegators addresses)
        elseif (!empty($delegators)) {
            $identities = $this->rc->user->list_emails();
            $emails[] = $this->rc->user->get_username();

            foreach ($identities as $identity) {
                $emails[] = $identity['email'];
            }

            foreach ($delegators as $delegator) {
                $emails = array_diff($emails, $delegator['emails']);
            }

            $args['emails'] = array_unique($emails);
            $args['abort']  = true;
        }
    }

    /**
     * Filters list of calendar/task folders according to delegator context
     *
     * @param array $args Reference to plugin hook arguments
     */
    protected function filterFolders(&$args, $mode = 'calendars'): void
    {
        $context = $this->getContext();

        if (empty($context)) {
            return;
        }

        if ($mode == 'calendars') {
            $editable = $args['filter'] & \calendar_driver::FILTER_WRITEABLE;
            $active   = $args['filter'] & \calendar_driver::FILTER_ACTIVE;
            $personal = $args['filter'] & \calendar_driver::FILTER_PERSONAL;
            $shared   = $args['filter'] & \calendar_driver::FILTER_SHARED;
        } else {
            $editable = $args['filter'] & \tasklist_driver::FILTER_WRITEABLE;
            $active   = $args['filter'] & \tasklist_driver::FILTER_ACTIVE;
            $personal = $args['filter'] & \tasklist_driver::FILTER_PERSONAL;
            $shared   = $args['filter'] & \tasklist_driver::FILTER_SHARED;
        }

        $folders = [];

        foreach ($args['list'] as $folder) {
            if (isset($folder->ready) && !$folder->ready) {
                continue;
            }

            if ($editable && !$folder->editable) {
                continue;
            }

            if ($active && !$folder->storage->is_active()) {
                continue;
            }

            if ($personal || $shared) {
                $ns = $folder->get_namespace();

                if ($personal && $ns == 'personal') {
                    continue;
                } elseif ($personal && $ns == 'other') {
                    if ($folder->get_owner() != $context) {
                        continue;
                    }
                } elseif (!$shared || $ns != 'shared') {
                    continue;
                }
            }

            $folders[$folder->id] = $folder;
        }

        $args[$mode] = $folders;
        $args['abort'] = true;
    }

    /**
     * Return (set) current delegator context
     *
     * @return ?string Delegator UID
     */
    protected function getContext(): ?string
    {
        if (!$this->context) {
            $context = \rcube_utils::get_input_string('_context', \rcube_utils::INPUT_GPC);
            if ($context) {
                $delegators = $this->getDelegators();
                if (isset($delegators[$context])) {
                    $this->context = $context;
                }
            }
        }

        return $this->context;
    }

    /**
     * Get list of users that delegated the current user
     *
     * @return array<string, array> List of delegators indexed by delegator email
     */
    protected function getDelegators(): array
    {
        if ($this->delegators === null) {
            $this->delegators = [];

            if (in_array('delegation', (array) $this->rc->config->get('kolab-disabled-apis'))) {
                return [];
            }

            foreach (Client::getDelegators() as $delegator) {
                $this->delegators[$delegator->email] = [
                    'emails' => array_merge([$delegator->email], $delegator->aliases),
                    'name' => $delegator->name ?? '',
                ];
            }
        }

        return $this->delegators;
    }

    /**
     * List current user delegators in format compatible with Calendar plugin
     *
     * @return array List of delegators
     */
    public function jsDelegatorsList(): array
    {
        $result = [];

        foreach ($this->getDelegators() as $key => $delegator) {
            $result[$key] = [
                'emails' => ';' . implode(';', $delegator['emails']),
                'email'  => $delegator['emails'][0],
                'name'   => $delegator['name'],
            ];
        }

        return $result;
    }
}
