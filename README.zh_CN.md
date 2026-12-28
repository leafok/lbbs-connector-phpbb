# LBBS phpBB 连接器

用于让 LBBS 守护进程把现有 phpBB 3.3.x 论坛作为其后端的 POC 连接器。phpBB 数据库保持为唯一数据源。

英文版本位于 [README.md](README.md)。

## 组件

- `ext/lbbs/connector/`：phpBB 扩展（GPL-2.0-only）
  - 添加 `phpbb_lbbs_change_log` 表；
  - 监听帖子/主题事件（`submit_post_end`、`delete_post*`、`set_*_visibility_after`、`move_*_after`）以及附件删除事件（`delete_attachments_from_database_after`）并记录变更；
  - 在 ACP **版块配置 → LBBS 菜单** 中增加一个模块，用于调用外部菜单生成器；
  - 注册 phpBB 定时任务 `cron.task.lbbs.prune_change_log`，用于清理旧的
    `phpbb_lbbs_change_log` 记录。
- `bin/lbbs-worker.php`：常驻 CLI worker（GPL-2.0-only）
  - 从 `LBBS_PHPBB_ROOT` 引导 phpBB；
  - 从 stdin 读取按行分隔的 JSON 请求，向 stdout 写出单行 JSON，stdin 到达 EOF 时退出；
  - 在请求之间重置 phpBB 的全局用户/认证请求上下文，并回滚任何未结束的数据库事务；
  - 在显式用户上下文下通过 phpBB 自身函数（`submit_post` 等）执行写入，保证计数、搜索、通知和缓存保持一致。

## 安装（POC）

```bash
# 让 phpBB 能看到扩展（也可以复制到 ext/lbbs/connector）
ln -s "$PWD/lbbs-connector-phpbb/ext/lbbs/connector" /path/to/phpBB3/ext/lbbs/connector
cd /path/to/phpBB3
php bin/phpbbcli.php extension:enable lbbs/connector
php bin/phpbbcli.php cache:purge
```

worker 默认使用同级 `../phpBB3` 目录；可通过以下方式覆盖：

```bash
export LBBS_PHPBB_ROOT=/path/to/phpBB3
```

环境变量：

- `LBBS_PHPBB_ROOT`：包含 `config.php` 的 phpBB3 安装目录的绝对路径。worker 从该目录引导 phpBB，并从其 `config.php` 读取数据库设置。当 `bbsd` 启动 worker 时，LBBS 会从 `bbsd.conf` 的 `phpbb_root` 设置中取得该值并设置此环境变量，因此只有在手工运行 worker、生成菜单和运行集成测试时才需要 shell export。
- `LBBS_PHPBB_WORKER`：可选的 `bin/lbbs-worker.php` 路径，供 `gen_section_menu_phpbb.php`（以及真实 phpBB 的 C 集成测试）使用。未设置时，生成器会在 LBBS 目录旁的 `../lbbs-connector-phpbb/bin/lbbs-worker.php` 查找。`bbsd` 使用 `bbsd.conf` 中的 `phpbb_worker`，不使用此变量。

### 在 ACP 中重建 LBBS 菜单

启用扩展后，打开 **版块配置 → LBBS 菜单**，设置 `gen_section_menu_phpbb.php` 的路径、可选的 `bin/lbbs-worker.php` 路径以及 PHP CLI 可执行文件，然后点击 **重建 LBBS 菜单**。生成器会以 Web 服务用户身份运行，并把 `LBBS_PHPBB_ROOT` 设置为本 phpBB 安装目录，因此该用户必须能读取生成器和 worker，并能写入 LBBS 的 `var/menu_merged.conf`、`var/bbs_top.txt` 和 `var/bbs_top_menu.conf` 文件（后两个是 phpBB 模式下 `bbsd` 启动所需的空 TOP10 占位文件）。若 Web 用户不是 `www-data`，请替换为实际用户；在 Debian/Ubuntu 上 `setfacl` 由 `acl` 包提供，可用 ACL 授予写入权限：

```bash
sudo setfacl -m u:www-data:rw- /path/to/lbbs/var/menu_merged.conf \
    /path/to/lbbs/var/bbs_top.txt /path/to/lbbs/var/bbs_top_menu.conf
# 这些文件中尚不存在或需要允许首次创建时，再授予目录写权限
sudo setfacl -m u:www-data:rwx /path/to/lbbs/var
```

运行中的 `bbsd` 在收到 `SIGHUP` 后会重新加载菜单。

### 变更日志清理

