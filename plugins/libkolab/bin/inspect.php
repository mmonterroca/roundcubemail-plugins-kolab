#!/usr/bin/env php
<?php

/**
 * Kolab inspection script
 *
 * @author Christian Mollekopf <mollekopf@apheleia-it.ch>
 *
 * Copyright (C) 2026, Apheleia IT AG <contact@apheleia-it.ch>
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

define('INSTALL_PATH', __DIR__ . '/../../../');
ini_set('display_errors', 1);
libxml_use_internal_errors(true);

require_once INSTALL_PATH . 'program/include/clisetup.php';

function print_usage()
{
    print "Usage:  inspect.sh --user username --password password operation\n";
    print "-u, --user     Username\n";
    print "-p, --password Password\n";
}

// read arguments
$opts = rcube_utils::get_opt([
    'u' => 'username',
    'p' => 'password',
    'v' => 'verbose',
]);

$operation = $opts[0];
$user = $opts['username'];
$password = $opts['password'];
$verbose = $opts['verbose'] ?? false;

$rc = rcmail::get_instance();

if ($verbose) {
    $rc->config->set('kolab_api_debug', true);
}

// check the initial error state
if ($rc->config->get_error() || $rc->db->is_error()) {
    rcmail_fatal_error();
}

// Run plugin startup (loads plugin configuration)
$startup = $rc->plugins->exec_hook('startup', ['task' => 'cli', 'action' => 'cli']);

// Run authentication hook to load per user config
$auth = $rc->plugins->exec_hook('authenticate', [
    'host'  => $rc->autoselect_host(),
    'user'  => $user,
    'pass'  => $password,
    'valid' => true,
    'error' => null,
    'cookiecheck' => false,
]);

if (!$auth['valid'] || $auth['abort']) {
    print("Authentication failed\n");
    rcmail_fatal_error();
}

// Login to IMAP
if (!$rc->login($auth['user'], $auth['pass'], $auth['host'], $auth['cookiecheck'])) {
    print("Login failed\n");
    rcmail_fatal_error();
}

if ($operation == "dumpconfig") {
    var_export($rc->config->all());
}
if ($operation == "dumpfolders") {
    $storage = $rc->get_storage();
    print("IMAP Folders:\n");
    $typedata = kolab_storage::folders_typedata();
    foreach ($storage->list_folders() as $folder) {
        $type = $typedata[$folder] ?? null;
        print(" " . kolab_storage::object_prettyname($folder) . ($type ? " [$type]" : null));
        print("\n");
    }
    print("\n");

    if ($rc->config->get('calendar_driver') == 'caldav') {
        print("Caldav Calendars:\n");
        $davUrl = $rc->config->get('calendar_caldav_server');
        $dav = new kolab_storage_dav($davUrl);
        foreach ($dav->get_folders("event") as $folder) {
            print(" " . $folder->get_name() . "\n");
        }
        print("\n");
    }
    if ($rc->config->get('kolab_addressbook_driver') == 'carddav') {
        print("Caldav Addressbooks:\n");
        $davUrl = $rc->config->get('kolab_addressbook_carddav_server');
        $dav = new kolab_storage_dav($davUrl);
        foreach ($dav->get_folders("contact") as $folder) {
            print(" " . $folder->get_name() . "\n");
        }
        print("\n");
    }
}
