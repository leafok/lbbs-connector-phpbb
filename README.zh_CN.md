# LBBS phpBB 连接器

用于让 LBBS 守护进程把现有 phpBB 3.3.x 论坛作为其后端的 POC 连接器。phpBB 数据库保持为唯一数据源。

英文版本位于 [README.md](README.md)。

## 安装

```bash
make install
make install-phpbb PHPBB_ROOT=/path/to/phpBB3
sudo sh -c 'php /path/to/phpBB3/bin/phpbbcli.php extension:enable lbbs/connector || true; php /path/to/phpBB3/bin/phpbbcli.php cache:purge'
```

`make install` 会把 worker 和扩展安装到 `/usr/local/lbbs-connector-phpbb`；可用 `PREFIX`、`CONNECTOR_DIR` 覆盖路径，打包暂存时可使用 `DESTDIR`。请将 `lbbs-connector-phpbb` 放在 LBBS 安装目录旁（例如 `/usr/local/lbbs` 和 `/usr/local/lbbs-connector-phpbb`），这样菜单生成器可以找到 `../lbbs-connector-phpbb/bin/lbbs-worker.php`。

`make install-phpbb` 会同时在 phpBB 目录中创建 `ext/lbbs/connector` 软链接。手动链接方式：

```bash
ln -s /usr/local/lbbs-connector-phpbb/ext/lbbs/connector /path/to/phpBB3/ext/lbbs/connector
```

## 使用

在 ACP 中打开 **版块配置 → LBBS 菜单**，填写 `gen_section_menu_phpbb.php` 路径、可选的 `bin/lbbs-worker.php` 路径以及 PHP CLI 可执行文件，然后点击 **重建 LBBS 菜单**。

生成器以 Web 服务用户身份运行，该用户必须能读取生成器和 worker，并能写入以下文件：

```text
/path/to/lbbs/var/menu_merged.conf
/path/to/lbbs/var/bbs_top.txt
/path/to/lbbs/var/bbs_top_menu.conf
```

可用 ACL 授权（Debian/Ubuntu 上 `setfacl` 由 `acl` 包提供）：

```bash
sudo setfacl -m u:www-data:rw- /path/to/lbbs/var/menu_merged.conf \
    /path/to/lbbs/var/bbs_top.txt /path/to/lbbs/var/bbs_top_menu.conf
# 文件尚不存在或需要允许 Web 用户创建时：
sudo setfacl -m u:www-data:rwx /path/to/lbbs/var
```

运行中的 `bbsd` 收到 `SIGHUP` 后会重新加载菜单。

### 环境变量

- `LBBS_PHPBB_ROOT`：包含 `config.php` 的 phpBB3 安装目录的绝对路径。`bbsd` 会从 `bbsd.conf` 的 `phpbb_root` 设置该变量；只有手工运行 worker、生成菜单或测试时才需要 export。
- `LBBS_PHPBB_WORKER`：可选的 `bin/lbbs-worker.php` 路径，供菜单生成器使用。未设置时，生成器会查找 `../lbbs-connector-phpbb/bin/lbbs-worker.php`。`bbsd` 使用 `bbsd.conf` 中的 `phpbb_worker`。

### 变更日志清理

扩展注册了 phpBB 定时任务，用于删除早于 `lbbs_change_log_retention` 秒（默认 `86400`）的变更日志记录。调整保留时间：

```bash
php bin/phpbbcli.php config:set lbbs_change_log_retention 3600
```

流量较少的站点可定期运行 `php bin/phpbbcli.php cron:run`。保留时间需大于运行中的 bbsd 未能成功轮询变更的最长间隔。

## 测试

针对已配置的 phpBB 安装运行真实 phpBB MCP 集成测试（需要管理员账号、PHP CLI、`requests` 和 `beautifulsoup4`）：

```bash
python3 tests/integration_mcp.py --phpbb-root /path/to/phpBB3
```

使用 `--skip-bbsd` 可跳过 LBBS 运行时检查，使用 `--lbbs-root`/`--bbsd` 可指向一个构建产物。独立终端端到端测试（`tests/test_e2e_phpbb`）见 [LBBS 仓库](https://github.com/leafok/lbbs) 的 `PHPBB.md`。

## 许可证

- 本仓库（包括 `ext/` 和 `bin/lbbs-worker.php`）采用 **GPL-2.0-only** 许可证（`LICENSE`）。
- LBBS 本身采用 GPL-3.0-or-later。保持进程/API 边界；不要将 GPLv3 的 LBBS 代码复制到 phpBB 扩展中。
