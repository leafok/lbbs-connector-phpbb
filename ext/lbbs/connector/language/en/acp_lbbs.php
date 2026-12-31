<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026-2027 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - ACP language file (menu/rebuild).
 *
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

/**
 * DO NOT CHANGE
 */
if (!defined('IN_PHPBB'))
{
	exit;
}

if (empty($lang) || !is_array($lang))
{
	$lang = array();
}

$lang = array_merge($lang, array(
	'ACP_LBBS_MENU'						=> 'LBBS menu',
	'ACP_LBBS_MENU_EXPLAIN'			=> 'Rebuild the LBBS terminal menu from the current phpBB forums. The generator writes the menu file used by the running LBBS daemon; reload the daemon (SIGHUP) to apply the new menu.',
	'ACP_LBBS_MENU_SETTINGS'			=> 'Generator settings',
	'ACP_LBBS_MENU_GENERATOR'			=> 'Menu generator',
	'ACP_LBBS_MENU_GENERATOR_EXPLAIN'	=> 'Absolute path to <code>gen_section_menu_phpbb.php</code> in the LBBS installation (for example <code>/usr/local/lbbs/utils/bin/gen_section_menu_phpbb.php</code>).',
	'ACP_LBBS_MENU_WORKER'				=> 'Connector worker (optional)',
	'ACP_LBBS_MENU_WORKER_EXPLAIN'		=> 'Absolute path to <code>bin/lbbs-worker.php</code>. Leave empty to use the generator’s default lookup.',
	'ACP_LBBS_MENU_DATA_DIR'			=> 'LBBS data directory (optional)',
	'ACP_LBBS_MENU_DATA_DIR_EXPLAIN'	=> 'Absolute path passed to the generator as its <code>[data-dir]</code> argument, for sites where <code>bbsd</code> reads its data from outside the LBBS installation tree (for example <code>/home/bbs/lbbs_phpbb/var</code>). The PHP CLI user must be able to write there; the directory is created if missing. Leave empty to use the generator default <code>&lt;LBBS installation&gt;/var</code>.',
	'ACP_LBBS_MENU_DATA_DIR_RELATIVE'	=> 'The LBBS data directory must be an absolute path: %s',
	'ACP_LBBS_MENU_DATA_DIR_NOT_DIR'	=> 'The LBBS data directory exists but is not a directory: %s',
	'ACP_LBBS_MENU_PHP'					=> 'PHP CLI',
	'ACP_LBBS_MENU_PHP_EXPLAIN'		=> 'PHP CLI executable used to run the generator. Leave empty to use <code>php</code>. The CLI must have the <code>mbstring</code> extension.',
	'ACP_LBBS_MENU_REBUILD'				=> 'Rebuild LBBS menu',
	'ACP_LBBS_MENU_GENERATOR_REQUIRED'	=> 'The menu generator path is required.',
	'ACP_LBBS_MENU_GENERATOR_MISSING'	=> 'The menu generator was not found or is not readable: %s',
	'ACP_LBBS_MENU_WORKER_MISSING'		=> 'The connector worker was not found or is not readable: %s',
	'ACP_LBBS_MENU_PHPBB_ROOT_MISSING'	=> 'The phpBB root directory or its config.php was not found: %s',
	'ACP_LBBS_MENU_PROC_UNAVAILABLE'	=> 'The PHP <code>proc_open</code> function is not available, so the menu generator cannot be run.',
	'ACP_LBBS_MENU_REBUILT'			=> 'LBBS menu rebuilt successfully.<br>%s',
	'ACP_LBBS_MENU_FAILED'				=> 'Failed to rebuild the LBBS menu (exit code %1$s).<br>%2$s',
));
