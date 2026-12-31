#!/usr/bin/env php
<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026-2027 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - CLI worker.
 *
 * Persistent worker: reads newline-delimited JSON requests on stdin, writes
 * flat JSON lines on stdout (records followed by a {"type":"end",...} line),
 * and keeps running until stdin reaches EOF. A standalone request followed by
 * EOF is still handled as a one-shot call.
 *
 * PHPBB root is taken from LBBS_PHPBB_ROOT or the sibling phpBB3 directory.
 *
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

if (PHP_SAPI !== 'cli')
{
	fwrite(STDERR, "This worker must run from the command line.\n");
	exit(2);
}

define('IN_PHPBB', true);

ini_set('display_errors', 'stderr');
ini_set('log_errors', '1');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

const LBBS_WORKER_VERSION = '0.1.0';
const LBBS_MAX_ATTACHMENTS = 64;
const LBBS_MAX_MODERATORS = 3;

class LBBSWorkerFailure extends RuntimeException
{
}

function lbbs_emit($data)
{
	$line = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	if ($line === false)
	{
		$line = '{"type":"end","ok":false,"error":"json_encode_failed"}';
	}
	fwrite(STDOUT, $line . "\n");
	fflush(STDOUT);
}

function lbbs_fail($code, $message, $exit_code = 1)
{
	lbbs_emit(array(
		'type'          => 'end',
		'ok'            => false,
		'error'         => (string) $code,
		'error_message' => (string) $message,
	));
	throw new LBBSWorkerFailure((string) $code . ': ' . (string) $message, (int) $exit_code);
}

// phpBB's DB driver raises E_USER_ERROR on SQL failures unless return_on_error
// is enabled, which kills the worker before lbbs_fail() can emit an end record.
function lbbs_sql_query_soft($sql)
{
	global $db;

	$db->sql_return_on_error(true);
	$result = $db->sql_query($sql);
	$db->sql_return_on_error(false);

	return $result;
}

// Notification e-mails are rendered through Twig; the worker may run as a
// different user from phpBB and must not write the web server's Twig cache.
function lbbs_disable_template_cache($container)
{
	$name = 'core.template.cache_path';
	try
	{
		$cache_path = $container->getParameter($name);
	}
	catch (\Throwable $e)
	{
		return;
	}
	if ($cache_path === false || $cache_path === null)
	{
		return;
	}

	try
	{
		$container->setParameter($name, false);
		return;
	}
	catch (\LogicException $e)
	{
		// Compiled containers freeze their parameter bag; patch the private array
		// that getParameter() reads.
	}

	for ($class = new \ReflectionClass($container); $class !== false; $class = $class->getParentClass())
	{
		if (!$class->hasProperty('parameters'))
		{
			continue;
		}
		$property = $class->getProperty('parameters');
		$property->setAccessible(true);
		$parameters = $property->getValue($container);
		if (is_array($parameters))
		{
			$parameters[$name] = false;
			$property->setValue($container, $parameters);
			return;
		}
	}

	for ($class = new \ReflectionClass($container); $class !== false; $class = $class->getParentClass())
	{
		if (!$class->hasProperty('parameterBag'))
		{
			continue;
		}
		$property = $class->getProperty('parameterBag');
		$property->setAccessible(true);
		$bag = $property->getValue($container);
		if ($bag === null)
		{
			break;
		}
		$bag_class = new \ReflectionClass($bag);
		if ($bag_class->hasProperty('parameters'))
		{
			$bag_property = $bag_class->getProperty('parameters');
			$bag_property->setAccessible(true);
			$parameters = $bag_property->getValue($bag);
			if (is_array($parameters))
			{
				$parameters[$name] = false;
				$bag_property->setValue($bag, $parameters);
				return;
			}
		}
		break;
	}
}

function lbbs_normalize_ip($ip)
{
	$ip = trim((string) $ip);
	if ($ip === '')
	{
		return '';
	}

	// Strip [v6]:port, zone id and canonicalize.
	if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $ip, $m))
	{
		$ip = $m[1];
	}
	if (($pos = strpos($ip, '%')) !== false)
	{
		$ip = substr($ip, 0, $pos);
	}
	if (filter_var($ip, FILTER_VALIDATE_IP) === false)
	{
		return '';
	}
	$packed = @inet_pton($ip);
	if ($packed === false)
	{
		return '';
	}
	$norm = @inet_ntop($packed);
	return ($norm === false) ? '' : $norm;
}

function lbbs_plain_text($s)
{
	$s = strip_tags((string) $s);
	$s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	return trim(preg_replace('/\s+/u', ' ', $s));
}

function lbbs_worker_cache_dir($phpbb_root_path)
{
	$uid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
	$dir = rtrim(sys_get_temp_dir(), '/') . '/lbbs-phpbb-cache-' . $uid . '-' . substr(sha1($phpbb_root_path), 0, 8) . '/';
	if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))
	{
		return null;
	}

	return is_writable($dir) ? $dir : null;
}

function lbbs_bootstrap($root)
{
	global $phpbb_root_path, $phpEx, $phpbb_container, $cache, $user, $auth, $db, $config, $request,
		$language, $phpbb_log, $phpbb_dispatcher, $phpbb_class_loader, $phpbb_class_loader_ext,
		$lbbs_table_prefix, $table_prefix, $lbbs_db_driver, $lbbs_db_config;

	$phpbb_root_path = rtrim($root, '/') . '/';
	$phpEx = 'php';

	require($phpbb_root_path . 'includes/startup.' . $phpEx);
	require($phpbb_root_path . 'phpbb/class_loader.' . $phpEx);

	$phpbb_class_loader = new \phpbb\class_loader('phpbb\\', "{$phpbb_root_path}phpbb/", $phpEx);
	$phpbb_class_loader->register();

	$phpbb_config_php_file = new \phpbb\config_php_file($phpbb_root_path, $phpEx);
	$cfg = $phpbb_config_php_file->get_all();
	$table_prefix = $cfg['table_prefix'];
	$lbbs_table_prefix = $table_prefix;

	if (!defined('PHPBB_ENVIRONMENT'))
	{
		define('PHPBB_ENVIRONMENT', 'production');
	}
	if (!defined('PHPBB_INSTALLED') || !PHPBB_INSTALLED)
	{
		throw new RuntimeException('phpBB is not installed (config.php does not define PHPBB_INSTALLED)');
	}

	require($phpbb_root_path . 'includes/constants.' . $phpEx);
	require($phpbb_root_path . 'includes/functions.' . $phpEx);
	require($phpbb_root_path . 'includes/functions_content.' . $phpEx);
	require($phpbb_root_path . 'includes/functions_admin.' . $phpEx);
	require($phpbb_root_path . 'includes/functions_posting.' . $phpEx);
	require($phpbb_root_path . 'includes/functions_compatibility.' . $phpEx);
	require($phpbb_root_path . 'includes/utf/utf_tools.' . $phpEx);
	require_once($phpbb_root_path . 'includes/message_parser.' . $phpEx);

	$phpbb_class_loader_ext = new \phpbb\class_loader('\\', "{$phpbb_root_path}ext/", $phpEx);
	$phpbb_class_loader_ext->register();

	$builder = new \phpbb\di\container_builder($phpbb_root_path, $phpEx);
	$worker_cache_dir = lbbs_worker_cache_dir($phpbb_root_path);
	if ($worker_cache_dir !== null)
	{
		$builder->with_cache_dir($worker_cache_dir);
	}
	$phpbb_container = $builder->with_config($phpbb_config_php_file)->get_container();
	lbbs_disable_template_cache($phpbb_container);
	$phpbb_container->get('request')->enable_super_globals();
	$lbbs_db_driver = $phpbb_container->get('dbal.conn.driver');
	$lbbs_db_config = $cfg;
	require($phpbb_root_path . 'includes/compatibility_globals.' . $phpEx);
	register_compatibility_globals();

	// CLI workers may run as another user and cannot write phpBB's file cache;
	// a failed cache write in sql_save() would return an already-freed result.
	if ($cache->get_driver() instanceof \phpbb\cache\driver\file
		&& !is_writable($phpbb_root_path . 'cache/' . PHPBB_ENVIRONMENT . '/'))
	{
		$cache->set_driver(new \phpbb\cache\driver\dummy());
	}

	$config = $phpbb_container->get('config');
	$language = $phpbb_container->get('language');
	$language->set_default_language($config['default_lang']);
	$language->add_lang(array('common', 'posting', 'mcp', 'viewtopic', 'acp/common'));

	$user = $phpbb_container->get('user');
	$user->data = array(
		'user_id'        => ANONYMOUS,
		'user_type'      => USER_IGNORE,
		'username'       => 'Anonymous',
		'username_clean' => 'anonymous',
		'user_colour'    => '',
		'is_registered'  => false,
		'is_bot'         => false,
	);
	$user->ip = '127.0.0.1';
	$user->browser = 'LBBS';
	$user->forwarded_for = '';
}

function lbbs_db_ensure_connected()
{
	global $lbbs_db_driver, $lbbs_db_config;

	if (!is_object($lbbs_db_driver))
	{
		return false;
	}

	$link = $lbbs_db_driver->get_db_connect_id();
	if ($link instanceof \mysqli)
	{
		$result = @$link->query('SELECT 1');
		if ($result instanceof \mysqli_result)
		{
			$result->free();
			return true;
		}
		@$link->close();
	}
	if (!is_array($lbbs_db_config))
	{
		return false;
	}

	$lbbs_db_driver->sql_return_on_error(true);
	$connected = $lbbs_db_driver->sql_connect(
		$lbbs_db_config['dbhost'],
		$lbbs_db_config['dbuser'],
		$lbbs_db_config['dbpasswd'],
		$lbbs_db_config['dbname'],
		$lbbs_db_config['dbport'] ?? null,
		false,
		defined('PHPBB_DB_NEW_LINK') && PHPBB_DB_NEW_LINK
	);
	$lbbs_db_driver->sql_return_on_error(false);

	return $connected !== false && !is_array($connected);
}

function lbbs_get_user($uid)
{
	global $db;

	$sql = 'SELECT * FROM ' . USERS_TABLE . ' WHERE user_id = ' . (int) $uid;
	$result = $db->sql_query($sql);
	$row = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);

	return $row ?: null;
}

function lbbs_set_user_context($row, $client_ip, $is_registered = null)
{
	global $user, $auth;

	$data = $row;
	$data['user_id'] = (int) $row['user_id'];
	if ($is_registered === null)
	{
		$is_registered = ((int) $row['user_type'] === USER_NORMAL || (int) $row['user_type'] === USER_FOUNDER);
	}
	$data['is_registered'] = (bool) $is_registered;
	$data['is_bot'] = false;
	if (!isset($data['user_colour']) || $data['user_colour'] === null)
	{
		$data['user_colour'] = '';
	}
	if (!isset($data['username']) || $data['username'] === null)
	{
		$data['username'] = '';
	}

	$user->data = $data;
	$auth->acl($user->data);
	$user->data = $data;

	$user->ip = ($client_ip !== '') ? $client_ip : '127.0.0.1';
	$user->browser = 'LBBS';
	$user->forwarded_for = '';

	return $user->data;
}

