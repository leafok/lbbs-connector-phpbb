# LBBS connector for phpBB

Chinese version: [README.zh_CN.md](README.zh_CN.md)

POC connector that lets an LBBS daemon use an existing phpBB 3.3.x board as its
backend. The phpBB database stays the single source of truth.

## Components

- `ext/lbbs/connector/`: phpBB extension (GPL-2.0-only)
  - adds the `phpbb_lbbs_change_log` table;
  - listens to post/topic events (`submit_post_end`, `delete_post*`,
    `set_*_visibility_after`, `move_*_after`) and attachment deletion
    (`delete_attachments_from_database_after`) and records mutations;
  - adds an ACP module under **Board configuration → LBBS menu** that runs the
    external menu generator;
  - registers the `cron.task.lbbs.prune_change_log` phpBB cron task that prunes
    old `phpbb_lbbs_change_log` rows.
- `bin/lbbs-worker.php`: persistent CLI worker (GPL-2.0-only)
  - bootstraps phpBB from `LBBS_PHPBB_ROOT`;
  - reads newline-delimited JSON requests on stdin, writes flat JSON lines on
    stdout, and exits when stdin reaches EOF;
  - resets phpBB's global user/auth request context and rolls back any open DB
    transaction between requests;
  - executes writes with phpBB's own functions (`submit_post`, etc.) under an
    explicit user context, so counters, search, notifications and caches stay
    consistent.

## Install (POC)

```bash
# make the extension visible to phpBB (or copy it into ext/lbbs/connector)
ln -s "$PWD/lbbs-connector-phpbb/ext/lbbs/connector" /path/to/phpBB3/ext/lbbs/connector
cd /path/to/phpBB3
php bin/phpbbcli.php extension:enable lbbs/connector
php bin/phpbbcli.php cache:purge
```

The worker defaults to the sibling `../phpBB3` directory; override with:

```bash
export LBBS_PHPBB_ROOT=/path/to/phpBB3
```

Environment variables:

- `LBBS_PHPBB_ROOT`: absolute path to the phpBB3 installation that contains
  `config.php`. The worker bootstraps phpBB from this directory and reads the
  database settings from its `config.php`. When `bbsd` launches the worker,
  LBBS sets this variable from the `phpbb_root` setting in `bbsd.conf`, so a
  shell export is only needed for manual worker runs, the menu generator and
  integration tests.
- `LBBS_PHPBB_WORKER`: optional path to `bin/lbbs-worker.php` used by
  `gen_section_menu_phpbb.php` (and the real-phpBB C integration test). When
  unset, the generator looks for `../lbbs-connector-phpbb/bin/lbbs-worker.php`
  next to the LBBS directory. `bbsd` uses `phpbb_worker` in `bbsd.conf`
  instead.

### Rebuilding the LBBS menu from the ACP

After enabling the extension, open **Board configuration → LBBS menu**, set the
paths to `gen_section_menu_phpbb.php`, optionally `bin/lbbs-worker.php`, and the
PHP CLI executable, then click **Rebuild LBBS menu**. The generator runs as the
web server user with `LBBS_PHPBB_ROOT` set to this phpBB installation, so that
user must be able to read the generator/worker and write the LBBS
`var/menu_merged.conf`, `var/bbs_top.txt` and `var/bbs_top_menu.conf` files (the
last two are empty TOP10 placeholders required by `bbsd` in phpBB mode).
Substitute your web server user if it is not `www-data`; on Debian/Ubuntu
`setfacl` is provided by the `acl` package, and the write permission can be
granted with ACLs:

```bash
sudo setfacl -m u:www-data:rw- /path/to/lbbs/var/menu_merged.conf \
    /path/to/lbbs/var/bbs_top.txt /path/to/lbbs/var/bbs_top_menu.conf
# if any of these files do not exist yet, or the web user must create them:
sudo setfacl -m u:www-data:rwx /path/to/lbbs/var
```

A running `bbsd` reloads the menu on `SIGHUP`.

### Change log cleanup

