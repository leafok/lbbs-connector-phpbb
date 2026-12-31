<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026-2027 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - initial release: change log table, ACP menu
 * rebuild module, generator settings and change log cleanup configuration.
 *
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace lbbs\connector\migrations;

class release_1_0_0 extends \phpbb\db\migration\migration
{
	public function effectively_installed()
	{
		return $this->db_tools->sql_table_exists($this->table_prefix . 'lbbs_change_log');
	}

	public function update_schema()
	{
		return array(
			'add_tables' => array(
				$this->table_prefix . 'lbbs_change_log' => array(
					'COLUMNS' => array(
						'change_id'   => array('ULINT', null, 'auto_increment'),
						'entity'      => array('VCHAR:16', ''),
						'action'      => array('VCHAR:16', ''),
						'object_id'   => array('ULINT', 0),
						'parent_id'   => array('ULINT', 0),
						'user_id'     => array('ULINT', 0),
						'change_time' => array('TIMESTAMP', 0),
					),
					'PRIMARY_KEY' => array('change_id'),
					'KEYS' => array(
						'object' => array('INDEX', array('entity', 'object_id')),
					),
				),
			),
		);
	}

	public function revert_schema()
	{
		return array(
			'drop_tables' => array($this->table_prefix . 'lbbs_change_log'),
		);
	}

	public function update_data()
	{
		return array(
			array('config.add', array('lbbs_menu_generator', '/usr/local/lbbs/utils/bin/gen_section_menu_phpbb.php')),
			array('config.add', array('lbbs_menu_worker', '')),
			array('config.add', array('lbbs_menu_php', 'php')),
			array('config.add', array('lbbs_data_dir', '')),
			array('config.add', array('lbbs_change_log_retention', 86400)),
			array('config.add', array('lbbs_change_log_last_gc', 0)),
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
			array('config.remove', array('lbbs_data_dir')),
			array('config.remove', array('lbbs_change_log_retention')),
			array('config.remove', array('lbbs_change_log_last_gc')),
		);
	}
}
