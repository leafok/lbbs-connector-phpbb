<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026-2027 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - event listener.
 *
 * Records post/topic mutations into phpbb_lbbs_change_log so the LBBS
 * connector worker can expose an incremental change stream.
 *
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace lbbs\connector\event;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class listener implements EventSubscriberInterface
{
	protected $db;

	protected $change_log_table;

	protected $topics_table;

	protected $fork_topics = array();

	public function __construct($db, $table_prefix)
	{
		$this->db = $db;
		$this->change_log_table = $table_prefix . 'lbbs_change_log';
		$this->topics_table = $table_prefix . 'topics';
	}

	public static function getSubscribedEvents()
	{
		return array(
			'core.submit_post_end' => 'on_submit_post_end',
			'core.delete_post_after' => 'on_delete_post_after',
			'core.delete_posts_after' => 'on_delete_posts_after',
			'core.delete_attachments_from_database_after' => 'on_delete_attachments_from_database_after',
			'core.set_post_visibility_after' => 'on_set_post_visibility_after',
			'core.set_topic_visibility_after' => 'on_set_topic_visibility_after',
			'core.move_topics_after' => 'on_move_topics_after',
			'core.mcp_lock_unlock_after' => 'on_mcp_lock_unlock_after',
			'core.mcp_change_topic_type_after' => 'on_mcp_change_topic_type_after',
			'core.mcp_topic_split_topic_after' => 'on_mcp_topic_split_topic_after',
			'core.mcp_topics_merge_posts_after' => 'on_mcp_topics_merge_posts_after',
			'core.mcp_forum_merge_topics_after' => 'on_mcp_forum_merge_topics_after',
			'core.mcp_main_fork_sql_after' => 'on_mcp_main_fork_sql_after',
		);
	}

	protected function log_change($entity, $action, $object_id, $parent_id = 0, $user_id = 0)
	{
		$object_id = (int) $object_id;
		$parent_id = (int) $parent_id;
		$user_id = (int) $user_id;

		if ($object_id <= 0)
		{
			return;
		}

		$sql_ary = array(
			'entity'      => (string) $entity,
			'action'      => (string) $action,
			'object_id'   => $object_id,
			'parent_id'   => $parent_id,
			'user_id'     => $user_id,
			'change_time' => time(),
		);

		$sql = 'INSERT INTO ' . $this->change_log_table . ' ' . $this->db->sql_build_array('INSERT', $sql_ary);
		$this->db->sql_query($sql);
	}

	public function on_submit_post_end($event)
	{
		$data = $event['data'];
		$post_id = isset($data['post_id']) ? (int) $data['post_id'] : 0;
		$topic_id = isset($data['topic_id']) ? (int) $data['topic_id'] : 0;
		$poster_id = isset($data['poster_id']) ? (int) $data['poster_id'] : 0;

		$this->log_change('post', 'upsert', $post_id, $topic_id, $poster_id);
	}

	public function on_delete_post_after($event)
	{
		$this->log_change('post', 'delete', $event['post_id'], $event['topic_id'], 0);

		$post_mode = isset($event['post_mode']) ? (string) $event['post_mode'] : '';
		$next_post_id = isset($event['next_post_id']) ? (int) $event['next_post_id'] : 0;
		if ($post_mode === 'delete_first_post' && $next_post_id > 0)
		{
			$this->log_change('topic', 'reroot', $event['topic_id'], $next_post_id, 0);
		}
	}

	public function on_delete_posts_after($event)
	{
		$post_ids = $event['post_ids'];
		$topic_ids = $event['topic_ids'];

		if (!is_array($post_ids))
		{
			return;
		}

		foreach ($post_ids as $key => $post_id)
		{
			$topic_id = isset($topic_ids[$key]) ? $topic_ids[$key] : 0;
			$this->log_change('post', 'delete', $post_id, $topic_id, 0);
		}
	}

	public function on_delete_attachments_from_database_after($event)
	{
		if ((int) ($event['num_deleted'] ?? 0) <= 0)
		{
			return;
		}

		$post_ids = isset($event['post_ids']) && is_array($event['post_ids']) ? $event['post_ids'] : array();
		$topic_ids = isset($event['topic_ids']) && is_array($event['topic_ids']) ? $event['topic_ids'] : array();

		foreach ($post_ids as $key => $post_id)
		{
			$post_id = (int) $post_id;
			if ($post_id <= 0)
			{
				continue;
			}
			$topic_id = isset($topic_ids[$key]) ? (int) $topic_ids[$key] : 0;
			$this->log_change('post', 'upsert', $post_id, $topic_id, 0);
		}
	}

	public function on_set_post_visibility_after($event)
	{
		$visibility = (int) $event['visibility'];
		$action = ($visibility == ITEM_DELETED) ? 'delete' : 'upsert';
		$post_ids = $event['post_id'];
		$topic_id = (int) $event['topic_id'];

		if (!is_array($post_ids))
		{
			$post_ids = array($post_ids);
		}

		$id_list = array();
		foreach ($post_ids as $post_id)
		{
			$post_id = (int) $post_id;
			if ($post_id <= 0)
			{
				continue;
			}
			$id_list[] = $post_id;
			$this->log_change('post', $action, $post_id, $topic_id, $event['user_id']);
		}

		// A visibility change on the topic's first post affects every reply's
		// visibility in LBBS, so also re-emit the topic through the change feed.
		if ($topic_id > 0 && count($id_list) > 0)
		{
			$sql = 'SELECT topic_first_post_id FROM ' . $this->topics_table
				. ' WHERE topic_id = ' . $topic_id;
			$result = $this->db->sql_query_limit($sql, 1);
			$row = $this->db->sql_fetchrow($result);
			$this->db->sql_freeresult($result);
			$first_post_id = $row ? (int) $row['topic_first_post_id'] : 0;

			if ($first_post_id > 0 && in_array($first_post_id, $id_list, true))
			{
				$this->log_change('topic', $action, $topic_id, 0, $event['user_id']);
			}
			else if (!empty($event['is_starter']) && $first_post_id > 0 && $visibility == ITEM_DELETED)
			{
				// MCP soft-deleting the starter changes topic_first_post_id without
				// firing delete_post_after; record the same reroot operation here.
				$this->log_change('topic', 'reroot', $topic_id, $first_post_id, $event['user_id']);
			}
		}
	}

	public function on_set_topic_visibility_after($event)
	{
		$visibility = (int) $event['visibility'];
		$action = ($visibility == ITEM_DELETED) ? 'delete' : 'upsert';
		$this->log_change('topic', $action, $event['topic_id'], $event['forum_id'], $event['user_id']);
	}

	public function on_move_topics_after($event)
	{
		$topic_ids = $event['topic_ids'];
		if (!is_array($topic_ids))
		{
			return;
		}

		foreach ($topic_ids as $topic_id)
		{
			$this->log_change('topic', 'move', $topic_id, 0, 0);
		}
	}

	public function on_mcp_lock_unlock_after($event)
	{
		$action = (string) $event['action'];
		if ($action !== 'lock' && $action !== 'unlock')
		{
			return;
		}

		$ids = $event['ids'];
		if (!is_array($ids))
		{
			$ids = array($ids);
		}

		foreach ($ids as $topic_id)
		{
			$this->log_change('topic', $action, $topic_id, 0, 0);
		}
	}

	public function on_mcp_topic_split_topic_after($event)
	{
		$source_topic_id = (int) $event['topic_id'];
		$dest_topic_id = (int) $event['to_topic_id'];

		// Log the source topic first so the loader reroots it before the moved
		// first post (now root of the destination topic) is moved.
		if ($source_topic_id > 0)
		{
			$this->log_change('topic', 'reroot', $source_topic_id, 0, 0);
		}
		if ($dest_topic_id > 0)
		{
			$this->log_change('topic', 'upsert', $dest_topic_id, 0, 0);
		}
	}

	public function on_mcp_topics_merge_posts_after($event)
	{
		$source_topic_id = (int) $event['topic_id'];
		$dest_topic_id = (int) $event['to_topic_id'];

		if ($source_topic_id > 0)
		{
			$this->log_change('topic', 'reroot', $source_topic_id, 0, 0);
		}
		if ($dest_topic_id > 0)
		{
			$this->log_change('topic', 'merge', $dest_topic_id, $source_topic_id, 0);
		}
	}

	public function on_mcp_forum_merge_topics_after($event)
	{
		$dest_topic_id = (int) $event['to_topic_id'];
		$all_topic_data = $event['all_topic_data'];
		if (!is_array($all_topic_data))
		{
			return;
		}

		foreach (array_keys($all_topic_data) as $source_topic_id)
		{
			$source_topic_id = (int) $source_topic_id;
			if ($source_topic_id > 0 && $source_topic_id !== $dest_topic_id)
			{
				$this->log_change('topic', 'reroot', $source_topic_id, 0, 0);
			}
		}
		if ($dest_topic_id > 0)
		{
			$this->log_change('topic', 'merge', $dest_topic_id, 0, 0);
		}
	}

	public function on_mcp_main_fork_sql_after($event)
	{
		$new_topic_id = (int) $event['new_topic_id'];
		if ($new_topic_id > 0 && !isset($this->fork_topics[$new_topic_id]))
		{
			// Fork fires this event once per copied post; one topic change row
			// is enough because the worker expands the whole topic.
			$this->fork_topics[$new_topic_id] = 1;
			$this->log_change('topic', 'upsert', $new_topic_id, (int) $event['to_forum_id'], 0);
		}
	}

	public function on_mcp_change_topic_type_after($event)
	{
		$topic_ids = $event['topic_ids'];
		if (!is_array($topic_ids))
		{
			$topic_ids = array($topic_ids);
		}

		$forum_id = (int) $event['forum_id'];
		foreach ($topic_ids as $topic_id)
		{
			$this->log_change('topic', 'upsert', $topic_id, $forum_id, 0);
		}
	}
}
