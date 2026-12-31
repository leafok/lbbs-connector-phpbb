<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026-2027 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - ACP module info.
 *
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace lbbs\connector\acp;

class main_info
{
	public function module()
	{
		return array(
			'filename'	=> '\lbbs\connector\acp\main_module',
			'title'		=> 'ACP_LBBS_MENU',
			'modes'		=> array(
				'main'	=> array(
					'title'	=> 'ACP_LBBS_MENU',
					'auth'	=> 'ext_lbbs/connector && acl_a_board',
					'cat'	=> array('ACP_BOARD_CONFIGURATION'),
				),
			),
		);
	}
}
