# StarCarefree Spark AI Analyzer

基于 **PHP 8.2+ 原生架构 + 零构建 MC SaaS 工作台** 的 Minecraft 服务器性能诊断平台。服主只需粘贴 `https://spark.lucko.me/{code}` 链接，系统即通过安全服务端抓取、协议级调用树解剖、JVM/配置审计、确定性证据链与 AI 校对生成中英文双视角诊断报告，并支持优化前后同口径复测对比。

## 技术栈

- **后端运行环境**：PHP 8.2+（零第三方 Composer 依赖，原生 PSR-4 自动加载 + PDO MySQL）
- **数据库**：MySQL 8.0+（9 张核心表，含报告、分析结果、AI 加密配置、13 项系统参数、5 类 Prompt 模板、运行与审计日志及限流计数表）
- **前台与后台 GUI**：原生 PHP 视图模板（`resources/views/`）+ 原生现代 CSS（MC SaaS 工作台主题）+ 原生无构建 JS（SSE 实时流 + SVG 多轨时序图 + 交互式调用树 + XSS-safe Markdown 渲染）
- **安全与认证**：SSRF 严格域名/路径校验、管理员 HttpOnly JWT + CSRF 双重防护、API Key AES-256-GCM 加密存储、分钟/日级 IP 限流

## 目录结构

```text
├── public/                 # Web 唯一对外根目录（index.php 入口、.htaccess、静态资产）
├── app/
│   ├── Core/               # 原生微内核（Autoload、Env、Router、Request、Response、SseStream、Database、Crypto、Validator、View）
│   ├── Http/               # 鉴权/CSRF/限流中间件与公开/后台 API 及页面控制器
│   ├── Services/           # Spark 协议解析与审计、AI 防幻觉校验、SSE 分析管道、报告与后台服务
│   └── Support/            # UUID、安全 JSON、IP 脱敏辅助类
├── resources/views/        # MC SaaS 工作台前后台 PHP 视图模板
├── database/               # MySQL 8 建表脚本（schema.sql）与幂等初始化脚本（seed.php）
├── Prompt/                 # 5 份默认 Prompt 模板源文件
├── bin/                    # 环境自检（check-env.php）与过期清理 CLI（cleanup-reports.php）
├── deploy/                 # Nginx / 1Panel 参考配置（nginx.conf.example）
└── docs/                   # 接口契约文档（api.md）
```

## 核心能力与 `lucko/spark` 协议对齐

- **双端点安全抓取**：默认拉取 `?raw=1` 元数据，识别为 `sampler` / `heap` / `unknown` 时自动补充拉取 `?raw=1&full=true`（HTTP 请求支持 `gzip`/`deflate`/`br` 自动解压，并在解压流阶段校验字节上限；`full=true` 拉取超时自适应放大至 `30s–120s`）。
- **V2 深度解析（Mixin 归因 + 客户端双线程 + 体积瘦身）**：
  - **Mixin 来源归因**：先查 `methodSources` / `lineSources`，命中通用源或缺失具体来源时识别标准 Mixin/MixinExtras 合成方法（如 `handler$zoc000$iris$injectMidBlock` → `iris`、`wrapMethod$...$render_profiler$...` → `render_profiler`）。
  - **客户端双线程识别**：自动识别 `platformType === 'client'`，区分 `Render thread`（渲染线程，`msPerTick` 置空避免服务端 TPS 误除）与 `Server thread`（集成服务端），输出 `primaryThreadRole`、`renderSummary` / `serverSummary`，前端调用树与报告均切换为双视角展示。
  - **全树热点与模组聚合排行**：剥离 `Unsafe.park` / `LockSupport.park` / `epollWait` 等空闲等待帧，生成 `sourceBreakdown`（模组/插件含子调用与自身耗时排行及代表方法）与 `topSelfMethods[].attributionPath`（过滤样板帧的上游归因链）。
  - **MSPT 双口径与报告瘦身**：区分 `sampleMax`（本次采样窗口峰值）与 `historicalMax5m`（采样前 5 分钟历史峰值），避免历史瞬时波动误判；按活跃度排序线程、折叠 `idleOnly` 休眠线程、对 `tree` 节点做预算裁剪与稀疏 `windowWeights` 压缩，显著缩减大报告存储体积。
