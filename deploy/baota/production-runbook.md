# ns.315credit.org 生产运行与验收说明

## 已部署的服务

- 网站：https://ns.315credit.org/
- 审核后台：https://ns.315credit.org/admin/index.php
- 内容接口文档：https://ns.315credit.org/actions/openapi.json
- 版本标记：https://ns.315credit.org/release.json
- 源码仓库：cnmit/beijing-fitness-platform，main 分支。
- 生产数据库：ns_fitness；验收数据库：ns_fitness_qa；均使用服务器本地数据库实例。
- PHP：独立 PHP 8.4 FPM 服务 ns-fitness-php.service。
- 发布目录：/www/wwwroot/ns-releases/current/public，current 指向不可变的提交版本目录。

## 登录与密钥

审核后台只需输入审核员密码。服务器管理员通过宝塔查看：
/www/server/ns-fitness/credentials.json

字段 ADMIN_PASSWORD 为审核员密码，API_TOKEN 为专用内容接口令牌。
该文件仅 root 可读，位于网站目录之外；请勿上传 GitHub，也不要通过网站对外提供。
运行时只注入密码和令牌的摘要。正式接口只允许读取栏目和文章、保存草稿、提交审核；不能直接发布。
接口创建的测试记录已退回，未公开展示。正式内容由后台核验后发布。

## GitHub 自动发布

ns-fitness-sync.timer 每五分钟启动 ns-fitness-sync.service。
同步方向为 GitHub main → 网站代码。后台内容保存在 MySQL，不被源码同步覆盖。
服务器不保存 GitHub 写入令牌，也不把数据库、密码、接口令牌或服务器日志提交到仓库。

更新过程：

1. 从固定仓库解析 main 的完整提交 SHA，并下载该提交的代码。
2. 拒绝不安全归档路径及链接，对下载大小和解包大小设上限。
3. 检查 PHP 语法，以网站运行用户验证数据库连接。
4. 表结构与当前版本不一致时停止自动发布，等待人工处理迁移。
5. 备份当前代码、本站 Nginx 配置和本站数据库，并记录 SHA-256。
6. 原子切换 current，只重启本站独立 PHP 服务。
7. 验证 HTTPS 页面、接口未授权响应和版本标记；失败时恢复上一目录。

常用命令：

```sh
systemctl list-timers ns-fitness-sync.timer
systemctl status ns-fitness-php.service
journalctl -u ns-fitness-sync.service -n 30 --no-pager
systemctl start ns-fitness-sync.service
```

部署脚本固定安装在 /www/server/ns-fitness/sync.py。
自动更新不会执行仓库中的部署钩子，也不会自动替换这个 root 管理的脚本。

## 备份与回滚

首次静态站文件、Nginx 和重写配置备份：
/www/backup/ns-deploy-20261208-050342

之后每次代码切换前的备份：
/www/backup/ns-fitness/时间戳

最近一次部署状态：
/www/server/ns-fitness/last-deploy.json

代码回滚应先停止同步计时器，核对 last-deploy.json 中的 previous 和 backup，
将 current 原子切回上一版本，再重启 ns-fitness-php.service。
数据库不随代码回滚，以保留上线后新增内容；数据库恢复前必须先另做当前快照。

恢复最初静态站时，先停同步任务，恢复首次备份中的 nginx.conf 至本站虚拟主机配置，
执行 Nginx 配置检查，再平滑加载。原静态站目录 /www/wwwroot/ns.315credit.org 保留。

## ChatGPT Actions 配置

1. 在你自己的私有 GPT 中添加 Action，导入上述公开 OpenAPI 文档 URL。
2. 认证选择 API Key / Bearer，填入服务器 credentials.json 的 API_TOKEN。
3. 先测试 listCategories，再创建草稿、修改和提交审核；确认返回文章编号和版本。
4. 发布由后台审核员完成。不要把令牌写入 GPT 指令或公开说明。

推荐指令：

> 你是 ns.315credit.org 的内容运营助手。用户要求更新网站时，先读取栏目，按用户内容创建或修改草稿。保存前保留原意，不虚构机构授权、政策或活动完成状态。修改前读取最新版本；409 冲突时重新读取，不能覆盖他人的更新。仅在用户明确要求时提交审核。接口不提供直接发布；返回文章编号、版本和状态，并提醒后台审核。未经确认不要改变原站设计、栏目或既有内容。

服务器接口已完成 HTTPS、鉴权、创建草稿、提交审核和后台退回联调。
ChatGPT 配置页在本次操作中被浏览器安全策略阻止，因此 GPT 端的导入、令牌保存和 Action 调用仍需在用户端完成后验收；不能把服务器接口通过等同于 GPT 端已激活。

## 验收证据

服务器 /www/server/ns-fitness/ 内保存：

- qa-results.log：隔离业务测试结果。
- production-acceptance.json：正式接口和后台审核验证。
- restore-verification.json：备份校验及隔离数据库恢复验证。
- cutover-results.json：HTTPS 页面切换检查。
- other-vhosts-before.json：其他原有虚拟主机配置校验基线。
- last-deploy.json：代码版本、备份和部署状态。

原站七个 HTML 模板在迁移前逐个比对一致，原站目录和首次备份均保留。
