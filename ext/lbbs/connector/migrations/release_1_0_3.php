<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - menu generator data directory.
 *
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace lbbs\connector\migrations;

class release_1_0_3 extends \phpbb\db\migration\migration
{
	public static function depends_on()
	{
		return array('\lbbs\connector\migrations\release_1_0_2');
	}

	public function effectively_installed()
	{
		return isset($this->config['lbbs_data_dir']);
	}

	public function update_data()
	{
		return array(
			array('config.add', array('lbbs_data_dir', '')),
		);
	}

	public function revert_data()
	{
		return array(
			array('config.remove', array('lbbs_data_dir')),
		);
	}
}