- **双协议 AI 路由与防幻觉校对**：原生支持 OpenAI `/chat/completions` 与 Anthropic `/v1/messages`（含 Command Code 智能路由），配合 `EvidenceGuard` 强制核验 `evidence_id`、栈编号与实测误差 `< 0.15`；AI 未启用或校验失败时平滑降级为纯规则中文报告。
- **GC 双口径分离**：严格区分 `platformStatistics.gc`（采样期/开服后增量）与 `systemStatistics.gc`（JVM 启动累计 `uptime`），绝不将累计 GC 误判为当前卡顿主因。
- **JVM 与服务端配置审计**：自动审计 `-Xms/-Xmx` 对齐、物理内存超配、Swap 占用、G1/ZGC 标志，以及 `server.properties`、`paper-world-defaults.yml`、`spigot.yml`、`bukkit.yml`、`purpur.yml` 关键阈值。
- **AI 反幻觉校对（EvidenceGuard）**：强制 AI 仅引用真实 `evidence_id`、有效栈编号与绝对误差 `< 0.15` 的实测数值；AI 未启用或校验失败时自动平滑降级为纯规则中文报告。
- **同口径复测对比**：对比两份已完成报告时先核查报告类型、采样模式、采样间隔、在线人数与调用树完整性，再量化输出 TPS/MSPT 与主线程关键方法 `Self%` 变化。

## 环境要求

- **PHP**：8.2 或更高版本
- **PHP 扩展**：`pdo_mysql`、`curl`、`openssl`、`mbstring`、`json`、`zlib`
- **数据库**：MySQL 8.0+
- **Web 服务器**：1Panel（OpenResty + PHP 8.2）、Nginx + PHP-FPM、Apache（已内置 `public/.htaccess`）或本地开发 `php -S`

## 快速部署步骤（本地 / 常规环境）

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

---

## 1Panel 面板生产部署指南

1Panel 基于 Docker 容器编排 OpenResty、PHP 与 MySQL，部署本项目时请重点留意 **运行目录设 `public`**、**容器间数据库主机名** 与 **SSE 关闭缓冲** 三项关键配置。

### 1. 安装基础应用

在 1Panel「应用商店」安装：
- **OpenResty**
- **MySQL**（选择 `8.0` 及以上版本）

### 2. 创建 PHP 8.2 运行环境

1. 进入 1Panel「网站 → 运行环境 → PHP → 创建运行环境」。
2. **版本** 选择 `PHP 8.2`（或 `8.3`）。
3. **扩展** 务必包含：`pdo_mysql`、`curl`、`openssl`、`mbstring`、`zlib`（`json` 为 PHP 8.2 内置）。
4. 创建后等待容器处于「运行中」状态。

### 3. 创建 MySQL 数据库

1. 进入「数据库 → MySQL → 创建数据库」，字符集选择 **`utf8mb4`**，记下数据库名、用户名与密码。
2. **重要**：在 1Panel 容器网络下，PHP 容器与 MySQL 容器隔离，**`DB_HOST` 不能填 `127.0.0.1`**，应填写 1Panel 中 MySQL 应用的**容器名称/服务名**（默认通常为 `mysql`，可在「容器」或数据库「连接信息」的「容器连接」中查看）。

### 4. 创建 PHP 站点并上传源码

1. 进入「网站 → 创建网站 → 运行环境」，选择刚刚创建的 PHP 8.2 运行环境，填写你的域名并创建。
2. 通过 SSH 或 1Panel 文件管理，将本仓库代码拉取/上传到该站点的网站目录（通常为 `/opt/1panel/apps/openresty/openresty/www/sites/<你的域名>/index/`）：
   ```bash
   cd /opt/1panel/apps/openresty/openresty/www/sites/<你的域名>/index
   git clone <你的仓库地址> .
   ```
3. 点击站点进入设置 → **「网站目录」**：将 **运行目录** 修改为 **`public`** 并保存（不要留在 `/`）。

### 5. 配置 `.env`

在站点源码目录复制 `.env.example` 为 `.env`：

```bash
cp .env.example .env
```

按实际填写以下关键配置：