function lbbs_reset_user_context()
{
	global $user;

	if ((int) ($user->data['user_id'] ?? 0) !== ANONYMOUS)
	{
		$row = lbbs_get_user(ANONYMOUS);
		if ($row)
		{
			lbbs_set_user_context($row, '', false);
			return;
		}
	}

	$user->ip = '127.0.0.1';
	$user->browser = 'LBBS';
	$user->forwarded_for = '';
}

function lbbs_rollback_transaction()
{
	global $db;

	if (!is_object($db))
	{
		return;
	}
	try
	{
		$db->sql_transaction('rollback');
	}
	catch (Throwable $e)
	{
		fwrite(STDERR, 'lbbs-worker rollback failed: ' . $e->getMessage() . "\n");
	}
}

function lbbs_article_row_sql($where, $order_limit)
{
	return 'SELECT p.post_id, p.topic_id, p.forum_id, p.poster_id, p.post_username, p.post_subject, p.post_text, '
		. 'p.post_time, p.poster_ip, p.post_edit_time, p.post_edit_count, p.post_visibility, p.post_attachment, p.bbcode_uid, '
		. 'p.bbcode_bitfield, p.enable_bbcode, p.enable_smilies, p.enable_magic_url, p.enable_sig, '
		. 't.topic_title, t.topic_status, t.topic_type, t.topic_visibility, t.topic_first_post_id, '
		. '(SELECT MIN(CASE WHEN p2.post_visibility <> ' . ITEM_APPROVED . ' THEN p2.post_id END) FROM ' . POSTS_TABLE . ' p2 WHERE p2.topic_id = p.topic_id) AS topic_min_hidden_post_id, '
		. 'u.username '
		. 'FROM ' . POSTS_TABLE . ' p '
		. 'INNER JOIN ' . TOPICS_TABLE . ' t ON t.topic_id = p.topic_id '
		. 'LEFT JOIN ' . USERS_TABLE . ' u ON u.user_id = p.poster_id '
		. $where . ' ' . $order_limit;
}

function lbbs_revision($row)
{
	return (int) $row['post_edit_time'] . ':' . (int) $row['post_edit_count'] . ':'
		. md5((string) $row['post_subject'] . "\n" . (string) $row['post_text']);
}

function lbbs_fetch_post_attachments($row)
{
	global $db;

	if (empty($row['post_attachment']))
	{
		return array();
	}

	$sql = 'SELECT attach_id, real_filename, filesize FROM ' . ATTACHMENTS_TABLE
		. ' WHERE post_msg_id = ' . (int) $row['post_id']
		. ' AND in_message = 0 AND is_orphan = 0'
		. ' ORDER BY attach_id ASC'
		. ' LIMIT ' . LBBS_MAX_ATTACHMENTS;
	$result = $db->sql_query($sql);
	$attachments = array();
	if ($result)
	{
		while ($att = $db->sql_fetchrow($result))
		{
			$attachments[] = array(
				'id'       => (int) $att['attach_id'],
				'filename' => utf8_basename((string) $att['real_filename']),
				'size'     => (int) $att['filesize'],
			);
		}
		$db->sql_freeresult($result);
	}

	return $attachments;
}

function lbbs_fetch_post_attachment_data($post_id)
{
	global $db;

	$sql = 'SELECT attach_id, attach_comment FROM ' . ATTACHMENTS_TABLE
		. ' WHERE post_msg_id = ' . (int) $post_id
		. ' AND in_message = 0 AND is_orphan = 0'
		. ' ORDER BY attach_id ASC';
	$result = $db->sql_query($sql);
	$attachment_data = array();
	if ($result)
	{
		while ($att = $db->sql_fetchrow($result))
		{
			$attachment_data[] = array(
				'attach_id'      => (int) $att['attach_id'],
				'is_orphan'      => 0,
				'attach_comment' => (string) $att['attach_comment'],
			);
		}
		$db->sql_freeresult($result);
	}

	return $attachment_data;
}

function lbbs_emit_article($row, $extra = array())
{
	$revision = lbbs_revision($row);
	$visible = ((int) $row['post_visibility'] === ITEM_APPROVED && (int) $row['topic_visibility'] === ITEM_APPROVED) ? 1 : 0;

	$first_post_id = (int) $row['topic_first_post_id'];
	$post_id = (int) $row['post_id'];
	$parent_post_id = $first_post_id;
	if ($post_id < $first_post_id && (int) $row['post_visibility'] !== ITEM_APPROVED)
	{
		// Hidden posts before the current first approved post form the old
		// topic chain rooted at the earliest hidden post. Visible posts with
		// smaller post_id here are replies moved in from another topic.
		$min_hidden_post_id = (int) ($row['topic_min_hidden_post_id'] ?? 0);
		$parent_post_id = ($min_hidden_post_id > 0) ? $min_hidden_post_id : $post_id;
	}

	$topic_type = (int) $row['topic_type'];
	$ontop = 0;
	if ($post_id === $first_post_id)
	{
		if ($topic_type === 1) // POST_STICKY
		{
			$ontop = 1;
		}
		else if ($topic_type === 2 || $topic_type === 3) // POST_ANNOUNCE / POST_GLOBAL
		{
			$ontop = 2;
		}
	}

	$title = ($row['post_subject'] !== '' && $row['post_subject'] !== null) ? $row['post_subject'] : $row['topic_title'];
	$author = ($row['username'] !== null && $row['username'] !== '') ? $row['username'] : (($row['post_username'] !== '' && $row['post_username'] !== null) ? $row['post_username'] : 'Guest');

	$attachments = lbbs_fetch_post_attachments($row);
	$attachment_fields = array(
		'attachment_count' => count($attachments),
	);
	foreach ($attachments as $index => $att)
	{
		$n = $index + 1;
		$attachment_fields['attach_' . $n . '_id'] = $att['id'];
		$attachment_fields['attach_' . $n . '_filename'] = $att['filename'];
		$attachment_fields['attach_' . $n . '_size'] = $att['size'];
	}

	$out = array_merge(array(
		'type'            => 'article',
		'article_id'      => (int) $row['post_id'],
		'thread_id'       => (int) $row['topic_id'],
		'board_id'        => (int) $row['forum_id'],
		'parent_post_id'  => $parent_post_id,
		'revision'        => $revision,
		'poster_id'       => (int) $row['poster_id'],
		'title'           => (string) $title,
		'author'          => (string) $author,
		'sub_dt'          => (int) $row['post_time'],
		'sub_ip'          => (string) $row['poster_ip'],
		'visible'         => $visible,
		'lock'            => ((int) $row['topic_status'] === ITEM_LOCKED) ? 1 : 0,
		'ontop'           => $ontop,
		'transship'       => 0,
	), $attachment_fields, array(
		'content'         => (string) $row['post_text'],
		'bbcode_uid'      => (string) $row['bbcode_uid'],
		'post_visibility' => (int) $row['post_visibility'],
		'topic_visibility'=> (int) $row['topic_visibility'],
	), $extra);

	lbbs_emit($out);
}

function lbbs_fetch_post($post_id)
{
	global $db;

	$sql = lbbs_article_row_sql('WHERE p.post_id = ' . (int) $post_id, '');
	$result = $db->sql_query($sql);
	$row = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);

	return $row ?: null;
}

function lbbs_is_topic_watched($uid, $topic_id)
{
	global $db;

	$uid = (int) $uid;
	$topic_id = (int) $topic_id;
	if ($uid <= 0 || $uid === ANONYMOUS || $topic_id <= 0)
	{
		return 0;
	}
	$sql = 'SELECT topic_id FROM ' . TOPICS_WATCH_TABLE . '
		WHERE topic_id = ' . $topic_id . '
			AND user_id = ' . $uid;
	$result = $db->sql_query_limit($sql, 1);
	$row = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);

	return $row ? 1 : 0;
}

function lbbs_set_topic_watch($uid, $topic_id, $watch)
{
	global $db;

	$uid = (int) $uid;
	$topic_id = (int) $topic_id;
	if ($uid <= 0 || $uid === ANONYMOUS || $topic_id <= 0)
	{
		return;
	}
	$sql = 'SELECT notify_status FROM ' . TOPICS_WATCH_TABLE . '
		WHERE topic_id = ' . $topic_id . '
			AND user_id = ' . $uid;
	$result = $db->sql_query_limit($sql, 1);
	$row = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);

	if ($watch)
	{
		if (!$row)
		{
			$sql = 'INSERT INTO ' . TOPICS_WATCH_TABLE . ' (user_id, topic_id, notify_status)
				VALUES (' . $uid . ', ' . $topic_id . ', ' . NOTIFY_YES . ')';
			$db->sql_query($sql);
		}
		else if ((int) $row['notify_status'] !== NOTIFY_YES)
		{
			$sql = 'UPDATE ' . TOPICS_WATCH_TABLE . ' SET notify_status = ' . NOTIFY_YES . '
				WHERE topic_id = ' . $topic_id . '
					AND user_id = ' . $uid;
			$db->sql_query($sql);
		}
	}
	else if ($row)
	{
		$sql = 'DELETE FROM ' . TOPICS_WATCH_TABLE . '
			WHERE topic_id = ' . $topic_id . '
				AND user_id = ' . $uid;
		$db->sql_query($sql);
	}
}

