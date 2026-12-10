# StarCarefree Spark AI — 前后端接口与路由契约文档

> 本文档对齐 **PHP 8.2+ 原生后端 + MC SaaS 工作台前端**（`public/index.php`、`App\Core\AppException`、`PublicApiController`、`AdminApiController`、`SparkNormalizer` schemaVersion 3）。  
> 后端严格执行 SSRF 防护、AI 输出防幻觉校验与密钥加密，不暴露原始 API Key 明文与未脱敏系统日志。

---

## 1. Base URL

- **本地开发（`php -S`）**：`http://127.0.0.1:8080`
- **生产环境**：`https://<你的域名>`

所有 JSON/SSE 接口均以 `/api/` 开头。每个响应默认附带 `X-Request-Id` 响应头。

---

## 2. 统一响应格式

### 成功响应

```json
{
  "success": true,
  "data": { ... }
}
```

### 错误响应

```json
{
  "success": false,
  "error": {
    "code": "ERROR_CODE",
    "message": "人类可读的中文错误信息",
    "requestId": "uuid-v4",
    "detail": { ... }
  }
}
```

`detail` 仅在部分校验错误或调试开启时返回。

---

## 3. 错误码一览（对齐 `AppException::STATUS_MAP`）

| 错误码 | HTTP 状态 | 说明 |
|---|---:|---|
| `INVALID_SPARK_URL` | 400 | spark 链接格式无效或协议/域名不合法 |
| `SPARK_CODE_NOT_FOUND` | 400 | 链接路径中无法提取有效的 spark 报告 ID |
| `INVALID_REPORT_QUERY` | 400 | 报告查询、对比或清理参数无效 |
| `INVALID_CURRENT_PASSWORD` | 400 | 修改密码时当前密码错误 |
| `INVALID_PASSWORD_INPUT` | 400 | 新密码强度不满足要求或两次输入不一致 |
| `PASSWORD_UNCHANGED` | 400 | 新密码与原密码相同 |
| `INVALID_SETTINGS_KEY` | 400 | 系统设置包含不在 13 项白名单内的键名 |
| `INVALID_SETTINGS_INPUT` | 400 | 系统设置值类型或数值边界无效 |
| `INVALID_ADMIN_INPUT` | 400 | 后台配置参数校验失败 |
| `INVALID_PROMPT_INPUT` | 400 | Prompt 模板参数无效 |
| `VALIDATION_ERROR` | 400 | 通用请求参数校验失败 |
| `INVALID_CREDENTIALS` | 401 | 用户名或密码错误 |
| `UNAUTHORIZED` | 401 | 未登录、Cookie/Bearer Token 无效或过期 |
| `ACCOUNT_DISABLED` | 403 | 管理员账号已被禁用 |
| `FORBIDDEN` | 403 | 无权访问 |
| `CSRF_INVALID` | 403 | Cookie 会话写请求缺少或无效的 `X-CSRF-Token` |
| `REPORT_NOT_FOUND` | 404 | 分析报告不存在（或非有效 UUID） |
| `NOT_FOUND` | 404 | 路由或目标资源不存在 |
| `METHOD_NOT_ALLOWED` | 405 | HTTP 请求方法不允许 |
| `PAYLOAD_TOO_LARGE` | 413 | 请求体超出限制（例如 `/api/public/analyze` 超过 1KB） |
| `RATE_LIMIT_EXCEEDED` | 429 | 触发分钟级/日级或登录频率限制 |
| `AI_NOT_CONFIGURED` | 500 | AI 服务未配置、未启用或密钥解密失败 |
| `INTERNAL_ERROR` | 500 | 服务器内部错误 |
| `SPARK_FETCH_TIMEOUT` | 502 | 抓取 `spark.lucko.me` 数据超时 |
| `SPARK_REPORT_NOT_FOUND` | 502 | 远端 spark 报告不存在（404） |
| `SPARK_RESPONSE_TOO_LARGE` | 502 | 远端 spark 响应体超过 `sparkRawMaxBytes` / `sparkFullMaxBytes` 上限 |
| `SPARK_RESPONSE_INVALID` | 502 | 远端返回体无法解析为有效 JSON |
| `SPARK_REMOTE_ERROR` | 502 | 远端请求或 SSRF 规则拒绝 |
| `AI_TIMEOUT` | 502 | AI 模型请求超时 |
| `AI_ERROR` | 502 | AI 服务端返回异常 |

