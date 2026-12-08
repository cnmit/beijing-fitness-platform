# 北京市全民健身公共服务管理平台 V3.0

当前版本覆盖内容运营、旧站页面迁移、赛事报名、场馆预约、指导员档案及其积分台账。原站演示内容在页面上统一标注。另有区级指导员管理、党建活动及高校 AI 体育公开栏目。高校外部 AI 系统须取得校方接口规范和联调授权后接入。

## 安装和访问

1. 使用 PHP 8.3 或 8.4，启用 DOM、Session 和 PDO MySQL。数据库使用 MySQL 8.0 或以上，字符集使用 utf8mb4。
2. 在独立的 `beijing_fitness` 库执行 `db/schema.sql`。初始化账户执行 DDL。运行账户仅在这个库中配置 SELECT、INSERT、UPDATE。审计表的运行账号可进一步限制为 SELECT、INSERT。
3. 设置 `FITNESS_DB_HOST`、`FITNESS_DB_PORT`（默认 3306）、`FITNESS_DB_USER`、`FITNESS_DB_PASSWORD`。设置 `FITNESS_ADMIN_PASSWORD_HASH` 为用 PHP `password_hash` 生成的密码摘要。设置 `FITNESS_API_TOKEN_SHA256` 为随机 API 令牌的 SHA-256 十六进制摘要。把实际凭据通过服务器密钥配置注入。
4. 开发环境可从项目根目录运行 `FITNESS_LOCAL_HTTP=1 php -S 127.0.0.1:3000 -t public router.php`。生产使用 Nginx 和 PHP-FPM，站点根目录指向 `public/`，将旧 HTML 路由交由 `index.php`，将 `/admin/` 和 `/api.php` 明确映射。启用 HTTPS 和登录、接口限流，将 Authorization 请求头传给 PHP-FPM。生产环境保持安全 Cookie 默认设置。
5. 访问 `/admin/index.php`，登录后可编辑网站名称、主标题、简介、导航显示文本、页脚说明和备案信息。空字段使用原版默认内容。内容区域可保存草稿、提交、退回、发布或撤回。审核员核对内容及统计来源后才能勾选已核验。未核验发布内容显示演示标记。

## 赛事报名与场馆预约

后台按北京时间创建赛事或单独的场馆时段，填入已核实的名称、开始时间和可批准名额。访问者从旧站赛事、报名或场馆页面进入申请页。提交后使用随机查询码查询本人申请。后台可通过、拒绝或取消申请。通过操作锁定对应时段并检查名额，取消后释放名额。已批准的赛事申请可由后台登记签到和成绩，申请人用原查询码查看。已签到申请不能取消。场馆时段须关联场馆资源并填写结束时间。后台和预约页展示时段，同一资源禁止重叠，允许首尾相邻。迁移前已有的场馆时段可以继续预约，运营员须在排期时核对该批未绑定资源的旧时段。当前版本未接入手机号验证。

## 指导员与积分

后台录入指导员的公开名称、所属区和专长。新档案默认隐藏，核验后启用公开显示。后台按业务编号记录加分或扣分，同一指导员的相同编号只入账一次。冲正使用新的业务编号，保留原记录。公开名录和积分排行只展示已启用档案。积分榜按正积分累计值排序，区级汇总只统计已公开的指导员。区级账号可管理本区档案及积分，市级后台负责公开审核。指导员派单流程见下文。

## 区级账号、党建与高校 AI 体育

- 服务器管理员在应用环境中运行 `php bin/create-district-staff.php 账号 行政区`，通过标准输入提供初始密码。区级登录入口为 `/admin/district.php`。后台每次请求检查账号启用状态，区级权限仅覆盖本区指导员档案和积分。登录生产环境前，为区级后台路径同样配置限流。
- 后台可选择「党建活动」创建专用报名时段。公开报名和查询路径为 `/service.php?kind=party`。党建活动可审核、签到并登记成绩。党建公告走常规草稿发布流程。
- 高校 AI 体育栏目仅展示人工审核发布的高校内容与 HTTPS 服务链接。当前功能不需要校方令牌。数据收发、身份联通与真实 AI 能力须在校方授权后联调。

