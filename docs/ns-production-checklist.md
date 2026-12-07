# ns.315credit.org 生产切换清单

当前状态：现网静态首页可访问；服务器目录、PHP-FPM 套接字、数据库及部署权限尚未核实。不得把示例路径直接当作现网路径。

1. 宝塔面板核实域名对应的虚拟主机、证书、运行目录、PHP 版本及数据库版本；备份旧站、Nginx 配置及已有数据库，验证备份可读。
2. 在独立候选目录克隆本仓库，经审核后检出指定提交。不要覆盖旧站。将站点根目录设为候选版本 public/，不公开仓库根目录。
3. PHP 8.3/8.4 启用 DOM、PDO MySQL、Session；创建独立 beijing_fitness 数据库，使用初始化账号导入 db/schema.sql。已有数据库先备份并核对结构。运行账号限制为业务所需权限。
4. 通过独立 FPM pool 注入 FITNESS_DB_HOST、FITNESS_DB_PORT、FITNESS_DB_USER、FITNESS_DB_PASSWORD、FITNESS_ADMIN_PASSWORD_HASH、FITNESS_API_TOKEN_SHA256。不要将凭据提交到 GitHub。不要在生产设置 FITNESS_LOCAL_HTTP=1。
5. 参考 deploy/nginx-locations.conf.example；替换实际路径和套接字，合并现有 TLS 配置，避免重复 location 与泛 PHP 路由，配置管理员登录、报名及接口限流。nginx -t 通过后才允许 reload。
6. 在独立测试域名和测试库执行 PHP 语法检查及 bin/smoke.py；使用测试令牌 FITNESS_TEST_TOKEN、测试密码 FITNESS_TEST_ADMIN_PASSWORD、FITNESS_TEST_URL。此脚本写入测试记录，不在生产库运行。
7. 验证前台原有七条路径、样式图片、后台登录、草稿审核、报名和预约、区级权限、指导员派单、API 未授权拒绝、敏感文件不可访问。原站演示数字不得作为真实官方统计。
8. 备份当前虚拟主机配置后切换正式域名，保留旧站目录，验证 HTTPS 与核心页面。失败则恢复原配置并 reload；保留新数据库，避免丢失切换后的写入。
9. 正式站稳定后，再配置 GitHub 至服务器的只读部署凭据、固定提交发布、人工批准及回滚。不得让公开仓库持有生产密码。
10. ChatGPT 内容接口导入 docs/chatgpt-actions.openapi.json，使用独立 Bearer 令牌；仅允许草稿和提交审核，发布由后台审核员执行。

验收记录：候选提交、测试域名、PHP/MySQL 版本、配置检查结果、备份位置、测试结果、切换时间、回滚点、责任人。未实际检查的项目标注待验证。
