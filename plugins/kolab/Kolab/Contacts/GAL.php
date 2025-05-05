<?php

namespace Kolab\Contacts;

use Kolab\Client;
use Kolab\Contacts;

/**
 * Kolab Global Addressbook for recipient autocmpletion
 */
class GAL extends \rcube_addressbook
{
    public $readonly = true;
    public $groups = false;


    #[\Override]
    public function get_name()
    {
        return Contacts::GAL_ID;
    }

    #[\Override]
    public function set_search_set($filter): void
    {
        // We do not expect this method to be used in autocomplete
        throw new \Exception("Not implemented");
    }

    #[\Override]
    public function get_search_set()
    {
        // We do not expect this method to be used in autocomplete
        throw new \Exception("Not implemented");
    }

    #[\Override]
    public function reset(): void
    {
        // We do not expect this method to be used in autocomplete
        throw new \Exception("Not implemented");
    }

    #[\Override]
    public function list_records($cols = null, $subset = 0, $nocount = false)
    {
        // We do not expect this method to be used in autocomplete
        throw new \Exception("Not implemented");
    }

    #[\Override]
    public function search($fields, $value, $mode = 0, $select = true, $nocount = false, $required = [])
    {
        // Note: we do not implement all possible search request modes and variants.
        //       We implement only the autocompletion search

        $result = new \rcube_result_set();

        if (!is_string($value) || !strlen($value)) {
            return $result;
        }

        $contacts = Client::getContacts($value, $this->page_size);

        foreach ($contacts as $contact) {
            $contact = (array) $contact;
            $contact['_type'] = 'person';

            $result->add($contact);
        }

        $result->count = count($contacts);

        return $result;
    }

    #[\Override]
    public function count()
    {
        // We do not expect this method to be used in autocomplete
        throw new \Exception("Not implemented");
    }

    #[\Override]
    public function get_result()
    {
        // We do not expect this method to be used in autocomplete
        throw new \Exception("Not implemented");
    }

    #[\Override]
    public function get_record($id, $assoc = false)
    {
        // We do not expect this method to be used in autocomplete
        throw new \Exception("Not implemented");
    }
}
