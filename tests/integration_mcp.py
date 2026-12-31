#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-2.0-only
# Copyright (C) 2026-2027 Ling YE <leaflet@leafok.com>
"""Repeatable real-phpBB MCP regression test for the LBBS connector.

It drives the real phpBB web Moderator Control Panel through HTTP forms as an
administrator, checks the resulting phpBB state and the connector change feed
from the CLI worker, and cleans up its own fixtures afterwards.

Usage:
    python3 tests/integration_mcp.py [--phpbb-root PATH] [--worker PATH]
                                      [--admin-id 2] [--admin-username admin]
                                      [--forum-id 2] [--url http://localhost:8090/]

Requires Python 3 with requests and beautifulsoup4, PHP CLI, and a phpBB 3.3
installation whose config.php is already configured.
"""

import argparse
import calendar
import json
import os
import re
import secrets
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import time
import urllib.parse

import requests
from bs4 import BeautifulSoup


HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(HERE)
HELPER = os.path.join(HERE, 'phpbb_test_helper.php')


class TestFailure(RuntimeError):
    pass


class Checks:
    def __init__(self):
        self.count = 0
        self.failed = 0

    def check(self, cond, msg):
        self.count += 1
        if not cond:
            self.failed += 1
            print('FAILED: ' + msg, flush=True)
            raise TestFailure(msg)

    def eq(self, actual, expected, msg):
        self.check(actual == expected, f'{msg}: got {actual!r}, expected {expected!r}')


