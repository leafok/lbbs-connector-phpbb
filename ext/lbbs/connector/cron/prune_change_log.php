<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026-2027 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - change log cleanup cron task.
 *
 * Removes change log rows older than the configured retention window.
 *
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace lbbs\connector\cron;

class prune_change_log extends \phpbb\cron\task\base
{
	const DEFAULT_RETENTION = 86400;
	const RUN_INTERVAL = 3600;

	protected $config;
	protected $db;
	protected $change_log_table;

	public function __construct(\phpbb\config\config $config, \phpbb\db\driver\driver_interface $db, $table_prefix)
	{
		$this->config = $config;
		$this->db = $db;
		$this->change_log_table = $table_prefix . 'lbbs_change_log';
	}

	public function run()
	{
		$now = time();
		$retention = $this->retention_seconds();
		$cutoff = $now - $retention;

		$sql = 'DELETE FROM ' . $this->change_log_table
			. ' WHERE change_time < ' . (int) $cutoff;
		$this->db->sql_query($sql);

		$this->config->set('lbbs_change_log_last_gc', $now);
	}

	public function should_run()
	{
		return (int) ($this->config['lbbs_change_log_last_gc'] ?? 0) < time() - self::RUN_INTERVAL;
	}

	protected function retention_seconds()
	{
		$retention = (int) ($this->config['lbbs_change_log_retention'] ?? self::DEFAULT_RETENTION);

		return ($retention > 0) ? $retention : self::DEFAULT_RETENTION;
	}
}
