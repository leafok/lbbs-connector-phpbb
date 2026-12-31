# LBBS connector for phpBB

POC connector that lets an LBBS daemon use an existing phpBB 3.3.x board as its backend. phpBB remains the source of truth.

Chinese version: [README.zh_CN.md](README.zh_CN.md)

## Install

```bash
make install
make install-phpbb PHPBB_ROOT=/path/to/phpBB3
sudo sh -c 'php /path/to/phpBB3/bin/phpbbcli.php extension:enable lbbs/connector || true; php /path/to/phpBB3/bin/phpbbcli.php cache:purge'
```

`make install` installs the worker and extension to `/usr/local/lbbs-connector-phpbb`. Override `PREFIX` or `CONNECTOR_DIR` if needed; `DESTDIR` is supported for staged installs. Keep `lbbs-connector-phpbb` beside the LBBS directory (for example `/usr/local/lbbs` and `/usr/local/lbbs-connector-phpbb`) so the menu generator can find `../lbbs-connector-phpbb/bin/lbbs-worker.php`.

`make install-phpbb` also creates the `ext/lbbs/connector` symlink in the phpBB tree. To link manually:

```bash
ln -s /usr/local/lbbs-connector-phpbb/ext/lbbs/connector /path/to/phpBB3/ext/lbbs/connector
```

## Use

In the ACP, open **Board configuration → LBBS menu**, set the paths to `gen_section_menu_phpbb.php`, the optional `bin/lbbs-worker.php`, and the PHP CLI executable, then click **Rebuild LBBS menu**.

The generator runs as the web server user and must be able to read the generator/worker and write these files:

```text
/path/to/lbbs/var/menu_merged.conf
/path/to/lbbs/var/bbs_top.txt
/path/to/lbbs/var/bbs_top_menu.conf
```

Grant access with ACLs (`setfacl` is provided by the `acl` package on Debian/Ubuntu):

```bash
sudo setfacl -m u:www-data:rw- /path/to/lbbs/var/menu_merged.conf \
    /path/to/lbbs/var/bbs_top.txt /path/to/lbbs/var/bbs_top_menu.conf
# if the files do not exist yet or the web user must create them:
sudo setfacl -m u:www-data:rwx /path/to/lbbs/var
```

A running `bbsd` reloads the menu on `SIGHUP`.

### Environment variables

- `LBBS_PHPBB_ROOT`: absolute path to the phpBB3 installation containing `config.php`. `bbsd` sets it from `phpbb_root` in `bbsd.conf`; export it only when running the worker, generator or tests manually.
- `LBBS_PHPBB_WORKER`: optional path to `bin/lbbs-worker.php` for the menu generator. If unset, the generator looks for `../lbbs-connector-phpbb/bin/lbbs-worker.php`. `bbsd` uses `phpbb_worker` from `bbsd.conf` instead.

### Change log cleanup

The extension registers a phpBB cron task that deletes change-log rows older than `lbbs_change_log_retention` seconds (default `86400`). To change the retention period:

```bash
php bin/phpbbcli.php config:set lbbs_change_log_retention 3600
```

Low-traffic boards can run `php bin/phpbbcli.php cron:run` periodically. Keep the retention period longer than the longest interval a running `bbsd` can go without polling changes.

## Tests

Run the real-phpBB MCP integration test against a configured phpBB installation (requires an admin account, PHP CLI, `requests` and `beautifulsoup4`):

```bash
python3 tests/integration_mcp.py --phpbb-root /path/to/phpBB3
```

Use `--skip-bbsd` to skip the LBBS runtime check, or `--lbbs-root`/`--bbsd` to point at a build. The standalone terminal end-to-end test (`tests/test_e2e_phpbb`) is described in `PHPBB.md` in the [LBBS repository](https://github.com/leafok/lbbs).

## License

- This repository, including `ext/` and `bin/lbbs-worker.php`, is **GPL-2.0-only** (`LICENSE`).
- LBBS itself is GPL-3.0-or-later. Keep the process/API boundary; do not copy GPLv3 LBBS code into the phpBB extension.
