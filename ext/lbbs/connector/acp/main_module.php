<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (C) 2026-2027 Ling YE <leaflet@leafok.com>
/**
 * LBBS connector for phpBB - ACP menu rebuild module.
 *
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace lbbs\connector\acp;

class main_module
{
	public $page_title;
	public $tpl_name;
	public $u_action;

	public function main($id, $mode)
	{
		global $phpbb_container, $phpbb_log, $phpbb_root_path;

		/** @var \phpbb\config\config $config */
		$config = $phpbb_container->get('config');
		/** @var \phpbb\language\language $language */
		$language = $phpbb_container->get('language');
		/** @var \phpbb\request\request $request */
		$request = $phpbb_container->get('request');
		/** @var \phpbb\template\template $template */
		$template = $phpbb_container->get('template');
		/** @var \phpbb\user $user */
		$user = $phpbb_container->get('user');

		$language->add_lang('acp_lbbs', 'lbbs/connector');

		$this->tpl_name = 'acp_lbbs_connector';
		$this->page_title = 'ACP_LBBS_MENU';

		if ($mode !== 'main')
		{
			return;
		}

		$form_key = 'acp_lbbs_menu';
		add_form_key($form_key);

		$errors = array();
		$generator = isset($config['lbbs_menu_generator']) ? (string) $config['lbbs_menu_generator'] : '';
		$worker = isset($config['lbbs_menu_worker']) ? (string) $config['lbbs_menu_worker'] : '';
		$php = isset($config['lbbs_menu_php']) ? (string) $config['lbbs_menu_php'] : 'php';
		$data_dir = isset($config['lbbs_data_dir']) ? (string) $config['lbbs_data_dir'] : '';

		if ($request->is_set_post('submit'))
		{
			if (!check_form_key($form_key))
			{
				$errors[] = $language->lang('FORM_INVALID');
			}

			$generator = trim((string) $request->variable('lbbs_menu_generator', '', false));
			$worker = trim((string) $request->variable('lbbs_menu_worker', '', false));
			$php = trim((string) $request->variable('lbbs_menu_php', '', false));
			$data_dir = trim((string) $request->variable('lbbs_data_dir', '', false));

			if ($php === '')
			{
				$php = 'php';
			}

			if ($generator === '')
			{
				$errors[] = $language->lang('ACP_LBBS_MENU_GENERATOR_REQUIRED');
			}
			else if (!is_file($generator) || !is_readable($generator))
			{
				$errors[] = $language->lang('ACP_LBBS_MENU_GENERATOR_MISSING', $this->escape_html($generator));
			}

			if ($worker !== '' && (!is_file($worker) || !is_readable($worker)))
			{
				$errors[] = $language->lang('ACP_LBBS_MENU_WORKER_MISSING', $this->escape_html($worker));
			}

			// The optional [data-dir] generator argument must be absolute; a missing directory
			// is allowed, the generator creates it
			if ($data_dir !== '' && $data_dir[0] !== '/')
			{
				$errors[] = $language->lang('ACP_LBBS_MENU_DATA_DIR_RELATIVE', $this->escape_html($data_dir));
			}
			else if ($data_dir !== '' && !is_dir($data_dir) && file_exists($data_dir))
			{
				$errors[] = $language->lang('ACP_LBBS_MENU_DATA_DIR_NOT_DIR', $this->escape_html($data_dir));
			}

			if (!function_exists('proc_open'))
			{
				$errors[] = $language->lang('ACP_LBBS_MENU_PROC_UNAVAILABLE');
			}

			$phpbb_root = $this->phpbb_root($phpbb_root_path);
			if ($phpbb_root === '' || !is_file($phpbb_root . '/config.php'))
			{
				$errors[] = $language->lang('ACP_LBBS_MENU_PHPBB_ROOT_MISSING', $this->escape_html($phpbb_root));
			}

			if (!count($errors))
			{
				$config->set('lbbs_menu_generator', $generator);
				$config->set('lbbs_menu_worker', $worker);
				$config->set('lbbs_menu_php', $php);
				$config->set('lbbs_data_dir', $data_dir);

				@set_time_limit(0);
				$result = $this->run_generator($php, $generator, $worker, $phpbb_root, $data_dir);

				if ($result['ok'])
				{
					$output_html = $this->escape_html(trim($result['output']));
					if ($output_html === '')
					{
						$output_html = '-';
					}

					$phpbb_log->add('admin', $user->data['user_id'], $user->ip, 'LOG_LBBS_MENU_REBUILT', false, array(trim($result['output'])));

					trigger_error($language->lang('ACP_LBBS_MENU_REBUILT', $output_html) . adm_back_link($this->u_action));
				}

				$error_text = trim($result['error']);
				if ($error_text === '')
				{
					$error_text = trim($result['output']);
				}
				$error_html = $this->escape_html($error_text);
				if ($error_html === '')
				{
					$error_html = '-';
				}

				$phpbb_log->add('admin', $user->data['user_id'], $user->ip, 'LOG_LBBS_MENU_REBUILD_FAILED', false, array((int) $result['exit_code']));
				$errors[] = $language->lang('ACP_LBBS_MENU_FAILED', (int) $result['exit_code'], $error_html);
			}
		}

		$template->assign_vars(array(
			'S_ERROR'				=> (bool) count($errors),
			'ERROR_MSG'				=> implode('<br>', $errors),
			'LBBS_MENU_GENERATOR'	=> $this->escape_html($generator),
			'LBBS_MENU_WORKER'		=> $this->escape_html($worker),
			'LBBS_MENU_PHP'			=> $this->escape_html($php),
			'LBBS_DATA_DIR'			=> $this->escape_html($data_dir),
			'U_ACTION'				=> $this->u_action,
		));
	}

	protected function phpbb_root($phpbb_root_path)
	{
		$root = realpath($phpbb_root_path);
		if ($root === false)
		{
			$root = rtrim((string) $phpbb_root_path, '/\\');
		}

		return $root;
	}

	protected function run_generator($php, $generator, $worker, $phpbb_root, $data_dir = '')
	{
		if (PHP_VERSION_ID >= 70400)
		{
			$command = array($php, $generator);
			if ($data_dir !== '')
			{
				$command[] = $data_dir;
			}
		}
		else
		{
			$command = escapeshellarg($php) . ' ' . escapeshellarg($generator);
			if ($data_dir !== '')
			{
				$command .= ' ' . escapeshellarg($data_dir);
			}
		}

		$env = getenv();
		if (!is_array($env))
		{
			$env = array();
		}
		$env['LBBS_PHPBB_ROOT'] = $phpbb_root;
		if ($worker !== '')
		{
			$env['LBBS_PHPBB_WORKER'] = $worker;
		}

		$descriptors = array(
			0 => array('pipe', 'r'),
			1 => array('pipe', 'w'),
			2 => array('pipe', 'w'),
		);
		$process = proc_open($command, $descriptors, $pipes, null, $env);
		if (!is_resource($process))
		{
			return array(
				'ok'		=> false,
				'exit_code'	=> -1,
				'output'	=> '',
				'error'		=> 'proc_open failed',
			);
		}

		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit_code = proc_close($process);

		return array(
			'ok'		=> $exit_code === 0,
			'exit_code'	=> $exit_code,
			'output'	=> $output === false ? '' : $output,
			'error'		=> $error === false ? '' : $error,
		);
	}

	protected function escape_html($text)
	{
		return nl2br(htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
	}
}
