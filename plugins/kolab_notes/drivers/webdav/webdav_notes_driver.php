<?php

/**
 * Kolab notes driver for WebDAV
 *
 * @author Aleksander Machniak <machniak@apheleia-it.ch>
 *
 * Copyright (C) 2014-2026, Apheleia IT <contact@apheleia-it.ch>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/../kolab/kolab_notes_driver.php';

class webdav_notes_driver extends kolab_notes_driver
{
    public $subscriptions = false;

    protected $storage;
    protected $tags;

    /**
     * Driver constructor.
     *
     * @param kolab_notes $plugin Plugin object
     */
    public function __construct($plugin)
    {
        parent::__construct($plugin);

        // Initialize the WebDAV storage
        $url = $this->rc->config->get('kolab_notes_webdav_server', 'http://localhost');
        $url = str_replace('%u', $_SESSION['username'], $url);

        $this->storage = new kolab_storage_dav($url);
    }

    /**
     * Read available folders for the current user and store them internally
     */
    private function _read_lists($force = false)
    {
        // already read sources
        if (isset($this->lists) && !$force) {
            return $this->lists;
        }

        $folders = $this->storage->get_folders('note');

        // find default folder
        $default_index = 0;
        foreach ($folders as $i => $folder) {
            if ($folder->default) {
                $default_index = $i;
            }
        }

        // put default folder on top of the list
        if ($default_index > 0) {
            $default_folder = $folders[$default_index];
            unset($folders[$default_index]);
            array_unshift($folders, $default_folder);
        }

        $this->lists = $this->folders = [];

        foreach ($folders as $folder) {
            $item = $this->folder_props($folder);
            $this->lists[$item['id']] = $item;
            $this->folders[$item['id']] = $folder;
        }
    }

    /**
     * Get a list of available folders from this source
     *
     * @return array List of note folders
     */
    public function get_lists(&$tree = null)
    {
        $this->_read_lists();

        // attempt to create a default folder for this user
        if (empty($this->lists)) {
            $folder = ['name' => 'Notes', 'type' => 'note'];
            if ($this->storage->folder_update($folder)) {
                $this->_read_lists(true);
            }
        }

        $folders = [];
        $lists = [];

        foreach ($this->lists as $id => $list) {
            if (!empty($this->folders[$id])) {
                $folders[] = $this->folders[$id];
            }
        }

        foreach ($folders as $folder) {
            $list_id = $folder->id;

            if (empty($this->lists[$list_id])) {
                $this->lists[$list_id] = $this->folder_props($folder);
                $this->folders[$list_id] = $folder;
            }

            $this->lists[$list_id]['parent'] = null;
            $lists[$list_id] = $this->lists[$list_id];
        }

        return $lists;
    }

    /**
     * Search for shared or otherwise not listed folders the user has access to
     *
     * @param string $query  Search string
     * @param string $source Section/source to search
     *
     * @return array List of note folders
     */
    public function search_lists($query, $source)
    {
        return [];
    }

    /**
     * Derive list properties from the given kolab_storage_folder object
     */
    protected function folder_props($folder)
    {
        $ns = $folder->get_namespace();
        if ($ns == 'personal') {
            $norename = false;
            $editable = true;
            $rights = 'lrswikxtea';
        } else {
            $rights = 'lr';
            $editable = false;
            $myrights = $folder->get_myrights();
            $rights = $myrights;
            $editable = strpos($rights, 'i') !== false;
            $norename = !$editable;
        }

        return [
            'id' => $folder->id,
            'name' => $folder->get_name(),
            'listname' => $folder->get_name(),
            'editname' => $folder->get_foldername(),
            'editable' => $editable,
            'rights'   => $rights,
            'norename' => $norename,
            // 'subscribed' => (bool) $folder->is_subscribed(),
            'default'  => $folder->default,
            'group'    => $folder->default ? 'default' : $ns,
            'class'    => trim($ns . ($folder->default ? ' default' : '')),
        ];
    }

    /**
     * Get the kolab_calendar instance for the given calendar ID
     *
     * @param string $id List identifier (encoded imap folder name)
     *
     * @return ?kolab_storage_folder Object nor null if list doesn't exist
     */
    protected function get_folder($id)
    {
        // create list and folder instance if necessary
        if (empty($this->lists[$id])) {
            if ($folder = $this->storage->get_folder($id, 'note')) {
                $this->folders[$id] = $folder;
                $this->lists[$id] = $this->folder_props($folder);
            }
        }

        return $this->folders[$id] ?? null;
    }

    /**
     * Returns last error message
     *
     * @return ?string
     */
    public function last_error()
    {
        return kolab_storage_dav::$last_error ? $this->plugin->gettext(kolab_storage_dav::$last_error) : null;
    }

    /**
     * Create a list (notebook)
     *
     * @param array $list Notebook properties
     *
     * @return bool
     */
    public function list_create(&$list)
    {
        return $this->list_update($list);
    }

    /**
     * Update a list (notebook)
     *
     * @param array $list Notebook properties
     *
     * @return bool
     */
    public function list_update(&$list)
    {
        $list['type'] = 'note';
        $folder_id = $this->storage->folder_update($list);

        if ($folder_id === false) {
            return false;
        }

        $list['id'] = $folder_id;
        $list['editname'] = $list['name'];
        $list['listname'] = $list['editname'];
        $list['parent'] = null;

        return true;
    }

    /**
     * Delete a list (notebook)
     *
     * @param array $list Notebook properties
     *
     * @return bool
     */
    public function list_delete($list)
    {
        return $this->storage->folder_delete($list['id'], 'note');
    }

    /**
     * Subscibe a list (notebook)
     *
     * @param array $list Notebook properties
     *
     * @return bool
     */
    public function list_subscribe($list)
    {
        return false;
    }

    /**
     * Create form for notebook creation/edition
     *
     * @param ?string $list_id List (notebook) identifier
     *
     * @return string Form HTML code
     */
    public function list_form($list_id)
    {
        $folder = $list_id ? $this->get_folder($list_id) : null;

        $input_name = new html_inputfield(['name' => 'name', 'id' => 'noteslist-name', 'size' => 20]);

        $form = [
            'properties' => [
                'name' => $this->rc->gettext('properties'),
                'fields' => [
                    'name' => [
                        'label' => $this->plugin->gettext('listname'),
                        'value' => $input_name->show($folder ? $folder->get_foldername() : ''),
                        'id' => 'noteslist-name',
                    ],
                ],
            ],
        ];

        return kolab_utils::folder_form($form, $folder ?? null, 'kolab_notes', [], true);
    }

    /**
     * Read note records for the given list from the storage backend
     */
    public function list_notes($list_id, $search = null)
    {
        $results = [];
        $query = [];

        // full text search (only works with cache enabled)
        if (strlen($search)) {
            $words = array_filter(rcube_utils::normalize_string(mb_strtolower($search), true));
            foreach ($words as $word) {
                if (strlen($word) > 2) {  // only words > 3 chars are stored in DB
                    $query[] = ['words', '~', $word];
                }
            }
        }

        $this->_read_lists();

        if ($folder = $this->get_folder($list_id)) {
            foreach ($folder->select($query, true) as $record) {
                // TODO: Kolab driver post-filters search results to return only these
                // that match all search words
                $results[] = $this->read_postprocess($record, $list_id);
            }
        }

        return $results;
    }

    /**
     * Get the full note record identified by the given UID + Lolder identifier
     *
     * @param array|string $note Note identifier or note properties (uid + list)
     *
     * @return false|array Note properties if found, False otherwise
     */
    public function get_note($note)
    {
        if (is_array($note)) {
            $uid = $note['uid'];
            $list_id = $note['list'];
        } else {
            $uid = $note;
        }

        // deliver from in-memory cache
        if (!empty($list_id) && !empty($this->cache["$list_id:$uid"])) {
            return $this->cache["$list_id:$uid"];
        }

        $result = false;

        if (!empty($list_id)) {
            if ($folder = $this->get_folder($list_id)) {
                $result = $folder->get_object($uid);
            }
        } else {
            $this->_read_lists();
            foreach ($this->folders as $list_id => $folder) {
                if ($result = $folder->get_object($uid)) {
                    break;
                }
            }
        }

        if ($result) {
            $result = $this->read_postprocess($result, $list_id);
        }

        return $result;
    }

    /**
     * Update a note record with the given data
     *
     * @param array $note Hash array with note properties (uid, list)
     *
     * @return bool True on success, False on error
     */
    public function save_note(&$note)
    {
        $list_id = $note['list'] ?? null;
        if (!$list_id || !($folder = $this->get_folder($list_id))) {
            return false;
        }

        // load previous version of this record to merge
        $old = null;
        if (!empty($note['uid'])) {
            $old = $folder->get_object($note['uid']);
            if (!$old || PEAR::isError($old)) {
                return false;
            }

            // merge existing properties if the update isn't complete
            if (!isset($note['title']) || !isset($note['description'])) {
                $note += $old;
            }
        }

        $object = $this->write_preprocess($note, $old);

        $saved = $folder->save($object, 'note', $note['uid'] ?? null);

        if (!$saved) {
            rcube::raise_error(
                [
                'code' => 600, 'type' => 'php',
                'file' => __FILE__, 'line' => __LINE__,
                'message' => "Error saving note object to DAV server"],
                true,
                false
            );
            $saved = false;
        } else {
            $note = $this->read_postprocess($object, $list_id);
            if ($old && !empty($old['created'])) {
                $note['created'] = $old['created'];
            }

            // cache this in memory for later read
            $key = $list_id . ':' . $note['uid'];
            $this->cache[$key] = $note;
        }

        return $saved;
    }

    /**
     * Remove a single note record from the backend
     *
     * @param array $note  Hash array with note properties (id, list)
     * @param bool  $force Remove record irreversible (mark as deleted otherwise)
     *
     * @return bool True on success, False on error
     */
    public function delete_note($note, $force = true)
    {
        $list_id = $note['list'];
        if (!$list_id || !($folder = $this->get_folder($list_id))) {
            return false;
        }

        return $folder->delete($note['uid'], $force);
    }

    /**
     * Provide a list of revisions for the given object
     *
     * @param array $note Hash array with note properties
     *
     * @return array|false List of changes, each as a hash array
     */
    public function get_changelog($note)
    {
        return false;
    }

    /**
     * Return full data of a specific revision of a note record
     *
     * @param mixed $note UID string or hash array with note properties
     * @param mixed $rev Revision number
     *
     * @return array|false Note object as hash array
     */
    public function get_revison($note, $rev)
    {
        return false;
    }

    /**
     * Get a list of property changes beteen two revisions of a note object
     *
     * @param array $note Hash array with note properties
     * @param mixed $rev1   Revision: "from"
     * @param mixed $rev2   Revision: "to"
     *
     * @return array|false List of property changes, each as a hash array
     */
    public function get_diff($note, $rev1, $rev2)
    {
        return false;
    }

    /**
     * Command the backend to restore a certain revision of a note.
     * This shall replace the current object with an older version.
     *
     * @param array $note Hash array with note properties (id, list)
     * @param mixed $rev  Revision number
     *
     * @return bool True on success, False on failure
     */
    public function restore_revision($note, $rev)
    {
        return false;
    }

    /**
     * Find notes assigned to a specified mail message
     *
     * @param rcube_message_header $message Message headers
     *
     * @return array<array> List of notes
     */
    public function get_message_notes($message)
    {
        $uri = kolab_storage_config::get_message_uri($message, $message->folder);

        $url = parse_url(str_replace(':///', '://', $uri));

        if ($url['scheme'] != 'imap') {
            return [];
        }

        parse_str($url['query'], $param);

        // See kolab_storage_dav_cache_note::get_tags()
        $query = [['tags', '=', 'ref:' . trim($param['message-id'] ?: urldecode($url['fragment']), '<> ')]];
        $results = [];

        $this->_read_lists();

        foreach ($this->folders as $list_id => $folder) {
            foreach ($folder->select($query, true) as $record) {
                $results[] = $this->read_postprocess($record, $list_id);
            }
        }

        return $results;
    }

    /**
     * Parse list of categories
     */
    private function parse_categories($list, $create = true)
    {
        // If kolab_tags plugin is enabled and configured to use the 'annotate' driver...
        // TODO: Support other drivers (e.g. the 'database' driver)
        // TODO: This probably should be moved into the kolab_tags plugin
        if ($this->tags || ($this->rc->plugins->get_plugin('kolab_tags')
            && $this->rc->config->get('kolab_tags_driver') === 'annotate')
        ) {
            if (!$this->tags) {
                $this->tags = new kolab_storage_tags();
            }

            // Remove tags that do not exist or create new ones
            return $this->tags->compute($list, $create);
        }

        return array_values(array_filter(array_unique($list)));
    }

    /**
     * Prepare the given note data for the plugin
     */
    protected function read_postprocess($note, $list_id)
    {
        $note['list'] = $list_id;

        if (empty($note['changed']) && !empty($note['created'])) {
            $note['changed'] = $note['created'];
        }

        // Remove tags that do not exist
        $note['tags'] = $this->parse_categories($note['categories'] ?? [], false);

        unset($note['categories']);

        return $note;
    }

    /**
     * Process the given note data (submitted by the client) before saving it
     */
    protected function write_preprocess($note, $old = [])
    {
        $object = $note;

        // clean up HTML content
        $object['description'] = $this->plugin->wash_html($object['description']);

        // Add proper HTML header
        $object['description'] = "<!DOCTYPE html>\n" . $object['description'];

        // copy meta data (starting with _) from old object
        foreach ((array) $old as $key => $val) {
            if (!isset($object[$key]) && $key[0] == '_') {
                $object[$key] = $val;
            }
        }

        // convert link references into simple URIs
        if (array_key_exists('links', $object)) {
            $object['links'] = array_map(function ($link) {
                return is_array($link) ? $link['uri'] : strval($link);
            }, $object['links']);
        } else {
            if ($old) {
                $object['links'] = $old['links'] ?? [];
            }
        }

        // cleanup the tags list, create tags that does not exist yet
        $object['categories'] = $this->parse_categories($object['tags'] ?? [], true);

        unset($object['list'], $object['created'], $object['changed'], $object['tags']);

        return $object;
    }
}
