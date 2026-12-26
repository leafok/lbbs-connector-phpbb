<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - change log table.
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
}