```env
APP_ENV=production
APP_DEBUG=false

# 容器内连接 1Panel MySQL 请填容器连接名（通常为 mysql），勿填 127.0.0.1
DATABASE_URL="mysql://你的库用户:你的库密码@mysql:3306/spark_ai_analyzer"
DB_HOST=mysql
DB_PORT=3306
DB_NAME=spark_ai_analyzer
DB_USER=你的库用户
DB_PASS=你的库密码
DB_CHARSET=utf8mb4

# 以下密钥请生成随机强密钥（可使用 php -r "echo base64_encode(random_bytes(32)) . PHP_EOL;"）
APP_ENCRYPTION_KEY="替换为32字节Base64密钥"
APP_JWT_SECRET="替换为至少32位随机字符串"
IP_HASH_SALT="替换为至少16位随机字符串"

CORS_ORIGIN="https://你的域名"
DEFAULT_ADMIN_USERNAME="admin"
DEFAULT_ADMIN_PASSWORD="改为强密码"
```

### 6. 在 PHP 容器内自检并初始化数据库

进入 1Panel「容器」页面，找到 PHP 8.2 运行环境容器并点击「终端」（或在宿主机执行 `docker exec -it <PHP容器名> sh`），进入站点代码目录（容器内路径通常为 `/www/sites/<你的域名>/index`）：

```bash
cd /www/sites/<你的域名>/index
php bin/check-env.php
php database/seed.php --init-schema
```

确认两步全部输出 `[OK]` 与初始化成功信息。

### 7. 配置伪静态与 SSE 流关闭缓冲（关键）

1. 在 1Panel 站点管理中打开 **「伪静态」**，填入以下路由重写规则并保存：
   ```nginx
   location / {
       try_files $uri $uri/ /index.php?$query_string;
   }
   ```
2. 打开站点 **「配置文件」**（OpenResty Nginx 配置）：
   - 查看配置里 1Panel 为当前站点自动生成的 `fastcgi_pass` 地址（一般类似 `127.0.0.1:9000` 或 `1Panel-php8-xxxx:9000`）；
   - 在 `server { ... }` 块内增加隐藏文件保护与 SSE 专属段落（**把下面示例中的 `fastcgi_pass` 替换成你配置文件里已有的那个地址**）：
   ```nginx
   location ~ /\. {
       deny all;
       return 404;
   }

   location ~ ^/api/public/reports/[^/]+/stream$ {
       gzip off;
       fastcgi_buffering off;
       proxy_buffering off;
       fastcgi_read_timeout 300s;
       include fastcgi_params;
       fastcgi_param SCRIPT_FILENAME $document_root/index.php;
       fastcgi_param SCRIPT_NAME /index.php;
       fastcgi_pass <替换为当前站点配置中已有的fastcgi_pass地址>;
   }
   ```
   - 保存后 1Panel 会自动重载 OpenResty，这样提交 Spark 链接后 6 阶段 SSE 实时进度条即可毫秒级响应。

### 8. 开启 HTTPS 与定时清理（推荐）

- **HTTPS**：在 1Panel「网站 → HTTPS」中申请 Let's Encrypt 免费证书并开启「强制 HTTPS」。
- **定时清理过期报告**：在 1Panel「计划任务 → 创建计划任务（Shell 脚本）」，设置每日执行一次：
  ```bash
  docker exec <PHP容器名> php /www/sites/<你的域名>/index/bin/cleanup-reports.php
  ```

### 9. 首次登录与配置 AI

1. 浏览器访问 `https://<你的域名>/admin/login`，使用 `.env` 中的默认管理员账号密码登录。
2. 立即进入「修改密码」更换默认密码。
3. 进入「AI 配置」，填写模型服务参数并点击「测试连通性」验证通过后开启启用开关即可：
   - **OpenAI / DeepSeek / Qwen / Kimi 等兼容服务**：选择对应服务商或 `custom`，自动请求 `/chat/completions`。
   - **Anthropic 原生接口**：选择 `anthropic`（或 Base URL 以 `/messages` 结尾），自动请求 `/v1/messages`（使用 `x-api-key` 与 `anthropic-version` 请求头）。
   - **Command Code（`commandcode`）**：填写 Command Code 网关地址与统一 API Key；当模型名包含 `claude` 时自动路由至 `/v1/messages`（携带 `Authorization: Bearer` 认证），OpenAI / DeepSeek / Qwen / Kimi 等其他模型自动路由至 `/chat/completions`。

## 相关文档

- [`docs/api.md`](docs/api.md) — 全部公开/后台 API 接口、SSE 事件流、错误码与数据结构契约
- [`deploy/nginx.conf.example`](deploy/nginx.conf.example) — 完整 Nginx 生产配置参考
