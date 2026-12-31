<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026-2027 Ling YE <leaflet@leafok.com>
/**
 * DB/fixture helper for tests/integration_mcp.py.
 *
 * Usage: php phpbb_test_helper.php <phpbb_root> <command> [args...]
 * Commands: set_password, restore_password, create_forum, clear_tracking,
 *           online_insert, online_delete, set_user_allow_viewonline, set_config,
 *           set_user_fields, zebra_set, query, cleanup
 */

if ($argc < 3)
{
	fwrite(STDERR, "usage: phpbb_test_helper.php <phpbb_root> <command> [args...]\n");
	exit(2);
}

$phpbb_root = rtrim($argv[1], '/');
$command = $argv[2];
require $phpbb_root . '/config.php';

$prefix = $table_prefix;
$pdo = new PDO("mysql:host=$dbhost;dbname=$dbname;charset=utf8", $dbuser, $dbpasswd);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

function fail($message)
{
	fwrite(STDERR, $message . "\n");
	exit(2);
}

function read_stdin()
{
	$data = stream_get_contents(STDIN);
	if ($data === false)
	{
		$data = '';
	}
	return $data;
}

if ($command === 'set_password')
{
	if (!isset($argv[4]))
	{
		fail('set_password requires uid and backup file');
	}
	$uid = (int) $argv[3];
	$backup_file = $argv[4];
	$new_password = trim(read_stdin());
	if ($new_password === '')
	{
		fail('empty new password');
	}

	$stmt = $pdo->prepare("SELECT user_password FROM {$prefix}users WHERE user_id = ?");
	$stmt->execute(array($uid));
	$old_hash = $stmt->fetchColumn();
	if ($old_hash === false)
	{
		fail("user $uid not found");
	}
	if (file_put_contents($backup_file, $old_hash, LOCK_EX) === false)
	{
		fail("unable to write backup $backup_file");
	}
	chmod($backup_file, 0600);

	$new_hash = password_hash($new_password, PASSWORD_ARGON2ID);
	$stmt = $pdo->prepare("UPDATE {$prefix}users SET user_password = ? WHERE user_id = ?");
	$stmt->execute(array($new_hash, $uid));
	echo "ok\n";
}
elseif ($command === 'restore_password')
{
	if (!isset($argv[4]))
	{
		fail('restore_password requires uid and backup file');
	}
	$uid = (int) $argv[3];
	$backup_file = $argv[4];
	$old_hash = @file_get_contents($backup_file);
	if ($old_hash === false)
	{
		fail("unable to read backup $backup_file");
	}
	$stmt = $pdo->prepare("UPDATE {$prefix}users SET user_password = ? WHERE user_id = ?");
	$stmt->execute(array($old_hash, $uid));
	echo "ok\n";
}
elseif ($command === 'create_forum')
{
	$name = isset($argv[3]) ? $argv[3] : 'MCP Integration Forum';
	$src_forum_id = isset($argv[4]) ? (int) $argv[4] : 2;

	$stmt = $pdo->prepare("SELECT parent_id FROM {$prefix}forums WHERE forum_id = ?");
	$stmt->execute(array($src_forum_id));
	$parent_id = $stmt->fetchColumn();
	if ($parent_id === false)
	{
		fail("source forum $src_forum_id not found");
	}
	$parent_id = (int) $parent_id;

	$right_id = (int) $pdo->query("SELECT COALESCE(MAX(right_id), 0) FROM {$prefix}forums")->fetchColumn();
	$left_id = $right_id + 1;
	$my_right_id = $left_id + 1;

	$pdo->exec("SET SESSION sql_mode = ''");
	$stmt = $pdo->prepare("INSERT INTO {$prefix}forums
		(parent_id, left_id, right_id, forum_parents, forum_name, forum_desc, forum_type, forum_status, forum_link, forum_flags)
		VALUES (?, ?, ?, '', ?, 'Temporary forum for MCP integration tests', 1, 0, '', 48)");
	$stmt->execute(array($parent_id, $left_id, $my_right_id, $name));
	$forum_id = (int) $pdo->lastInsertId();

	$pdo->exec("INSERT INTO {$prefix}acl_groups (group_id, forum_id, auth_option_id, auth_role_id, auth_setting)
		SELECT group_id, $forum_id, auth_option_id, auth_role_id, auth_setting
		FROM {$prefix}acl_groups WHERE forum_id = $src_forum_id");
	$pdo->exec("UPDATE {$prefix}users SET user_permissions = ''");

	echo json_encode(array('forum_id' => $forum_id, 'left_id' => $left_id, 'right_id' => $my_right_id)), "\n";
}
elseif ($command === 'clear_tracking')
{
	if (!isset($argv[5]))
	{
		fail('clear_tracking requires uid, min_topic_id, min_forum_id');
	}
	$uid = (int) $argv[3];
	$min_topic_id = (int) $argv[4];
	$min_forum_id = (int) $argv[5];
	$pdo->beginTransaction();
	$stmt = $pdo->prepare("DELETE FROM {$prefix}topics_track WHERE user_id = ? AND topic_id > ?");
	$stmt->execute(array($uid, $min_topic_id));
	$stmt = $pdo->prepare("DELETE FROM {$prefix}forums_track WHERE user_id = ? AND forum_id > ?");
	$stmt->execute(array($uid, $min_forum_id));
	$pdo->commit();
	echo "ok\n";
}
elseif ($command === 'online_insert')
{
	$sessions = json_decode(read_stdin(), true);
	if (!is_array($sessions))
	{
		fail('online_insert requires a JSON array of sessions');
	}
	$columns = array(
		'session_id', 'session_user_id', 'session_last_visit', 'session_start',
		'session_time', 'session_ip', 'session_browser', 'session_forwarded_for',
		'session_page', 'session_viewonline', 'session_autologin', 'session_admin',
		'session_forum_id',
	);
	$int_columns = array(
		'session_user_id', 'session_last_visit', 'session_start', 'session_time',
		'session_viewonline', 'session_autologin', 'session_admin', 'session_forum_id',
	);
	$pdo->beginTransaction();
	$stmt = $pdo->prepare("REPLACE INTO {$prefix}sessions (" . implode(', ', $columns) . ') VALUES ('
		. implode(', ', array_fill(0, count($columns), '?')) . ')');
	foreach ($sessions as $session)
	{
		if (!is_array($session) || !isset($session['session_id']))
		{
			fail('each online session requires session_id');
		}
		$session_id = strtolower((string) $session['session_id']);
		if (preg_match('/^[0-9a-f]{32}$/', $session_id) !== 1)
		{
			fail("online session_id must be 32 hex characters: $session_id");
		}
		$row = array(
			'session_id'            => $session_id,
			'session_user_id'       => 0,
			'session_last_visit'    => 0,
			'session_start'         => 0,
			'session_time'          => 0,
			'session_ip'            => '127.0.0.1',
			'session_browser'       => 'LBBS-Test',
			'session_forwarded_for' => '',
			'session_page'          => '',
			'session_viewonline'    => 1,
			'session_autologin'     => 0,
			'session_admin'         => 0,
			'session_forum_id'      => 0,
		);
		foreach ($row as $column => $default)
		{
			if (array_key_exists($column, $session))
			{
				$row[$column] = in_array($column, $int_columns, true)
					? (int) $session[$column]
					: (string) $session[$column];
			}
		}
		$phpbb_row = array();
		foreach ($columns as $column)
		{
			$phpbb_row[] = $row[$column];
		}
		$stmt->execute($phpbb_row);
	}
	$pdo->commit();
	echo "ok\n";
}
elseif ($command === 'online_delete')
{
	$ids = json_decode(read_stdin(), true);
	if (!is_array($ids))
	{
		fail('online_delete requires a JSON array of session ids');
	}
	$ids = array_values($ids);
	if (count($ids) === 0)
	{
		echo "ok\n";
		exit(0);
	}
	foreach ($ids as $session_id)
	{
		if (preg_match('/^[0-9a-f]{32}$/', (string) $session_id) !== 1)
		{
			fail("online session_id must be 32 hex characters: $session_id");
		}
	}
	$pdo->beginTransaction();
	$stmt = $pdo->prepare("DELETE FROM {$prefix}sessions WHERE session_id = ?");
	foreach ($ids as $session_id)
	{
		$stmt->execute(array((string) $session_id));
	}
	$pdo->commit();
	echo "ok\n";
}
elseif ($command === 'set_user_allow_viewonline')
{
	if (!isset($argv[4]))
	{
		fail('set_user_allow_viewonline requires uid and 0/1 value');
	}
	$uid = (int) $argv[3];
	$value = ((int) $argv[4] !== 0) ? 1 : 0;
	$stmt = $pdo->prepare("UPDATE {$prefix}users SET user_allow_viewonline = ? WHERE user_id = ?");
	$stmt->execute(array($value, $uid));
	echo "ok\n";
}
elseif ($command === 'set_user_fields')
{
	if (!isset($argv[3]))
	{
		fail('set_user_fields requires uid and a JSON object of fields');
	}
	$uid = (int) $argv[3];
	$fields = json_decode(read_stdin(), true);
	if (!is_array($fields) || count($fields) === 0)
	{
		fail('set_user_fields requires a non-empty JSON object');
	}
	$allowed = array('user_type', 'user_regdate', 'user_lastvisit', 'user_posts',
		'user_birthday', 'user_allow_viewonline');
	$sets = array();
	$params = array();
	foreach ($fields as $column => $value)
	{
		if (!is_string($column) || !in_array($column, $allowed, true))
		{
			fail("unsupported user field: $column");
		}
		$sets[] = "$column = ?";
		$params[] = ($column === 'user_birthday') ? (string) $value : (int) $value;
	}
	$params[] = $uid;
	$stmt = $pdo->prepare("UPDATE {$prefix}users SET " . implode(', ', $sets) . " WHERE user_id = ?");
	$stmt->execute($params);
	echo "ok\n";
}
elseif ($command === 'zebra_set')
{
	$cfg = json_decode(read_stdin(), true);
	if (!is_array($cfg) || !isset($cfg['user_id'], $cfg['zebra_id']))
	{
		fail('zebra_set requires user_id and zebra_id');
	}
	$owner = (int) $cfg['user_id'];
	$zebra_id = (int) $cfg['zebra_id'];
	if ($owner <= 0 || $zebra_id <= 0)
	{
		fail('zebra_set requires positive user_id and zebra_id');
	}
	$friend = ((int) ($cfg['friend'] ?? 0) !== 0) ? 1 : 0;
	$foe = ((int) ($cfg['foe'] ?? 0) !== 0) ? 1 : 0;
	$stmt = $pdo->prepare("INSERT INTO {$prefix}zebra (user_id, zebra_id, friend, foe) VALUES (?, ?, ?, ?) "
		. 'ON DUPLICATE KEY UPDATE friend = VALUES(friend), foe = VALUES(foe)');
	$stmt->execute(array($owner, $zebra_id, $friend, $foe));
	echo "ok\n";
}
elseif ($command === 'set_config')
{
	if (!isset($argv[4]) || preg_match('/^[a-z0-9_]+$/', $argv[3]) !== 1)
	{
		fail('set_config requires a config name and value');
	}
	$stmt = $pdo->prepare("UPDATE {$prefix}config SET config_value = ? WHERE config_name = ?");
	$stmt->execute(array((string) $argv[4], (string) $argv[3]));
	echo "ok\n";
}
elseif ($command === 'query')
{
	$sql = trim(read_stdin());
	if ($sql === '' || preg_match('/^\s*(SELECT|SHOW)\b/i', $sql) !== 1)
	{
		fail('query only allows SELECT/SHOW');
	}
	$rows = $pdo->query($sql)->fetchAll();
	echo json_encode($rows, JSON_UNESCAPED_UNICODE), "\n";
}
elseif ($command === 'cleanup')
{
	$cfg = json_decode(read_stdin(), true);
	if (!is_array($cfg) || !isset($cfg['post_id'], $cfg['topic_id'], $cfg['forum_id'], $cfg['change_id']))
	{
		fail('cleanup requires post_id, topic_id, forum_id, change_id');
	}
	$post_id = (int) $cfg['post_id'];
	$topic_id = (int) $cfg['topic_id'];
	$forum_id = (int) $cfg['forum_id'];
	$change_id = (int) $cfg['change_id'];
	$pdo->exec("SET SESSION sql_mode = ''");

	$upload_path = 'files';
	$stmt = $pdo->query("SELECT config_value FROM {$prefix}config WHERE config_name = 'upload_path'");
	$config_upload_path = $stmt->fetchColumn();
	if ($config_upload_path !== false && trim((string) $config_upload_path) !== '')
	{
		$upload_path = trim((string) $config_upload_path, '/');
	}
	$attach_files = array();
	$attach_where = array();
	if (isset($cfg['attach_id']))
	{
		$attach_where[] = 'attach_id > ' . (int) $cfg['attach_id'];
	}
	$attach_where[] = '(post_msg_id > ' . $post_id . ' AND in_message = 0)';
	$stmt = $pdo->query("SELECT physical_filename, thumbnail FROM {$prefix}attachments WHERE " . implode(' OR ', $attach_where));
	foreach ($stmt->fetchAll() as $att_row)
	{
		$physical_filename = basename((string) $att_row['physical_filename']);
		if ($physical_filename !== '' && $physical_filename !== '.' && $physical_filename !== '..')
		{
			$attach_files[] = $upload_path . '/' . $physical_filename;
			if ((int) $att_row['thumbnail'] !== 0)
			{
				$attach_files[] = $upload_path . '/thumb_' . $physical_filename;
			}
		}
	}

	$pdo->beginTransaction();
	$pdo->exec("DELETE FROM {$prefix}attachments WHERE " . implode(' OR ', $attach_where));
	$pdo->exec("DELETE FROM {$prefix}bookmarks WHERE topic_id > $topic_id");
	$pdo->exec("DELETE FROM {$prefix}topics_watch WHERE topic_id > $topic_id");
	$pdo->exec("DELETE FROM {$prefix}topics_track WHERE topic_id > $topic_id");
	$pdo->exec("DELETE FROM {$prefix}forums_track WHERE forum_id > $forum_id");
	$pdo->exec("DELETE FROM {$prefix}posts WHERE post_id > $post_id");
	$pdo->exec("DELETE FROM {$prefix}topics WHERE topic_id > $topic_id");
	$pdo->exec("DELETE FROM {$prefix}acl_groups WHERE forum_id > $forum_id");
	$pdo->exec("DELETE FROM {$prefix}forums WHERE forum_id > $forum_id");
	$pdo->exec("DELETE FROM {$prefix}lbbs_change_log WHERE change_id > $change_id");

	$forum_stats_cols = array(
		'forum_posts_approved', 'forum_posts_unapproved', 'forum_posts_softdeleted',
		'forum_topics_approved', 'forum_topics_unapproved', 'forum_topics_softdeleted',
		'forum_last_post_id', 'forum_last_poster_id', 'forum_last_post_subject',
		'forum_last_post_time', 'forum_last_poster_name', 'forum_last_poster_colour',
	);
	if (isset($cfg['forum_stats']) && is_array($cfg['forum_stats']) && isset($cfg['baseline_forum_id']))
	{
		$sets = array();
		$params = array((int) $cfg['baseline_forum_id']);
		foreach ($forum_stats_cols as $col)
		{
			if (array_key_exists($col, $cfg['forum_stats']))
			{
				$sets[] = "$col = ?";
				$params[] = $cfg['forum_stats'][$col];
			}
		}
		if (count($sets) > 0)
		{
			$stmt = $pdo->prepare("UPDATE {$prefix}forums SET " . implode(', ', $sets) . " WHERE forum_id = ?");
			$stmt->execute($params);
		}
	}
	if (isset($cfg['config_values']) && is_array($cfg['config_values']))
	{
		$stmt = $pdo->prepare("UPDATE {$prefix}config SET config_value = ? WHERE config_name = ?");
		foreach ($cfg['config_values'] as $name => $value)
		{
			$stmt->execute(array((string) $value, (string) $name));
		}
	}
	if (isset($cfg['online_sessions']) && is_array($cfg['online_sessions']) && count($cfg['online_sessions']) > 0)
	{
		$del_stmt = $pdo->prepare("DELETE FROM {$prefix}sessions WHERE session_id = ?");
		foreach ($cfg['online_sessions'] as $session_id)
		{
			if (preg_match('/^[0-9a-f]{32}$/', (string) $session_id) !== 1)
			{
				fail("online session_id must be 32 hex characters: $session_id");
			}
			$del_stmt->execute(array((string) $session_id));
		}
	}
	if (isset($cfg['zebra_owner_id']) && isset($cfg['zebra_rows']) && is_array($cfg['zebra_rows']))
	{
		$owner = (int) $cfg['zebra_owner_id'];
		if ($owner <= 0)
		{
			fail('zebra cleanup requires positive zebra_owner_id');
		}
		$stmt = $pdo->prepare("DELETE FROM {$prefix}zebra WHERE user_id = ?");
		$stmt->execute(array($owner));
		$ins = $pdo->prepare("INSERT INTO {$prefix}zebra (user_id, zebra_id, friend, foe) VALUES (?, ?, ?, ?)");
		foreach ($cfg['zebra_rows'] as $row)
		{
			if (!is_array($row) || !isset($row['zebra_id']))
			{
				fail('zebra cleanup row requires zebra_id');
			}
			$ins->execute(array($owner, (int) $row['zebra_id'],
				((int) ($row['friend'] ?? 0) !== 0) ? 1 : 0,
				((int) ($row['foe'] ?? 0) !== 0) ? 1 : 0));
		}
	}
	if (isset($cfg['user_snapshots']) && is_array($cfg['user_snapshots']))
	{
		$snapshot_columns = array('user_type', 'user_regdate', 'user_lastvisit',
			'user_posts', 'user_birthday', 'user_allow_viewonline');
		foreach ($cfg['user_snapshots'] as $snapshot)
		{
			if (!is_array($snapshot) || !isset($snapshot['user_id']))
			{
				fail('user snapshot requires user_id');
			}
			$sets = array();
			$params = array();
			foreach ($snapshot_columns as $column)
			{
				if (array_key_exists($column, $snapshot))
				{
					$sets[] = "$column = ?";
					$params[] = ($column === 'user_birthday') ? (string) $snapshot[$column]
						: (int) $snapshot[$column];
				}
			}
			if (count($sets) > 0)
			{
				$params[] = (int) $snapshot['user_id'];
				$stmt = $pdo->prepare("UPDATE {$prefix}users SET " . implode(', ', $sets)
					. " WHERE user_id = ?");
				$stmt->execute($params);
			}
		}
	}
	if (isset($cfg['user_id'], $cfg['user_posts']))
	{
		$stmt = $pdo->prepare("UPDATE {$prefix}users SET user_posts = ? WHERE user_id = ?");
		$stmt->execute(array((int) $cfg['user_posts'], (int) $cfg['user_id']));
	}
	if (isset($cfg['user_id'], $cfg['user_allow_viewonline']))
	{
		$stmt = $pdo->prepare("UPDATE {$prefix}users SET user_allow_viewonline = ? WHERE user_id = ?");
		$stmt->execute(array((int) $cfg['user_allow_viewonline'], (int) $cfg['user_id']));
	}
	if (isset($cfg['user_id'], $cfg['user_permissions']))
	{
		$stmt = $pdo->prepare("UPDATE {$prefix}users SET user_permissions = ? WHERE user_id = ?");
		$stmt->execute(array((string) $cfg['user_permissions'], (int) $cfg['user_id']));
	}
	$pdo->commit();
	foreach ($attach_files as $attach_file)
	{
		@unlink($phpbb_root . '/' . $attach_file);
	}
	echo "ok\n";
}
else
{
	fail("unknown command: $command");
}