The extension registers a phpBB cron task, `cron.task.lbbs.prune_change_log`,
which runs at most once per hour and deletes `phpbb_lbbs_change_log` rows whose
`change_time` is older than `lbbs_change_log_retention` seconds (default
`86400`, i.e. one day). Change the retention period with the phpBB config key
`lbbs_change_log_retention` (for example
`php bin/phpbbcli.php config:set lbbs_change_log_retention 3600`). phpBB's web
cron triggers the task on normal page requests; boards with little traffic can
run `php bin/phpbbcli.php cron:run` (or `cron.php`) periodically instead. The
retention window must exceed the longest period a running bbsd can go without
successfully polling changes.

## Worker protocol

Request (stdin): one JSON object per line, e.g.

```json
{"action":"auth","username":"alice","password":"secret","client_ip":"203.0.113.7"}
{"action":"board_url"}
{"action":"boards","uid":84,"client_ip":"203.0.113.7"}
{"action":"snapshot","cursor":"0","limit":200}
{"action":"changes","cursor":"0","limit":200}
{"action":"reply","uid":84,"topic_id":1,"subject":"","message":"Hi","sign_id":1,"reply_note":1,"client_ip":"198.51.100.9"}
{"action":"post","uid":84,"forum_id":2,"subject":"New topic","message":"Body","sign_id":0,"reply_note":1,"client_ip":"198.51.100.9"}
{"action":"fetch","post_id":4}
{"action":"edit","uid":84,"post_id":4,"subject":"","message":"Edited","reply_note":0,"client_ip":"198.51.100.9"}
{"action":"delete","uid":84,"post_id":4,"reason":"","client_ip":"198.51.100.9"}
{"action":"view_log","uid":84}
{"action":"view_log_save","uid":84,"aids":[4,5]}
{"action":"favorite_load","uid":84}
{"action":"favorite_save","uid":84,"adds":[4],"removes":[7]}
{"action":"friend_load","uid":84}
{"action":"friend_save","uid":84,"adds":[5],"removes":[6]}
{"action":"online_list"}
{"action":"user_list"}
```

Response (stdout): one flat JSON object per line; records first, then an end line:

```json
{"type":"article","article_id":4,"thread_id":1,"board_id":2,"revision":"0:0:...","visible":1,"sub_ip":"198.51.100.9","content":"..."}
{"type":"end","ok":true,"count":1,"next_cursor":"2","has_more":0}
```

Errors use `{"type":"end","ok":false,"error":"code","error_message":"..."}`.
A request error is reported on the end line and the worker stays alive for the
next request; a bootstrap failure also emits an end line but exits with status
2. A standalone request followed by EOF is still handled as a one-shot call.

Actions:

| action | purpose |
|---|---|
| `ping` | phpBB version, table prefix, required tables/change log presence |
| `board_url` | board URL from phpBB's `generate_board_url()` (used to build attachment download links) |
| `auth` | verify credentials through phpBB's DB auth provider; uses `client_ip` for attempts; end record carries `is_admin` (0/1) indicating whether the user has any phpBB ACP (`a_*`) permission |
| `boards` | forum list with effective `can_read/can_post/can_reply/can_moderate` and `article_count` for `uid` |
| `snapshot` | posts ordered by `post_id`, cursor = last `post_id` |
| `changes` | change-log rows with cursor = last `change_id`; post rows include current article data; topic rows expand to their posts |
| `reply` | create a reply through `submit_post()` as `uid` |
| `post` | create a new topic through `submit_post()` as `uid` |
| `fetch` | return a post's current subject, raw `message`, revision and author `reply_note` watch state for editing |
| `edit` | edit a post through `submit_post('edit')` as `uid`, honoring phpBB edit permissions/locks |
| `delete` | soft-delete a post/topic through `delete_post()` as `uid`, honoring phpBB delete permissions |
| `view_log` | posts marked read for `uid` through `topics_track` (`post_time <= mark_time`), ordered by `post_id` |
| `view_log_save` | mark posts read for `uid`: insert/update `topics_track` and `forums_track` `mark_time` monotonically, merging per topic/forum |
| `favorite_load` | bookmarked topics for `uid` as `{"type":"favorite","aid":<topic_first_post_id>}` lines, ordered by root AID |
| `favorite_save` | add/remove phpBB `bookmarks` rows for `uid`; changed AIDs resolve to topics through `posts.topic_id`, removals run before additions |
| `friend_load` | friends for `uid` as `{"type":"friend","uid":<zebra_id>}` lines from `phpbb_zebra` (`friend = 1`), ordered by `zebra_id` |
| `friend_save` | add/remove phpBB `zebra` rows for `uid`; additions are limited to active users and convert existing foe rows to friends, removals delete only `friend = 1` rows |
| `online_list` | public online registered users within phpBB's `load_online_time` window as `{"type":"online_user",...}` lines; end record carries `user_count` and distinct-IP `guest_count` |
| `user_list` | registered phpBB users (`USER_NORMAL`/`USER_FOUNDER`) as `{"type":"user",...}` lines ordered by `username_clean`, `user_id`; end record carries `user_count` |

