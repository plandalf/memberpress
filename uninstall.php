<?php

/**
 * Runs when the plugin is deleted from Plugins. See Plandalf_Mepr_Uninstall.
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

defined('PLANDALF_MEPR_VERSION') || define('PLANDALF_MEPR_VERSION', get_file_data(__DIR__.'/plandalf-memberpress.php', ['Version' => 'Version'])['Version']);

require_once __DIR__.'/includes/class-plandalf-mepr-settings.php';
require_once __DIR__.'/includes/class-plandalf-mepr-api.php';
require_once __DIR__.'/includes/class-plandalf-mepr-connection.php';
require_once __DIR__.'/includes/class-plandalf-mepr-event-log.php';
require_once __DIR__.'/includes/class-plandalf-mepr-uninstall.php';

Plandalf_Mepr_Uninstall::run();
