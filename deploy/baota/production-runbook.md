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
运行时只注入审核员密码和内容接口令牌的摘要，数据库使用本站专用连接凭据。正式接口只允许读取栏目和文章、保存草稿、提交审核；不能直接发布。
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

## ChatGPT 接入：当前状态与下一步

服务器端 REST 内容接口已完成 HTTPS、鉴权、创建草稿、提交审核和后台退回联调。
公开接口定义：https://ns.315credit.org/actions/openapi.json

**ChatGPT 账户端尚未激活。服务器接口通过不等于对话端工具已连接。**

Plugin Creator 已安装，私有插件已创建：
https://chatgpt.com/plugins/plugins_6b179592c0b48191bc48388f93363c00

标准 MCP 连接已实现，复用现有 API 路由及内容授权：
https://ns.315credit.org/api.php?resource=mcp

插件只包含连接配置和操作指引，不含密钥。需在该插件连接窗口填写服务器 credentials.json 的 API_TOKEN；不要发送到聊天。连接完成后还需核验来自 ChatGPT 的真实调用。
本次浏览器扩展连接上下文不可用，服务器代码通过既有 GitHub 自动部署机制更新。公网部署核验和账号连接状态以实际测试结果为准。

根据 2026-12-08 核验的 OpenAI 官方说明：

- 个人账户已不能新建或发布新的自定义 GPT。
- 自定义 GPT 标准退役日期为 2026-12-11；部分账户或工作区时间不同，以账户通知为准。
- 新工作流应按账户可用选项使用插件。旧 GPT 的自定义 Action 不会自动迁移为插件工具。
- REST OpenAPI 与 MCP 分别保留。插件使用上述 resource=mcp 标准 Streamable HTTP 端点；原 REST 接口继续兼容。

官方依据：

- https://help.openai.com/en/articles/11325361-troubleshooting-gpts
- https://help.openai.com/en/articles/20001519-custom-gpt-retirement-and-migration-faq
- https://help.openai.com/en/articles/20001256-plugins-in-chatgpt
- https://developers.openai.com/api/docs/guides/custom-mcp-server

### 已有且未迁移 GPT 的临时兼容方式

仅当账户仍可编辑已有 GPT 时，可在其中添加 Action，导入上述 OpenAPI URL。
认证选择 API Key / Bearer，密钥取服务器 credentials.json 的 API_TOKEN。
先测试 listCategories，再创建草稿、修改和提交审核。
这只是已有 GPT 的兼容方案，不代表已经完成配置，也不作为新工作流的长期方案。

### 内容助手应遵循的行为

- 更新前先读取栏目和已有文章的最新版本。
- 保留用户原意，不虚构机构授权、政策或活动完成状态。
- 409 冲突时重新读取，不覆盖他人的更新。
- 仅在用户明确要求时提交审核；返回文章编号、版本和状态。
- 接口不能发布，正式发布由后台审核员核验完成。
- 不把令牌写进指令、公开文件、源码仓库或聊天示例。
- 向 ChatGPT 保存凭据或授权访问之前，确认该账户端授权，不扩大已部署接口的权限。

## MCP 工具与验证

插件提供 list_categories、list_articles、get_article、create_draft、update_draft、submit_for_review 六个工具，不提供发布、删除或服务器管理。
读写继续使用当前内容令牌，所有业务修改都经过既有版本控制和审计事务。

GitHub Actions 的隔离 MySQL 验收已通过原有业务流程、MCP 鉴权、Origin 检查、消息生命周期、工具识别、草稿编辑、版本冲突和审核隔离。
bin/mcp-sdk-smoke.py 进一步使用官方 Python MCP SDK 验证协议互操作。
公网探针 .github/workflows/live-content-connection.yml 不使用生产密钥，仅检查 TLS、版本和 MCP 端点未授权响应；不读取或修改生产文章。

## 验收证据

服务器 /www/server/ns-fitness/ 内保存：

- qa-results.log：隔离业务测试结果。
- production-acceptance.json：正式接口和后台审核验证。
- restore-verification.json：备份校验及隔离数据库恢复验证。
- cutover-results.json：HTTPS 页面切换检查。
- other-vhosts-before.json：其他原有虚拟主机配置校验基线。
- last-deploy.json：代码版本、备份和部署状态。

原站七个 HTML 模板逐个比对一致。CSS 唯一差异为原远程主图改用同一图片的本地地址；原站目录和首次备份均保留。17 个公开页面和功能入口检查通过，后台登录与正式接口链路通过，定时任务已自行部署主分支更新。