Notes:

- `client_ip` is required for `auth`, `reply`, `post`, `edit` and `delete` and is set to phpBB's
  `$user->ip` before the call, so `poster_ip`, logs, login attempts and IP bans
  see the terminal client address, not `127.0.0.1`.
- `content` is phpBB's stored post text (`s9e`/BBCode markers included);
  BBCode/LML conversion belongs to the LBBS backend adapter. Existing phpBB
  signatures are not appended when loading content.
- `sign_id`: `0` maps to `enable_sig=false`; any `sign_id>0` maps to
  `enable_sig=true`, gated by phpBB's `allow_sig`, `f_sigs` and `u_sig` checks.
  `edit` preserves the stored `enable_sig` value.
- `reply_note`: `1`/`0` sets the post author's `topics_watch` state for the
  topic (`NOTIFY_YES`/no row). `reply` and `post` update the posting user;
  `edit` updates the post author. In the `reply`/`post`/`edit` requests it is
  also passed through phpBB's `notify`/`notify_set` fields. `fetch` returns the
  post author's current watch state as `reply_note` (0/1).
- `snapshot` and `changes` article records include `attachment_count` and, for
  `n = 1..attachment_count`, `attach_<n>_id`, `attach_<n>_filename` and
  `attach_<n>_size`. Only post attachments (`in_message=0`, `is_orphan=0`) are
  included, ordered by `attach_id`, up to 64 per post. `edit` passes the post's
  existing attachments back to `submit_post()` so phpBB preserves
  `post_attachment` and `topic_attachment`.
- Attachment change-log coverage: posting/editing attachments reaches
  `core.submit_post_end`; deletions through posting, UCP or ACP trigger
  `core.delete_attachments_from_database_after` and log a `post/upsert` change.
  Direct SQL attachment paths without events (for example ACP reassignment of
  orphans to posts) and the attachment copy performed after
  `core.mcp_main_fork_sql_after` are not observed. Private-message attachments
  (`in_message=1`) are ignored. LBBS builds attachment download links from the
  board URL returned by `board_url` plus
  `/download/file.php?id=<attach_id>`; the worker does not proxy downloads.