---

## 4. 鉴权与 CSRF 安全机制

1. **后台登录（`POST /api/admin/auth/login`）**：
   - 验证成功后，服务端通过 `Set-Cookie` 下发 `HttpOnly` JWT Cookie（`spark_admin_token`）与前端可读 CSRF Cookie（`spark_csrf_token`），并在响应体中返回 `token`、`csrfToken` 和 `user`。
2. **后台受保护接口（除登录外的所有 `/api/admin/*`）**：
   - 支持两种认证方式：浏览器携带 Cookie（同域自动发送）或请求头 `Authorization: Bearer <token>`。
   - 当使用 **Cookie 会话** 发起 `POST` / `PUT` / `PATCH` / `DELETE` 写请求时，必须在请求头携带 `X-CSRF-Token: <csrfToken>`（或在 JSON 请求体中传 `_csrf`）。纯 Bearer API 调用免校验 CSRF。

---

## 5. 健康检查与公开接口

### 5.1 `GET /api/health`

基础服务存活检查（无需认证）。

```json
{
  "success": true,
  "data": {
    "status": "ok",
    "php": "8.2.30",
    "timestamp": "2026-12-10T04:45:00+00:00"
  }
}
```

### 5.2 `POST /api/public/analyze`

提交 `https://spark.lucko.me/{code}` 链接创建分析任务（或命中 TTL 缓存直接复用）。

- **Auth**：公开
- **Body Limit**：`1024` 字节（超限返回 `413 PAYLOAD_TOO_LARGE`）
- **限流**：MySQL 原子计数表实现多进程一致限流（默认 5 次/分钟 + 30 次/天；命中复用不扣减日限额）

**请求体：**

```json
{
  "url": "https://spark.lucko.me/kPy1L2N05S"
}
```

**成功响应（201）：**

```json
{
  "success": true,
  "data": {
    "reportId": "550e8400-e29b-41d4-a716-446655440000",
    "status": "pending",
    "sparkCode": "kPy1L2N05S",
    "reused": false,
    "reuseReason": null
  }
}
```

当 `reuseCompletedReport` 开启且在 `reuseReportTtlSeconds` 内存在同一 `sparkCode` 的已完成报告时，返回 `"status": "completed"`、`"reused": true`、`"reuseReason": "cached_within_ttl"`。

### 5.3 `GET /api/public/reports/:id/stream`

SSE（`text/event-stream`）实时进度流接口，前端通过 `EventSource` 连接。

- **并发锁**：MySQL 下使用 `GET_LOCK('spark_report_<id>', 0)` 保证同一报告只有一个执行者运行 `AnalysisPipeline`；重复打开或刷新页面的连接自动进入轮询推送当前库内进度与心跳，不会重复请求 Spark 或 AI。
- **SSE 事件类型**：
  - `event: progress` — 6 阶段进度更新：
    ```json
    {
      "reportId": "...",
      "status": "processing",
      "stage": "fetching_spark",
      "progress": 15,
      "message": "正在读取 spark 报告"
    }
    ```
    阶段进度依次为：`fetching_spark` (15) → `normalizing` (30) → `rule_analyzing` (45) → `building_prompt` (60) → `calling_ai` (80) → `saving_result` (95)。
  - `event: ping`（SSE comment 心跳 `ping`，每 15 秒一次防代理断开）
  - `event: completed` — 分析成功完结：
    ```json
    {
      "reportId": "...",
      "status": "completed",
      "stage": "completed",
      "progress": 100,
      "message": "分析完成"
    }
    ```
  - `event: error` — 发生异常失败：
    ```json
    {
      "reportId": "...",
      "status": "failed",
      "errorCode": "SPARK_REPORT_NOT_FOUND",
      "errorMessage": "报告不存在或已过期"
    }
    ```

### 5.4 `GET /api/public/reports/:id/status`

