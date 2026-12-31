<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026-2027 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - ACP module information language file.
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
	'ACP_LBBS_MENU'					=> 'LBBS menu',
	'LOG_LBBS_MENU_REBUILT'			=> '<strong>LBBS menu rebuilt</strong><br>» %s',
	'LOG_LBBS_MENU_REBUILD_FAILED'	=> '<strong>LBBS menu rebuild failed</strong><br>» exit code %s',
));
