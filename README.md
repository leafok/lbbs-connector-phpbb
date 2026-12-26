# LBBS connector for phpBB

POC connector that lets an LBBS daemon use an existing phpBB 3.3.x board as its
backend. The phpBB database stays the single source of truth.

## Components

- `ext/lbbs/connector/`: phpBB extension (GPL-2.0-only)
  - adds the `phpbb_lbbs_change_log` table;
  - listens to post/topic events (`submit_post_end`, `delete_post*`,
    `set_*_visibility_after`, `move_*_after`) and records mutations.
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

## Worker protocol

Request (stdin): one JSON object per line, e.g.

```json
{"action":"auth","username":"alice","password":"secret","client_ip":"203.0.113.7"}
{"action":"boards","uid":84,"client_ip":"203.0.113.7"}
{"action":"snapshot","cursor":"0","limit":200}
{"action":"changes","cursor":"0","limit":200}
{"action":"reply","uid":84,"topic_id":1,"subject":"","message":"Hi","client_ip":"198.51.100.9"}
{"action":"post","uid":84,"forum_id":2,"subject":"New topic","message":"Body","client_ip":"198.51.100.9"}
{"action":"fetch","post_id":4}
{"action":"edit","uid":84,"post_id":4,"subject":"","message":"Edited","client_ip":"198.51.100.9"}
{"action":"delete","uid":84,"post_id":4,"reason":"","client_ip":"198.51.100.9"}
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
| `auth` | verify credentials through phpBB's DB auth provider; uses `client_ip` for attempts |
| `boards` | forum list with effective `can_read/can_post/can_reply/can_moderate` and `article_count` for `uid` |
| `snapshot` | posts ordered by `post_id`, cursor = last `post_id` |
| `changes` | change-log rows with cursor = last `change_id`; post rows include current article data; topic rows expand to their posts |
| `reply` | create a reply through `submit_post()` as `uid` |
| `post` | create a new topic through `submit_post()` as `uid` |
| `fetch` | return a post's current subject, raw `message` and revision for editing |
| `edit` | edit a post through `submit_post('edit')` as `uid`, honoring phpBB edit permissions/locks |
| `delete` | soft-delete a post/topic through `delete_post()` as `uid`, honoring phpBB delete permissions |

Notes:

- `client_ip` is required for `auth`, `reply`, `post`, `edit` and `delete` and is set to phpBB's
  `$user->ip` before the call, so `poster_ip`, logs, login attempts and IP bans
  see the terminal client address, not `127.0.0.1`.
- `content` is phpBB's stored post text (`s9e`/BBCode markers included);
  BBCode/LML conversion belongs to the LBBS backend adapter.
- First-post changes use a `topic / reroot` change action: the old root is detached
  as its own hidden chain and all other articles stay in the new root chain; moved
  single posts are detached/reparented (split/merge posts); LBBS core also provides
  `section_list_promote_topic_root()` for promoting a non-first article to the topic root.
- The worker is persistent: one process per backend instance (the loader child,
  an SSH connection, or a session client process) handles sequential requests
  until its backend is destroyed or the parent exits. Each request resets
  phpBB's global user/auth context first, so a failed or successful request does
  not leak the previous user's ACL or IP into the next one.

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
first post) through `mcp.php`, and verifies the DB state and the worker change
stream. When `<lbbs-root>/src/bbsd` exists it also starts a temporary LBBS
runtime and checks that the loader applies reroot/merge and produces no errors.
It then removes the test rows, change-log rows and temporary forum. It requires
`requests` and `beautifulsoup4`. If an `install/` directory exists it is
temporarily renamed during the test and restored afterwards. Use `--skip-bbsd`
to skip the loader runtime part or `--lbbs-root`/`--bbsd` to point at a build.

## License

- This repository, including `ext/` and `bin/lbbs-worker.php`, is licensed
  under **GPL-2.0-only** (root `LICENSE`; the extension also carries its own
  copy in `ext/lbbs/connector/LICENSE`). The worker and extension run inside
  or rely on phpBB's GPL-2.0-only code.
- LBBS itself is GPL-3.0-or-later. Keep the process/API boundary; do not copy
  GPLv3 LBBS code into the phpBB extension.