进度轮询接口（SSE 断线时的自动兜底）。

```json
{
  "success": true,
  "data": {
    "reportId": "...",
    "status": "processing",
    "progress": 45,
    "stage": "rule_analyzing",
    "message": "正在进行规则预分析"
  }
}
```

`stage` 可选值：`queued`、`fetching_spark`、`normalizing`、`rule_analyzing`、`building_prompt`、`calling_ai`、`saving_result`、`completed`、`failed`。

### 5.5 `GET /api/public/reports/:id`

获取公开报告详情：
- 当 `status` 为 `pending` / `processing` 时，返回进度对象（同 `/status`）；
- 当 `status` 为 `failed` 时，返回 `reportId`、`status`、`errorCode`、`errorMessage`、`createdAt`；
- 当 `status` 为 `completed` 时，返回完整诊断载荷：

```json
{
  "success": true,
  "data": {
    "reportId": "...",
    "sparkCode": "kPy1L2N05S",
    "sparkUrl": "https://spark.lucko.me/kPy1L2N05S",
    "reportType": "sampler",
    "status": "completed",
    "severity": "high",
    "summary": "...",
    "markdownReport": "# ...",
    "isFallback": false,
    "createdAt": "2026-12-10T04:40:00Z",
    "completedAt": "2026-12-10T04:40:06Z",
    "normalizedSummary": {
      "schemaVersion": 3,
      "server": { "platform": "Paper", "platformType": "server", "minecraftVersion": "1.21.4", "sparkVersion": "1.10.109", "sparkDataVersion": 2, "brand": "Paper" },
      "timing": { "durationSeconds": 120, "numberOfTicks": 2400 },
      "health": {
        "tps": {},
        "mspt": { "mean": 13.8, "median": 13.2, "p95": 18.0, "max": 29.1, "sampleMax": 29.1, "historicalMax5m": 120.7 },
        "cpu": {},
        "memory": { "heap": {}, "nonHeap": {}, "pools": [], "allocMBSLast1m": null, "allocMBSLast5m": null, "allocMBSLast15m": null },
        "gc": { "platform": {}, "system": {} }
      },
      "profiler": {
        "mode": "execution",
        "engine": "async",
        "primaryThreadRole": "main",
        "interval": { "value": 4000, "unit": "us" },
        "windows": [],
        "threads": [],
        "topSelfMethods": [],
        "sourceBreakdown": [],
        "omittedIdleThreadCount": 0
      },
      "heap": {}
    },
    "ruleAnalysis": { "severity": "high", "summary": "...", "evidence": [], "suspectedCauses": [], "recommendedCommands": [], "limitations": [] },
    "diagnosis": { "version": 2, "runtime": "spikes", "localization": "source_candidate", "evidenceQuality": "sufficient", "headline": "...", "nextStep": "...", "evidence": [], "findings": [], "actions": [], "samplingAdvice": [] },
    "aiResult": { "one_sentence_summary": "...", "severity": "high", "beginner_explanation": {}, "key_evidence": [], "suspected_causes": [], "fix_plan": [], "retest_commands": [], "missing_information": [] }
  }
}
```

> **V2 协议字段说明**：
> - `server.platformType` 为 `'client'` 时，`profiler` 额外返回 `renderSummary` 与 `serverSummary`（`primaryThreadRole` 通常为 `'render'`），且 `Render thread` 节点 `msPerTick` / `selfMsPerTick` 为 `null`。
> - `profiler.threads` 按核心线程 → 非空闲活跃线程（最多保留 15 条含可交互 `tree`）→ 折叠休眠线程（`idleOnly: true`、`tree: []`，最多保留 30 条并记录 `omittedIdleThreadCount`）排序；不再持久化冗余全量 `nodes`。
> - `profiler.sourceBreakdown` 与各线程 `sourceBreakdown` 按来源聚合 `inclusivePercent`、`selfPercent`、`category` 与 `topMethods`；`topSelfMethods[]` 附加 `attributionPath` 上游归因链。

### 5.6 `GET /api/public/reports/:id/markdown`