扩展注册了 phpBB 定时任务 `cron.task.lbbs.prune_change_log`，最多每小时运行一次，
删除 `phpbb_lbbs_change_log` 中 `change_time` 早于 `lbbs_change_log_retention`
秒的记录（默认 `86400`，即一天）。可以通过 phpBB 配置项
`lbbs_change_log_retention` 调整保留时间（例如
`php bin/phpbbcli.php config:set lbbs_change_log_retention 3600`）。phpBB 的 Web
cron 会在正常页面请求时触发该任务；流量较少的站点也可以定期运行
`php bin/phpbbcli.php cron:run`（或 `cron.php`）。保留时间必须大于运行中的 bbsd
未能成功轮询变更的最长持续时间。

## Worker 协议

请求（stdin）：每行一个 JSON 对象，例如：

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

响应（stdout）：每行一个扁平 JSON 对象；先输出记录行，最后输出 end 行：

```json
{"type":"article","article_id":4,"thread_id":1,"board_id":2,"revision":"0:0:...","visible":1,"sub_ip":"198.51.100.9","content":"..."}
{"type":"end","ok":true,"count":1,"next_cursor":"2","has_more":0}
```

错误使用 `{"type":"end","ok":false,"error":"code","error_message":"..."}`。
单个请求的错误在 end 行中报告，worker 保持存活以处理下一个请求；引导失败也会输出 end 行，但以状态码 2 退出。单独请求后跟 EOF 仍按一次性调用处理。

操作：

| action | 用途 |
|---|---|
| `ping` | phpBB 版本、表前缀、必需表/变更日志是否存在 |
| `board_url` | 来自 phpBB `generate_board_url()` 的论坛地址（用于生成附件下载链接） |
| `auth` | 通过 phpBB 的数据库认证提供器校验凭据；使用 `client_ip` 记录登录尝试；结束记录包含 `is_admin`（0/1），表示用户是否具有任意 phpBB ACP（`a_*`）权限 |
| `boards` | 返回 `uid` 对应各版块的论坛列表及实际生效的 `can_read/can_post/can_reply/can_moderate` 和 `article_count` |
| `snapshot` | 按 `post_id` 排序的帖子，游标 = 最后一个 `post_id` |
| `changes` | 变更日志行，游标 = 最后一个 `change_id`；帖子行附带当前文章数据；主题行会展开为其帖子 |
| `reply` | 以 `uid` 身份通过 `submit_post()` 创建回复 |
| `post` | 以 `uid` 身份通过 `submit_post()` 创建新主题 |
| `fetch` | 返回帖子当前的主题、原始 `message`、用于编辑的 revision 以及作者当前的回复通知状态 `reply_note` |
| `edit` | 以 `uid` 身份通过 `submit_post('edit')` 编辑帖子，遵循 phpBB 的编辑权限/锁定状态 |
| `delete` | 以 `uid` 身份通过 `delete_post()` 软删除帖子/主题，遵循 phpBB 的删除权限 |
| `view_log` | 通过 `topics_track` 返回 `uid` 已读的帖子（`post_time <= mark_time`），按 `post_id` 排序 |
| `view_log_save` | 为 `uid` 标记已读帖子：单调插入或更新 `topics_track` 与 `forums_track` 的 `mark_time`，按主题/版块合并 |
| `favorite_load` | 返回 `uid` 已收藏的主题，按根文章 AID 排序，记录格式为 `{"type":"favorite","aid":<topic_first_post_id>}` |
| `favorite_save` | 为 `uid` 添加/删除 phpBB `bookmarks` 记录；变更 AID 通过 `posts.topic_id` 解析到主题，先执行删除再执行添加 |
| `friend_load` | 返回 `uid` 的好友（`phpbb_zebra` 中 `friend = 1` 的记录），按 `zebra_id` 排序，记录格式为 `{"type":"friend","uid":<zebra_id>}` |
| `friend_save` | 为 `uid` 添加/删除 phpBB `zebra` 记录；添加仅限有效用户并把已有 foe 行转换为好友，删除只移除 `friend = 1` 的行 |
| `online_list` | 按 phpBB `load_online_time` 时间窗返回公开可见的在线注册用户，记录格式为 `{"type":"online_user",...}`；结束记录包含 `user_count` 和按唯一 IP 统计的 `guest_count` |
| `user_list` | 返回 phpBB 注册用户（`USER_NORMAL`/`USER_FOUNDER`），按 `username_clean`、`user_id` 排序，记录格式为 `{"type":"user",...}`；结束记录包含 `user_count` |

说明：