function lbbs_submit_posting($req, $mode)
{
	global $db, $auth, $config;

	$client_ip = lbbs_normalize_ip($req['client_ip'] ?? '');
	if ($client_ip === '')
	{
		lbbs_fail('invalid_client_ip', 'client_ip is required and must be a valid IP address');
	}
	$uid = (int) ($req['uid'] ?? 0);
	$message = (string) ($req['message'] ?? '');
	$sign_id = (int) ($req['sign_id'] ?? 0);
	$reply_note = !empty($req['reply_note']) ? 1 : 0;
	if ($uid <= 0 || trim($message) === '')
	{
		lbbs_fail('invalid_request', 'uid and message are required');
	}

	$row = lbbs_get_user($uid);
	if (!$row)
	{
		lbbs_fail('user_not_found', 'user not found');
	}
	$udata = lbbs_set_user_context($row, $client_ip);
	if (!$udata['is_registered'])
	{
		lbbs_fail('user_not_registered', 'user is not an active registered user');
	}

	$topic = null;
	if ($mode === 'reply')
	{
		$topic_id = (int) ($req['topic_id'] ?? 0);
		$target_post_id = (int) ($req['post_id'] ?? 0);
		if ($topic_id <= 0 && $target_post_id > 0)
		{
			$sql = 'SELECT topic_id FROM ' . POSTS_TABLE . ' WHERE post_id = ' . $target_post_id;
			$result = $db->sql_query($sql);
			$row = $db->sql_fetchrow($result);
			$db->sql_freeresult($result);
			if (!$row)
			{
				lbbs_fail('post_not_found', 'target post not found');
			}
			$topic_id = (int) $row['topic_id'];
		}
		if ($topic_id <= 0)
		{
			lbbs_fail('invalid_request', 'topic_id or post_id is required');
		}

		$sql = 'SELECT * FROM ' . TOPICS_TABLE . ' WHERE topic_id = ' . $topic_id;
		$result = $db->sql_query($sql);
		$topic = $db->sql_fetchrow($result);
		$db->sql_freeresult($result);
		if (!$topic)
		{
			lbbs_fail('topic_not_found', 'topic not found');
		}
		$forum_id = (int) $topic['forum_id'];
	}
	else
	{
		$forum_id = (int) ($req['forum_id'] ?? $req['board_id'] ?? 0);
		if ($forum_id <= 0)
		{
			lbbs_fail('invalid_request', 'forum_id is required');
		}
	}

	$sql = 'SELECT * FROM ' . FORUMS_TABLE . ' WHERE forum_id = ' . $forum_id;
	$result = $db->sql_query($sql);
	$forum = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);
	if (!$forum)
	{
		lbbs_fail('forum_not_found', 'forum not found');
	}

	$subject = trim((string) ($req['subject'] ?? ''));
	if ($mode === 'reply')
	{
		if (!$auth->acl_get('f_reply', $forum_id))
		{
			lbbs_fail('not_allowed', 'user may not reply in this forum');
		}
		if ((int) $topic['topic_visibility'] !== ITEM_APPROVED)
		{
			lbbs_fail('not_allowed', 'topic is not approved/visible');
		}
		if (((int) $forum['forum_status'] === ITEM_LOCKED || (int) $topic['topic_status'] === ITEM_LOCKED)
			&& !$auth->acl_get('m_lock', $forum_id))
		{
			lbbs_fail('topic_locked', 'forum or topic is locked');
		}
		if ($subject === '')
		{
			$subject = (string) $topic['topic_title'];
			if (str_starts_with($subject, 'Re: ') === false)
			{
				$subject = 'Re: ' . $subject;
			}
		}
	}
	else
	{
		if (!$auth->acl_get('f_post', $forum_id))
		{
			lbbs_fail('not_allowed', 'user may not post in this forum');
		}
		if ((int) $forum['forum_status'] === ITEM_LOCKED && !$auth->acl_get('m_edit', $forum_id))
		{
			lbbs_fail('forum_locked', 'forum is locked');
		}
		if ($subject === '')
		{
			lbbs_fail('invalid_request', 'subject is required for a new topic');
		}
	}
	$subject = truncate_string($subject, 120);

	$bbcode_status = ($config['allow_bbcode'] && $auth->acl_get('f_bbcode', $forum_id));
	$smilies_status = ($config['allow_smilies'] && $auth->acl_get('f_smilies', $forum_id));
	$img_status = ($bbcode_status && $auth->acl_get('f_img', $forum_id));
	$url_status = (bool) $config['allow_post_links'];
	$flash_status = ($bbcode_status && $auth->acl_get('f_flash', $forum_id) && $config['allow_post_flash']);
	$quote_status = true;

	$message_parser = new \parse_message();
	$message_parser->message = $message;
	$message_parser->parse($bbcode_status ? 1 : 0, $url_status ? 1 : 0, $smilies_status ? 1 : 0,
		$img_status, $flash_status, $quote_status, $url_status);
	$message_md5 = md5($message_parser->message);

	$enable_sig = ($sign_id > 0) && (bool) $config['allow_sig']
		&& $auth->acl_get('f_sigs', $forum_id) && $auth->acl_get('u_sig');
	$notify_allowed = (bool) $config['allow_topic_notify'];
	$watch_topic_id = ($mode === 'reply') ? (int) $topic['topic_id'] : 0;
	$notify_set = $notify_allowed ? lbbs_is_topic_watched($uid, $watch_topic_id) : 0;
	$notify = ($notify_allowed && $reply_note) ? 1 : 0;

	$data = array(
		'topic_title'       => ($mode === 'reply') ? (string) $topic['topic_title'] : $subject,
		'topic_first_post_id' => ($mode === 'reply') ? (int) $topic['topic_first_post_id'] : 0,
		'topic_last_post_id'  => ($mode === 'reply') ? (int) $topic['topic_last_post_id'] : 0,
		'topic_time_limit'  => 0,
		'topic_attachment'  => 0,
		'post_id'           => 0,
		'topic_id'          => ($mode === 'reply') ? (int) $topic['topic_id'] : 0,
		'forum_id'          => $forum_id,
		'icon_id'           => 0,
		'poster_id'         => $uid,
		'enable_sig'        => $enable_sig,
		'enable_bbcode'     => (bool) $bbcode_status,
		'enable_smilies'    => (bool) $smilies_status,
		'enable_urls'       => (bool) $url_status,
		'enable_indexing'   => true,
		'message_md5'       => (string) $message_md5,
		'post_checksum'     => '',
		'post_edit_reason'  => '',
		'post_edit_user'    => 0,
		'forum_parents'     => '',
		'forum_name'        => (string) $forum['forum_name'],
		'notify'            => $notify,
		'notify_set'        => $notify_set,
		'poster_ip'         => $client_ip,
		'post_edit_locked'  => 0,
		'bbcode_bitfield'   => (string) $message_parser->bbcode_bitfield,
		'bbcode_uid'        => (string) $message_parser->bbcode_uid,
		'message'           => (string) $message_parser->message,
		'attachment_data'   => array(),
		'filename_data'     => array(),
		'topic_status'      => ($mode === 'reply') ? (int) $topic['topic_status'] : 0,
		'topic_visibility'  => false,
		'post_visibility'   => false,
	);

	$poll = array();
	$url = submit_post($mode, $subject, '', POST_NORMAL, $poll, $data, true, true);

	$new_post_id = (int) ($data['post_id'] ?? 0);
	if ($notify_allowed)
	{
		$watch_topic_id = (int) ($data['topic_id'] ?? (($mode === 'reply') ? (int) $topic['topic_id'] : 0));
		lbbs_set_topic_watch($uid, $watch_topic_id, $notify);
	}
	$new_row = ($new_post_id > 0) ? lbbs_fetch_post($new_post_id) : null;
	$revision = $new_row ? lbbs_revision($new_row) : '';

	lbbs_emit(array(
		'type'      => 'end',
		'ok'        => true,
		'post_id'   => $new_post_id,
		'topic_id'  => (int) ($data['topic_id'] ?? ($topic['topic_id'] ?? 0)),
		'forum_id'  => $forum_id,
		'revision'  => $revision,
		'redirect'  => (string) $url,
		'client_ip' => $client_ip,
	));
}

function lbbs_edit_post($req)
{
	global $db, $auth, $config;

	$client_ip = lbbs_normalize_ip($req['client_ip'] ?? '');
	if ($client_ip === '')
	{
		lbbs_fail('invalid_client_ip', 'client_ip is required and must be a valid IP address');
	}
	$uid = (int) ($req['uid'] ?? 0);
	$post_id = (int) ($req['post_id'] ?? 0);
	$message = (string) ($req['message'] ?? '');
	$reply_note = !empty($req['reply_note']) ? 1 : 0;
	if ($uid <= 0 || $post_id <= 0 || trim($message) === '')
	{
		lbbs_fail('invalid_request', 'uid, post_id and message are required');
	}

	$row = lbbs_get_user($uid);
	if (!$row)
	{
		lbbs_fail('user_not_found', 'user not found');
	}
	$udata = lbbs_set_user_context($row, $client_ip);
	if (!$udata['is_registered'])
	{
		lbbs_fail('user_not_registered', 'user is not an active registered user');
	}

	$sql = 'SELECT p.* FROM ' . POSTS_TABLE . ' p WHERE p.post_id = ' . $post_id;
	$result = $db->sql_query($sql);
	$post = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);
	if (!$post)
	{
		lbbs_fail('post_not_found', 'post not found');
	}

	$topic_id = (int) $post['topic_id'];
	$forum_id = (int) $post['forum_id'];
	$sql = 'SELECT * FROM ' . TOPICS_TABLE . ' WHERE topic_id = ' . $topic_id;
	$result = $db->sql_query($sql);
	$topic = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);
	if (!$topic)
	{
		lbbs_fail('topic_not_found', 'topic not found');
	}
	$sql = 'SELECT * FROM ' . FORUMS_TABLE . ' WHERE forum_id = ' . $forum_id;
	$result = $db->sql_query($sql);
	$forum = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);
	if (!$forum)
	{
		lbbs_fail('forum_not_found', 'forum not found');
	}

	$is_mod = (bool) $auth->acl_get('m_edit', $forum_id);
	if (!$auth->acl_gets('f_edit', 'm_edit', $forum_id))
	{
		lbbs_fail('not_allowed', 'user may not edit posts in this forum');
	}
	if (((int) $forum['forum_status'] === ITEM_LOCKED || (int) $topic['topic_status'] === ITEM_LOCKED) && !$is_mod)
	{
		lbbs_fail('topic_locked', 'forum or topic is locked');
	}
	if ((int) $topic['topic_visibility'] !== ITEM_APPROVED || (int) $post['post_visibility'] !== ITEM_APPROVED)
	{
		lbbs_fail('not_allowed', 'post or topic is not approved/visible');
	}
	if (!$is_mod)
	{
		if ((int) $post['poster_id'] !== $uid)
		{
			lbbs_fail('not_allowed', 'user may not edit another user\'s post');
		}
		if ((int) $config['edit_time'] && (int) $post['post_time'] <= time() - ((int) $config['edit_time'] * 60))
		{
			lbbs_fail('edit_time_expired', 'edit time limit has passed');
		}
		if ((int) $post['post_edit_locked'])
		{
			lbbs_fail('post_edit_locked', 'post is locked for editing');
		}
	}

	$subject = trim((string) ($req['subject'] ?? ''));
	if ($subject === '')
	{
		$subject = (string) $post['post_subject'];
	}
	$subject = truncate_string($subject, 120);

	$bbcode_status = ($config['allow_bbcode'] && $auth->acl_get('f_bbcode', $forum_id));
	$smilies_status = ($config['allow_smilies'] && $auth->acl_get('f_smilies', $forum_id));
	$img_status = ($bbcode_status && $auth->acl_get('f_img', $forum_id));
	$url_status = (bool) $config['allow_post_links'];
	$flash_status = ($bbcode_status && $auth->acl_get('f_flash', $forum_id) && $config['allow_post_flash']);
	$quote_status = true;

	$message_parser = new \parse_message();
	$message_parser->message = $message;
	$message_parser->parse($bbcode_status ? 1 : 0, $url_status ? 1 : 0, $smilies_status ? 1 : 0,
		$img_status, $flash_status, $quote_status, $url_status);
	$message_md5 = md5($message_parser->message);

	$is_first_post = ($post_id === (int) $topic['topic_first_post_id']);
	$notify_allowed = (bool) $config['allow_topic_notify'];
	$watch_uid = (int) $post['poster_id'];
	$notify_set = $notify_allowed ? lbbs_is_topic_watched($watch_uid, $topic_id) : 0;
	$notify = ($notify_allowed && $reply_note) ? 1 : 0;
	$data = array(
		'topic_title'          => $is_first_post ? $subject : (string) $topic['topic_title'],
		'topic_first_post_id'  => (int) $topic['topic_first_post_id'],
		'topic_last_post_id'   => (int) $topic['topic_last_post_id'],
		'topic_time_limit'     => 0,
		'topic_attachment'     => (int) $topic['topic_attachment'],
		'post_id'              => $post_id,
		'topic_id'             => $topic_id,
		'forum_id'             => $forum_id,
		'icon_id'              => (int) $post['icon_id'],
		'poster_id'            => (int) $post['poster_id'],
		'enable_sig'           => (bool) $post['enable_sig'],
		'enable_bbcode'        => (bool) $bbcode_status,
		'enable_smilies'       => (bool) $smilies_status,
		'enable_urls'          => (bool) $url_status,
		'enable_indexing'      => true,
		'message_md5'          => (string) $message_md5,
		'post_checksum'        => (string) $post['post_checksum'],
		'post_edit_reason'     => '',
		'post_edit_user'       => $uid,
		'forum_parents'        => (string) ($forum['forum_parents'] ?? ''),
		'forum_name'           => (string) $forum['forum_name'],
		'notify'               => $notify,
		'notify_set'           => $notify_set,
		'poster_ip'            => (string) $post['poster_ip'],
		'post_edit_locked'     => (int) $post['post_edit_locked'],
		'bbcode_bitfield'      => (string) $message_parser->bbcode_bitfield,
		'bbcode_uid'           => (string) $message_parser->bbcode_uid,
		'message'              => (string) $message_parser->message,
		'attachment_data'      => lbbs_fetch_post_attachment_data($post_id),
		'filename_data'        => array(),
		'topic_status'         => (int) $topic['topic_status'],
		'topic_visibility'     => (int) $topic['topic_visibility'],
		'post_visibility'      => (int) $post['post_visibility'],
		'topic_posts_approved' => (int) $topic['topic_posts_approved'],
		'topic_posts_unapproved' => (int) $topic['topic_posts_unapproved'],
		'topic_posts_softdeleted' => (int) $topic['topic_posts_softdeleted'],
	);

	$poll = array();
	$topic_type = (int) $topic['topic_type'];
	$poster_id = (int) $post['poster_id'];
	if ($poster_id === ANONYMOUS)
	{
		$post_author = trim((string) $post['post_username']);
	}
	else
	{
		$poster = lbbs_get_user($poster_id);
		$post_author = $poster ? trim((string) $poster['username']) : '';
	}
	$url = submit_post('edit', $subject, $post_author, $topic_type, $poll, $data, true, true);
	if ($notify_allowed)
	{
		lbbs_set_topic_watch($watch_uid, $topic_id, $notify);
	}

	$new_row = lbbs_fetch_post($post_id);
	lbbs_emit(array(
		'type'      => 'end',
		'ok'        => true,
		'post_id'   => $post_id,
		'topic_id'  => $topic_id,
		'forum_id'  => $forum_id,
		'revision'  => $new_row ? lbbs_revision($new_row) : '',
		'redirect'  => (string) $url,
		'client_ip' => $client_ip,
	));
}