导出已完成报告的 Markdown 文档（`Content-Type: text/markdown; charset=utf-8`，附带 `Content-Disposition: attachment; filename="spark-analysis-{code}.md"`）。未完成报告返回 `400 INVALID_REPORT_QUERY`。

### 5.7 `GET /api/public/reports/compare?before=<uuid>&after=<uuid>`

双报告同口径复测对比。要求 `before` 与 `after` 均为不同且有效的 UUID，且对应报告均已完成。返回可比性判定 `comparability`、`result`（`improved` / `worsened` / `no_clear_change` / `incomparable`）、控制条件核查 `conditions[]`、健康指标差值 `metrics[]`（自动剔除 `uptime` 口径 GC）与主线程关键方法 `Self%` 变化 `methods[]`。

---

## 6. 管理后台接口（`/api/admin/*`）

除 `POST /api/admin/auth/login` 外，以下接口均受 `AdminAuthMiddleware` 与 `CsrfMiddleware` 保护。

### 6.1 身份认证

- **`POST /api/admin/auth/login`**：Body `{ "username", "password" }`（15 分钟内同 IP 最多 10 次）。成功返回 `{ token, csrfToken, user: { id, username, role } }` 并写入 Cookies。
- **`POST /api/admin/auth/logout`**：退出并清理认证 Cookie，记录审计日志。
- **`GET /api/admin/auth/me`**：返回当前管理员 `{ id, username, role, lastLoginAt }`。
- **`PUT /api/admin/auth/password`**：Body `{ "currentPassword", "newPassword", "confirmPassword" }`（新密码至少 8 位且包含字母与数字）。

### 6.2 仪表盘

- **`GET /api/admin/dashboard`**：返回 `{ todayReports, totalReports, statusCounts, severityCounts, recentReports, recentLogs, environment }`，其中 `environment` 实时汇报 PHP 版本、SAPI、`pdo_mysql`/`curl`/`openssl`/`mbstring`/`json` 扩展状态、`memoryLimit`、`maxExecutionTime` 与数据库连通状态。

### 6.3 报告管理

- **`GET /api/admin/reports`**：支持 Query 筛选 `status`、`severity`、`reportType`、`sparkCode`、`createdFrom`、`createdTo`、`page`、`pageSize`（1–100）、`sortBy`（`createdAt` / `completedAt` / `status` / `reportType` / `progress`）、`sortOrder`（`asc` / `desc`）。
- **`GET /api/admin/reports/:id`**：返回后台完整报告详情（含 `rawMetadataJson`、`normalizedJson`、`ruleAnalysisJson` 及 `analysisResult` Token 用量）。
- **`DELETE /api/admin/reports/:id`**：删除指定报告并记录审计日志。
- **`POST /api/admin/reports/cleanup`**：Body `{ "olderThanDays": 30, "dryRun": true }`（仅允许这两个键；`dryRun=true` 仅预估匹配条数不实际删除）。

### 6.4 AI 模型配置

- **`GET /api/admin/settings/ai`**：返回 `{ id, provider, baseUrl, hasApiKey, apiKeyMasked, model, temperature, maxTokens, timeoutMs, enabled, updatedAt }`（永不返回明文密钥）。
- **`PUT /api/admin/settings/ai`**：允许更新字段 `provider`、`baseUrl`、`apiKey`（留空则保留原密文）、`model`、`temperature`（0–2）、`maxTokens`（128–128000）、`timeoutMs`（5000–180000）、`enabled`（启用前必须已配置密钥）。密钥采用 AES-256-GCM 加密存库。
  - **协议自动路由（`AiProviderFactory`）**：
    - `provider="anthropic"` 或 `baseUrl` 以 `/messages` 结尾：走 Anthropic `/v1/messages` 协议（`AnthropicMessagesProvider`）。
    - `provider="commandcode"`（或 `baseUrl` 含 `commandcode.ai`）：当 `model` 含 `claude` 时自动走 `/v1/messages`（使用 `Authorization: Bearer` 认证），OpenAI / DeepSeek / Qwen / Kimi 等其他模型走 `/chat/completions`。
    - 其他兼容服务（`deepseek` / `openai` / `custom` 等）：走 OpenAI `/chat/completions` 协议。