- `auth`、`reply`、`post`、`edit` 和 `delete` 必须提供 `client_ip`，调用前会被设置到 phpBB 的
  `$user->ip`，因此 `poster_ip`、日志、登录尝试和 IP 封禁看到的是终端客户端地址，
  而不是 `127.0.0.1`。
- `content` 是 phpBB 存储的帖子文本（包含 `s9e`/BBCode 标记）；
  BBCode/LML 转换属于 LBBS 后端适配器。加载内容时不读取也不追加 phpBB 签名。
- `sign_id`：`0` 映射为 `enable_sig=false`；`sign_id>0` 映射为
  `enable_sig=true`，并受 phpBB 的 `allow_sig`、`f_sigs`、`u_sig` 检查约束。
  `edit` 保留已存储的 `enable_sig` 值。
- `reply_note`：`1`/`0` 设置帖子作者该主题的 `topics_watch` 状态
  （`NOTIFY_YES`/无记录）。`reply` 和 `post` 更新发帖用户；`edit` 更新帖子作者。
  在 `reply`/`post`/`edit` 请求中也会传给 phpBB 的 `notify`/`notify_set` 字段。
  `fetch` 以 `reply_note`（0/1）返回帖子作者当前的关注状态。
- `snapshot` 和 `changes` 的文章记录包含 `attachment_count`，以及
  `n = 1..attachment_count` 对应的 `attach_<n>_id`、`attach_<n>_filename`
  和 `attach_<n>_size`。仅包含帖子附件（`in_message=0`、`is_orphan=0`），
  按 `attach_id` 排序，每帖最多 64 个。`edit` 会把帖子现有附件传回
  `submit_post()`，使 phpBB 保留 `post_attachment` 和 `topic_attachment`。
- 附件变更日志覆盖范围：发帖/编辑附件会触发 `core.submit_post_end`；通过
  发帖页、UCP 或 ACP 删除附件会触发
  `core.delete_attachments_from_database_after` 并记录 `post/upsert` 变更。
  不触发事件、直接执行 SQL 的附件路径（例如 ACP 将孤立附件重新分配给帖子）
  以及 `core.mcp_main_fork_sql_after` 之后的附件复制不会被记录；私信附件
  （`in_message=1`）会被忽略。LBBS 使用 `board_url` 返回的论坛地址加上
  `/download/file.php?id=<attach_id>` 生成附件下载链接；worker 不代理下载。
- 浏览状态使用 phpBB 自有表：`view_log` 为 `post_time <= topics_track.mark_time` 的帖子输出 `{"type":"view","aid":<post_id>}` 行；`view_log_save` 把每个 AID 解析到当前 `topic_id` 和 `forum_id`，取最大的 `post_time`，仅插入缺失行或前进已有 `mark_time`（不减小）。`topics_track.forum_id` 会刷新为主题当前所在版块。
- 主题收藏使用 phpBB 的 `bookmarks` 表：`favorite_load` 将书签与主题连接，返回每个主题当前的 `topic_first_post_id` 作为收藏 AID。主题重新定根不会改写书签记录；加载会跟随新根，旧的根文章 AID 留给用户自行处理。`favorite_save` 通过 `posts.topic_id` 解析变更 AID，删除对应书签并用 `INSERT IGNORE` 补齐缺失记录；重复添加是幂等的，同一请求同时涉及同一主题的删除与添加时先删除后添加。
- 好友使用 phpBB 的 `zebra` 表：`friend_load` 将 `friend = 1` 的行与有效用户（`USER_NORMAL`/`USER_FOUNDER`）连接，排除自己和游客。`friend_save` 对正整数且非自己的 ID 去重，只在有效用户中验证添加项，删除时只匹配 `friend = 1` 的行，添加时以 `ON DUPLICATE KEY UPDATE friend = 1, foe = 0` 写入，因此把已有 foe 加为好友会转换为好友，而移除好友不会改动 foe 行。删除与添加在同一事务内执行。
- 用户列表读取 `phpbb_users` 中 `user_type` 为 `USER_NORMAL` 或 `USER_FOUNDER` 的记录，按 `username_clean ASC, user_id ASC` 排序，最多 100000 行。每条 `user` 记录包含 `uid`、`username`、`signup_dt`（`user_regdate`）、`last_login_dt`（`user_lastvisit`）、`birthday`（从 phpBB 的 `DD-MM-YYYY` 格式 `user_birthday` 解析为 UTC 零点时间戳；年份 `0` 按闰年 2000 校验，无效或空值返回 `0`）和 `exp`（`user_posts`）。游客、机器人和未激活用户（`user_type` 1/2）不返回。
- 在线列表使用 phpBB 的 `sessions` 表，并以 `load_online_time`（分钟）作为时间窗。`guest_count` 为时间窗内 `session_user_id=ANONYMOUS` 的唯一 `session_ip` 数量，与 phpBB `viewonline.php` 一致。注册用户行要求 `session_viewonline=1` 且 `user_allow_viewonline=1`，按最新会话优先排序并按 uid 去重（每个用户保留第一行），最多 10000 行。每条 `online_user` 记录包含 `uid`、`username`、`session_id`、`ip`、`current_action`、`login_tm`（`session_start`）和 `last_tm`（`session_time`）。`session_page` 映射到 LBBS `user_action_map` 中已定义的动作名（版块/主题页映射为 `VIEW_ARTICLE`，发帖模式映射为回复/编辑/发帖动作，以及在线列表、会员列表/邮件、下载和 UCP 私信/收藏/好友页面）；没有对应 LBBS 动作的页面映射为 `WWW`。终端的 `online` 动作使用反向页面映射，使 phpBB `viewonline.php` 与 LBBS 保持一致。
- 首帖变更使用 `topic / reroot` 变更动作：旧根被分离成自身隐藏链，
  其它所有文章保留在新根链中；被移动的单篇帖子会被分离/重新挂接（拆分/合并帖子）；
  LBBS 核心还提供 `section_list_promote_topic_root()`，用于将非首篇文章提升为主题根。