function lbbs_delete_post($req)
{
	global $db, $auth, $config, $phpbb_container;

	$client_ip = lbbs_normalize_ip($req['client_ip'] ?? '');
	if ($client_ip === '')
	{
		lbbs_fail('invalid_client_ip', 'client_ip is required and must be a valid IP address');
	}
	$uid = (int) ($req['uid'] ?? 0);
	$post_id = (int) ($req['post_id'] ?? 0);
	if ($uid <= 0 || $post_id <= 0)
	{
		lbbs_fail('invalid_request', 'uid and post_id are required');
	}
	$reason = trim((string) ($req['reason'] ?? ''));

	$row = lbbs_get_user($uid);
	if (!$row)
	{
		lbbs_fail('user_not_found', 'user not found');
	}
	$udata = lbbs_set_user_context($row, $client_ip);
	if (!$udata['is_registered'])
	{
		lbbs_fail('user_not_registered', 'user is not an active registered user');
	}

	$sql = 'SELECT p.* FROM ' . POSTS_TABLE . ' p WHERE p.post_id = ' . $post_id;
	$result = $db->sql_query($sql);
	$post = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);
	if (!$post)
	{
		lbbs_fail('post_not_found', 'post not found');
	}

	$topic_id = (int) $post['topic_id'];
	$forum_id = (int) $post['forum_id'];
	$sql = 'SELECT * FROM ' . TOPICS_TABLE . ' WHERE topic_id = ' . $topic_id;
	$result = $db->sql_query($sql);
	$topic = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);
	if (!$topic)
	{
		lbbs_fail('topic_not_found', 'topic not found');
	}
	$sql = 'SELECT * FROM ' . FORUMS_TABLE . ' WHERE forum_id = ' . $forum_id;
	$result = $db->sql_query($sql);
	$forum = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);
	if (!$forum)
	{
		lbbs_fail('forum_not_found', 'forum not found');
	}

	if ((int) $post['post_visibility'] !== ITEM_APPROVED)
	{
		lbbs_fail('already_deleted', 'post is not approved/visible');
	}

	$is_moderator = ((bool) $auth->acl_get('m_delete', $forum_id)) || ((bool) $auth->acl_get('m_softdelete', $forum_id));
	$is_owner = ((int) $post['poster_id'] === $uid)
		&& (((bool) $auth->acl_get('f_delete', $forum_id)) || ((bool) $auth->acl_get('f_softdelete', $forum_id)))
		&& ($post_id === (int) $topic['topic_last_post_id'])
		&& !(int) $post['post_edit_locked']
		&& ((int) $post['post_time'] > time() - ((int) $config['delete_time'] * 60) || !(int) $config['delete_time']);
	if (!$is_moderator && !$is_owner)
	{
		lbbs_fail('not_allowed', 'user may not delete this post');
	}
	if (((int) $forum['forum_status'] === ITEM_LOCKED || (int) $topic['topic_status'] === ITEM_LOCKED)
		&& !$auth->acl_get('m_delete', $forum_id) && !$auth->acl_get('m_edit', $forum_id))
	{
		lbbs_fail('topic_locked', 'forum or topic is locked');
	}

	$topic_total_posts = (int) $topic['topic_posts_approved'] + (int) $topic['topic_posts_unapproved']
		+ (int) $topic['topic_posts_softdeleted'];
	if ($post_id === (int) $topic['topic_first_post_id'] && $topic_total_posts > 1)
	{
		// LBBS deleting the root article removes the whole thread; mirror that
		// instead of letting phpBB promote another post to topic_first_post_id.
		$content_visibility = $phpbb_container->get('content.visibility');
		$content_visibility->set_topic_visibility(ITEM_DELETED, $topic_id, $forum_id, $uid, time(), $reason);
		lbbs_emit(array(
			'type'          => 'end',
			'ok'            => true,
			'post_id'       => $post_id,
			'topic_id'      => $topic_id,
			'forum_id'      => $forum_id,
			'deleted_topic' => 1,
			'next_post_id'  => 0,
			'client_ip'     => $client_ip,
		));
		return;
	}

	$data = array(
		'topic_first_post_id'       => (int) $topic['topic_first_post_id'],
		'topic_last_post_id'        => (int) $topic['topic_last_post_id'],
		'topic_posts_approved'      => (int) $topic['topic_posts_approved'],
		'topic_posts_unapproved'    => (int) $topic['topic_posts_unapproved'],
		'topic_posts_softdeleted'   => (int) $topic['topic_posts_softdeleted'],
		'topic_visibility'          => (int) $topic['topic_visibility'],
		'topic_type'                => (int) $topic['topic_type'],
		'post_visibility'           => (int) $post['post_visibility'],
		'post_reported'             => (int) $post['post_reported'],
		'post_time'                 => (int) $post['post_time'],
		'poster_id'                 => (int) $post['poster_id'],
		'post_postcount'            => (int) $post['post_postcount'],
	);

	$next_post_id = delete_post($forum_id, $topic_id, $post_id, $data, true, $reason);

	lbbs_emit(array(
		'type'          => 'end',
		'ok'            => true,
		'post_id'       => $post_id,
		'topic_id'      => $topic_id,
		'forum_id'      => $forum_id,
		'deleted_topic' => ($next_post_id === false) ? 1 : 0,
		'next_post_id'  => ($next_post_id === false) ? 0 : (int) $next_post_id,
		'client_ip'     => $client_ip,
	));
}

function lbbs_online_action($session_page)
{
	$page = html_entity_decode(trim((string) $session_page), ENT_QUOTES, 'UTF-8');
	if ($page === '')
	{
		return 'WWW';
	}

	$qpos = strpos($page, '?');
	$path = ($qpos === false) ? $page : substr($page, 0, $qpos);
	$query = ($qpos === false) ? '' : substr($page, $qpos + 1);
	$path = preg_replace('#^(?:\./|\.\./|/)+#', '', $path);
	$path = strtolower($path);

	$params = array();
	if ($query !== '')
	{
		parse_str($query, $params);
	}
	$mode = (isset($params['mode']) && is_scalar($params['mode'])) ? strtolower((string) $params['mode']) : '';
	$i = (isset($params['i']) && is_scalar($params['i'])) ? strtolower((string) $params['i']) : '';

	// Actions without a native phpBB page (e.g. section names) are carried as-is.
	if (isset($params['lbbs_action']) && is_scalar($params['lbbs_action']))
	{
		$direct_action = trim((string) $params['lbbs_action']);
		if ($direct_action !== '')
		{
			return $direct_action;
		}
	}

	if ($path === 'index.php')
	{
		return 'MENU';
	}
	if ($path === 'viewforum.php' || $path === 'viewtopic.php')
	{
		return 'VIEW_ARTICLE';
	}
	if ($path === 'posting.php')
	{
		if ($mode === 'reply' || $mode === 'quote')
		{
			return 'REPLY_ARTICLE';
		}
		if ($mode === 'edit' || $mode === 'editpost')
		{
			return 'EDIT_ARTICLE';
		}
		return 'POST_ARTICLE';
	}
	if ($path === 'viewonline.php')
	{
		return 'USER_ONLINE';
	}
	if ($path === 'memberlist.php')
	{
		if ($mode === 'email' || $mode === 'contact' || $mode === 'contactadmin')
		{
			return 'SEND_MAIL';
		}
		return 'USER_LIST';
	}
	if ($path === 'download/file.php')
	{
		return 'VIEW_FILE';
	}
	if ($path === 'ucp.php')
	{
		if ($i === 'pm')
		{
			if ($mode === 'compose' || $mode === 'reply' || $mode === 'quote')
			{
				return 'SEND_MAIL';
			}
			if ($mode === 'view' || $mode === 'read')
			{
				return 'VIEW_MAIL';
			}
			return 'MAIL_LIST';
		}
		if ($i === 'ucp_main' || $i === 'main')
		{
			if ($mode === 'bookmarks' || $mode === 'favourites' || $mode === 'favorites')
			{
				return 'ARTICLE_FAVOR';
			}
			return 'MENU';
		}
		if ($i === 'ucp_zebra')
		{
			return 'USER_FRIEND';
		}
		return 'MENU';
	}

	return 'WWW';
}

