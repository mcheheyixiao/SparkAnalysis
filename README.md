# StarCarefree Spark AI Analyzer

基于 **PHP 8.2+ 原生架构 + 零构建 MC SaaS 工作台** 的 Minecraft 服务器性能诊断平台。服主只需粘贴 `https://spark.lucko.me/{code}` 链接，系统即通过安全服务端抓取、协议级调用树解剖、JVM/配置审计、确定性证据链与 AI 校对生成中英文双视角诊断报告，并支持优化前后同口径复测对比。

## 技术栈

- **后端运行环境**：PHP 8.2+（零第三方 Composer 依赖，原生 PSR-4 自动加载 + PDO MySQL）
- **数据库**：MySQL 8.0+（9 张核心表，含报告、分析结果、AI 加密配置、13 项系统参数、5 类 Prompt 模板、运行与审计日志及限流计数表）
- **前台与后台 GUI**：原生 PHP 视图模板（`resources/views/`）+ 原生现代 CSS（MC SaaS 工作台主题）+ 原生无构建 JS（SSE 实时流 + SVG 多轨时序图 + 交互式调用树 + XSS-safe Markdown 渲染）
- **安全与认证**：SSRF 严格域名/路径校验、管理员 HttpOnly JWT + CSRF 双重防护、API Key AES-256-GCM 加密存储、分钟/日级 IP 限流

## 核心能力与 `lucko/spark` 协议对齐

- **双端点安全抓取**：默认拉取 `?raw=1` 元数据，识别为 `sampler` / `unknown` 时自动补充拉取 `?raw=1&full=true` 完整调用树并兼容 `childrenRefs` 节点池与内联 `children`。
- **全树自耗时（Self%）索引**：严格剥离 `Unsafe.park` / `LockSupport.park` / `epollWait` 等空闲等待帧，按 `methodSources -> lineSources -> classSources -> 包名` 优先级归因来源，支持交互式线程切换、按窗口权重重算与搜索筛选。
- **GC 双口径分离**：严格区分 `platformStatistics.gc`（采样期/开服后增量）与 `systemStatistics.gc`（JVM 启动累计 `uptime`），绝不将累计 GC 误判为当前卡顿主因。
- **JVM 与服务端配置审计**：自动审计 `-Xms/-Xmx` 对齐、物理内存超配、Swap 占用、G1/ZGC 标志，以及 `server.properties`、`paper-world-defaults.yml`、`spigot.yml`、`bukkit.yml`、`purpur.yml` 关键阈值。
- **AI 反幻觉校对（EvidenceGuard）**：强制 AI 仅引用真实 `evidence_id`、有效栈编号与误差 < 15% 的实测数值；AI 未启用或校验失败时自动平滑降级为纯规则中文报告。
- **同口径复测对比**：对比两份已完成报告时先核查报告类型、采样模式、采样间隔、在线人数与调用树完整性，再量化输出 TPS/MSPT 与主线程关键方法 `Self%` 变化。

## 环境要求

- **PHP**：8.2 或更高版本
- **PHP 扩展**：`pdo_mysql`、`curl`、`openssl`、`mbstring`、`json`、`zlib`
- **数据库**：MySQL 8.0+
- **Web 服务器**：Nginx + PHP-FPM、Apache（已内置 `public/.htaccess`）或本地开发 `php -S`

## 快速部署步骤

### 1. 配置环境变量

```bash
cp .env.example .env
```

编辑 `.env` 并配置数据库连接与安全密钥（`APP_ENCRYPTION_KEY` 必须为 32 字节 Base64 密钥，`APP_JWT_SECRET` 至少 32 个字符）：

```bash
php -r "echo base64_encode(random_bytes(32)) . PHP_EOL;"
```

### 2. 初始化数据库与默认数据

使用内置脚本一键导入 `database/schema.sql` 并写入默认管理员账号、13 项系统参数、AI 占位配置与 5 类默认 Prompt 模板：

```bash
php database/seed.php --init-schema
```

也可先手动导入表结构再执行填充：

```bash
mysql -u root -p spark_ai_analyzer < database/schema.sql
php database/seed.php
```

> 首次登录管理后台（`/admin/login`）后，请及时在「修改密码」页面更改 `.env` 中设置的默认管理员密码。

### 3. 运行环境自检

```bash
php bin/check-env.php
```

所有检查项输出 `[OK]` 且退出码为 `0` 即代表环境就绪。

### 4. 启动服务

- **本地开发调试**：

```bash
php -S 127.0.0.1:8080 -t public public/index.php
```

- **Nginx + PHP-FPM 生产部署**：
  - 参考 [`deploy/nginx.conf.example`](deploy/nginx.conf.example)，将站点根目录指向 `public/`。
  - 确保针对 `/api/public/reports/:id/stream` SSE 接口关闭 `fastcgi_buffering` 与 `gzip`，保证 6 阶段进度实时推送。
- **Apache 生产部署**：
  - 将 `DocumentRoot` 指向 `public/`，启用 `mod_rewrite`，[`public/.htaccess`](public/.htaccess) 已内置伪静态与 `Authorization` 请求头透传规则。

### 5. 定时清理过期报告（可选）

可通过系统 Crontab 定期清理超过保留天数的历史报告：

```bash
php bin/cleanup-reports.php
```