- worker 是常驻的：在 LBBS 默认的直连模式下，每个后端实例（loader 子进程、SSH 连接或
  会话客户端进程）对应一个进程，按顺序处理请求，直到其后端被销毁或父进程退出。LBBS 配置
  `phpbb_daemon` 时，由 LBBS 的 `phpbbd` 守护进程维护一组 worker 进程并在请求间复用；
  每个 worker 仍一次只处理一个请求，且每个请求开始时会重置 phpBB 的全局用户/认证上下文，
  因此失败或成功的请求都不会把上一个用户的 ACL 或 IP 泄漏到下一个请求。

## 集成测试

针对已配置的 phpBB 3.3 安装运行可重复的真实 phpBB MCP 回归测试
（需要管理员账号和 PHP CLI）：

```bash
python3 tests/integration_mcp.py --phpbb-root /path/to/phpBB3
```

该脚本会启动自己的 phpBB 内置 Web 服务器，临时为管理员账号设置随机密码，并在
`finally` 中恢复原始哈希；通过 worker 创建临时版块/主题；通过 `mcp.php` 驱动真实 MCP
操作（锁定/解锁、置顶/普通、移动、拆分、合并帖子、合并主题、fork、删除/恢复主题、
删除/恢复单篇帖子以及删除/恢复首帖）以及通过 `posting.php` 上传和删除真实附件；
通过 worker 的 `favorite_load`/`favorite_save` 对 `phpbb_bookmarks` 做收藏读写及主题重定根校验；
通过 worker 的 `friend_load`/`friend_save` 对 `phpbb_zebra` 做好友读写校验（添加/加载、无效添加、删除、混合变更、foe 转为好友，以及移除好友后保留 foe 行）；
通过临时 phpBB 会话和自定义 `load_online_time` 窗口校验 `online_list`（唯一 IP 游客统计、
隐藏会话过滤、uid 去重及 `session_page` 动作映射）；通过临时更新 `phpbb_users` 校验 `user_list`
的排序、`user_type` 过滤及字段/生日映射；并校验数据库状态和 worker 变更流。当
`<lbbs-root>/src/bbsd` 存在时，它还会启动一个临时 LBBS 运行时，检查 loader 是否正确
应用 reroot/merge 且没有错误。随后它会删除测试数据行、附件文件、变更日志行和临时版块。测试
需要 `requests` 和 `beautifulsoup4`。如果存在 `install/` 目录，测试期间会临时重命名，
结束后恢复。使用 `--skip-bbsd` 可跳过 loader 运行时部分，使用 `--lbbs-root`/`--bbsd`
可指向一个构建产物。

phpBB 后端的独立终端端到端测试（`tests/test_e2e_phpbb`）说明见
[LBBS 仓库](https://github.com/leafok/lbbs) 的 `PHPBB.md`「端到端测试」一节。

## 许可证

- 本仓库（包括 `ext/` 和 `bin/lbbs-worker.php`）采用 **GPL-2.0-only** 许可证
  （根目录 `LICENSE`）。
  worker 和扩展运行在 phpBB 的 GPL-2.0-only 代码内或依赖其代码。
- LBBS 本身采用 GPL-3.0-or-later。保持进程/API 边界；不要将 GPLv3 的 LBBS 代码
  复制到 phpBB 扩展中。