function lbbs_online_page($action, $forum_id)
{
	$action = trim((string) $action);
	$forum_id = (int) $forum_id;

	if ($action !== '' && preg_match('/^f([0-9]+)$/i', $action, $m))
	{
		$forum_id = (int) $m[1];
		return array('viewforum.php?f=' . $forum_id, $forum_id);
	}

	$upper = strtoupper($action);
	if ($upper === 'VIEW_ARTICLE')
	{
		if ($forum_id > 0)
		{
			return array('viewtopic.php?f=' . $forum_id, $forum_id);
		}
		return array('viewforum.php', 0);
	}
	if ($upper === 'REPLY_ARTICLE' || $upper === 'POST_ARTICLE' || $upper === 'EDIT_ARTICLE')
	{
		$mode = ($upper === 'REPLY_ARTICLE') ? 'reply' : (($upper === 'EDIT_ARTICLE') ? 'edit' : 'post');
		return array('posting.php?mode=' . $mode . ($forum_id > 0 ? '&f=' . $forum_id : ''), $forum_id);
	}
	if ($upper === 'MAIL_LIST')
	{
		return array('ucp.php?i=pm&folder=inbox', 0);
	}
	if ($upper === 'SEND_MAIL')
	{
		return array('ucp.php?i=pm&mode=compose', 0);
	}
	if ($upper === 'VIEW_MAIL')
	{
		return array('ucp.php?i=pm&mode=view', 0);
	}
	if ($upper === 'ARTICLE_FAVOR')
	{
		return array('ucp.php?i=ucp_main&mode=bookmarks', 0);
	}
	if ($upper === 'USER_FRIEND')
	{
		return array('ucp.php?i=ucp_zebra&mode=friends', 0);
	}
	if ($upper === 'USER_LIST')
	{
		return array('memberlist.php', 0);
	}
	if ($upper === 'USER_ONLINE')
	{
		return array('viewonline.php', 0);
	}
	if ($upper === 'VIEW_FILE')
	{
		return array('download/file.php', 0);
	}
	if ($action !== '')
	{
		return array('index.php?lbbs_action=' . rawurlencode($action), 0);
	}

	return array('index.php', 0);
}

function lbbs_online_list($req)
{
	global $db, $config;

	$window_min = isset($config['load_online_time']) ? (int) $config['load_online_time'] : 15;
	if ($window_min < 0)
	{
		$window_min = 0;
	}
	$threshold = time() - $window_min * 60;

	$sql = 'SELECT COUNT(DISTINCT session_ip) AS guest_count FROM ' . SESSIONS_TABLE
		. ' WHERE session_user_id = ' . ANONYMOUS . ' AND session_time >= ' . $threshold;
	$result = $db->sql_query($sql);
	if (!$result)
	{
		lbbs_fail('query_failed', 'unable to count online guests');
	}
	$row = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);
	$guest_count = ($row && isset($row['guest_count'])) ? (int) $row['guest_count'] : 0;

	$sql = 'SELECT s.session_user_id, s.session_id, s.session_ip, s.session_page, '
		. 's.session_start, s.session_time, u.username FROM ' . SESSIONS_TABLE . ' s '
		. 'INNER JOIN ' . USERS_TABLE . ' u ON u.user_id = s.session_user_id '
		. 'WHERE s.session_user_id <> ' . ANONYMOUS
		. ' AND s.session_time >= ' . $threshold
		. ' AND s.session_viewonline = 1 AND u.user_allow_viewonline = 1 '
		. 'ORDER BY s.session_time DESC, s.session_id DESC';
	$result = $db->sql_query($sql);
	if (!$result)
	{
		lbbs_fail('query_failed', 'unable to list online users');
	}

	$user_count = 0;
	while ($row = $db->sql_fetchrow($result))
	{
		$uid = (int) $row['session_user_id'];
		if ($uid <= 0)
		{
			continue;
		}
		if ($user_count >= 10000)
		{
			break;
		}
		$user_count++;
		lbbs_emit(array(
			'type'           => 'online_user',
			'uid'            => $uid,
			'username'       => (string) $row['username'],
			'session_id'     => (string) $row['session_id'],
			'ip'             => (string) $row['session_ip'],
			'current_action' => lbbs_online_action($row['session_page'] ?? ''),
			'login_tm'       => (int) $row['session_start'],
			'last_tm'        => (int) $row['session_time'],
		));
	}
	$db->sql_freeresult($result);

	lbbs_emit(array(
		'type'        => 'end',
		'ok'          => true,
		'user_count'  => $user_count,
		'guest_count' => $guest_count,
	));
}

function lbbs_birthday_timestamp($value)
{
	$value = trim((string) $value);
	if ($value === '')
	{
		return 0;
	}
	$parts = explode('-', $value);
	if (count($parts) < 3)
	{
		return 0;
	}
	$day = (int) trim($parts[0]);
	$month = (int) trim($parts[1]);
	$year = (int) trim($parts[2]);
	if ($year === 0)
	{
		if (!checkdate($month, $day, 2000))
		{
			return 0;
		}
	}
	else if ($year < 1 || !checkdate($month, $day, $year))
	{
		return 0;
	}
	$timestamp = gmmktime(0, 0, 0, $month, $day, $year);
	return ($timestamp === false) ? 0 : (int) $timestamp;
}

function lbbs_user_list($req)
{
	global $db;

	$sql = 'SELECT user_id, username, user_regdate, user_lastvisit, user_posts, user_birthday '
		. 'FROM ' . USERS_TABLE
		. ' WHERE user_type IN (' . USER_NORMAL . ', ' . USER_FOUNDER . ')'
		. ' ORDER BY username_clean ASC, user_id ASC';
	$result = $db->sql_query($sql);
	if (!$result)
	{
		lbbs_fail('query_failed', 'unable to list users');
	}

	$count = 0;
	while ($row = $db->sql_fetchrow($result))
	{
		if ($count >= 100000)
		{
			break;
		}
		$count++;
		lbbs_emit(array(
			'type'          => 'user',
			'uid'           => (int) $row['user_id'],
			'username'      => (string) $row['username'],
			'signup_dt'     => (int) $row['user_regdate'],
			'last_login_dt' => (int) $row['user_lastvisit'],
			'birthday'      => lbbs_birthday_timestamp($row['user_birthday'] ?? ''),
			'exp'           => (int) $row['user_posts'],
		));
	}
	$db->sql_freeresult($result);

	lbbs_emit(array(
		'type'       => 'end',
		'ok'         => true,
		'count'      => $count,
		'user_count' => $count,
	));
}

function lbbs_online_update($req)
{
	global $db;

	$client_ip = lbbs_normalize_ip($req['client_ip'] ?? '');
	if ($client_ip === '')
	{
		lbbs_fail('invalid_client_ip', 'client_ip is required and must be a valid IP address');
	}

	$uid = (int) ($req['uid'] ?? 0);
	$user_id = ($uid > 0) ? $uid : ANONYMOUS;
	$user_row = lbbs_get_user($user_id);
	if (!$user_row)
	{
		if ($user_id !== ANONYMOUS)
		{
			lbbs_fail('user_not_found', 'user not found');
		}
		$user_row = array('user_allow_viewonline' => 1, 'user_lastvisit' => 0);
	}

	$session_id = strtolower(trim((string) ($req['session_id'] ?? '')));
	if ($session_id === '')
	{
		$session_id = md5('lbbs-terminal:' . uniqid('', true) . bin2hex(random_bytes(16)));
	}
	if (!preg_match('/^[0-9a-f]{32}$/', $session_id))
	{
		lbbs_fail('invalid_session_id', 'session_id must be 32 hex characters');
	}

	$viewonline = 1;
	if ($user_id !== ANONYMOUS)
	{
		$viewonline = ((int) ($user_row['user_allow_viewonline'] ?? 1) !== 0) ? 1 : 0;
	}

	list($page, $page_forum_id) = lbbs_online_page($req['current_action'] ?? '', $req['forum_id'] ?? 0);
	$page = substr($page, 0, 199);
	$now = time();
	$start_time = (int) ($req['start_time'] ?? 0);
	if ($start_time <= 0 || $start_time > $now)
	{
		$start_time = $now;
	}

	$sql = 'SELECT session_id FROM ' . SESSIONS_TABLE
		. " WHERE session_id = '" . $db->sql_escape($session_id) . "'";
	$result = $db->sql_query($sql);
	$existing = $db->sql_fetchrow($result);
	$db->sql_freeresult($result);

	$sql_ary = array(
		'session_user_id'		=> $user_id,
		'session_time'			=> $now,
		'session_ip'			=> $client_ip,
		'session_browser'		=> 'LBBS',
		'session_forwarded_for'	=> '',
		'session_page'			=> $page,
		'session_viewonline'	=> $viewonline,
		'session_autologin'		=> 0,
		'session_admin'			=> 0,
		'session_forum_id'		=> $page_forum_id,
	);
	if ($existing)
	{
		$sql = 'UPDATE ' . SESSIONS_TABLE . ' SET ' . $db->sql_build_array('UPDATE', $sql_ary)
			. " WHERE session_id = '" . $db->sql_escape($session_id) . "'";
		$db->sql_query($sql);
	}
	else
	{
		$last_visit = (int) ($user_row['user_lastvisit'] ?? 0);
		if ($last_visit <= 0)
		{
			$last_visit = $now;
		}
		$sql_ary = array_merge($sql_ary, array(
			'session_id'			=> $session_id,
			'session_last_visit'	=> $last_visit,
			'session_start'			=> $start_time,
		));
		$sql = 'INSERT INTO ' . SESSIONS_TABLE . ' ' . $db->sql_build_array('INSERT', $sql_ary);
		$db->sql_query($sql);
	}

	if ($user_id !== ANONYMOUS)
	{
		$db->sql_query('UPDATE ' . USERS_TABLE . ' SET user_last_active = ' . $now
			. ' WHERE user_id = ' . $user_id);
	}

	lbbs_emit(array(
		'type'			=> 'end',
		'ok'			=> true,
		'session_id'	=> $session_id,
	));
}