- **`POST /api/admin/settings/ai/test`**：可传表单未保存参数（`provider`/`baseUrl`/`apiKey`/`model`/`timeoutMs`）或留空使用已存配置发起真实连通性探测，返回 `{ ok, connected, latencyMs, model, inputTokens, outputTokens }`；失败时自动脱敏密钥后返回错误。

### 6.5 系统运行参数（13 项白名单）

- **`GET /api/admin/settings/system`**：返回全部 13 项键值。
- **`PUT /api/admin/settings/system`**：Body 直接传待更新的键值对象（支持部分更新；出现未知键名抛 `400 INVALID_SETTINGS_KEY`）：

| 键名 | 类型 | 默认值 | 允许范围 | 说明 |
|---|---|---|---:|---|
| `saveRawSparkData` | bool | `false` | — | 是否落库保存原始 spark JSON |
| `saveNormalizedSummary` | bool | `true` | — | 是否保存标准化摘要 JSON |
| `saveAiResult` | bool | `true` | — | 是否保存完整 AI 结构化 JSON |
| `autoCleanupDays` | int | `30` | `0–365` | 报告保留天数（0 表示不过期） |
| `sparkFetchTimeoutMs` | int | `10000` | `1000–60000` | 单次抓取 Spark 超时（ms） |
| `sparkRawMaxBytes` | int | `5242880` | `1024–10485760` | `?raw=1` 最大允许字节数（默认 5MB） |
| `sparkFullMaxBytes` | int | `31457280` | `1048576–52428800` | `?raw=1&full=true` 最大允许字节数（默认 30MB） |
| `aiTimeoutMs` | int | `60000` | `5000–180000` | AI 分析超时上限（ms） |
| `publicRateLimitPerMinute` | int | `5` | `1–100` | 单 IP 每分钟公开分析上限 |
| `publicRateLimitPerDay` | int | `30` | `1–1000` | 单 IP 每天新建报告上限 |
| `maxConcurrency` | int | `2` | `1–5` | 并发控制参数 |
| `reuseCompletedReport` | bool | `true` | — | 是否复用 TTL 内同一 `sparkCode` 已完成报告 |
| `reuseReportTtlSeconds` | int | `3600` | `0–86400` | 报告缓存复用有效期（秒） |

### 6.6 Prompt 模板管理

- **`GET /api/admin/prompts`**：支持 `?type=system|user|json_schema|beginner|advanced`。
- **`POST /api/admin/prompts`**：Body `{ "name", "type", "content" }`（201 返回 `{ prompt }`）。
- **`GET /api/admin/prompts/:id`**：查询单个模板详情。
- **`PUT /api/admin/prompts/:id`**：Body `{ "name", "content" }`，更新后版本号自动递增。
- **`DELETE /api/admin/prompts/:id`**：删除模板（默认模板受保护策略约束）。
- **`POST /api/admin/prompts/:id/set-default`**：事务切换同类型唯一默认模板。

### 6.7 运行日志与审计日志

- **`GET /api/admin/logs`**：支持 `?level=&module=&page=&pageSize=`。
- **`GET /api/admin/audit-logs`**：支持 `?adminUserId=&action=&page=&pageSize=`。

---

## 7. 前后台页面路由一览

- **公开页面**：
  - `GET /` — MC SaaS 首页提交与最近本地分析历史
  - `GET /analyze/:id` — 6 阶段 SSE 实时进度页
  - `GET /report/:id` — 诊断报告完整工作台（白话/专业切换、SVG 多轨时序图、交互式调用树、JVM/配置/实体/Heap 审计）
  - `GET /compare` — 双报告同口径对比页
- **管理后台页面**：
  - `GET /admin/login` — 管理员登录页
  - `GET /admin` — 后台仪表盘
  - `GET /admin/reports` — 报告管理列表
  - `GET /admin/reports/:id` — 后台报告原始数据详情
  - `GET /admin/ai` — AI 模型与连通性测试
  - `GET /admin/settings` — 系统运行参数设置
  - `GET /admin/prompts` — Prompt 模板管理
  - `GET /admin/logs` — 系统运行与审计日志
  - `GET /admin/password` — 修改管理员密码