class PhpBBTest:
    def __init__(self, args):
        self.args = args
        self.phpbb_root = os.path.abspath(os.path.expanduser(args.phpbb_root))
        self.worker = os.path.abspath(os.path.expanduser(args.worker))
        self.checks = Checks()
        self.tmpdir = tempfile.mkdtemp(prefix='lbbs_mcp_test_')
        self.server = None
        self.server_log = None
        self.moved_install = None
        self.temp_forum_id = None
        self.baseline = None
        self.admin_password = None
        self.password_backup = os.path.join(self.tmpdir, 'admin_password.backup')
        self.session = None
        self.cursor = None
        self.bbsd_rt = None
        self.bbsd_proc = None
        self.bbsd_log_path = None
        self.bbsd_error_log_path = None

    # ---------- PHP helper / worker ----------

    def php_helper(self, command, *args, input_text=None):
        proc = subprocess.run(
            ['php', HELPER, self.phpbb_root, command, *[str(a) for a in args]],
            input=input_text, text=True, capture_output=True)
        if proc.returncode != 0:
            raise TestFailure(f'helper {command} failed ({proc.returncode}): {proc.stderr.strip()}')
        return proc.stdout.strip()

    def query(self, sql):
        out = self.php_helper('query', input_text=sql)
        return json.loads(out) if out else []

    def purge_cache(self):
        subprocess.run(['php', 'bin/phpbbcli.php', 'cache:purge'],
                       cwd=self.phpbb_root, capture_output=True, text=True)

    def worker_call(self, req):
        env = os.environ.copy()
        env['LBBS_PHPBB_ROOT'] = self.phpbb_root
        proc = subprocess.run(['php', self.worker], input=json.dumps(req),
                              text=True, capture_output=True, env=env)
        lines = []
        for line in proc.stdout.splitlines():
            line = line.strip()
            if line:
                try:
                    lines.append(json.loads(line))
                except json.JSONDecodeError:
                    pass
        end = lines[-1] if lines else {}
        if proc.returncode != 0 or not end.get('ok'):
            raise TestFailure(f'worker {req.get("action")} failed rc={proc.returncode} '
                              f'end={end!r} stderr={proc.stderr.strip()[:400]}')
        return end, lines[:-1]

    def worker_cursor(self):
        end, _ = self.worker_call({'action': 'cursor'})
        return int(end['cursor'])

    def worker_changes(self, cursor):
        articles = []
        changes = []
        limit = 500
        while True:
            end, records = self.worker_call(
                {'action': 'changes', 'cursor': str(cursor), 'limit': limit})
            cursor = int(end.get('next_cursor', cursor))
            for rec in records:
                if rec.get('type') == 'article':
                    articles.append(rec)
                else:
                    changes.append(rec)
            if not end.get('has_more') or not records:
                break
        return cursor, articles, changes

    def drain_changes(self):
        self.cursor, articles, changes = self.worker_changes(self.cursor)
        return articles, changes

    def worker_online_list(self):
        end, records = self.worker_call({'action': 'online_list'})
        users = [r for r in records if r.get('type') == 'online_user']
        return end, users

    def worker_user_list(self):
        end, records = self.worker_call({'action': 'user_list'})
        users = [r for r in records if r.get('type') == 'user']
        return end, users

    # ---------- HTTP / phpBB MCP ----------

    def start_server(self):
        if self.args.url:
            self.base = self.args.url.rstrip('/') + '/'
            return

        install = os.path.join(self.phpbb_root, 'install')
        if os.path.isdir(install):
            backup = os.path.join(self.phpbb_root, f'install.lbbs_test_disabled_{os.getpid()}')
            os.rename(install, backup)
            self.moved_install = (backup, install)

        sock = socket.socket()
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
        sock.close()
        self.base = f'http://localhost:{port}/'
        self.server_log = open(os.path.join(self.tmpdir, 'phpbb_http.log'), 'w')
        self.server = subprocess.Popen(
            ['php', '-S', f'127.0.0.1:{port}', '-t', self.phpbb_root],
            stdout=self.server_log, stderr=subprocess.STDOUT,
            start_new_session=True)
        deadline = time.time() + 15
        while time.time() < deadline:
            try:
                r = requests.get(self.base + 'index.php', timeout=1)
                if r.status_code == 200:
                    return
            except requests.RequestException:
                pass
            time.sleep(0.2)
        raise TestFailure('phpBB built-in web server did not become ready')

    def stop_server(self):
        if self.server is not None:
            try:
                os.killpg(os.getpgid(self.server.pid), signal.SIGTERM)
            except ProcessLookupError:
                pass
            try:
                self.server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                try:
                    os.killpg(os.getpgid(self.server.pid), signal.SIGKILL)
                except ProcessLookupError:
                    pass
                self.server.wait(timeout=5)
            self.server = None
        if self.server_log is not None:
            self.server_log.close()
            self.server_log = None
        if self.moved_install is not None:
            backup, install = self.moved_install
            if os.path.isdir(backup) and not os.path.exists(install):
                os.rename(backup, install)
            self.moved_install = None

    @staticmethod
    def form_fields(form):
        data = {}
        for tag in form.find_all(['input', 'select', 'textarea']):
            name = tag.get('name')
            if not name:
                continue
            if tag.name == 'input':
                typ = (tag.get('type') or 'text').lower()
                if typ in ('submit', 'button', 'image', 'reset', 'file'):
                    continue
                if typ in ('checkbox', 'radio'):
                    if tag.has_attr('checked'):
                        data[name] = tag.get('value', 'on')
                    continue
                data[name] = tag.get('value', '')
            elif tag.name == 'textarea':
                data[name] = tag.get_text()
            else:
                opt = tag.find('option', selected=True) or tag.find('option')
                if opt is not None:
                    data[name] = opt.get('value', '')
        return data

    @staticmethod
    def find_confirm_form(html):
        soup = BeautifulSoup(html, 'lxml')
        for form in soup.find_all('form'):
            if form.find('input', {'name': 'confirm_token'}) and \
                    form.find('input', {'name': 'confirm'}) is not None:
                return soup, form
        return soup, None

    def submit_confirm(self, html, overrides=None):
        soup, form = self.find_confirm_form(html)
        if form is None:
            title = soup.title.string if soup.title else ''
            text = ' '.join(soup.get_text(' ', strip=True).split())[-500:]
            raise TestFailure(f'expected confirm form, got {title!r}: {text}')
        data = self.form_fields(form)
        btn = form.find('input', {'name': 'confirm'})
        data['confirm'] = btn.get('value', 'Yes') if btn is not None else 'Yes'
        if overrides:
            data.update({k: str(v) for k, v in overrides.items()})
        url = urllib.parse.urljoin(self.base, form.get('action'))
        r = self.session.post(url, data=data, allow_redirects=True)
        if r.status_code != 200:
            raise TestFailure(f'confirm POST returned HTTP {r.status_code}')
        return r

    def login(self):
        self.session = requests.Session()
        last_text = ''
        for _ in range(3):
            r = self.session.get(self.base + 'ucp.php?mode=login')
            soup = BeautifulSoup(r.text, 'lxml')
            form = soup.find('form', {'action': re.compile(r'ucp\.php\?mode=login')})
            if form is None:
                raise TestFailure('phpBB login form not found')
            data = self.form_fields(form)
            data.update(username=self.args.admin_username,
                        password=self.admin_password, login='Login')
            time.sleep(1.2)  # phpBB rejects form tokens created in the same second
            url = urllib.parse.urljoin(self.base, form.get('action'))
            r = self.session.post(url, data=data, allow_redirects=True)
            last_text = r.text
            if 'The submitted form was invalid' not in r.text:
                break
        soup = BeautifulSoup(last_text, 'lxml')
        if 'Logout' not in last_text and 'mode=logout' not in last_text:
            title = soup.title.string if soup.title else ''
            raise TestFailure(f'phpBB admin login failed (title={title!r})')

    def mcp_forum_form(self, forum_id):
        r = self.session.get(self.base + f'mcp.php?i=main&mode=forum_view&f={forum_id}')
        soup = BeautifulSoup(r.text, 'lxml')
        form = soup.find('form', {'id': 'mcp'})
        if form is None:
            title = soup.title.string if soup.title else ''
            raise TestFailure(f'MCP forum_view form not found for forum {forum_id} (title={title!r})')
        return form

    def quickmod(self, forum_id, topic_ids, action, overrides=None):
        form = self.mcp_forum_form(forum_id)
        data = {'st': '0', 'sk': 't', 'sd': 'd', 'action': action}
        for idx, tid in enumerate(topic_ids):
            data[f'topic_id_list[{idx}]'] = str(tid)
        url = urllib.parse.urljoin(self.base, form.get('action'))
        r = self.session.post(url, data=data, allow_redirects=True)
        if r.status_code != 200:
            raise TestFailure(f'quickmod {action} HTTP {r.status_code}')
        if action == 'merge_topics':
            return r
        if self.find_confirm_form(r.text)[1] is not None:
            r = self.submit_confirm(r.text, overrides)
        return r

    def topic_quickmod(self, forum_id, topic_id, post_ids, action, overrides=None):
        r = self.session.get(
            self.base + f'mcp.php?i=main&mode=topic_view&t={topic_id}&f={forum_id}')
        soup = BeautifulSoup(r.text, 'lxml')
        form = soup.find('form', {'id': 'mcp'})
        if form is None:
            raise TestFailure(f'MCP topic_view form not found for topic {topic_id}')
        data = {'st': '0', 'sk': 't', 'sd': 'd', 'action': action}
        for idx, pid in enumerate(post_ids):
            data[f'post_id_list[{idx}]'] = str(pid)
        if overrides:
            data.update({k: str(v) for k, v in overrides.items()})
        url = urllib.parse.urljoin(self.base, form.get('action'))
        r = self.session.post(url, data=data, allow_redirects=True)
        if r.status_code != 200:
            raise TestFailure(f'topic quickmod {action} HTTP {r.status_code}')
        if self.find_confirm_form(r.text)[1] is not None:
            r = self.submit_confirm(r.text, overrides)
        return r

    def merge_topics(self, forum_id, source_topic_id, target_topic_id):
        r = self.quickmod(forum_id, [source_topic_id], 'merge_topics')
        soup = BeautifulSoup(r.text, 'lxml')
        link = None
        for a in soup.find_all('a', href=True):
            href = a['href']
            if 'action=merge_topics' in href and \
                    f'to_topic_id={target_topic_id}' in href and \
                    str(source_topic_id) in href and f'f={forum_id}' in href:
                link = href
                break
        if link is None:
            raise TestFailure('merge_topics target link not found on selection page')
        r = self.session.get(urllib.parse.urljoin(self.base, link))
        if self.find_confirm_form(r.text)[1] is None:
            raise TestFailure('merge_topics confirm form not found')
        return self.submit_confirm(r.text)

    def run_backend_test(self, topic_id):
        if self.args.skip_backend_test:
            return
        lbbs_root = os.path.abspath(os.path.expanduser(self.args.lbbs_root))
        binary = os.path.join(lbbs_root, 'tests', 'test_backend_phpbb')
        if not os.path.isfile(binary):
            print(f'SKIP C backend test: {binary} not found', flush=True)
            return
        if not topic_id:
            print('SKIP C backend test: no topic available', flush=True)
            return
        env = os.environ.copy()
        env.update({
            'LBBS_PHPBB_ROOT': self.phpbb_root,
            'LBBS_PHPBB_WORKER': self.worker,
            'LBBS_PHPBB_TEST_USER': self.args.admin_username,
            'LBBS_PHPBB_TEST_PASS': self.admin_password,
            'LBBS_PHPBB_TEST_WRITE': '1',
            'LBBS_PHPBB_TEST_UID': str(self.args.admin_id),
            'LBBS_PHPBB_TEST_TOPIC': str(topic_id),
        })
        proc = subprocess.run([binary], env=env, text=True, capture_output=True, timeout=120)
        if proc.returncode != 0 or 'test_backend_phpbb OK' not in proc.stdout:
            raise TestFailure('C test_backend_phpbb failed:\n' + proc.stdout[-1000:] +
                              '\n' + proc.stderr[-1000:])

    def start_bbsd(self):
        if self.args.skip_bbsd:
            return
        lbbs_root = os.path.abspath(os.path.expanduser(self.args.lbbs_root))
        bbsd = os.path.abspath(os.path.expanduser(self.args.bbsd or os.path.join(lbbs_root, 'src', 'bbsd')))
        if not os.path.isfile(bbsd):
            print(f'SKIP bbsd loader check: {bbsd} not found', flush=True)
            return

        rt = os.path.join(self.tmpdir, 'bbsd_rt')
        self.bbsd_rt = rt
        os.makedirs(rt, exist_ok=True)
        shutil.copytree(os.path.join(lbbs_root, 'data'), os.path.join(rt, 'data'))
        shutil.copytree(os.path.join(lbbs_root, 'conf'), os.path.join(rt, 'conf'))
        os.makedirs(os.path.join(rt, 'var'), exist_ok=True)
        src_var = os.path.join(lbbs_root, 'var')
        if os.path.isdir(src_var):
            for name in os.listdir(src_var):
                if name in ('articles', 'bbsd.lock', 'menu_merged.conf', 'bbs_top.txt', 'bbs_top_menu.conf'):
                    continue
                src_path = os.path.join(src_var, name)
                dst_path = os.path.join(rt, 'var', name)
                if os.path.isdir(src_path):
                    shutil.copytree(src_path, dst_path)
                else:
                    shutil.copy2(src_path, dst_path)
        os.makedirs(os.path.join(rt, 'log'), exist_ok=True)
        os.makedirs(os.path.join(rt, 'bin'), exist_ok=True)
        shutil.copy2(bbsd, os.path.join(rt, 'bin', 'bbsd'))

        env = os.environ.copy()
        env['LBBS_PHPBB_ROOT'] = self.phpbb_root
        env['LBBS_PHPBB_WORKER'] = self.worker
        subprocess.run(
            ['php', os.path.join(lbbs_root, 'utils', 'bin', 'gen_section_menu_phpbb.php'),
             os.path.join(rt, 'var', 'menu_merged.conf')],
            cwd=lbbs_root, env=env, capture_output=True, text=True, check=True)
        for name in ('bbs_top.txt', 'bbs_top_menu.conf'):
            path = os.path.join(rt, 'var', name)
            if not os.path.isfile(path):
                raise TestFailure(f'generator did not create {name}')

        sock = socket.socket()
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
        sock.close()
        conf = f"""bbs_id LBBS-phpBB-test
bbs_name phpBB-TEST
bbs_server localhost
bbs_address 127.0.0.1
bbs_port {port}
bbs_ssh_port 0
bbs_ws_port 0
bbs_editor_scroll_region 1
bbs_max_client 100
bbs_max_client_per_ip 20
bbs_start_dt 2026-01-01
bbs_sys_id 1
db_use_tls 0
db_host localhost
db_username unused
db_password unused
db_database unused
db_timezone +08:00
backend phpbb
phpbb_worker {self.worker}
phpbb_root {self.phpbb_root}
phpbb_batch_limit 200
section_list_load_interval 1
news_port 119
innd_port 0
innd_uid 2333
innd_interval 60
innd_out_mode IHAVE
innd_timeout 8
innd_peer_idle 60
innd_max_article 65536
"""
        with open(os.path.join(rt, 'conf', 'bbsd.conf'), 'w') as f:
            f.write(conf)

        self.bbsd_log_path = os.path.join(rt, 'log', 'bbsd.log')
        self.bbsd_error_log_path = os.path.join(rt, 'log', 'error.log')
        out = open(os.path.join(rt, 'log', 'stdout.log'), 'w')
        self.bbsd_proc = subprocess.Popen(
            [os.path.join(rt, 'bin', 'bbsd'), '-f'], cwd=rt,
            stdout=out, stderr=subprocess.STDOUT, start_new_session=True)

        def read_log():
            try:
                with open(self.bbsd_log_path, encoding='utf-8', errors='replace') as f:
                    return f.read()
            except OSError:
                return ''

        deadline = time.time() + 20
        while time.time() < deadline:
            if self.bbsd_proc.poll() is not None:
                raise TestFailure('bbsd exited during startup: ' + read_log()[-800:])
            log = read_log()
            if 'Listening at' in log and 'initial snapshot loaded' in log:
                return
            time.sleep(0.2)
        raise TestFailure('bbsd did not become ready: ' + read_log()[-800:])

    def stop_bbsd(self):
        if self.bbsd_proc is not None:
            try:
                os.killpg(os.getpgid(self.bbsd_proc.pid), signal.SIGTERM)
            except ProcessLookupError:
                pass
            try:
                self.bbsd_proc.wait(timeout=8)
            except subprocess.TimeoutExpired:
                try:
                    os.killpg(os.getpgid(self.bbsd_proc.pid), signal.SIGKILL)
                except ProcessLookupError:
                    pass
                self.bbsd_proc.wait(timeout=5)
            self.bbsd_proc = None

    def bbsd_log(self):
        if not self.bbsd_log_path or not os.path.exists(self.bbsd_log_path):
            return ''
        with open(self.bbsd_log_path, encoding='utf-8', errors='replace') as f:
            return f.read()

    def wait_bbsd_log(self, needles, timeout=20):
        deadline = time.time() + timeout
        while time.time() < deadline:
            if self.bbsd_proc is not None and self.bbsd_proc.poll() is not None:
                raise TestFailure('bbsd exited early: ' + self.bbsd_log()[-800:])
            log = self.bbsd_log()
            if all(n in log for n in needles):
                return log
            time.sleep(0.2)
        err = ''
        if self.bbsd_error_log_path and os.path.exists(self.bbsd_error_log_path):
            with open(self.bbsd_error_log_path, encoding='utf-8', errors='replace') as f:
                err = f.read()
        raise TestFailure('bbsd log missing expected markers: ' + repr(needles) +
                          '\nlog tail:\n' + self.bbsd_log()[-2000:] +
                          '\nerror log:\n' + err[-2000:])

    @staticmethod
    def find_posting_form(soup):
        for f in soup.find_all('form'):
            if f.find('textarea', {'name': 'message'}) is not None and \
                    f.find('input', {'name': 'subject'}) is not None:
                return f
        return None

    def web_submit_posting(self, url, message, subject=None):
        r = self.session.get(self.base + url)
        soup = BeautifulSoup(r.text, 'lxml')
        form = self.find_posting_form(soup)
        if form is None:
            title = soup.title.string if soup.title else ''
            raise TestFailure(f'phpBB posting form not found at {url} (title={title!r})')
        data = self.form_fields(form)
        data['message'] = message
        if subject is not None:
            data['subject'] = subject
        submit = form.find('input', {'type': 'submit', 'name': 'post'})
        if submit is None:
            submit = form.find('input', {'type': 'submit'})
        if submit is not None and submit.get('name'):
            data[submit['name']] = submit.get('value', 'Submit')
        time.sleep(1.2)
        r = self.session.post(urllib.parse.urljoin(self.base, form.get('action')), data=data,
                              allow_redirects=True)
        if r.status_code != 200:
            raise TestFailure(f'posting POST {url} returned HTTP {r.status_code}')
        return r

    @staticmethod
    def posting_page_summary(html):
        soup = BeautifulSoup(html, 'lxml')
        title = soup.title.string if soup.title else ''
        text = ' '.join(soup.get_text(' ', strip=True).split())[-500:]
        return f'title={title!r}: {text}'

    def web_posting_button(self, form, name):
        button = form.find('input', {'type': 'submit', 'name': name})
        if button is None:
            for candidate in form.find_all('input', {'type': 'submit'}):
                if (candidate.get('name') or '').startswith(name):
                    button = candidate
                    break
        return button

    def web_post_with_attachment(self, forum_id, subject, message, filename, content):
        url = 'posting.php?mode=post&f=' + str(forum_id)
        r = self.session.get(self.base + url)
        soup = BeautifulSoup(r.text, 'lxml')
        form = self.find_posting_form(soup)
        if form is None:
            raise TestFailure(f'phpBB posting form not found at {url} ({self.posting_page_summary(r.text)})')
        action = urllib.parse.urljoin(self.base, form.get('action'))
        data = self.form_fields(form)
        data['message'] = message
        data['subject'] = subject
        add_file = self.web_posting_button(form, 'add_file')
        if add_file is None or not add_file.get('name'):
            raise TestFailure('posting form has no add_file button')
        data[add_file['name']] = add_file.get('value', 'Add File')
        time.sleep(1.2)
        r = self.session.post(action, data=data,
                              files={'fileupload': (filename, content, 'image/png')},
                              allow_redirects=True)
        if r.status_code != 200:
            raise TestFailure(f'posting upload POST {url} returned HTTP {r.status_code}')
        soup = BeautifulSoup(r.text, 'lxml')
        form = self.find_posting_form(soup)
        if form is None or form.find(
                'input', {'name': re.compile(r'^attachment_data\[[0-9]+\]\[attach_id\]$')}) is None:
            raise TestFailure('posting attachment upload did not produce attachment_data: ' +
                              self.posting_page_summary(r.text))
        data = self.form_fields(form)
        data['message'] = message
        data['subject'] = subject
        submit = self.web_posting_button(form, 'post')
        if submit is None or not submit.get('name'):
            submit = form.find('input', {'type': 'submit'})
        if submit is not None and submit.get('name'):
            data[submit['name']] = submit.get('value', 'Submit')
        action = urllib.parse.urljoin(self.base, form.get('action'))
        time.sleep(1.2)
        r = self.session.post(action, data=data, allow_redirects=True)
        if r.status_code != 200:
            raise TestFailure(f'posting submit POST {url} returned HTTP {r.status_code}')
        return r

    def web_remove_attachment(self, forum_id, post_id):
        url = f'posting.php?mode=edit&f={forum_id}&p={post_id}'
        r = self.session.get(self.base + url)
        soup = BeautifulSoup(r.text, 'lxml')
        form = self.find_posting_form(soup)
        if form is None:
            raise TestFailure(f'phpBB edit form not found at {url} ({self.posting_page_summary(r.text)})')
        delete_button = self.web_posting_button(form, 'delete_file')
        if delete_button is None or not delete_button.get('name'):
            raise TestFailure('phpBB edit form has no delete_file button')
        action = urllib.parse.urljoin(self.base, form.get('action'))
        data = self.form_fields(form)
        data[delete_button['name']] = delete_button.get('value', 'Delete File')
        time.sleep(1.2)
        r = self.session.post(action, data=data, allow_redirects=True)
        if r.status_code != 200:
            raise TestFailure(f'posting delete_file POST returned HTTP {r.status_code}')
        soup = BeautifulSoup(r.text, 'lxml')
        form = self.find_posting_form(soup)
        if form is None:
            raise TestFailure('phpBB edit form not found after delete_file: ' +
                              self.posting_page_summary(r.text))
        if form.find('input', {'name': re.compile(r'^attachment_data\[[0-9]+\]\[attach_id\]$')}) is not None:
            raise TestFailure('delete_file did not remove attachment from edit form')
        data = self.form_fields(form)
        submit = self.web_posting_button(form, 'post')
        if submit is None or not submit.get('name'):
            submit = form.find('input', {'type': 'submit'})
        if submit is not None and submit.get('name'):
            data[submit['name']] = submit.get('value', 'Submit')
        action = urllib.parse.urljoin(self.base, form.get('action'))
        time.sleep(1.2)
        r = self.session.post(action, data=data, allow_redirects=True)
        if r.status_code != 200:
            raise TestFailure(f'posting edit submit POST returned HTTP {r.status_code}')
        return r

    # ---------- fixtures / assertions ----------

    def make_topic(self, subject, replies, forum_id):
        end, _ = self.worker_call({
            'action': 'post', 'uid': self.args.admin_id, 'forum_id': forum_id,
            'subject': subject, 'message': subject + ' root', 'client_ip': '127.0.0.1'})
        topic_id = int(end['topic_id'])
        posts = [int(end['post_id'])]
        for i in range(replies):
            end, _ = self.worker_call({
                'action': 'reply', 'uid': self.args.admin_id, 'topic_id': topic_id,
                'subject': '', 'message': f'{subject} reply {i + 1}',
                'client_ip': '127.0.0.1'})
            posts.append(int(end['post_id']))
        return {'id': topic_id, 'posts': posts, 'forum_id': forum_id}

    def topic_row(self, topic_id):
        rows = self.query(
            f"SELECT topic_id, forum_id, topic_status, topic_type, topic_visibility, "
            f"topic_first_post_id, topic_last_post_id FROM phpbb_topics WHERE topic_id={int(topic_id)}")
        if not rows:
            raise TestFailure(f'topic {topic_id} not found')
        row = rows[0]
        for key in ('topic_id', 'forum_id', 'topic_status', 'topic_type', 'topic_visibility',
                    'topic_first_post_id', 'topic_last_post_id'):
            row[key] = int(row[key])
        return row

    def post_row(self, post_id):
        rows = self.query(
            f"SELECT post_id, topic_id, forum_id, post_visibility, post_subject "
            f"FROM phpbb_posts WHERE post_id={int(post_id)}")
        if not rows:
            raise TestFailure(f'post {post_id} not found')
        row = rows[0]
        for key in ('post_id', 'topic_id', 'forum_id', 'post_visibility'):
            row[key] = int(row[key])
        return row

    def post_enable_sig(self, post_id):
        rows = self.query(
            f"SELECT enable_sig FROM phpbb_posts WHERE post_id={int(post_id)}")
        if not rows:
            raise TestFailure(f'post {post_id} not found')
        return int(rows[0]['enable_sig'])

    def topic_watch_count(self, topic_id, user_id):
        rows = self.query(
            f"SELECT COUNT(*) AS c FROM phpbb_topics_watch "
            f"WHERE topic_id={int(topic_id)} AND user_id={int(user_id)}")
        return int(rows[0]['c'])

    def favorite_aids(self, uid):
        _end, records = self.worker_call({'action': 'favorite_load', 'uid': int(uid)})
        return {int(r['aid']) for r in records if r.get('type') == 'favorite'}

    def bookmark_count(self, uid, topic_id):
        rows = self.query(
            f"SELECT COUNT(*) AS c FROM phpbb_bookmarks "
            f"WHERE user_id={int(uid)} AND topic_id={int(topic_id)}")
        return int(rows[0]['c'])

    def test_favorite_flow(self, forum_id):
        c = self.checks
        uid = self.args.admin_id
        topic_a = self.make_topic('MCP Favorite A', 2, forum_id)
        topic_b = self.make_topic('MCP Favorite B', 0, forum_id)
        root_a = topic_a['posts'][0]
        reply_a = topic_a['posts'][-1]
        root_b = topic_b['posts'][0]

        reads = self.favorite_aids(uid)
        c.check(root_a not in reads and root_b not in reads,
                'favorite_load starts without fixture topics')

        self.worker_call({'action': 'favorite_save', 'uid': uid,
                          'adds': [root_a, root_b], 'removes': []})
        c.eq(self.bookmark_count(uid, topic_a['id']), 1,
             'favorite_save inserts one bookmark per topic')
        c.eq(self.bookmark_count(uid, topic_b['id']), 1,
             'favorite_save inserts second bookmark')
        reads = self.favorite_aids(uid)
        c.check(root_a in reads and root_b in reads,
                'favorite_load returns bookmarked root AIDs')
        c.check(reply_a not in reads,
                'favorite_load returns root AID rather than a reply AID')

        self.worker_call({'action': 'favorite_save', 'uid': uid,
                          'adds': [root_a, root_a], 'removes': []})
        c.eq(self.bookmark_count(uid, topic_a['id']), 1,
             'duplicate favorite add does not duplicate bookmark')

        self.worker_call({'action': 'favorite_save', 'uid': uid,
                          'adds': [], 'removes': [root_a]})
        c.eq(self.bookmark_count(uid, topic_a['id']), 0,
             'favorite_save removes bookmark A')
        c.eq(self.bookmark_count(uid, topic_b['id']), 1,
             'favorite_save leaves untouched bookmark B')
        reads = self.favorite_aids(uid)
        c.check(root_a not in reads and root_b in reads,
                'favorite_load reflects removal')

        self.worker_call({'action': 'favorite_save', 'uid': uid,
                          'adds': [root_a], 'removes': [root_b]})
        c.eq(self.bookmark_count(uid, topic_a['id']), 1,
             'favorite_save adds A in the same request')
        c.eq(self.bookmark_count(uid, topic_b['id']), 0,
             'favorite_save removes B in the same request')

        topic_c = self.make_topic('MCP Favorite Reroot', 1, forum_id)
        root_c = topic_c['posts'][0]
        reply_c = topic_c['posts'][1]
        self.worker_call({'action': 'favorite_save', 'uid': uid,
                          'adds': [root_c], 'removes': []})
        c.eq(self.bookmark_count(uid, topic_c['id']), 1,
             'favorite_save bookmarks reroot fixture topic')
        c.check(root_c in self.favorite_aids(uid),
                'reroot fixture starts at original root')

        self.topic_quickmod(forum_id, topic_c['id'], [root_c], 'delete_post')
        c.eq(self.topic_row(topic_c['id'])['topic_first_post_id'], reply_c,
             'favorite reroot fixture promotes reply as first post')
        c.eq(self.bookmark_count(uid, topic_c['id']), 1,
             'topic reroot does not actively rewrite bookmark rows')
        reads = self.favorite_aids(uid)
        c.check(reply_c in reads and root_c not in reads,
                'favorite_load returns current topic root after reroot')

        self.worker_call({'action': 'favorite_save', 'uid': uid,
                          'adds': [], 'removes': [reply_c]})
        c.eq(self.bookmark_count(uid, topic_c['id']), 0,
             'favorite_save removes bookmark via current root AID')

    def friend_uids(self, uid):
        _end, records = self.worker_call({'action': 'friend_load', 'uid': int(uid)})
        return {int(r['uid']) for r in records if r.get('type') == 'friend'}

    def zebra_row(self, uid, zebra_id):
        rows = self.query(
            f"SELECT friend, foe FROM phpbb_zebra "
            f"WHERE user_id={int(uid)} AND zebra_id={int(zebra_id)}")
        if not rows:
            return None
        return (int(rows[0]['friend']), int(rows[0]['foe']))

    def test_friend_flow(self):
        c = self.checks
        uid = self.args.admin_id
        baseline_zebra = {int(r['zebra_id']) for r in self.baseline.get('zebra_rows', [])}
        rows = self.query(
            f"SELECT user_id FROM phpbb_users WHERE user_type IN (0, 3) "
            f"AND user_id <> 1 AND user_id <> {int(uid)} ORDER BY user_id")
        targets = [int(r['user_id']) for r in rows
                   if int(r['user_id']) not in baseline_zebra][:2]
        if len(targets) < 2:
            raise TestFailure('friend flow requires two phpBB users without baseline zebra rows')
        target_a, target_b = targets

        reads = self.friend_uids(uid)
        c.check(target_a not in reads and target_b not in reads,
                'friend_load starts without fixture users')

        self.worker_call({'action': 'friend_save', 'uid': uid,
                          'adds': [target_a, target_b], 'removes': []})
        c.eq(self.friend_uids(uid), {target_a, target_b},
             'friend_save adds both friends')
        c.eq(self.zebra_row(uid, target_a), (1, 0),
             'friend_save stores friend=1 foe=0')

        self.worker_call({'action': 'friend_save', 'uid': uid,
                          'adds': [target_a, target_a, uid, 999999], 'removes': []})
        c.eq(self.friend_uids(uid), {target_a, target_b},
             'duplicate, self and missing friend adds are ignored')

        self.worker_call({'action': 'friend_save', 'uid': uid,
                          'adds': [], 'removes': [target_a]})
        c.eq(self.friend_uids(uid), {target_b},
             'friend_save removes target A')
        c.eq(self.zebra_row(uid, target_a), None,
             'friend_save deletes a removed friend row')

        self.worker_call({'action': 'friend_save', 'uid': uid,
                          'adds': [target_a], 'removes': [target_b]})
        c.eq(self.friend_uids(uid), {target_a},
             'friend_save applies mixed add and remove in one request')

        self.php_helper('zebra_set', input_text=json.dumps({
            'user_id': uid, 'zebra_id': target_b, 'friend': 0, 'foe': 1}))
        self.worker_call({'action': 'friend_save', 'uid': uid,
                          'adds': [target_b], 'removes': []})
        c.eq(self.zebra_row(uid, target_b), (1, 0),
             'friend_save converts an existing foe row to friend')
        c.eq(self.friend_uids(uid), {target_a, target_b},
             'friend_load reflects converted friend')

        self.php_helper('zebra_set', input_text=json.dumps({
            'user_id': uid, 'zebra_id': target_a, 'friend': 0, 'foe': 1}))
        self.worker_call({'action': 'friend_save', 'uid': uid,
                          'adds': [], 'removes': [target_a]})
        c.eq(self.zebra_row(uid, target_a), (0, 1),
             'friend_save removal leaves a foe row untouched')
        c.eq(self.friend_uids(uid), {target_b},
             'friend_load excludes an untouched foe row')

    def view_log_aids(self, uid):
        _end, records = self.worker_call({'action': 'view_log', 'uid': int(uid)})
        return {int(r['aid']) for r in records if r.get('type') == 'view'}

    def test_view_log_flow(self, forum_id):
        c = self.checks
        uid = self.args.admin_id
        second_forum_id = int(json.loads(
            self.php_helper('create_forum', 'MCP View Log Forum 2', self.args.forum_id))['forum_id'])
        self.purge_cache()

        topic_a = self.make_topic('MCP View Log A', 0, forum_id)
        time.sleep(1.1)
        topic_b = self.make_topic('MCP View Log B', 0, second_forum_id)
        time.sleep(1.1)
        end, _ = self.worker_call({
            'action': 'reply', 'uid': uid, 'topic_id': topic_a['id'],
            'subject': '', 'message': 'view log reply 1', 'client_ip': '127.0.0.1'})
        reply_a1 = int(end['post_id'])
        time.sleep(1.1)
        end, _ = self.worker_call({
            'action': 'reply', 'uid': uid, 'topic_id': topic_a['id'],
            'subject': '', 'message': 'view log reply 2', 'client_ip': '127.0.0.1'})
        reply_a2 = int(end['post_id'])

        root_a = topic_a['posts'][0]
        root_b = topic_b['posts'][0]
        self.php_helper('clear_tracking', uid,
                        self.baseline['topic_id'], self.baseline['forum_id'])
        post_ids = [root_a, root_b, reply_a1, reply_a2]
        rows = self.query(
            "SELECT post_id, post_time FROM phpbb_posts WHERE post_id IN "
            f"({','.join(str(p) for p in post_ids)})")
        post_time = {int(r['post_id']): int(r['post_time']) for r in rows}
        c.check(post_time[root_a] < post_time[root_b] < post_time[reply_a1] < post_time[reply_a2],
                'view log fixture posts have increasing timestamps')

        def topic_mark(topic_id):
            rows = self.query(
                f"SELECT forum_id, mark_time FROM phpbb_topics_track "
                f"WHERE user_id={uid} AND topic_id={int(topic_id)}")
            return (int(rows[0]['forum_id']), int(rows[0]['mark_time'])) if rows else None

        def forum_mark(fid):
            rows = self.query(
                f"SELECT mark_time FROM phpbb_forums_track "
                f"WHERE user_id={uid} AND forum_id={int(fid)}")
            return int(rows[0]['mark_time']) if rows else None

        c.eq(topic_mark(topic_a['id']), None, 'view log starts without topic A track row')
        c.eq(topic_mark(topic_b['id']), None, 'view log starts without topic B track row')

        self.worker_call({'action': 'view_log_save', 'uid': uid, 'aids': [root_a]})
        c.eq(topic_mark(topic_a['id']), (forum_id, post_time[root_a]),
             'view_log_save inserts topic A mark_time')
        c.eq(topic_mark(topic_b['id']), None, 'view_log_save leaves untracked topic B alone')
        c.eq(forum_mark(forum_id), post_time[root_a],
             'view_log_save inserts forum 1 mark_time')
        c.eq(forum_mark(second_forum_id), None,
             'view_log_save leaves untracked forum 2 alone')
        reads = self.view_log_aids(uid)
        c.check(root_a in reads, 'view_log includes earlier root in tracked topic')
        c.check(root_b not in reads, 'view_log excludes post from untracked topic')
        c.check(reply_a1 not in reads and reply_a2 not in reads,
                'view_log excludes later posts in tracked topic')

        self.worker_call({'action': 'view_log_save', 'uid': uid, 'aids': [root_b, reply_a1]})
        c.eq(topic_mark(topic_a['id']), (forum_id, post_time[reply_a1]),
             'view_log_save advances topic A mark_time')
        c.eq(topic_mark(topic_b['id']), (second_forum_id, post_time[root_b]),
             'view_log_save inserts topic B mark_time')
        c.eq(forum_mark(forum_id), post_time[reply_a1],
             'view_log_save advances forum 1 mark_time')
        c.eq(forum_mark(second_forum_id), post_time[root_b],
             'view_log_save merges a second forum mark_time in one request')
        reads = self.view_log_aids(uid)
        c.check(root_a in reads and root_b in reads and reply_a1 in reads,
                'view_log includes posts at or before each topic mark_time')
        c.check(reply_a2 not in reads,
                'view_log excludes post later than topic mark_time')

        self.worker_call({'action': 'view_log_save', 'uid': uid, 'aids': [root_a]})
        c.eq(topic_mark(topic_a['id']), (forum_id, post_time[reply_a1]),
             'view_log_save never decreases topic mark_time')
        c.eq(forum_mark(forum_id), post_time[reply_a1],
             'view_log_save never decreases forum mark_time')

        self.worker_call({'action': 'view_log_save', 'uid': uid, 'aids': [reply_a2]})
        c.eq(topic_mark(topic_a['id']), (forum_id, post_time[reply_a2]),
             'view_log_save advances topic mark_time to latest viewed reply')
        c.eq(forum_mark(forum_id), post_time[reply_a2],
             'view_log_save advances forum mark_time to latest viewed reply')
        reads = self.view_log_aids(uid)
        c.check(reply_a2 in reads, 'view_log includes latest viewed post')

    def test_online_list_flow(self):
        c = self.checks
        uid = self.args.admin_id
        original_window = self.baseline['config_values'].get('load_online_time', '15')
        original_flag = int(self.baseline.get('user_allow_viewonline', 1))
        session_ids = {}

        def new_sid(name):
            sid = secrets.token_hex(16)
            session_ids[name] = sid
            self.baseline.setdefault('online_sessions', []).append(sid)
            return sid

        admin_old = new_sid('admin_old')
        admin_new = new_sid('admin_new')
        admin_hidden = new_sid('admin_hidden')
        admin_stale = new_sid('admin_stale')
        guest_a1 = new_sid('guest_a1')
        guest_a2 = new_sid('guest_a2')
        guest_b = new_sid('guest_b')
        guest_stale = new_sid('guest_stale')
        map_sid = new_sid('map')

        self.php_helper('set_user_allow_viewonline', uid, '1')
        self.php_helper('set_config', 'load_online_time', '1')
        self.purge_cache()
        try:
            end_base, users_base = self.worker_online_list()
            base_guest = int(end_base['guest_count'])
            c.check(all(int(u['uid']) > 0 for u in users_base),
                    'online_list emits only registered users')
            c.eq(int(end_base['user_count']), len(users_base),
                 'online_list user_count matches emitted records')

            now = int(time.time())
            used = {r['session_ip'] for r in self.query(
                "SELECT DISTINCT session_ip FROM phpbb_sessions "
                f"WHERE session_user_id = 1 AND session_time >= {now - 60}")}
            candidates = ([f'203.0.113.{i}' for i in range(200, 240)] +
                          [f'198.51.100.{i}' for i in range(200, 240)])
            guest_ips = [ip for ip in candidates if ip not in used][:3]
            c.check(len(guest_ips) == 3, 'found three unused guest fixture IPs')
            guest_a, guest_b_ip, guest_stale_ip = guest_ips

            sessions = [
                {'session_id': admin_old, 'session_user_id': uid,
                 'session_last_visit': now - 300, 'session_start': now - 300,
                 'session_time': now + 10, 'session_ip': '203.0.113.101',
                 'session_page': 'viewtopic.php?f=2&t=1', 'session_viewonline': 1,
                 'session_forum_id': 2},
                {'session_id': admin_new, 'session_user_id': uid,
                 'session_last_visit': now - 200, 'session_start': now - 150,
                 'session_time': now + 20, 'session_ip': '203.0.113.102',
                 'session_page': 'posting.php?mode=reply&f=2', 'session_viewonline': 1,
                 'session_forum_id': 2},
                {'session_id': admin_hidden, 'session_user_id': uid,
                 'session_last_visit': now - 100, 'session_start': now - 90,
                 'session_time': now + 40, 'session_ip': '203.0.113.103',
                 'session_page': 'posting.php?mode=edit&f=2', 'session_viewonline': 0,
                 'session_forum_id': 2},
                {'session_id': admin_stale, 'session_user_id': uid,
                 'session_last_visit': now - 400, 'session_start': now - 400,
                 'session_time': now - 120, 'session_ip': '203.0.113.104',
                 'session_page': 'viewforum.php?f=2', 'session_viewonline': 1,
                 'session_forum_id': 2},
                {'session_id': guest_a1, 'session_user_id': 1,
                 'session_last_visit': now, 'session_start': now - 30,
                 'session_time': now + 5, 'session_ip': guest_a,
                 'session_page': 'index.php', 'session_viewonline': 1},
                {'session_id': guest_a2, 'session_user_id': 1,
                 'session_last_visit': now, 'session_start': now - 20,
                 'session_time': now + 6, 'session_ip': guest_a,
                 'session_page': 'viewforum.php?f=2', 'session_viewonline': 1},
                {'session_id': guest_b, 'session_user_id': 1,
                 'session_last_visit': now, 'session_start': now - 10,
                 'session_time': now + 7, 'session_ip': guest_b_ip,
                 'session_page': 'viewtopic.php?f=2&t=1', 'session_viewonline': 1},
                {'session_id': guest_stale, 'session_user_id': 1,
                 'session_last_visit': now - 200, 'session_start': now - 200,
                 'session_time': now - 120, 'session_ip': guest_stale_ip,
                 'session_page': 'index.php', 'session_viewonline': 1},
            ]
            self.php_helper('online_insert', input_text=json.dumps(sessions))

            end, users = self.worker_online_list()
            c.eq(int(end['user_count']), len(users),
                 'online_list user_count includes each emitted registered row once')
            c.eq(int(end['guest_count']), base_guest + 2,
                 'guest_count adds distinct fresh guest IPs only')
            admin_rows = [u for u in users if int(u['uid']) == uid]
            c.eq(len(admin_rows), 2, 'online_list emits every visible session per uid')
            c.eq([u['session_id'] for u in admin_rows], [admin_new, admin_old],
                 'online rows are ordered by session_time descending')
            admin = admin_rows[0]
            c.eq(admin['current_action'], 'REPLY_ARTICLE',
                 'posting.php reply maps to REPLY_ARTICLE')
            c.eq(admin['ip'], '203.0.113.102', 'online row keeps session ip')
            c.eq(int(admin['login_tm']), now - 150, 'online row maps session_start to login_tm')
            c.eq(int(admin['last_tm']), now + 20, 'online row maps session_time to last_tm')
            admin_old_row = admin_rows[1]
            c.eq(admin_old_row['current_action'], 'VIEW_ARTICLE',
                 'viewtopic.php maps to VIEW_ARTICLE')
            c.eq(admin_old_row['ip'], '203.0.113.101', 'older session keeps its own ip')
            c.eq(int(admin_old_row['login_tm']), now - 300,
                 'older session maps its own session_start to login_tm')
            c.eq(int(admin_old_row['last_tm']), now + 10,
                 'older session maps its own session_time to last_tm')
            emitted_sids = {u['session_id'] for u in users}
            c.check(admin_hidden not in emitted_sids,
                    'session_viewonline=0 hides that session')
            c.check(admin_stale not in emitted_sids,
                    'load_online_time window excludes older registered sessions')
            c.check(not any(int(u['uid']) in (0, 1) for u in users),
                    'anonymous guest sessions are not emitted as registered users')

            defined_actions = {
                'ARTICLE_FAVOR', 'BBS_NET', 'CHICKEN', 'EDIT_ARTICLE', 'LOGIN',
                'MAIL_LIST', 'MENU', 'POST_ARTICLE', 'REPLY_ARTICLE', 'SEND_MAIL',
                'TOP10_MENU', 'USER_FRIEND', 'USER_LIST', 'USER_ONLINE',
                'VIEW_ARTICLE', 'VIEW_FILE', 'VIEW_MAIL', 'WWW',
            }
            c.check(all(u['current_action'] in defined_actions for u in users),
                    'every online action is a defined LBBS user_action_map name')

            self.php_helper('set_user_allow_viewonline', uid, '0')
            _end_hidden, users_hidden = self.worker_online_list()
            c.check(all(int(u['uid']) != uid for u in users_hidden),
                    'user_allow_viewonline=0 hides all sessions of that user')
            self.php_helper('set_user_allow_viewonline', uid, original_flag)

            page_map = [
                ('', 'WWW'),
                ('index.php', 'MENU'),
                ('./viewtopic.php?f=2&amp;t=1&amp;start=10', 'VIEW_ARTICLE'),
                ('viewforum.php?f=2', 'VIEW_ARTICLE'),
                ('posting.php?mode=reply&amp;f=2', 'REPLY_ARTICLE'),
                ('posting.php?mode=quote&f=2&p=1', 'REPLY_ARTICLE'),
                ('posting.php?mode=edit&f=2&p=1', 'EDIT_ARTICLE'),
                ('posting.php?mode=post&f=2', 'POST_ARTICLE'),
                ('viewonline.php', 'USER_ONLINE'),
                ('memberlist.php?mode=email&u=2', 'SEND_MAIL'),
                ('memberlist.php?mode=viewprofile&u=2', 'USER_LIST'),
                ('download/file.php?id=1', 'VIEW_FILE'),
                ('ucp.php?i=pm&mode=compose', 'SEND_MAIL'),
                ('ucp.php?i=pm&mode=reply', 'SEND_MAIL'),
                ('ucp.php?i=pm&mode=view&p=1', 'VIEW_MAIL'),
                ('ucp.php?i=pm&folder=inbox', 'MAIL_LIST'),
                ('ucp.php?i=ucp_main&mode=bookmarks', 'ARTICLE_FAVOR'),
                ('ucp.php?i=ucp_main&mode=profile', 'MENU'),
                ('ucp.php?i=ucp_zebra&mode=friends', 'USER_FRIEND'),
                ('search.php?keywords=test', 'WWW'),
                ('adm/index.php', 'WWW'),
                ('app.php/help/faq', 'WWW'),
            ]
            for page, expected in page_map:
                self.php_helper('online_insert', input_text=json.dumps([{
                    'session_id': map_sid, 'session_user_id': uid,
                    'session_last_visit': now + 400, 'session_start': now - 100,
                    'session_time': now + 500, 'session_ip': '203.0.113.150',
                    'session_page': page, 'session_viewonline': 1,
                    'session_forum_id': 2,
                }]))
                _end_map, users_map = self.worker_online_list()
                row = next((u for u in users_map if u.get('session_id') == map_sid), None)
                c.check(row is not None, f'session_page {page!r} is online')
                if row is not None:
                    c.eq(row['current_action'], expected,
                         f'session_page {page!r} maps to {expected}')
        finally:
            self.php_helper('set_user_allow_viewonline', uid, original_flag)
            self.php_helper('set_config', 'load_online_time', original_window)
            self.php_helper('online_delete', input_text=json.dumps(list(session_ids.values())))
            self.purge_cache()

    def test_user_list_flow(self):
        c = self.checks
        admin_id = self.args.admin_id
        bot = self.query(
            "SELECT user_id, user_type FROM phpbb_users "
            f"WHERE user_id > 1 AND user_id <> {admin_id} "
            "AND user_type IN (1, 2) ORDER BY user_id LIMIT 1")
        c.check(len(bot) == 1, 'found a guest/bot user fixture')
        if not bot:
            return
        bot_id = int(bot[0]['user_id'])
        snapshots = self.query(
            "SELECT user_id, user_type, user_regdate, user_lastvisit, user_posts, user_birthday "
            f"FROM phpbb_users WHERE user_id IN ({admin_id}, {bot_id}) ORDER BY user_id")
        self.baseline.setdefault('user_snapshots', []).extend(snapshots)

        def restore_snapshots():
            for snapshot in snapshots:
                payload = {k: snapshot[k] for k in (
                    'user_type', 'user_regdate', 'user_lastvisit',
                    'user_posts', 'user_birthday') if k in snapshot}
                self.php_helper('set_user_fields', snapshot['user_id'],
                                input_text=json.dumps(payload))

        def expected_users():
            return self.query(
                "SELECT user_id, username FROM phpbb_users "
                "WHERE user_type IN (0, 3) ORDER BY username_clean ASC, user_id ASC "
                "LIMIT 100000")

        try:
            end, users = self.worker_user_list()
            expected = expected_users()
            c.eq(int(end['user_count']), len(users), 'user_list user_count matches emitted records')
            c.eq(int(end['count']), len(users), 'user_list end count matches emitted records')
            c.eq([int(u['uid']) for u in users], [int(r['user_id']) for r in expected],
                 'user_list order matches username_clean, user_id')
            c.eq([u['username'] for u in users], [r['username'] for r in expected],
                 'user_list username matches phpbb_users')
            c.check(all(int(u['uid']) not in (1, bot_id) for u in users),
                    'user_list excludes guest and bot/inactive rows')

            self.php_helper('set_user_fields', admin_id, input_text=json.dumps({
                'user_regdate': 1700000000,
                'user_lastvisit': 1700000123,
                'user_posts': 42,
                'user_birthday': ' 5-11-1990',
            }))
            _end, users = self.worker_user_list()
            admin = next((u for u in users if int(u['uid']) == admin_id), None)
            c.check(admin is not None, 'user_list includes admin founder row')
            if admin is not None:
                c.eq(int(admin['signup_dt']), 1700000000,
                     'user_list signup_dt maps user_regdate')
                c.eq(int(admin['last_login_dt']), 1700000123,
                     'user_list last_login_dt maps user_lastvisit')
                c.eq(int(admin['exp']), 42, 'user_list exp maps user_posts')
                c.eq(int(admin['birthday']), calendar.timegm((1990, 11, 5, 0, 0, 0)),
                     'user_list birthday maps DD-MM-YYYY to UTC midnight')

            birthday_cases = [
                ('29- 2-   0', calendar.timegm((2000, 2, 29, 0, 0, 0)),
                 'birthday year 0 validates as leap year 2000'),
                ('29- 2-   1', 0, 'invalid leap-day birthday maps to 0'),
                ('31- 2-1990', 0, 'invalid day birthday maps to 0'),
                ('not-a-date', 0, 'malformed birthday maps to 0'),
                ('', 0, 'empty birthday maps to 0'),
            ]
            for value, expected_birthday, message in birthday_cases:
                self.php_helper('set_user_fields', admin_id, input_text=json.dumps({
                    'user_birthday': value,
                }))
                _end, users = self.worker_user_list()
                admin = next((u for u in users if int(u['uid']) == admin_id), None)
                c.check(admin is not None, f'user_list includes admin for birthday {value!r}')
                if admin is not None:
                    c.eq(int(admin['birthday']), expected_birthday, message)

            for user_type in (1, 2):
                self.php_helper('set_user_fields', bot_id, input_text=json.dumps({
                    'user_type': user_type,
                }))
                _end, users = self.worker_user_list()
                c.check(all(int(u['uid']) != bot_id for u in users),
                        f'user_list excludes user_type={user_type}')

            self.php_helper('set_user_fields', bot_id, input_text=json.dumps({
                'user_type': 0,
                'user_regdate': 1700001000,
                'user_lastvisit': 1700001100,
                'user_posts': 7,
                'user_birthday': ' 1- 1-2000',
            }))
            end, users = self.worker_user_list()
            expected = expected_users()
            uids = [int(u['uid']) for u in users]
            c.check(bot_id in uids, 'user_list includes promoted user_type=0 row')
            c.eq(uids, [int(r['user_id']) for r in expected],
                 'user_list ordering includes promoted row')
            c.eq(int(end['user_count']), len(users),
                 'user_list user_count includes promoted row')
            bot_row = next((u for u in users if int(u['uid']) == bot_id), None)
            if bot_row is not None:
                c.eq(int(bot_row['signup_dt']), 1700001000,
                     'promoted user signup_dt maps user_regdate')
                c.eq(int(bot_row['last_login_dt']), 1700001100,
                     'promoted user last_login_dt maps user_lastvisit')
                c.eq(int(bot_row['exp']), 7, 'promoted user exp maps user_posts')
                c.eq(int(bot_row['birthday']), calendar.timegm((2000, 1, 1, 0, 0, 0)),
                     'promoted user birthday maps DD-MM-YYYY')
        finally:
            restore_snapshots()

    def test_signature_notify_mapping(self, forum_id):
        c = self.checks
        end, _ = self.worker_call({
            'action': 'post', 'uid': self.args.admin_id, 'forum_id': forum_id,
            'subject': 'MCP Signature Notify', 'message': 'sig notify root',
            'client_ip': '127.0.0.1', 'sign_id': 2, 'reply_note': 1})
        topic_id = int(end['topic_id'])
        root_id = int(end['post_id'])
        c.eq(self.post_enable_sig(root_id), 1, 'sign_id>0 maps to enable_sig=1')
        c.eq(self.topic_watch_count(topic_id, self.args.admin_id), 1,
             'new topic reply_note=1 creates topics_watch row')
        end, _ = self.worker_call({'action': 'fetch', 'post_id': root_id})
        c.eq(int(end.get('reply_note', -1)), 1, 'fetch reports watched root reply_note=1')

        end, _ = self.worker_call({
            'action': 'reply', 'uid': self.args.admin_id, 'topic_id': topic_id,
            'subject': '', 'message': 'sig notify reply 1',
            'client_ip': '127.0.0.1', 'sign_id': 0, 'reply_note': 0})
        reply_id = int(end['post_id'])
        c.eq(self.post_enable_sig(reply_id), 0, 'sign_id=0 maps to enable_sig=0')
        c.eq(self.topic_watch_count(topic_id, self.args.admin_id), 0,
             'reply with reply_note=0 removes topics_watch row')
        end, _ = self.worker_call({'action': 'fetch', 'post_id': root_id})
        c.eq(int(end.get('reply_note', -1)), 0, 'fetch reports unwatched root reply_note=0')

        end, _ = self.worker_call({
            'action': 'edit', 'uid': self.args.admin_id, 'post_id': root_id,
            'subject': 'MCP Signature Notify', 'message': 'sig notify root edited',
            'client_ip': '127.0.0.1', 'reply_note': 1})
        c.eq(self.post_enable_sig(root_id), 1, 'edit preserves existing enable_sig')
        topics = self.query(
            f"SELECT topic_first_poster_name FROM phpbb_topics WHERE topic_id={topic_id}")
        c.eq(str(topics[0]['topic_first_poster_name']), self.args.admin_username,
             'edit preserves topic_first_poster_name')
        c.eq(self.topic_watch_count(topic_id, self.args.admin_id), 1,
             'edit with reply_note=1 restores topics_watch row')
        end, _ = self.worker_call({'action': 'fetch', 'post_id': root_id})
        c.eq(int(end.get('reply_note', -1)), 1, 'fetch reports reply_note=1 after edit')

        end, _ = self.worker_call({
            'action': 'edit', 'uid': self.args.admin_id, 'post_id': root_id,
            'subject': 'MCP Signature Notify', 'message': 'sig notify root edited again',
            'client_ip': '127.0.0.1', 'reply_note': 0})
        c.eq(self.topic_watch_count(topic_id, self.args.admin_id), 0,
             'edit with reply_note=0 removes topics_watch row')
        end, _ = self.worker_call({'action': 'fetch', 'post_id': root_id})
        c.eq(int(end.get('reply_note', -1)), 0, 'fetch reports reply_note=0 after edit')

        end, _ = self.worker_call({
            'action': 'reply', 'uid': self.args.admin_id, 'topic_id': topic_id,
            'subject': '', 'message': 'sig notify reply 2',
            'client_ip': '127.0.0.1', 'sign_id': 1, 'reply_note': 1})
        reply2_id = int(end['post_id'])
        c.eq(self.post_enable_sig(reply2_id), 1, 'reply sign_id>0 maps to enable_sig=1')
        c.eq(self.topic_watch_count(topic_id, self.args.admin_id), 1,
             'reply with reply_note=1 creates topics_watch row')
        end, _ = self.worker_call({'action': 'fetch', 'post_id': reply2_id})
        c.eq(int(end.get('reply_note', -1)), 1, 'fetch reports watched reply reply_note=1')

    def test_attachment_flow(self, forum_id):
        c = self.checks
        subject = 'MCP Web Attachment Topic'
        message = 'web attachment body'
        filename = 'lbbs attach.png'
        content = bytes.fromhex(
            '89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c489'
            '0000000d4944415478da6364f8cff01f00040101ffef0e42ec0000000049454e44ae426082')
        c.eq(len(content), 70, 'attachment fixture size')

        self.web_post_with_attachment(forum_id, subject, message, filename, content)
        topics = self.query(
            f"SELECT topic_id, topic_first_post_id, topic_attachment FROM phpbb_topics "
            f"WHERE forum_id={int(forum_id)} AND topic_title='{subject}'")
        c.eq(len(topics), 1, 'posting.php upload creates one new topic')
        topic_id = int(topics[0]['topic_id'])
        post_id = int(topics[0]['topic_first_post_id'])
        c.eq(int(topics[0]['topic_attachment']), 1, 'uploaded topic has topic_attachment=1')
        post = self.query(
            f"SELECT post_attachment FROM phpbb_posts WHERE post_id={post_id}")
        c.eq(int(post[0]['post_attachment']), 1, 'uploaded post has post_attachment=1')

        att = self.query(
            f"SELECT attach_id, post_msg_id, topic_id, in_message, is_orphan, "
            f"physical_filename, real_filename, filesize FROM phpbb_attachments "
            f"WHERE post_msg_id={post_id}")
        c.eq(len(att), 1, 'uploaded post has one attachment row')
        att_id = int(att[0]['attach_id'])
        c.eq(int(att[0]['in_message']), 0, 'uploaded attachment is not a message attachment')
        c.eq(int(att[0]['is_orphan']), 0, 'uploaded attachment is linked to the post')
        c.eq(int(att[0]['topic_id']), topic_id, 'uploaded attachment has topic_id')
        real_filename = str(att[0]['real_filename']).replace('\\', '/').split('/')[-1]
        filesize = int(att[0]['filesize'])
        upload_path = self.query(
            "SELECT config_value FROM phpbb_config WHERE config_name='upload_path'")[0]['config_value']
        physical_name = str(att[0]['physical_filename'])
        physical_path = os.path.join(self.phpbb_root, upload_path, physical_name)
        c.check(os.path.isfile(physical_path), 'uploaded physical attachment file exists')

        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=post_id, thread_id=topic_id,
                                 attachment_count=1, attach_1_id=att_id,
                                 attach_1_filename=real_filename, attach_1_size=filesize),
                'upload change emits attachment metadata')

        end, _ = self.worker_call({
            'action': 'edit', 'uid': self.args.admin_id, 'post_id': post_id,
            'subject': subject, 'message': message + ' worker edited',
            'client_ip': '127.0.0.1'})
        c.eq(int(end['post_id']), post_id, 'worker edit returns post_id')
        post = self.query(f"SELECT post_attachment FROM phpbb_posts WHERE post_id={post_id}")
        c.eq(int(post[0]['post_attachment']), 1, 'worker edit preserves post_attachment=1')
        att = self.query(f"SELECT attach_id FROM phpbb_attachments WHERE post_msg_id={post_id}")
        c.eq([int(r['attach_id']) for r in att], [att_id], 'worker edit preserves attachment row')
        c.check(os.path.isfile(physical_path), 'worker edit keeps physical attachment file')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=post_id, thread_id=topic_id,
                                 attachment_count=1, attach_1_id=att_id,
                                 attach_1_filename=real_filename, attach_1_size=filesize),
                'worker edit change still emits existing attachment metadata')

        self.web_remove_attachment(forum_id, post_id)
        att = self.query(f"SELECT attach_id FROM phpbb_attachments WHERE post_msg_id={post_id}")
        c.eq(len(att), 0, 'delete_file removes attachment row')
        post = self.query(f"SELECT post_attachment FROM phpbb_posts WHERE post_id={post_id}")
        c.eq(int(post[0]['post_attachment']), 0, 'delete_file resync clears post_attachment')
        topic = self.query(f"SELECT topic_attachment FROM phpbb_topics WHERE topic_id={topic_id}")
        c.eq(int(topic[0]['topic_attachment']), 0, 'delete_file resync clears topic_attachment')
        c.check(not os.path.exists(physical_path), 'delete_file removes physical attachment file')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=post_id, thread_id=topic_id,
                                 attachment_count=0),
                'attachment delete change emits attachment_count=0')
        c.check(all(a.get('attach_1_id') is None for a in arts
                    if a.get('article_id') == post_id and a.get('entity') == 'post'),
                'attachment delete change omits removed attachment fields')

    @staticmethod
    def has_article(articles, **conds):
        for a in articles:
            if all(a.get(k) == v for k, v in conds.items()):
                return True
        return False

    def run(self):
        self.admin_password = secrets.token_urlsafe(18)
        self.php_helper('set_password', self.args.admin_id, self.password_backup,
                        input_text=self.admin_password)

        self.baseline = self.query(
            "SELECT (SELECT COALESCE(MAX(post_id),0) FROM phpbb_posts) AS post_id, "
            "(SELECT COALESCE(MAX(topic_id),0) FROM phpbb_topics) AS topic_id, "
            "(SELECT COALESCE(MAX(forum_id),0) FROM phpbb_forums) AS forum_id, "
            "(SELECT COALESCE(MAX(change_id),0) FROM phpbb_lbbs_change_log) AS change_id, "
            "(SELECT COALESCE(MAX(attach_id),0) FROM phpbb_attachments) AS attach_id"
        )[0]
        self.baseline = {k: int(v) for k, v in self.baseline.items()}

        self.baseline['baseline_forum_id'] = self.args.forum_id
        forum_stats = self.query(
            "SELECT forum_posts_approved, forum_posts_unapproved, forum_posts_softdeleted, "
            "forum_topics_approved, forum_topics_unapproved, forum_topics_softdeleted, "
            "forum_last_post_id, forum_last_poster_id, forum_last_post_subject, "
            "forum_last_post_time, forum_last_poster_name, forum_last_poster_colour "
            f"FROM phpbb_forums WHERE forum_id={self.args.forum_id}")
        if forum_stats:
            self.baseline['forum_stats'] = forum_stats[0]
        self.baseline['config_values'] = {
            r['config_name']: r['config_value'] for r in self.query(
                "SELECT config_name, config_value FROM phpbb_config "
                "WHERE config_name IN ('num_posts', 'num_topics', 'num_files', "
                "'upload_dir_size', 'load_online_time')")
        }
        user_posts = self.query(
            f"SELECT user_posts, user_allow_viewonline, user_permissions FROM phpbb_users "
            f"WHERE user_id={self.args.admin_id}")
        if user_posts:
            self.baseline['user_id'] = self.args.admin_id
            self.baseline['user_posts'] = int(user_posts[0]['user_posts'])
            self.baseline['user_allow_viewonline'] = int(user_posts[0]['user_allow_viewonline'])
            self.baseline['user_permissions'] = user_posts[0]['user_permissions']
        self.baseline['zebra_owner_id'] = self.args.admin_id
        self.baseline['zebra_rows'] = [
            {'zebra_id': int(r['zebra_id']), 'friend': int(r['friend']), 'foe': int(r['foe'])}
            for r in self.query(
                f"SELECT zebra_id, friend, foe FROM phpbb_zebra "
                f"WHERE user_id={self.args.admin_id} ORDER BY zebra_id")
        ]
        self.baseline['online_sessions'] = []

        self.temp_forum_id = int(json.loads(
            self.php_helper('create_forum', 'MCP Test Forum', self.args.forum_id))['forum_id'])
        self.purge_cache()

        self.start_server()
        self.login()
        end, _ = self.worker_call({
            'action': 'auth', 'username': self.args.admin_username,
            'password': self.admin_password, 'client_ip': '127.0.0.1'})
        self.checks.eq(int(end.get('is_admin', 0)), 1, 'auth reports admin for phpBB administrator')

        # Fixtures are created through the worker (phpBB submit_post) as admin.
        lock_topic = self.make_topic('MCP Lock Sticky', 1, self.args.forum_id)
        move_topic = self.make_topic('MCP Move Topic', 1, self.args.forum_id)
        split_topic = self.make_topic('MCP Split Topic', 3, self.args.forum_id)
        merge_src = self.make_topic('MCP Merge Source', 1, self.args.forum_id)
        merge_dst = self.make_topic('MCP Merge Destination', 1, self.args.forum_id)
        fork_topic = self.make_topic('MCP Fork Topic', 1, self.args.forum_id)
        delete_topic = self.make_topic('MCP Delete Restore', 1, self.args.forum_id)
        post_topic = self.make_topic('MCP Post Delete Restore', 2, self.args.forum_id)
        post_lock_topic = self.make_topic('MCP Post Lock', 1, self.args.forum_id)
        split_beyond_topic = self.make_topic('MCP Split Beyond', 3, self.args.forum_id)
        batch_topic = self.make_topic('MCP Batch Posts', 3, self.args.forum_id)
        backend_topic = self.make_topic('MCP Backend Client', 0, self.args.forum_id)
        self.test_signature_notify_mapping(self.args.forum_id)
        self.test_view_log_flow(self.temp_forum_id)
        self.test_favorite_flow(self.temp_forum_id)
        self.test_friend_flow()
        self.test_online_list_flow()
        self.test_user_list_flow()
        c = self.checks
        c.eq(self.post_enable_sig(backend_topic['posts'][0]), 0,
             'omitted sign_id maps to enable_sig=0')
        self.run_backend_test(backend_topic['id'])
        self.cursor = self.worker_cursor()
        self.start_bbsd()

        # 0. Real web posting.php: new topic and edit through HTTP forms.
        web_subject = 'MCP Web Post Topic'
        web_message = 'web post body'
        self.web_submit_posting('posting.php?mode=post&f=' + str(self.args.forum_id),
                                web_message, web_subject)
        web_topics = self.query(
            f"SELECT topic_id, topic_first_post_id FROM phpbb_topics "
            f"WHERE forum_id={self.args.forum_id} AND topic_title='{web_subject}'")
        c.check(len(web_topics) == 1, 'posting.php creates one new topic')
        web_topic_id = int(web_topics[0]['topic_id'])
        web_post_id = int(web_topics[0]['topic_first_post_id'])
        c.check('web post body' in self.query(
            f"SELECT post_text FROM phpbb_posts WHERE post_id={web_post_id}")[0]['post_text'],
            'posting.php stores web message')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=web_post_id, thread_id=web_topic_id,
                                 entity='post', action='upsert'),
                'posting.php fires submit_post change')

        web_message2 = 'web post body edited'
        self.web_submit_posting(
            f'posting.php?mode=edit&f={self.args.forum_id}&p={web_post_id}',
            web_message2)
        c.check('web post body edited' in self.query(
            f"SELECT post_text FROM phpbb_posts WHERE post_id={web_post_id}")[0]['post_text'],
            'posting.php edit updates web message')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=web_post_id, thread_id=web_topic_id,
                                 entity='post', action='upsert'),
                'posting.php edit fires submit_post change')

        # 0b. Real web attachment upload, worker edit preservation, and delete hook.
        self.test_attachment_flow(self.args.forum_id)

        # 1. lock / unlock through quickmod.
        self.quickmod(self.args.forum_id, [lock_topic['id']], 'lock')
        c.eq(self.topic_row(lock_topic['id'])['topic_status'], 1, 'lock sets topic_status=1')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, thread_id=lock_topic['id'], action='lock',
                                 entity='topic', lock=1), 'lock change expands topic with lock=1')

        self.quickmod(self.args.forum_id, [lock_topic['id']], 'unlock')
        c.eq(self.topic_row(lock_topic['id'])['topic_status'], 0, 'unlock sets topic_status=0')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, thread_id=lock_topic['id'], action='unlock',
                                 entity='topic', lock=0), 'unlock change expands topic with lock=0')

        # 2. sticky / normal through quickmod.
        self.quickmod(self.args.forum_id, [lock_topic['id']], 'make_sticky')
        c.eq(self.topic_row(lock_topic['id'])['topic_type'], 1, 'make_sticky sets topic_type=1')
        arts, _ = self.drain_changes()
        root_id = lock_topic['posts'][0]
        c.check(self.has_article(arts, article_id=root_id, entity='topic', ontop=1),
                'sticky root has ontop=1')
        c.check(all(a.get('ontop') == 0 for a in arts
                    if a.get('thread_id') == lock_topic['id'] and a.get('article_id') != root_id),
                'sticky replies have ontop=0')

        self.quickmod(self.args.forum_id, [lock_topic['id']], 'make_normal')
        c.eq(self.topic_row(lock_topic['id'])['topic_type'], 0, 'make_normal sets topic_type=0')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=root_id, entity='topic', ontop=0),
                'normal root has ontop=0')

        # 3. move topic to temporary forum.
        self.quickmod(self.args.forum_id, [move_topic['id']], 'move',
                      overrides={'to_forum_id': self.temp_forum_id})
        c.eq(self.topic_row(move_topic['id'])['forum_id'], self.temp_forum_id,
             'MCP move changes topic forum_id')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, thread_id=move_topic['id'], board_id=self.temp_forum_id,
                                 action='move', entity='topic'),
                'move change expands topic in destination board')

        # 4. split last reply of a topic into a new topic in the temporary forum.
        moved_reply_id = split_topic['posts'][-1]
        self.topic_quickmod(self.args.forum_id, split_topic['id'], [moved_reply_id], 'split_all',
                            overrides={'subject': 'MCP Split Child', 'to_forum_id': self.temp_forum_id})
        moved_post = self.post_row(moved_reply_id)
        c.check(moved_post['topic_id'] != split_topic['id'], 'split moves selected post to a new topic')
        c.eq(moved_post['forum_id'], self.temp_forum_id, 'split moves post to target forum')
        new_topic = self.topic_row(moved_post['topic_id'])
        c.eq(new_topic['topic_first_post_id'], moved_reply_id, 'split child topic root is moved post')
        c.eq(new_topic['forum_id'], self.temp_forum_id, 'split child topic forum_id')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, thread_id=split_topic['id'], action='reroot',
                                 entity='topic'), 'split source topic emits reroot')
        c.check(self.has_article(arts, thread_id=new_topic['topic_id'], article_id=moved_reply_id,
                                 entity='topic'), 'split destination topic emits moved root')

        # 5. merge (move) a reply into an existing topic through topic_view.
        moved_merge_post_id = merge_src['posts'][1]
        self.topic_quickmod(self.args.forum_id, merge_src['id'], [moved_merge_post_id],
                            'merge_posts', overrides={'to_topic_id': merge_dst['id']})
        c.eq(self.post_row(moved_merge_post_id)['topic_id'], merge_dst['id'],
             'merge_posts reparents reply to target topic')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=moved_merge_post_id, thread_id=merge_dst['id'],
                                 action='merge', entity='topic'),
                'merge_posts event expands target with moved reply')

        # 6. merge the remaining source topic into destination topic via MCP merge_topics.
        self.merge_topics(self.args.forum_id, merge_src['id'], merge_dst['id'])
        c.eq(self.post_row(merge_src['posts'][0])['topic_id'], merge_dst['id'],
             'merge_topics moves source root into destination')
        src_topics = self.query(f"SELECT topic_id FROM phpbb_topics WHERE topic_id={merge_src['id']}")
        c.eq(len(src_topics), 0, 'merge_topics removes empty source topic')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, thread_id=merge_dst['id'], entity='topic', action='merge'),
                'merge_topics emits destination merge expansion')

        # 7. fork a topic into the temporary forum via MCP fork.
        c_before = self.topic_row(merge_dst['id'])
        fork_posts_before = self.query(
            f"SELECT post_id FROM phpbb_posts WHERE topic_id={c_before['topic_id']}")
        self.quickmod(self.args.forum_id, [merge_dst['id']], 'fork',
                      overrides={'to_forum_id': self.temp_forum_id})
        forked = self.query(
            f"SELECT topic_id, topic_first_post_id FROM phpbb_topics "
            f"WHERE forum_id={self.temp_forum_id} AND topic_title='MCP Merge Destination'")
        c.check(len(forked) >= 1, 'fork creates copied topic in destination forum')
        fork_topic_id = int(forked[0]['topic_id'])
        fork_posts = self.query(
            f"SELECT post_id FROM phpbb_posts WHERE topic_id={fork_topic_id}")
        c.eq(len(fork_posts), len(fork_posts_before), 'fork copies all posts')
        arts, _ = self.drain_changes()
        c.check(any(a.get('thread_id') == fork_topic_id and a.get('board_id') == self.temp_forum_id
                    for a in arts), 'fork emits topic records in destination forum')

        # 8. soft delete and restore topic through quickmod.
        self.quickmod(self.args.forum_id, [delete_topic['id']], 'delete_topic')
        c.eq(self.topic_row(delete_topic['id'])['topic_visibility'], 2,
             'delete_topic soft deletes topic')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, thread_id=delete_topic['id'], visible=0, entity='topic'),
                'delete topic emits invisible articles')

        self.quickmod(self.args.forum_id, [delete_topic['id']], 'restore_topic')
        c.eq(self.topic_row(delete_topic['id'])['topic_visibility'], 1,
             'restore_topic restores topic visibility')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, thread_id=delete_topic['id'], visible=1, entity='topic'),
                'restore topic emits visible articles')

        # 9. lock_post / unlock_post on an individual reply.
        lock_post_id = post_lock_topic['posts'][1]
        self.topic_quickmod(self.args.forum_id, post_lock_topic['id'], [lock_post_id], 'lock_post')
        c.eq(int(self.query(f"SELECT post_edit_locked FROM phpbb_posts WHERE post_id={lock_post_id}")[0]['post_edit_locked']),
             1, 'lock_post sets post_edit_locked=1')
        self.topic_quickmod(self.args.forum_id, post_lock_topic['id'], [lock_post_id], 'unlock_post')
        c.eq(int(self.query(f"SELECT post_edit_locked FROM phpbb_posts WHERE post_id={lock_post_id}")[0]['post_edit_locked']),
             0, 'unlock_post sets post_edit_locked=0')

        # 10. split_beyond moves selected reply and all later posts into a new topic.
        sb_posts = split_beyond_topic['posts']
        self.topic_quickmod(self.args.forum_id, split_beyond_topic['id'], [sb_posts[2]], 'split_beyond',
                            overrides={'subject': 'MCP Split Beyond Child',
                                       'to_forum_id': self.temp_forum_id})
        src_rows = self.query(
            f"SELECT post_id FROM phpbb_posts WHERE topic_id={split_beyond_topic['id']} ORDER BY post_id")
        c.eq([int(r['post_id']) for r in src_rows], sb_posts[:2],
             'split_beyond leaves earlier posts in source topic')
        moved_post = self.post_row(sb_posts[2])
        c.check(moved_post['topic_id'] != split_beyond_topic['id'],
                'split_beyond moves selected post to a new topic')
        sb_new_topic = self.topic_row(moved_post['topic_id'])
        c.eq(sb_new_topic['topic_first_post_id'], sb_posts[2], 'split_beyond child topic root')
        c.eq(sb_new_topic['forum_id'], self.temp_forum_id, 'split_beyond child topic forum')
        moved_rows = self.query(
            f"SELECT post_id FROM phpbb_posts WHERE topic_id={sb_new_topic['topic_id']} ORDER BY post_id")
        c.eq([int(r['post_id']) for r in moved_rows], sb_posts[2:],
             'split_beyond moves the suffix of the topic')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, thread_id=split_beyond_topic['id'], action='reroot',
                                 entity='topic'), 'split_beyond source emits reroot')
        c.check(self.has_article(arts, article_id=sb_posts[2], thread_id=sb_new_topic['topic_id'],
                                 entity='topic'), 'split_beyond destination emits new root')

        # 11. lock_post/unlock_post and batch delete/restore of multiple replies.
        batch_replies = batch_topic['posts'][1:3]
        self.topic_quickmod(self.args.forum_id, batch_topic['id'], batch_replies, 'delete_post')
        for pid in batch_replies:
            c.eq(self.post_row(pid)['post_visibility'], 2, f'batch delete hides reply {pid}')
        arts, _ = self.drain_changes()
        for pid in batch_replies:
            c.check(self.has_article(arts, article_id=pid, visible=0),
                    f'batch delete emits invisible reply {pid}')
        self.topic_quickmod(self.args.forum_id, batch_topic['id'], batch_replies, 'restore')
        for pid in batch_replies:
            c.eq(self.post_row(pid)['post_visibility'], 1, f'batch restore shows reply {pid}')
        arts, _ = self.drain_changes()
        for pid in batch_replies:
            c.check(self.has_article(arts, article_id=pid, visible=1),
                    f'batch restore emits visible reply {pid}')

        # 12. Soft delete and restore a non-first reply (single post visibility).
        reply_post_id = post_topic['posts'][1]
        self.topic_quickmod(self.args.forum_id, post_topic['id'], [reply_post_id], 'delete_post')
        c.eq(self.post_row(reply_post_id)['post_visibility'], 2, 'delete_post soft deletes reply')
        c.eq(self.topic_row(post_topic['id'])['topic_first_post_id'], post_topic['posts'][0],
             'deleting a reply keeps topic first post')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=reply_post_id, visible=0),
                'delete_post emits invisible reply article')

        self.topic_quickmod(self.args.forum_id, post_topic['id'], [reply_post_id], 'restore')
        c.eq(self.post_row(reply_post_id)['post_visibility'], 1, 'restore post restores reply visibility')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=reply_post_id, visible=1),
                'restore post emits visible reply article')

        # 10. Soft delete and restore the first post: MCP promotes the first approved
        # reply while deleted, then syncs topic_first_post_id back to the restored root.
        root_post_id = post_topic['posts'][0]
        first_reply_id = post_topic['posts'][1]
        self.topic_quickmod(self.args.forum_id, post_topic['id'], [root_post_id], 'delete_post')
        c.eq(self.post_row(root_post_id)['post_visibility'], 2, 'delete_post soft deletes root')
        c.eq(self.topic_row(post_topic['id'])['topic_first_post_id'], first_reply_id,
             'deleting root promotes the next approved post')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=root_post_id, visible=0, entity='topic'),
                'first-post delete emits invisible old root')
        c.check(any(a.get('thread_id') == post_topic['id'] and a.get('entity') == 'topic'
                    and a.get('action') == 'reroot' for a in arts),
                'first-post delete emits topic reroot')

        # Let the loader consume the deleted state before restoring, otherwise
        # its periodic poll only sees the final restored DB state.
        if self.bbsd_proc is not None:
            self.wait_bbsd_log([f'phpBB topic reroot: new_root={first_reply_id}'])

        self.topic_quickmod(self.args.forum_id, post_topic['id'], [root_post_id], 'restore')
        c.eq(self.post_row(root_post_id)['post_visibility'], 1, 'restore post restores root visibility')
        c.eq(self.topic_row(post_topic['id'])['topic_first_post_id'], root_post_id,
             'restoring older root syncs topic_first_post_id back to it')
        arts, _ = self.drain_changes()
        c.check(self.has_article(arts, article_id=root_post_id, thread_id=post_topic['id'],
                                 entity='topic', visible=1),
                'first-post restore emits visible restored root')
        c.check(self.has_article(arts, article_id=first_reply_id, thread_id=post_topic['id'],
                                 parent_post_id=root_post_id, visible=1),
                'first-post restore re-parents replies to restored root')

        if self.bbsd_proc is not None:
            log = self.wait_bbsd_log([
                f'phpBB topic reroot: new_root={first_reply_id}',
                f'phpBB topic merge: aid={first_reply_id} into root={root_post_id}',
            ])
            section_count = int(self.query(
                "SELECT COUNT(*) AS cnt FROM phpbb_forums WHERE forum_type = 1")[0]['cnt'])
            c.check(f'Loaded {section_count} phpBB forum section(s)' in log,
                    'bbsd loaded all phpBB forum sections')
            err = ''
            if self.bbsd_error_log_path and os.path.exists(self.bbsd_error_log_path):
                with open(self.bbsd_error_log_path, encoding='utf-8', errors='replace') as f:
                    err = f.read()
            c.check('[ERROR]' not in err, 'bbsd loader produced no errors')

        print(f'OK: {c.count} checks passed', flush=True)

    def cleanup(self):
        errors = []
        try:
            if self.session is not None:
                try:
                    self.session.close()
                except Exception:
                    pass
            self.stop_bbsd()
            self.stop_server()
        except Exception as exc:
            errors.append(f'stop server: {exc}')
        try:
            if self.password_backup and os.path.exists(self.password_backup):
                self.php_helper('restore_password', self.args.admin_id, self.password_backup)
        except Exception as exc:
            errors.append(f'restore password: {exc}')
        try:
            if self.baseline is not None:
                self.php_helper('cleanup', input_text=json.dumps(self.baseline))
                self.purge_cache()
        except Exception as exc:
            errors.append(f'DB cleanup: {exc}')
        if not os.environ.get('KEEP_TMP'):
            try:
                shutil.rmtree(self.tmpdir, ignore_errors=True)
            except Exception:
                pass
        else:
            print('KEEP_TMP:', self.tmpdir, file=sys.stderr, flush=True)
        if errors:
            print('CLEANUP WARNINGS: ' + '; '.join(errors), file=sys.stderr, flush=True)


