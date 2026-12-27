<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - ACP menu rebuild module registration.
 *
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace lbbs\connector\migrations;

class release_1_0_1 extends \phpbb\db\migration\migration
{
	public static function depends_on()
	{
		return array('\lbbs\connector\migrations\release_1_0_0');
	}

	public function effectively_installed()
	{
		$module_basename = $this->db->sql_escape('\lbbs\connector\acp\main_module');
		$sql = 'SELECT module_id
			FROM ' . $this->table_prefix . "modules
			WHERE module_class = 'acp'
				AND module_basename = '" . $module_basename . "'
				AND module_mode = 'main'";
		$result = $this->db->sql_query_limit($sql, 1);
		$module_id = (int) $this->db->sql_fetchfield('module_id');
		$this->db->sql_freeresult($result);

		return $module_id > 0;
	}

	public function update_data()
	{
		return array(
			array('config.add', array('lbbs_menu_generator', '/usr/local/lbbs/utils/bin/gen_section_menu_phpbb.php')),
			array('config.add', array('lbbs_menu_worker', '')),
			array('config.add', array('lbbs_menu_php', 'php')),
			array('module.add', array(
				'acp',
				'ACP_BOARD_CONFIGURATION',
				array(
					'module_basename'	=> '\lbbs\connector\acp\main_module',
					'modes'				=> array('main'),
				),
			)),
		);
	}

	public function revert_data()
	{
		return array(
			array('module.remove', array(
				'acp',
				'ACP_BOARD_CONFIGURATION',
				array(
					'module_basename'	=> '\lbbs\connector\acp\main_module',
					'modes'				=> array('main'),
				),
			)),
			array('config.remove', array('lbbs_menu_generator')),
			array('config.remove', array('lbbs_menu_worker')),
			array('config.remove', array('lbbs_menu_php')),
		);
	}
}