- View tracking uses phpBB's own tables: `view_log` returns `{"type":"view","aid":<post_id>}` lines for posts whose `post_time <= topics_track.mark_time`; `view_log_save` resolves each AID to its current `topic_id` and `forum_id`, takes the maximum `post_time`, and only inserts rows or advances existing `mark_time` values (never decreases them). `topics_track.forum_id` is refreshed to the topic's current forum.
- Topic favorites use phpBB's `bookmarks` table: `favorite_load` joins bookmarks to topics and returns each topic's current `topic_first_post_id` as the favorite AID. A topic reroot does not rewrite bookmark rows; loading follows the new root while stale old-root AIDs are left to the user. `favorite_save` resolves changed AIDs through `posts.topic_id`, deletes matching bookmark rows, and inserts missing rows with `INSERT IGNORE`; duplicate adds are idempotent and removals run before adds when one request touches the same topic both ways.
- Friends use phpBB's `zebra` table: `friend_load` joins `friend = 1` rows with active users (`USER_NORMAL`/`USER_FOUNDER`), excluding self and anonymous. `friend_save` deduplicates positive non-self IDs, verifies additions against active users, deletes matching rows with `friend = 1` only, and upserts additions with `ON DUPLICATE KEY UPDATE friend = 1, foe = 0`, so adding an existing foe converts it to a friend while removals leave foe rows untouched. Removals and additions run in one transaction.
- User lists read `phpbb_users` rows with `user_type` `USER_NORMAL` or `USER_FOUNDER`, ordered by `username_clean ASC, user_id ASC` and capped at 100000 rows. Each `user` record contains `uid`, `username`, `signup_dt` (`user_regdate`), `last_login_dt` (`user_lastvisit`), `birthday` (UTC midnight timestamp parsed from phpBB's `DD-MM-YYYY` `user_birthday`; year `0` is validated as leap year 2000, and malformed/empty values return `0`), and `exp` (`user_posts`). Guest, bot and inactive rows (`user_type` 1/2) are excluded.
- Online lists use phpBB's `sessions` table and `load_online_time` (minutes) as the time window. `guest_count` is the number of distinct `session_ip` values for `session_user_id=ANONYMOUS` within the window, matching phpBB's `viewonline.php`. Registered rows require `session_viewonline=1` and `user_allow_viewonline=1`, are ordered newest-first and deduplicated by uid (first row per user), and are capped at 10000 rows. Each `online_user` record contains `uid`, `username`, `session_id`, `ip`, `current_action`, `login_tm` (`session_start`) and `last_tm` (`session_time`). `session_page` maps to an existing LBBS `user_action_map` action name (forum/topic pages to `VIEW_ARTICLE`, posting modes to reply/edit/post actions, online list, member list/mail, downloads and UCP PM/bookmark/friend pages); pages without a specific LBBS action map to `WWW`. The terminal `online` action uses the reverse page mapping so phpBB `viewonline.php` and LBBS stay consistent.
- First-post changes use a `topic / reroot` change action: the old root is detached
  as its own hidden chain and all other articles stay in the new root chain; moved
  single posts are detached/reparented (split/merge posts); LBBS core also provides
  `section_list_promote_topic_root()` for promoting a non-first article to the topic root.
- The worker is persistent: in LBBS's default direct mode, one process per
  backend instance (the loader child, an SSH connection, or a session client
  process) handles sequential requests until its backend is destroyed or the
  parent exits. When LBBS is configured with `phpbb_daemon`, the LBBS `phpbbd`
  daemon keeps a pool of worker processes and reuses them across requests.
  Each worker still handles one request at a time, and every request resets
  phpBB's global user/auth context first, so a failed or successful request
  does not leak the previous user's ACL or IP into the next one.

## Integration tests

Run the repeatable real-phpBB MCP regression test against a configured phpBB 3.3
installation (admin account and PHP CLI required):

```bash
python3 tests/integration_mcp.py --phpbb-root /path/to/phpBB3
```

The script starts its own phpBB built-in web server, temporarily sets a random
password for the admin account and restores the original hash in `finally`,
creates a temporary forum/topics through the worker, drives real MCP actions
(lock/unlock, sticky/normal, move, split, merge posts, merge topics, fork,
delete/restore topic, delete/restore individual posts and delete/restore the
first post) through `mcp.php`, uploads and deletes a real post attachment through
`posting.php`, exercises worker `favorite_load`/`favorite_save` against
`phpbb_bookmarks` including a topic reroot, exercises worker
`friend_load`/`friend_save` against `phpbb_zebra` (add/load, invalid additions,
removal, mixed changes, foe-to-friend conversion and foe rows remaining after
friend removal), checks `online_list` against
temporary phpBB sessions with a custom `load_online_time` window (distinct guest
IPs, hidden-session filtering, uid deduplication and `session_page` action
mapping), checks `user_list` ordering, `user_type` filtering and field/birthday
mapping against temporary `phpbb_users` updates, and verifies the DB state and the
worker change stream. When `<lbbs-root>/src/bbsd` exists it also starts a temporary LBBS
runtime and checks that the loader applies reroot/merge and produces no errors.
It then removes the test rows, attachment files, change-log rows and temporary
forum. It requires
`requests` and `beautifulsoup4`. If an `install/` directory exists it is
temporarily renamed during the test and restored afterwards. Use `--skip-bbsd`
to skip the loader runtime part or `--lbbs-root`/`--bbsd` to point at a build.

See `PHPBB.md` (`End-to-end test`) in the [LBBS repository](https://github.com/leafok/lbbs)
for the standalone terminal end-to-end test (`tests/test_e2e_phpbb`).

## License

- This repository, including `ext/` and `bin/lbbs-worker.php`, is licensed
  under **GPL-2.0-only** (root `LICENSE`). The worker and extension run inside
  or rely on phpBB's GPL-2.0-only code.
- LBBS itself is GPL-3.0-or-later. Keep the process/API boundary; do not copy
  GPLv3 LBBS code into the phpBB extension.