function lbbs_online_delete($req)
{
	global $db;

	$uid = (int) ($req['uid'] ?? 0);
	$user_id = ($uid > 0) ? $uid : ANONYMOUS;
	$session_id = strtolower(trim((string) ($req['session_id'] ?? '')));
	if ($session_id !== '')
	{
		if (!preg_match('/^[0-9a-f]{32}$/', $session_id))
		{
			lbbs_fail('invalid_session_id', 'session_id must be 32 hex characters');
		}
		$db->sql_query('DELETE FROM ' . SESSIONS_TABLE
			. " WHERE session_id = '" . $db->sql_escape($session_id) . "'");
	}
	if ($user_id !== ANONYMOUS)
	{
		$db->sql_query('UPDATE ' . USERS_TABLE . ' SET user_last_active = ' . time()
			. ' WHERE user_id = ' . $user_id);
	}
	lbbs_emit(array('type' => 'end', 'ok' => true));
}

function lbbs_view_log_load($req)
{
	global $db;

	$uid = (int) ($req['uid'] ?? 0);
	if ($uid <= 0)
	{
		lbbs_fail('invalid_request', 'uid is required');
	}
	$sql = 'SELECT p.post_id FROM ' . TOPICS_TRACK_TABLE . ' tt '
		. 'INNER JOIN ' . POSTS_TABLE . ' p ON p.topic_id = tt.topic_id '
		. 'WHERE tt.user_id = ' . $uid . ' AND p.post_time <= tt.mark_time '
		. 'ORDER BY p.post_id';
	$result = $db->sql_query($sql);
	$count = 0;
	while ($row = $db->sql_fetchrow($result))
	{
		lbbs_emit(array(
			'type' => 'view',
			'aid'  => (int) $row['post_id'],
		));
		$count++;
	}
	$db->sql_freeresult($result);
	lbbs_emit(array('type' => 'end', 'ok' => true, 'count' => $count));
}

function lbbs_view_log_save($req)
{
	global $db;

	$uid = (int) ($req['uid'] ?? 0);
	if ($uid <= 0)
	{
		lbbs_fail('invalid_request', 'uid is required');
	}
	$raw_aids = $req['aids'] ?? array();
	if (!is_array($raw_aids))
	{
		lbbs_fail('invalid_request', 'aids must be an array');
	}
	$aids = array();
	foreach ($raw_aids as $raw_aid)
	{
		$aid = (int) $raw_aid;
		if ($aid > 0)
		{
			$aids[$aid] = $aid;
		}
	}
	if (empty($aids))
	{
		lbbs_emit(array('type' => 'end', 'ok' => true));
		return;
	}

	$sql = 'SELECT p.post_id, p.topic_id, p.post_time, t.forum_id '
		. 'FROM ' . POSTS_TABLE . ' p '
		. 'INNER JOIN ' . TOPICS_TABLE . ' t ON t.topic_id = p.topic_id '
		. 'WHERE p.post_id IN (' . implode(',', $aids) . ')';
	$result = $db->sql_query($sql);
	$topic_marks = array();
	$forum_marks = array();
	while ($row = $db->sql_fetchrow($result))
	{
		$topic_id = (int) $row['topic_id'];
		$forum_id = (int) $row['forum_id'];
		$post_time = (int) $row['post_time'];
		if (!isset($topic_marks[$topic_id]) || $post_time > $topic_marks[$topic_id]['mark_time'])
		{
			$topic_marks[$topic_id] = array(
				'forum_id'  => $forum_id,
				'mark_time' => $post_time,
			);
		}
		if (!isset($forum_marks[$forum_id]) || $post_time > $forum_marks[$forum_id])
		{
			$forum_marks[$forum_id] = $post_time;
		}
	}
	$db->sql_freeresult($result);
	if (empty($topic_marks))
	{
		lbbs_emit(array('type' => 'end', 'ok' => true));
		return;
	}

	$db->sql_transaction('begin');

	$existing_topics = array();
	$sql = 'SELECT topic_id, mark_time FROM ' . TOPICS_TRACK_TABLE
		. ' WHERE user_id = ' . $uid
		. ' AND ' . $db->sql_in_set('topic_id', array_keys($topic_marks));
	$result = $db->sql_query($sql);
	while ($row = $db->sql_fetchrow($result))
	{
		$existing_topics[(int) $row['topic_id']] = (int) $row['mark_time'];
	}
	$db->sql_freeresult($result);

	$new_topics = array();
	foreach ($topic_marks as $topic_id => $mark)
	{
		if (isset($existing_topics[$topic_id]))
		{
			if ($mark['mark_time'] > $existing_topics[$topic_id])
			{
				$sql = 'UPDATE ' . TOPICS_TRACK_TABLE
					. ' SET mark_time = ' . $mark['mark_time']
					. ', forum_id = ' . $mark['forum_id']
					. ' WHERE user_id = ' . $uid . ' AND topic_id = ' . (int) $topic_id
					. ' AND mark_time < ' . $mark['mark_time'];
				$db->sql_query($sql);
			}
		}
		else
		{
			$new_topics[] = array(
				'user_id'   => $uid,
				'topic_id'  => (int) $topic_id,
				'forum_id'  => $mark['forum_id'],
				'mark_time' => $mark['mark_time'],
			);
		}
	}
	if (!empty($new_topics))
	{
		$db->sql_multi_insert(TOPICS_TRACK_TABLE, $new_topics);
	}

	$existing_forums = array();
	$sql = 'SELECT forum_id, mark_time FROM ' . FORUMS_TRACK_TABLE
		. ' WHERE user_id = ' . $uid
		. ' AND ' . $db->sql_in_set('forum_id', array_keys($forum_marks));
	$result = $db->sql_query($sql);
	while ($row = $db->sql_fetchrow($result))
	{
		$existing_forums[(int) $row['forum_id']] = (int) $row['mark_time'];
	}
	$db->sql_freeresult($result);

	$new_forums = array();
	foreach ($forum_marks as $forum_id => $mark_time)
	{
		if (isset($existing_forums[$forum_id]))
		{
			if ($mark_time > $existing_forums[$forum_id])
			{
				$sql = 'UPDATE ' . FORUMS_TRACK_TABLE
					. ' SET mark_time = ' . $mark_time
					. ' WHERE user_id = ' . $uid . ' AND forum_id = ' . (int) $forum_id
					. ' AND mark_time < ' . $mark_time;
				$db->sql_query($sql);
			}
		}
		else
		{
			$new_forums[] = array(
				'user_id'   => $uid,
				'forum_id'  => (int) $forum_id,
				'mark_time' => $mark_time,
			);
		}
	}
	if (!empty($new_forums))
	{
		$db->sql_multi_insert(FORUMS_TRACK_TABLE, $new_forums);
	}

	$db->sql_transaction('commit');
	lbbs_emit(array('type' => 'end', 'ok' => true));
}

function lbbs_favorite_load($req)
{
	global $db;

	$uid = (int) ($req['uid'] ?? 0);
	if ($uid <= 0)
	{
		lbbs_fail('invalid_request', 'uid is required');
	}
	$sql = 'SELECT DISTINCT t.topic_first_post_id AS aid FROM ' . BOOKMARKS_TABLE . ' b '
		. 'INNER JOIN ' . TOPICS_TABLE . ' t ON t.topic_id = b.topic_id '
		. 'WHERE b.user_id = ' . $uid . ' AND t.topic_first_post_id > 0 '
		. 'ORDER BY t.topic_first_post_id';
	$result = $db->sql_query($sql);
	$count = 0;
	while ($row = $db->sql_fetchrow($result))
	{
		lbbs_emit(array(
			'type' => 'favorite',
			'aid'  => (int) $row['aid'],
		));
		$count++;
	}
	$db->sql_freeresult($result);
	lbbs_emit(array('type' => 'end', 'ok' => true, 'count' => $count));
}

function lbbs_favorite_save($req)
{
	global $db;

	$uid = (int) ($req['uid'] ?? 0);
	if ($uid <= 0)
	{
		lbbs_fail('invalid_request', 'uid is required');
	}
	$raw_adds = $req['adds'] ?? array();
	$raw_removes = $req['removes'] ?? array();
	if (!is_array($raw_adds) || !is_array($raw_removes))
	{
		lbbs_fail('invalid_request', 'adds and removes must be arrays');
	}
	$aids = array();
	foreach ($raw_adds as $raw_aid)
	{
		$aid = (int) $raw_aid;
		if ($aid > 0)
		{
			$aids[$aid] = $aid;
		}
	}
	foreach ($raw_removes as $raw_aid)
	{
		$aid = (int) $raw_aid;
		if ($aid > 0)
		{
			$aids[$aid] = $aid;
		}
	}
	if (empty($aids))
	{
		lbbs_emit(array('type' => 'end', 'ok' => true));
		return;
	}

	$sql = 'SELECT p.post_id, p.topic_id FROM ' . POSTS_TABLE . ' p '
		. 'INNER JOIN ' . TOPICS_TABLE . ' t ON t.topic_id = p.topic_id '
		. 'WHERE ' . $db->sql_in_set('p.post_id', array_keys($aids));
	$result = $db->sql_query($sql);
	$aid_topics = array();
	while ($row = $db->sql_fetchrow($result))
	{
		$aid_topics[(int) $row['post_id']] = (int) $row['topic_id'];
	}
	$db->sql_freeresult($result);

	$add_topics = array();
	foreach ($raw_adds as $raw_aid)
	{
		$aid = (int) $raw_aid;
		if (isset($aid_topics[$aid]))
		{
			$add_topics[$aid_topics[$aid]] = $aid_topics[$aid];
		}
	}
	$remove_topics = array();
	foreach ($raw_removes as $raw_aid)
	{
		$aid = (int) $raw_aid;
		if (isset($aid_topics[$aid]))
		{
			$remove_topics[$aid_topics[$aid]] = $aid_topics[$aid];
		}
	}

	if (!empty($remove_topics) || !empty($add_topics))
	{
		$db->sql_transaction('begin');
		if (!empty($remove_topics))
		{
			$sql = 'DELETE FROM ' . BOOKMARKS_TABLE
				. ' WHERE user_id = ' . $uid
				. ' AND ' . $db->sql_in_set('topic_id', array_values($remove_topics));
			$db->sql_query($sql);
		}
		if (!empty($add_topics))
		{
			foreach (array_chunk(array_values($add_topics), 200) as $chunk)
			{
				$values = array();
				foreach ($chunk as $topic_id)
				{
					$values[] = '(' . $uid . ', ' . (int) $topic_id . ')';
				}
				$sql = 'INSERT IGNORE INTO ' . BOOKMARKS_TABLE
					. ' (user_id, topic_id) VALUES ' . implode(', ', $values);
				$db->sql_query($sql);
			}
		}
		$db->sql_transaction('commit');
	}
	lbbs_emit(array('type' => 'end', 'ok' => true));
}