## 内容接口

生产环境使用 HTTPS，发送 `Authorization: Bearer <token>`。写入请求使用 JSON。对象中的 `id` 和 `version` 用于查询文章及控制并发写入。

| 操作 | 请求 | 字段 |
| --- | --- | --- |
| 查询栏目 | GET /api.php?resource=categories | 无 |
| 查询内容及状态 | GET /api.php?resource=articles&id=编号 | 无 |
| 创建草稿 | POST /api.php?resource=articles | category_id、title、body、media_kind、media_url |
| 修改 | PATCH /api.php?resource=articles&id=编号 | version 和全部草稿字段 |
| 提交审核 | PATCH /api.php?resource=articles&id=编号 | action 为 submit，附当前 version |

`media_kind` 可为 none、image、video 或 link。图片、视频和网页使用 HTTPS 地址。视频地址应能直接播放。API 返回 401 表示令牌无效，403 表示操作超出权限，409 表示状态或版本已变化。发布由人工审核员在后台完成。每次草稿保存和状态变化都在事务中记录审计事件。API 支持接入 ChatGPT 的内容写入流程，实际 ChatGPT Actions 尚待生产域名与凭据接入后配置和验证。

## 备份与切换

核实目标虚拟主机后，先备份现网文件、该站点 Nginx 配置和数据库，记录哈希并独立解包。用单独目录部署候选版本，验证旧页路由、所有留存图片、TLS、账户授权、草稿不可见、审核和两次数据库快照。切换前记录当前站点根目录与配置版本，执行 Nginx 配置检查。需要回滚时恢复之前的根目录和虚拟主机配置，保留新库以免丢失切换后写入。数据库回滚应先核对切换后的新增记录，再在隔离环境演练恢复。

## 指导员派单

市级后台和区级工作台可向已核验的指导员派发服务事项。区级工作台限本区管理。建单后把仅显示一次的查询码交给指定指导员。指导员在 `/assignment.php` 查询，接单或退单，接单后可提交服务记录。管理人员确认后结单。查询码仅通过表单提交，数据库保存摘要。请在真实部署的 HTTPS 站点使用。

## ChatGPT Actions 配置

将 `docs/chatgpt-actions.openapi.json` 导入 Actions，认证类型选 API Key，方式选 Bearer。使用独立内容令牌，服务端只配置 `FITNESS_API_TOKEN_SHA256`。测试环境请在导入前修改架构内的服务器域名。Actions 只能查询、创建草稿、修改和提交人工审核。内容发布须由后台审核员执行。

## ChatGPT 私有内容插件

已创建的私有插件：[全民健身网站内容助手](https://chatgpt.com/plugins/plugins_6b179592c0b48191bc48388f93363c00)。

连接地址为 `https://ns.315credit.org/api.php?resource=mcp`，使用 Streamable HTTP 和 Bearer 认证。
插件配置和源码位于 `integrations/chatgpt/ns-fitness-content/`；其中不含凭据。用户在插件安全连接界面填写本站 `API_TOKEN`，不要把令牌写入插件或提交仓库。

该连接提供栏目查询、文章列表与详情、创建草稿、修改草稿和提交后台审核，不提供直接发布、删除或服务器管理。安装和连接后，需再核验来自 ChatGPT 的真实工具调用，不能仅凭插件创建成功就宣称已连接。

`bin/mcp-smoke.py` 与 `bin/mcp-sdk-smoke.py` 分别验证协议边界和官方 Python MCP SDK 兼容性。GitHub Actions 使用隔离 MySQL 测试，不使用生产凭据。公网探针只验证 TLS 和未授权响应，不读写生产文章。