def main():
    parser = argparse.ArgumentParser(description='Real phpBB MCP regression test for LBBS connector')
    parser.add_argument('--phpbb-root', default=os.environ.get(
        'LBBS_PHPBB_ROOT', os.path.abspath(os.path.join(REPO, '..', 'phpBB3'))))
    parser.add_argument('--worker', default=os.path.join(REPO, 'bin', 'lbbs-worker.php'))
    parser.add_argument('--admin-id', type=int, default=2)
    parser.add_argument('--admin-username', default='admin')
    parser.add_argument('--forum-id', type=int, default=2)
    parser.add_argument('--url', default=None, help='Use an already running phpBB web URL')
    parser.add_argument('--lbbs-root', default=os.environ.get(
        'LBBS_ROOT', os.path.abspath(os.path.join(REPO, '..', 'lbbs'))))
    parser.add_argument('--bbsd', default=None, help='bbsd binary (default <lbbs-root>/src/bbsd)')
    parser.add_argument('--skip-bbsd', action='store_true', help='Skip the LBBS loader runtime checks')
    parser.add_argument('--skip-backend-test', action='store_true',
                        help='Skip the C test_backend_phpbb integration binary')
    args = parser.parse_args()

    test = PhpBBTest(args)
    try:
        test.run()
        return 0
    except TestFailure as exc:
        print(f'FAILED: {exc}', file=sys.stderr, flush=True)
        return 1
    except Exception as exc:
        print(f'ERROR: {exc}', file=sys.stderr, flush=True)
        return 2
    finally:
        test.cleanup()


if __name__ == '__main__':
    sys.exit(main())