function lbbs_friend_load($req)
{
	global $db;

	$uid = (int) ($req['uid'] ?? 0);
	if ($uid <= 0)
	{
		lbbs_fail('invalid_request', 'uid is required');
	}
	$sql = 'SELECT DISTINCT z.zebra_id AS uid FROM ' . ZEBRA_TABLE . ' z '
		. 'INNER JOIN ' . USERS_TABLE . ' u ON u.user_id = z.zebra_id '
		. 'WHERE z.user_id = ' . $uid . ' AND z.friend = 1 '
		. 'AND z.zebra_id <> ' . ANONYMOUS . ' AND z.zebra_id <> ' . $uid . ' '
		. 'AND u.user_type IN (' . USER_NORMAL . ', ' . USER_FOUNDER . ') '
		. 'ORDER BY z.zebra_id';
	$result = $db->sql_query($sql);
	$count = 0;
	while ($row = $db->sql_fetchrow($result))
	{
		lbbs_emit(array(
			'type' => 'friend',
			'uid'  => (int) $row['uid'],
		));
		$count++;
	}
	$db->sql_freeresult($result);
	lbbs_emit(array('type' => 'end', 'ok' => true, 'count' => $count));
}

function lbbs_friend_save($req)
{
	global $db;

	$uid = (int) ($req['uid'] ?? 0);
	if ($uid <= 0)
	{
		lbbs_fail('invalid_request', 'uid is required');
	}
	$raw_adds = $req['adds'] ?? array();
	$raw_removes = $req['removes'] ?? array();
	if (!is_array($raw_adds) || !is_array($raw_removes))
	{
		lbbs_fail('invalid_request', 'adds and removes must be arrays');
	}
	$adds = array();
	foreach ($raw_adds as $raw_uid)
	{
		$zebra_id = (int) $raw_uid;
		if ($zebra_id > 0 && $zebra_id !== $uid)
		{
			$adds[$zebra_id] = $zebra_id;
		}
	}
	$removes = array();
	foreach ($raw_removes as $raw_uid)
	{
		$zebra_id = (int) $raw_uid;
		if ($zebra_id > 0 && $zebra_id !== $uid)
		{
			$removes[$zebra_id] = $zebra_id;
		}
	}
	if (!empty($adds))
	{
		$sql = 'SELECT user_id FROM ' . USERS_TABLE
			. ' WHERE user_type IN (' . USER_NORMAL . ', ' . USER_FOUNDER . ')'
			. ' AND user_id <> ' . ANONYMOUS . ' AND user_id <> ' . $uid
			. ' AND ' . $db->sql_in_set('user_id', array_keys($adds));
		$result = $db->sql_query($sql);
		$valid_adds = array();
		while ($row = $db->sql_fetchrow($result))
		{
			$zebra_id = (int) $row['user_id'];
			$valid_adds[$zebra_id] = $zebra_id;
		}
		$db->sql_freeresult($result);
		$adds = $valid_adds;
	}
	if (empty($adds) && empty($removes))
	{
		lbbs_emit(array('type' => 'end', 'ok' => true));
		return;
	}

	$db->sql_transaction('begin');
	if (!empty($removes))
	{
		foreach (array_chunk(array_values($removes), 200) as $chunk)
		{
			$sql = 'DELETE FROM ' . ZEBRA_TABLE
				. ' WHERE user_id = ' . $uid . ' AND friend = 1'
				. ' AND ' . $db->sql_in_set('zebra_id', $chunk);
			$db->sql_query($sql);
		}
	}
	if (!empty($adds))
	{
		foreach (array_chunk(array_values($adds), 200) as $chunk)
		{
			$values = array();
			foreach ($chunk as $zebra_id)
			{
				$values[] = '(' . $uid . ', ' . (int) $zebra_id . ', 1, 0)';
			}
			$sql = 'INSERT INTO ' . ZEBRA_TABLE
				. ' (user_id, zebra_id, friend, foe) VALUES ' . implode(', ', $values)
				. ' ON DUPLICATE KEY UPDATE friend = 1, foe = 0';
			$db->sql_query($sql);
		}
	}
	$db->sql_transaction('commit');
	lbbs_emit(array('type' => 'end', 'ok' => true));
}

$phpbb_root_path = getenv('LBBS_PHPBB_ROOT');
if (!$phpbb_root_path)
{
	$phpbb_root_path = realpath(__DIR__ . '/../../phpBB3');
}
if (!$phpbb_root_path || !is_file(rtrim($phpbb_root_path, '/') . '/config.php'))
{
	fwrite(STDERR, "phpBB root not found; set LBBS_PHPBB_ROOT\n");
	exit(2);
}

try
{
	lbbs_bootstrap($phpbb_root_path);
}
catch (Throwable $e)
{
	fwrite(STDERR, 'phpBB bootstrap failed: ' . $e->getMessage() . "\n");
	lbbs_emit(array(
		'type'          => 'end',
		'ok'            => false,
		'error'         => 'bootstrap_failed',
		'error_message' => $e->getMessage(),
	));
	exit(2);
}

