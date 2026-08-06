<?php

/**
 * Kolab notes driver for Kolab v3 format (IMAP)
 *
 * @author Thomas Bruederli <bruederli@kolabsys.com>
 * @author Aleksander Machniak <machniak@apheleia-it.ch>
 *
 * Copyright (C) 2014-2025, Apheleia IT <contact@apheleia-it.ch>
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

class kolab_notes_driver
{
    public $has_more = false;
    public $subscriptions = true;

    protected $cache = [];
    protected $bonnie_api = false;
    protected $lists;
    protected $folders;
    protected $plugin;
    protected $rc;

    /**
     * Driver constructor.
     *
     * @param kolab_notes $plugin Plugin object
     */
    public function __construct($plugin)
    {
        $this->rc = rcube::get_instance();
        $this->plugin = $plugin;

        $this->plugin->require_plugin('libkolab');

        // get configuration for the Bonnie API
        $this->bonnie_api = libkolab::get_bonnie_api();

        // notes use fully encoded identifiers
        kolab_storage::$encode_ids = true;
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

        // get all folders that have type "note"
        $folders = kolab_storage::sort_folders(kolab_storage::get_folders('note'));
        $this->lists = $this->folders = [];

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

        foreach ($folders as $folder) {
            $item = $this->folder_props($folder);
            $this->lists[$item['id']] = $item;
            $this->folders[$item['id']] = $folder;
            $this->folders[$folder->name] = $folder;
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
            $folder = ['name' => 'Notes', 'type' => 'note', 'default' => true, 'subscribed' => true];
            if (kolab_storage::folder_update($folder)) {
                $this->_read_lists(true);
            }
        }

        $folders = [];
        foreach ($this->lists as $id => $list) {
            if (!empty($this->folders[$id])) {
                $folders[] = $this->folders[$id];
            }
        }

        // include virtual folders for a full folder tree
        if (!is_null($tree)) {
            $folders = kolab_storage::folder_hierarchy($folders, $tree);
        }

        $lists = [];

        foreach ($folders as $folder) {
            $list_id = $folder->id;
            $parent_id = $this->folder_parent_id($folder);
            $fullname = $folder->get_name();
            $listname = $folder->get_foldername();

            // special handling for virtual folders
            if ($folder instanceof kolab_storage_folder_user) {
                $lists[$list_id] = [
                    'id'       => $list_id,
                    'name'     => $fullname,
                    'listname' => $listname,
                    'title'    => $folder->get_title(),
                    'virtual'  => true,
                    'editable' => false,
                    'rights'   => 'l',
                    'group'    => 'other virtual',
                    'class'    => 'user',
                    'parent'   => $parent_id,
                ];
            } elseif ($folder instanceof kolab_storage_folder_virtual) {
                $lists[$list_id] = [
                    'id'       => $list_id,
                    'name'     => $fullname,
                    'listname' => $listname,
                    'virtual'  => true,
                    'editable' => false,
                    'rights'   => 'l',
                    'group'    => $folder->get_namespace(),
                    'parent'   => $parent_id,
                ];
            } else {
                if (empty($this->lists[$list_id])) {
                    $this->lists[$list_id] = $this->folder_props($folder);
                    $this->folders[$list_id] = $folder;
                }
                $this->lists[$list_id]['parent'] = $parent_id;
                $lists[$list_id] = $this->lists[$list_id];
            }
        }

        return $lists;
    }

    /**
     * Search for shared or otherwise not listed folders the user has access
     *
     * @param string $query  Search string
     * @param string $source Section/source to search
     *
     * @return array List of note folders
     */
    public function search_lists($query, $source)
    {
        if (!kolab_storage::setup()) {
            return [];
        }

        $this->has_more = false;
        $this->lists = $this->folders = [];

        // find unsubscribed IMAP folders of "note" type
        if ($source == 'folders') {
            foreach ((array)kolab_storage::search_folders('note', $query, ['other']) as $folder) {
                $this->folders[$folder->id] = $folder;
                $this->lists[$folder->id] = $this->folder_props($folder);
            }
        }
        // search other user's namespace via LDAP
        elseif ($source == 'users') {
            $limit = $this->rc->config->get('autocomplete_max', 15) * 2;  // we have slightly more space, so display twice the number
            foreach (kolab_storage::search_users($query, 0, [], $limit * 10) as $user) {
                $folders = [];
                // search for note folders shared by this user
                foreach (kolab_storage::list_user_folders($user, 'note', false) as $foldername) {
                    $folders[] = new kolab_storage_folder($foldername, 'note');
                }

                $count = 0;
                if (count($folders)) {
                    $userfolder = new kolab_storage_folder_user($user['kolabtargetfolder'], '', $user);
                    $this->folders[$userfolder->id] = $userfolder;
                    $this->lists[$userfolder->id] = $this->folder_props($userfolder);

                    foreach ($folders as $folder) {
                        $this->folders[$folder->id] = $folder;
                        $this->lists[$folder->id] = $this->folder_props($folder);
                        $count++;
                    }
                }

                if ($count >= $limit) {
                    $this->has_more = true;
                    break;
                }
            }

        }

        return $this->get_lists();
    }

    protected function folder_parent_id($folder)
    {
        if (empty($folder)) {
            return null;
        }

        $this->_read_lists();

        $delim = $this->rc->get_storage()->get_hierarchy_delimiter();
        $imap_path = explode($delim, $folder->name);

        // find parent
        do {
            array_pop($imap_path);
            $parent_id = kolab_storage::folder_id(implode($delim, $imap_path));
        } while (count($imap_path) > 1 && empty($this->folders[$parent_id]));

        // restore "real" parent ID
        if ($parent_id && empty($this->folders[$parent_id])) {
            $parent_id = kolab_storage::folder_id($folder->get_parent());
        }

        return $parent_id;
    }

    /**
     * Derive list properties from the given kolab_storage_folder object
     */
    protected function folder_props($folder)
    {
        if ($folder->get_namespace() == 'personal') {
            $norename = false;
            $editable = true;
            $rights = 'lrswikxtea';
            $alarms = true;
        } else {
            $alarms = false;
            $rights = 'lr';
            $editable = false;
            if (($myrights = $folder->get_myrights()) && !PEAR::isError($myrights)) {
                $rights = $myrights;
                if (strpos($rights, 't') !== false || strpos($rights, 'd') !== false) {
                    $editable = strpos($rights, 'i');
                }
            }
            $info = $folder->get_folder_info();
            $norename = !$editable || $info['norename'] || $info['protected'];
        }

        $list_id = $folder->id;

        return [
            'id' => $list_id,
            'name' => $folder->get_name(),
            'listname' => $folder->get_foldername(),
            'editname' => $folder->get_foldername(),
            'editable' => $editable,
            'rights'   => $rights,
            'norename' => $norename,
            'parentfolder' => $folder->get_parent(),
            'subscribed' => (bool)$folder->is_subscribed(),
            'default'  => $folder->default,
            'group'    => $folder->default ? 'default' : $folder->get_namespace(),
            'class'    => trim($folder->get_namespace() . ($folder->default ? ' default' : '')),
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
        // $this->_read_lists();

        // create list and folder instance if necessary
        if (empty($this->lists[$id])) {
            $folder = kolab_storage::get_folder(kolab_storage::id_decode($id));
            if ($folder->type) {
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
        return kolab_storage::$last_error ? $this->plugin->gettext(kolab_storage::$last_error) : null;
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
        $list['type'] = 'note';
        $folder = kolab_storage::folder_update($list);

        if ($folder === false) {
            return false;
        }

        $list['id'] = kolab_storage::folder_id($folder);

        return true;
    }

    /**
     * Get a list (notebook) properties
     *
     * @param string $list_id Notebook identifier
     *
     * @return ?array
     */
    public function list_get($list_id)
    {
        if ($folder = $this->get_folder($list_id)) {
            return $this->lists[$list_id];
        }

        return null;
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
        $this->_read_lists();

        $parent_id = $this->folder_parent_id($this->get_folder($list['id']));
        $newfolder = kolab_storage::folder_update($list);

        if ($newfolder === false) {
            return false;
        }

        $list['id'] = kolab_storage::folder_id($newfolder);

        // compose the new display name
        $delim = $this->rc->get_storage()->get_hierarchy_delimiter();
        $path_imap = explode($delim, $newfolder);
        $list['name'] = kolab_storage::object_name($newfolder);
        $list['editname'] = rcube_charset::convert(array_pop($path_imap), 'UTF7-IMAP');
        $list['listname'] = $list['editname'];
        $list['parent'] = $this->folder_parent_id(new kolab_storage_folder($newfolder, 'note'));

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
        $folder = $this->get_folder($list['id']);

        return $folder && kolab_storage::folder_delete($folder->name);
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
        $success = false;

        if (!empty($list['id']) && ($folder = $this->get_folder($list['id']))) {
            if (isset($list['permanent'])) {
                $success |= $folder->subscribe((int) $list['permanent']);
            }
            if (isset($list['active'])) {
                $success |= $folder->activate((int) $list['active']);
            }

            // apply to child folders, too
            if (!empty($list['recursive'])) {
                foreach ((array)kolab_storage::list_folders($folder->name, '*', 'node') as $subfolder) {
                    if (isset($list['permanent'])) {
                        ($list['permanent'] ? kolab_storage::folder_subscribe($subfolder) : kolab_storage::folder_unsubscribe($subfolder));
                    }
                    if (isset($list['active'])) {
                        ($list['active'] ? kolab_storage::folder_activate($subfolder) : kolab_storage::folder_deactivate($subfolder));
                    }
                }
            }
        }

        return $success;
    }

    /**
     * Read note records for the given list from the storage backend
     */
    public function list_notes($list_id, $search = null)
    {
        $results = [];

        // query Kolab storage
        $query = [];

        $search = (string) $search;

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
            foreach ($folder->select($query, empty($query)) as $record) {
                // post-filter search results
                if (strlen($search)) {
                    $matches = 0;
                    $desc = $this->plugin->is_html($record) ? strip_tags($record['description']) : ($record['description'] ?? '');
                    $contents = mb_strtolower($record['title'] . $desc);

                    foreach ($words as $word) {
                        if (mb_strpos($contents, $word) !== false) {
                            $matches++;
                        }
                    }

                    // skip records not matching all search words
                    if ($matches < count($words)) {
                        continue;
                    }
                }
                $record['list'] = $list_id;
                $results[] = $record;
            }
        }

        if (count($results)) {
            $config = kolab_storage_config::get_instance();
            $config->apply_tags($results);
            $config->apply_links($results);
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
            $uid = $note['uid'] ?: $note['id'];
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
                    $result['list'] = $list_id;
                    break;
                }
            }
        }

        if ($result) {
            $result['tags'] = $this->get_tags($result['uid']);
            $result['links'] = $this->get_links($result['uid']);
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
        $list_id = $note['list'];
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

        // generate new note object from input
        $object = $this->write_preprocess($note, $old);

        // email links and tags are handled separately
        $links = $object['links'] ?? null;
        $tags  = $object['tags'] ?? null;

        unset($object['links']);
        unset($object['tags']);

        $saved = $folder->save($object, 'note', $note['uid']);

        if (!$saved) {
            rcube::raise_error(
                [
                'code' => 600, 'type' => 'php',
                'file' => __FILE__, 'line' => __LINE__,
                'message' => "Error saving note object to Kolab server"],
                true,
                false
            );
            $saved = false;
        } else {
            // save links in configuration.relation object
            $this->save_links($object['uid'], $links);
            // save tags in configuration.relation object
            $this->save_tags($object['uid'], $tags);

            $note         = $object;
            $note['list'] = $list_id;
            $note['tags'] = (array) $tags;

            // cache this in memory for later read
            $key = $list_id . ':' . $note['uid'];
            $this->cache[$key] = $note;
        }

        return $saved;
    }

    /**
     * Move the given note to another folder
     */
    public function move_note($note, $list_id)
    {
        $this->_read_lists();

        $tofolder   = $this->get_folder($list_id);
        $fromfolder = $this->get_folder($note['list']);

        if ($fromfolder && $tofolder) {
            return $fromfolder->move($note['uid'], $tofolder);
        }

        return false;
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

        $status = $folder->delete($note['uid'], $force);

        if ($status) {
            $this->save_links($note['uid'], null);
            $this->save_tags($note['uid'], null);
        }

        return $status;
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
        if (empty($this->bonnie_api)) {
            return false;
        }

        [$uid, $mailbox, $msguid] = $this->resolve_note_identity($note);

        $result = $uid && $mailbox ? $this->bonnie_api->changelog('note', $uid, $mailbox, $msguid) : null;
        if (is_array($result) && $result['uid'] == $uid) {
            return $result['changes'];
        }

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
        if (empty($this->bonnie_api)) {
            return false;
        }

        [$uid, $mailbox, $msguid] = $this->resolve_note_identity($note);

        // call Bonnie API
        $result = $this->bonnie_api->get('note', $uid, $rev, $mailbox, $msguid);
        if (is_array($result) && $result['uid'] == $uid && !empty($result['xml'])) {
            $format = kolab_format::factory('note');
            $format->load($result['xml']);
            $rec = $format->to_array();

            if ($format->is_valid()) {
                $rec['rev'] = $result['rev'];
                return $rec;
            }
        }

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
        if (empty($this->bonnie_api)) {
            return false;
        }

        [$uid, $mailbox, $msguid] = $this->resolve_note_identity($note);

        // call Bonnie API
        $result = $this->bonnie_api->diff('note', $uid, $rev1, $rev2, $mailbox, $msguid);
        if (is_array($result) && $result['uid'] == $uid) {
            $result['rev1'] = $rev1;
            $result['rev2'] = $rev2;

            // convert some properties, similar to self::_client_encode()
            $keymap = [
                'summary'  => 'title',
                'lastmodified-date' => 'changed',
            ];

            // map kolab object properties to keys and values the client expects
            array_walk($result['changes'], function (&$change, $i) use ($keymap) {
                if (array_key_exists($change['property'], $keymap)) {
                    $change['property'] = $keymap[$change['property']];
                }

                if ($change['property'] == 'created' || $change['property'] == 'changed') {
                    if ($old_ = rcube_utils::anytodatetime($change['old'])) {
                        $change['old_'] = $this->rc->format_date($old_);
                    }
                    if ($new_ = rcube_utils::anytodatetime($change['new'])) {
                        $change['new_'] = $this->rc->format_date($new_);
                    }
                }

                // compute a nice diff of note contents
                if ($change['property'] == 'description') {
                    $change['diff_'] = libkolab::html_diff($change['old'], $change['new']);
                    if (!empty($change['diff_'])) {
                        unset($change['old'], $change['new']);
                        $change['diff_'] = preg_replace(['!^.*<body[^>]*>!Uims','!</body>.*$!Uims'], '', $change['diff_']);
                        $change['diff_'] = preg_replace("!</(p|li|span)>\n!", '</\\1>', $change['diff_']);
                    }
                }
            });

            return $result;
        }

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
        if (empty($this->bonnie_api)) {
            return false;
        }

        [$uid, $mailbox, $msguid] = $this->resolve_note_identity($note);

        $folder = $this->get_folder($note['list']);
        $success = false;

        if ($folder && ($raw_msg = $this->bonnie_api->rawdata('note', $uid, $rev, $mailbox))) {
            $imap = $this->rc->get_storage();

            // insert $raw_msg as new message
            if ($imap->save_message($folder->name, $raw_msg, null, false)) {
                $success = true;

                // delete old revision from imap and cache
                $imap->delete_message($msguid, $folder->name);
                $folder->cache->set($msguid, false);
                $this->cache = [];
            }
        }

        return $success;
    }

    /**
     * Helper method to resolved the given note identifier into uid and mailbox
     *
     * @return array (uid,mailbox,msguid) tuple
     */
    private function resolve_note_identity($note)
    {
        $mailbox = $msguid = null;

        if (!is_array($note)) {
            $note = $this->get_note($note);
        }

        if (is_array($note)) {
            $uid = $note['uid'] ?: $note['id'];
            $list = $note['list'];
        } else {
            return [null, $mailbox, $msguid];
        }

        if (!empty($list) && ($folder = $this->get_folder($list))) {
            $mailbox = $folder->get_mailbox_id();

            // get object from storage in order to get the real object uid an msguid
            if ($rec = $folder->get_object($uid)) {
                $msguid = $rec['_msguid'];
                $uid = $rec['uid'];
            }
        }

        return [$uid, $mailbox, $msguid];
    }

    /**
     * Find mail messages assigned to a specified note
     */
    private function get_links($uid)
    {
        $config = kolab_storage_config::get_instance();
        return $config->get_object_links($uid);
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
        $config = kolab_storage_config::get_instance();
        $result = $config->get_message_relations($message, $message->folder, 'note');

        foreach ($result as $idx => $note) {
            $result[$idx]['list'] = kolab_storage::folder_id($note['_mailbox']);
        }

        return $result;
    }

    /**
     * Get mail message reference
     *
     * @param rcube_message_header|string $message Message headers or an URI
     *
     * @return false|array Reference info
     */
    public function get_message_reference($message)
    {
        return kolab_storage_config::get_message_reference(
            is_string($message) ? $message : kolab_storage_config::get_message_uri($message, $message->folder),
            'note'
        );
    }

    /**
     * Get note tags
     */
    private function get_tags($uid)
    {
        $config = kolab_storage_config::get_instance();
        $tags = $config->get_tags($uid);
        $tags = array_map(function ($v) {
            return $v['name'];
        }, $tags);

        return $tags;
    }

    /**
     * Save note-to-mail links
     */
    private function save_links($uid, $links)
    {
        $config = kolab_storage_config::get_instance();
        return $config->save_object_links($uid, (array) $links);
    }

    /**
     * Update note tags
     */
    private function save_tags($uid, $tags)
    {
        $config = kolab_storage_config::get_instance();
        $config->save_tags($uid, $tags);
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

        $folder_name = $folder ? $folder->get_name() : '';
        $hidden_fields[] = ['name' => 'oldname', 'value' => $folder_name];

        $storage = $this->rc->get_storage();
        $delim = $storage->get_hierarchy_delimiter();
        $form = [];

        if (strlen($folder_name)) {
            $options = $storage->folder_info($folder_name);

            $path_imap = explode($delim, $folder_name);
            array_pop($path_imap);  // pop off name part
            $path_imap = implode($delim, $path_imap);
        } else {
            $path_imap = '';
            $options   = [];
        }

        // General tab
        $form['properties'] = [
            'name'   => $this->rc->gettext('properties'),
            'fields' => [],
        ];

        // folder name (default field)
        $input_name = new html_inputfield(['name' => 'name', 'id' => 'noteslist-name', 'size' => 20]);
        $form['properties']['fields']['name'] = [
            'label' => $this->plugin->gettext('listname'),
            'value' => $input_name->show(
                $folder ? $folder->get_foldername() : '',
                ['disabled' => !empty($options['norename']) || !empty($options['protected'])]
            ),
            'id'    => 'noteslist-name',
        ];

        // prevent user from moving folder
        if (!empty($options['norename']) || !empty($options['protected'])) {
            $hidden_fields[] = ['name' => 'parent', 'value' => $path_imap];
        } else {
            $select = kolab_storage::folder_selector('note', ['name' => 'parent', 'id' => 'parent-folder'], $folder_name);
            $form['properties']['fields']['path'] = [
                'label' => $this->plugin->gettext('parentfolder'),
                'value' => $select->show(strlen($folder_name) ? $path_imap : ''),
                'id'    => 'parent-folder',
            ];
        }

        return kolab_utils::folder_form($form, $folder_name, 'kolab_notes', $hidden_fields);
    }

    /**
     * Process the given note data (submitted by the client) before saving it
     */
    protected function write_preprocess($note, $old = [])
    {
        $object = $note;

        // TODO: handle attachments

        // convert link references into simple URIs
        if (array_key_exists('links', $note)) {
            $object['links'] = array_map(function ($link) {
                return is_array($link) ? $link['uri'] : strval($link);
            }, $note['links']);
        } else {
            if ($old) {
                $object['links'] = $old['links'] ?? null;
            }
        }

        // clean up HTML content
        $object['description'] = $this->plugin->wash_html($object['description']);
        $is_html = true;

        // try to be smart and convert to plain-text if no real formatting is detected
        if (preg_match('!<body><(?:p|pre)>(.*)</(?:p|pre)></body>!Uims', $object['description'], $m)) {
            if (!preg_match('!<(a|b|i|strong|em|p|span|div|pre|li|img)(\s+[a-z]|>)!im', $m[1], $n)
                || ($n[1] != 'img' && !strpos($m[1], '</' . $n[1] . '>'))
            ) {
                // $converter = new rcube_html2text($m[1], false, true, 0);
                // $object['description'] = rtrim($converter->get_text());
                $object['description'] = html_entity_decode(preg_replace('!<br(\s+/)>!', "\n", $m[1]));
                $is_html = false;
            }
        }

        // Add proper HTML header, otherwise Kontact renders it as plain text
        if ($is_html) {
            $object['description'] = "<!DOCTYPE html>\n"
                . str_replace('<head>', '<head><meta name="qrichtext" content="1" />', $object['description']);
        }

        // copy meta data (starting with _) from old object
        foreach ((array) $old as $key => $val) {
            if (!isset($object[$key]) && $key[0] == '_') {
                $object[$key] = $val;
            }
        }

        // make list of categories unique
        if (!empty($object['tags'])) {
            $object['tags'] = array_unique(array_filter($object['tags']));
        }

        unset($object['list'], $object['tempid'], $object['created'], $object['changed'], $object['created_'], $object['changed_']);
        return $object;
    }
}