while (($raw = fgets(STDIN)) !== false)
{
	$raw = trim($raw);
	if ($raw === '')
	{
		continue;
	}
	$req = json_decode($raw, true);
	if (!is_array($req) || !isset($req['action']))
	{
		lbbs_emit(array(
			'type'          => 'end',
			'ok'            => false,
			'error'         => 'bad_request',
			'error_message' => 'stdin must be a JSON object with an action',
		));
		continue;
	}

	if (!lbbs_db_ensure_connected())
	{
		lbbs_emit(array(
			'type'          => 'end',
			'ok'            => false,
			'error'         => 'db_connect_failed',
			'error_message' => 'failed to reconnect to phpBB database',
		));
		continue;
	}

	try
	{
		lbbs_reset_user_context();
	}
	catch (Throwable $e)
	{
		fwrite(STDERR, 'lbbs-worker reset failed: ' . $e->getMessage() . "\n");
		lbbs_rollback_transaction();
		lbbs_emit(array(
			'type'          => 'end',
			'ok'            => false,
			'error'         => 'reset_failed',
			'error_message' => $e->getMessage(),
		));
		continue;
	}

	$action = (string) $req['action'];
	$client_ip = lbbs_normalize_ip($req['client_ip'] ?? '');

	try
	{
		switch ($action)
		{
		case 'ping':
			$tables = array();
			foreach (array('posts', 'topics', 'forums', 'users', 'lbbs_change_log') as $t)
			{
				$sql = 'SHOW TABLES LIKE \'' . $db->sql_escape($lbbs_table_prefix . $t) . '\'';
				$result = $db->sql_query($sql);
				$tables[$t] = (bool) $db->sql_fetchrow($result);
				$db->sql_freeresult($result);
			}
			lbbs_emit(array(
				'type'           => 'end',
				'ok'             => true,
				'worker_version' => LBBS_WORKER_VERSION,
				'phpbb_version'  => PHPBB_VERSION,
				'table_prefix'   => $lbbs_table_prefix,
				'tables'         => $tables,
			));
			break;

		case 'board_url':
			lbbs_emit(array(
				'type'      => 'end',
				'ok'        => true,
				'board_url' => generate_board_url(),
			));
			break;

		case 'auth':
			if ($client_ip === '')
			{
				lbbs_fail('invalid_client_ip', 'client_ip is required and must be a valid IP address');
			}
			$username = (string) ($req['username'] ?? '');
			$password = (string) ($req['password'] ?? '');
			if ($username === '' || $password === '')
			{
				lbbs_fail('invalid_credentials', 'username and password are required');
			}

			// auth.provider.db uses the user object's IP/browser for attempt records;
			// set them before invoking login().
			$user->ip = $client_ip;
			$user->browser = 'LBBS';
			$user->forwarded_for = '';

			$provider = $phpbb_container->get('auth.provider.db');
			$result = $provider->login($username, $password);
			$status = (int) ($result['status'] ?? -1);

			if ($status !== LOGIN_SUCCESS)
			{
				// auth.provider.db returns one of the LOGIN_ERROR_* constants from
				// includes/constants.php; the LOGIN_ERROR_OAUTH_* values in phpBB are
				// language strings from the OAuth login-link flow, not constants.
				$errors = array(
					LOGIN_ERROR_USERNAME  => 'invalid_username',
					LOGIN_ERROR_PASSWORD  => 'invalid_password',
					LOGIN_ERROR_ACTIVE    => 'inactive',
					LOGIN_ERROR_ATTEMPTS  => 'login_attempts',
				);
				$code = isset($errors[$status]) ? $errors[$status] : 'auth_failed';
				lbbs_fail($code, (string) ($result['error_msg'] ?? 'login failed'));
			}

			$row = $result['user_row'];
			lbbs_set_user_context($row, $client_ip);
			$is_admin = $auth->acl_get('a_') ? 1 : 0;
			lbbs_emit(array(
				'type'          => 'end',
				'ok'            => true,
				'uid'           => (int) $row['user_id'],
				'username'      => (string) $row['username'],
				'email'         => (string) $row['user_email'],
				'timezone'      => (string) $row['user_timezone'],
				'user_type'     => (int) $row['user_type'],
				'group_id'      => (int) $row['group_id'],
				'user_posts'    => (int) $row['user_posts'],
				'user_regdate'  => (int) $row['user_regdate'],
				'is_admin'      => $is_admin,
				'client_ip'     => $client_ip,
			));
			break;

		case 'boards':
			$uid = isset($req['uid']) ? (int) $req['uid'] : ANONYMOUS;
			if ($uid <= 0)
			{
				$uid = ANONYMOUS;
			}
			$row = lbbs_get_user($uid);
			if (!$row)
			{
				lbbs_fail('user_not_found', 'user not found');
			}
			lbbs_set_user_context($row, $client_ip);

			$moderators = array();
			$sql = 'SELECT forum_id, user_id, username FROM ' . MODERATOR_CACHE_TABLE
				. ' WHERE user_id > 0 ORDER BY forum_id, user_id';
			$result = $db->sql_query($sql);
			while ($m = $db->sql_fetchrow($result))
			{
				$fid = (int) $m['forum_id'];
				if (!isset($moderators[$fid]))
				{
					$moderators[$fid] = array();
				}
				if (count($moderators[$fid]) < LBBS_MAX_MODERATORS)
				{
					$moderators[$fid][(int) $m['user_id']] = (string) $m['username'];
				}
			}
			$db->sql_freeresult($result);

			$sql = 'SELECT m.forum_id, u.user_id, u.username FROM ' . MODERATOR_CACHE_TABLE . ' m '
				. 'INNER JOIN ' . USER_GROUP_TABLE . ' ug ON ug.group_id = m.group_id AND ug.user_pending = 0 '
				. 'INNER JOIN ' . USERS_TABLE . ' u ON u.user_id = ug.user_id '
				. 'WHERE m.group_id > 0 ORDER BY m.forum_id, m.group_id, u.user_id';
			$result = $db->sql_query($sql);
			while ($m = $db->sql_fetchrow($result))
			{
				$fid = (int) $m['forum_id'];
				$uid = (int) $m['user_id'];
				if (!isset($moderators[$fid]))
				{
					$moderators[$fid] = array();
				}
				if (count($moderators[$fid]) >= LBBS_MAX_MODERATORS || isset($moderators[$fid][$uid]))
				{
					continue;
				}
				$moderators[$fid][$uid] = (string) $m['username'];
			}
			$db->sql_freeresult($result);

			$sql = 'SELECT f.forum_id, f.parent_id, f.forum_name, f.forum_desc, f.forum_type, f.forum_status, '
				. 'f.left_id, f.right_id, '
				. '(SELECT COUNT(*) FROM ' . POSTS_TABLE . ' p INNER JOIN ' . TOPICS_TABLE . ' t ON t.topic_id = p.topic_id '
				. 'WHERE p.forum_id = f.forum_id AND p.post_visibility = ' . ITEM_APPROVED . ' AND t.topic_visibility = ' . ITEM_APPROVED . ') AS article_count '
				. 'FROM ' . FORUMS_TABLE . ' f ORDER BY f.left_id';
			$result = $db->sql_query($sql);
			$count = 0;
			while ($forum = $db->sql_fetchrow($result))
			{
				$fid = (int) $forum['forum_id'];
				$can_mod = 0;
				if ($user->data['is_registered'])
				{
					$can_mod = ($auth->acl_get('m_edit', $fid) || $auth->acl_get('m_delete', $fid)) ? 1 : 0;
				}
				$mod_list = isset($moderators[$fid]) ? array_values($moderators[$fid]) : array();
				$board = array(
					'type'         => 'board',
					'board_id'     => $fid,
					'parent_id'    => (int) $forum['parent_id'],
					'name'         => (string) $forum['forum_name'],
					'title'        => lbbs_plain_text($forum['forum_desc']),
					'description'  => (string) $forum['forum_desc'],
					'forum_type'   => (int) $forum['forum_type'],
					'status'       => (int) $forum['forum_status'],
					'can_read'     => $auth->acl_get('f_read', $fid) ? 1 : 0,
					'can_post'     => $auth->acl_get('f_post', $fid) ? 1 : 0,
					'can_reply'    => $auth->acl_get('f_reply', $fid) ? 1 : 0,
					'can_moderate' => $can_mod,
					'article_count'=> (int) $forum['article_count'],
					'moderator_count' => count($mod_list),
				);
				foreach ($mod_list as $i => $name)
				{
					$board['moderator_' . ($i + 1)] = $name;
				}
				lbbs_emit($board);
				$count++;
			}
			$db->sql_freeresult($result);
			lbbs_emit(array('type' => 'end', 'ok' => true, 'count' => $count));
			break;

		case 'snapshot':
			$after = (int) ($req['cursor'] ?? 0);
			$limit = (int) ($req['limit'] ?? 1000);
			if ($limit < 1)
			{
				$limit = 1;
			}
			if ($limit > 1000)
			{
				$limit = 1000;
			}

			$sql = lbbs_article_row_sql(
				'WHERE p.post_id > ' . $after,
				'ORDER BY p.post_id LIMIT ' . $limit
			);
			$result = $db->sql_query($sql);
			$count = 0;
			$last_id = $after;
			while ($row = $db->sql_fetchrow($result))
			{
				$last_id = (int) $row['post_id'];
				lbbs_emit_article($row);
				$count++;
			}
			$db->sql_freeresult($result);
			lbbs_emit(array(
				'type'        => 'end',
				'ok'          => true,
				'count'       => $count,
				'next_cursor' => (string) $last_id,
				'has_more'    => ($count === $limit) ? 1 : 0,
			));
			break;

		case 'cursor':
			$table = $lbbs_table_prefix . 'lbbs_change_log';
			$result = lbbs_sql_query_soft('SELECT COALESCE(MAX(change_id), 0) AS max_id FROM ' . $table);
			if ($result === false)
			{
				lbbs_fail('change_log_unavailable', 'lbbs_change_log table is not available; enable lbbs/connector extension');
			}
			$row = $db->sql_fetchrow($result);
			$db->sql_freeresult($result);
			lbbs_emit(array(
				'type'   => 'end',
				'ok'     => true,
				'cursor' => (string) (int) ($row['max_id'] ?? 0),
			));
			break;

		case 'changes':
			$table = $lbbs_table_prefix . 'lbbs_change_log';
			$after = (int) ($req['cursor'] ?? 0);
			$limit = (int) ($req['limit'] ?? 1000);
			if ($limit < 1)
			{
				$limit = 1;
			}
			if ($limit > 1000)
			{
				$limit = 1000;
			}

			$sql = 'SELECT change_id, entity, action, object_id, parent_id, user_id, change_time '
				. 'FROM ' . $table . ' WHERE change_id > ' . $after . ' ORDER BY change_id LIMIT ' . $limit;
			$result = lbbs_sql_query_soft($sql);
			if ($result === false)
			{
				lbbs_fail('change_log_unavailable', 'lbbs_change_log table is not available; enable lbbs/connector extension');
			}

			$count = 0;
			$last_id = $after;
			while ($chg = $db->sql_fetchrow($result))
			{
				$last_id = (int) $chg['change_id'];
				$entity = (string) $chg['entity'];
				$event_action = (string) $chg['action'];
				$object_id = (int) $chg['object_id'];
				$parent_id = (int) $chg['parent_id'];

				$extra = array(
					'change_id'  => $last_id,
					'action'     => $event_action,
					'entity'     => $entity,
					'change_time'=> (int) $chg['change_time'],
				);

				if ($entity === 'post')
				{
					$post = lbbs_fetch_post($object_id);
					if ($post)
					{
						lbbs_emit_article($post, $extra);
					}
					else
					{
						lbbs_emit(array_merge(array(
							'type'       => 'change',
							'object_id'  => $object_id,
							'parent_id'  => $parent_id,
						), $extra));
					}
				}
				else if ($entity === 'topic')
				{
					// Emit the current topic root first so a destination root exists
					// before moved posts attach to it. For merges emit the remaining
					// posts newest-first so children detach before an old source root.
					$order_dir = ($event_action === 'merge') ? 'DESC' : 'ASC';
					$first_post_id = 0;
					$topic_result = $db->sql_query('SELECT topic_first_post_id FROM ' . TOPICS_TABLE . ' WHERE topic_id = ' . $object_id);
					if ($topic_row = $db->sql_fetchrow($topic_result))
					{
						$first_post_id = (int) $topic_row['topic_first_post_id'];
					}
					$db->sql_freeresult($topic_result);
					$order_by = ($first_post_id > 0
							? 'CASE WHEN post_id = ' . $first_post_id . ' THEN 0 ELSE 1 END, '
							: '')
						. 'post_id ' . $order_dir;
					$sql = 'SELECT post_id FROM ' . POSTS_TABLE . ' WHERE topic_id = ' . $object_id . ' ORDER BY ' . $order_by;
					$post_result = $db->sql_query($sql);
					$topic_posts = 0;
					while ($post_row = $db->sql_fetchrow($post_result))
					{
						$post = lbbs_fetch_post((int) $post_row['post_id']);
						if ($post)
						{
							lbbs_emit_article($post, $extra);
							$topic_posts++;
						}
					}
					$db->sql_freeresult($post_result);
					if ($topic_posts === 0)
					{
						lbbs_emit(array_merge(array(
							'type'       => 'change',
							'object_id'  => $object_id,
							'parent_id'  => $parent_id,
						), $extra));
					}
				}
				else
				{
					lbbs_emit(array_merge(array(
						'type'       => 'change',
						'object_id'  => $object_id,
						'parent_id'  => $parent_id,
					), $extra));
				}
				$count++;
			}
			$db->sql_freeresult($result);
			lbbs_emit(array(
				'type'        => 'end',
				'ok'          => true,
				'count'       => $count,
				'next_cursor' => (string) $last_id,
				'has_more'    => ($count === $limit) ? 1 : 0,
			));
			break;

		case 'reply':
			lbbs_submit_posting($req, 'reply');
			break;

		case 'post':
			lbbs_submit_posting($req, 'post');
			break;

		case 'fetch':
			$post_id = (int) ($req['post_id'] ?? 0);
			if ($post_id <= 0)
			{
				lbbs_fail('invalid_request', 'post_id is required');
			}
			$post = lbbs_fetch_post($post_id);
			if (!$post)
			{
				lbbs_fail('post_not_found', 'post not found');
			}
			lbbs_emit(array(
				'type'    => 'end',
				'ok'      => true,
				'post_id' => $post_id,
				'topic_id'=> (int) $post['topic_id'],
				'forum_id'=> (int) $post['forum_id'],
				'poster_id' => (int) $post['poster_id'],
				'subject' => (string) (($post['post_subject'] !== '' && $post['post_subject'] !== null) ? $post['post_subject'] : $post['topic_title']),
				'message' => (string) $post['post_text'],
				'reply_note' => lbbs_is_topic_watched((int) $post['poster_id'], (int) $post['topic_id']),
				'revision'=> lbbs_revision($post),
				'bbcode_uid' => (string) $post['bbcode_uid'],
			));
			break;

		case 'edit':
			lbbs_edit_post($req);
			break;

		case 'delete':
			lbbs_delete_post($req);
			break;

		case 'online':
			lbbs_online_update($req);
			break;

		case 'online_list':
			lbbs_online_list($req);
			break;

		case 'user_list':
			lbbs_user_list($req);
			break;

		case 'offline':
			lbbs_online_delete($req);
			break;

		case 'view_log':
			lbbs_view_log_load($req);
			break;

		case 'view_log_save':
			lbbs_view_log_save($req);
			break;

		case 'favorite_load':
			lbbs_favorite_load($req);
			break;

		case 'favorite_save':
			lbbs_favorite_save($req);
			break;

		case 'friend_load':
			lbbs_friend_load($req);
			break;

		case 'friend_save':
			lbbs_friend_save($req);
			break;

		default:
			lbbs_fail('unknown_action', 'unknown action: ' . $action);
		}
	}
	catch (LBBSWorkerFailure $e)
	{
		lbbs_rollback_transaction();
	}
	catch (Throwable $e)
	{
		fwrite(STDERR, 'lbbs-worker error: ' . $e->getMessage() . "\n");
		lbbs_rollback_transaction();
		lbbs_emit(array(
			'type'          => 'end',
			'ok'            => false,
			'error'         => 'exception',
			'error_message' => $e->getMessage(),
		));
	}
}
exit(0);
