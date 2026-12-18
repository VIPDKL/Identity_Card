# 公民身份号码校验 API（PHP）

按 **GB 11643-1999《公民身份号码》** 校验 18 位（及 15 位旧版）身份证号码的格式、出生日期、顺序码、校验位和行政区划代码，并返回出生地、性别、周岁、星期、脱敏号码与逐位计算过程。

- 纯 PHP 实现，无第三方依赖，可直接放进虚拟主机
- 同时提供 HTTP API 和可复用的核心库 `idcard.php`
- 内置全国县以上行政区划代码（2025-12-31 截止，含 2026 年新设县市）
- 自带示例页面 `demo.html` 与 78 项回归测试

> 本工具只做“号码规则校验”，**不能证明号码真实存在、属于某人，也不能替代实名认证**。

---

## 1. v2.2 相对旧版的改进

| 项目 | 旧版 | v2.2 |
| --- | --- | --- |
| 代码结构 | `api.php` 单文件、压缩式写法 | 拆为 `idcard.php`（纯逻辑）+ `api.php`（HTTP 层） |
| 请求方法 | 仅 GET | GET、POST（JSON / 表单） |
| 参数 | 只有 `id` | `id`、`upgrade`、`strict`、`detail`、`mask`、`pretty`、`fields`、`exclude`、`debug` |
| 时间来源 | 请求外部授时 API（101.35.2.25 / 苏宁 / 腾讯） | 使用服务器 `Asia/Shanghai` 时区，不再依赖外网 |
| 行政区划 | 旧表，缺新码、含错名 | 民政部 2025-12-31 数据，3215 条；24 条历史码 |
| 层级解析 | “省 市 县”字符串直接拼接，直辖市/省直辖县易错位 | 按 6 位代码逐级拼装，直辖市、省直辖县、不设区市单独处理 |
| 历史码 | 无 | 识别旧证地址码，给出旧名与现行代码（非严格模式放行并提示） |
| 错误处理 | 一律 HTTP 200 + `success:false` | 细分 17 个错误码；参数、字段、方法、限流按情况使用 400/405/429 |
| 响应定制 | 固定返回全部字段 | `fields` 只返回指定字段、`exclude` 排除字段、`debug` 输出调试信息；未知/无值字段明确报错 |
| 安全 | 返回完整号码、无脱敏、无限流 | `mask` 脱敏、`no-store`、CORS、按 IP 限流、输入长度上限 |
| 文档 | `API使用方法.txt`（简略） | 本 README（参数、字段、错误码、算法、区划、示例） |
| 示例 | 无 | `demo.html` 可视化校验台 + 18 列计算表 + 接口联调 |
| 测试 | 无 | `tests/run.php`，78 项断言 |

---

## 2. 文件结构

```
idcard-api/
├── api.php                  # HTTP 入口：参数、字段选择、CORS、限流、JSON 输出
├── idcard.php               # 核心库：规范化、校验码、区划解析、年龄、脱敏
├── region_data.php          # 区划数据：current + historical（由脚本生成，勿手改）
├── demo.html                # 示例页（单文件，内置 3215+24 条区划，离线可用）
├── README.md                # 本文档
├── tests/
│   └── run.php              # 回归测试，命令行运行
└── tools/
    ├── fetch_region_data.py # 从民政部平台抓取省/地/县代码
    ├── build_region_data.py # 由 JSON 生成 region_data.php
    └── mca-2025.json        # 2025-12-31 区划数据快照（3211 条）
```

部署接口时至少需要 `api.php`、`idcard.php`、`region_data.php` 三个文件；`demo.html` 可单独分发（不依赖 PHP，双击即可离线校验并显示完整地区），`tests/`、`tools/` 可选。

---

## 3. 环境要求

- PHP **7.0 及以上**（推荐 7.4 / 8.x；开发与测试使用 PHP 8.1）
- 无强制扩展要求：`json`、`date`、`pcre` 为 PHP 内置
- `mbstring` 可选：装了会把全角字符转半角；没装则使用内置映射处理全角数字、`X` 和全角空格
- Web 服务器：Apache / Nginx / PHP 内置服务器均可

检查环境：

```bash
php -v
php -m | grep -i mbstring   # 可选
```

---

## 4. 部署

### 4.1 放到网站目录

把整个 `idcard-api/` 目录上传到 Web 根目录，确保 PHP 能读取：

```bash
chmod 644 idcard-api/*.php
```

访问：

```
https://你的域名/idcard-api/demo.html
https://你的域名/idcard-api/api.php?id=11010519491231002X
```

### 4.2 PHP 内置服务器（本地调试）

```bash
cd idcard-api
php -S 127.0.0.1:8099
```

然后打开 `http://127.0.0.1:8099/demo.html`。

> `demo.html` 通过 `file://` 直接双击打开时，本地校验和完整省/市/县解析都可使用；只有“接口联调”无法请求 `api.php`（浏览器限制本地文件跨域）。需要联调时请用 HTTP 方式访问。

### 4.3 Nginx 最小配置

```nginx
location ~ \.php$ {
    include        fastcgi_params;
    fastcgi_pass   127.0.0.1:9000;   # 按实际 php-fpm 地址修改
    fastcgi_param  SCRIPT_FILENAME $document_root$fastcgi_script_name;
}
```

### 4.4 Apache

确保 `mod_php` 或 `php-fpm` 已启用，`.php` 文件可执行即可，不需要额外 rewrite。

### 4.5 可调配置（`api.php` 顶部）

| 常量 | 默认 | 说明 |
| --- | --- | --- |
| `API_RATE_LIMIT` | `120` | 每 IP 每分钟请求数；`0` 关闭限流 |
| `API_ALLOW_ORIGIN` | `*` | 允许的跨域来源；生产环境建议改成自己的域名 |
| `API_MAX_INPUT_LENGTH` | `64` | `id` 参数最大字符数（给空格、连字符留余量） |
| `API_MAX_FIELDS` | `64` | `fields` / `exclude` 最多允许的字段数 |
| `API_VERSION` | `2.2.0` | 响应 `meta.api_version` |

---

## 5. HTTP 接口

### 5.1 基本约定

| 项 | 说明 |
| --- | --- |
| 地址 | `https://你的域名/idcard-api/api.php` |
| 方法 | `GET`、`POST`；`OPTIONS` 用于 CORS 预检（返回 204） |
| 字符编码 | UTF-8 |
| GET 参数 | URL query，需 `urlencode` |
| POST 参数 | `application/json` 对象，或 `application/x-www-form-urlencoded` 表单 |
| 响应 | `application/json; charset=utf-8` |
| 缓存 | `Cache-Control: no-store` |

POST 的合并规则：先取 URL query，再合并请求体；**同名参数以请求体为准**。JSON 解析失败时不会报错，只是忽略请求体。

### 5.2 参数表

| 参数 | 类型 | 必填 | 默认 | 取值 | 作用 |
| --- | --- | --- | --- | --- | --- |
| `id` | string | 是 | — | 18 位或 15 位号码 | 待校验的身份证号码。自动去除空格、连字符，全角转半角，`x` 转大写 `X`。为空返回 `EMPTY`；超过 64 字符返回 400 `INVALID_PARAM` |
| `upgrade` | bool | 否 | `1` | `1/0`、`true/false`、`yes/no`、`on/off` | 是否把 15 位旧号码自动升级为 18 位。`0` 时 15 位直接返回 `LENGTH` |
| `strict` | bool | 否 | `0` | 同上 | `1` 时地址码必须是**现行有效**代码；历史码返回 `REGION_HISTORICAL`，未知码返回 `REGION_UNKNOWN`。`0` 时放行并给 `warnings` |
| `detail` | bool | 否 | `1` | 同上 | `1` 返回 `checksum.weights/digits/products` 逐位明细；`0` 只保留 `sum/remainder/expected/actual`，响应更小 |
| `mask` | bool | 否 | `0` | 同上 | `1` 时 `data.idcard` 与 `data.input` 脱敏（前 6 后 4）；`data.idcard_masked` 始终脱敏 |
| `pretty` | bool | 否 | `0` | 同上 | `1` 时输出带缩进的 JSON，便于调试；生产环境建议关闭 |
| `fields` | string / string[] | 否 | 全部 | 逗号分隔或字符串数组，最多 64 个 | 只返回指定字段。支持短名（`birthplace`）、归属短名（`region.status`）和完整路径（`data.birthplace`、`meta.api_version`）。字段不存在返回 `INVALID_FIELD`；当前响应没有该值返回 `FIELD_UNAVAILABLE` |
| `exclude` | string / string[] | 否 | 空 | 同上 | 从响应中删除指定字段。适合“只要标准结构，不要大明细”的场景，例如 `exclude=idcard_masked,checksum.products`。字段名非法仍返回 `INVALID_FIELD` |
| `debug` | bool | 否 | `0` | 同上 | `1` 时增加 `debug` 对象：请求方法、参数名、选项、字段、限流、PHP 版本、内存等；不返回原始身份证号。和 `fields` 同用时仍会返回 `debug`，除非 `exclude=debug` |

布尔值不区分大小写，首尾空白会被去掉。无法识别的值（如 `abc`）按默认值处理，不报错。

### 5.2.1 字段选择与自定义响应

`fields` 和 `exclude` 都可以写成逗号分隔字符串，或 POST JSON 里的字符串数组：

```http
GET /idcard-api/api.php?id=11010519491231002X&fields=idcard,gender,birthplace,region.status
```

```json
POST /idcard-api/api.php
Content-Type: application/json

{"id":"11010519491231002X","fields":["idcard","gender","birthplace"],"exclude":["idcard_masked"]}
```

解析规则：

- 字段名大小写不敏感，首尾空白会去掉，重复字段自动去重。
- 完整路径优先，例如 `data.checksum.sum`、`meta.api_version`、`data.region.status`。
- 短名按以下顺序匹配：先匹配 `data` 下的直接字段（如 `birthday`、`gender`、`birthplace`），再匹配 `meta` 或深层路径（如 `region.status`、`api_version`、`checksum.sum`）。
- 同一个短名同时命中多处时会返回 `AMBIGUOUS_FIELD`，要求写完整路径。例如 `algorithm` 同时是 `data.checksum.algorithm` 和 `meta.algorithm`，必须二选一。
- 请求了协议不存在的字段，返回 400 `INVALID_FIELD`，并在 `data.invalid_fields` 中列出；`data.available_fields` 给出全部可用字段。
- 字段存在但**当前响应没有值**（例如号码为空时请求 `birthplace`，或校验失败时请求 `meta.region_data_counts`），返回 400 `FIELD_UNAVAILABLE`；`data.unavailable_fields` 列出缺的字段，`data.original_code` / `data.original_message` 保留原始校验结果。
- `fields` 是“只返回这些字段”，不会自动附带 `success`、`code`、`message`、`meta`。需要标准外层就显式写 `fields=success,code,message,data.birthplace,meta.api_version`。
- `fields` 与 `exclude` 同时使用时，先按 `fields` 取子集，再执行 `exclude`。
- 数组字段（如 `checksum.weights`、`checksum.products`、`warnings`）按整体返回，不支持下标的二次选择。
- 错误响应里的 `expected`、`actual`、`sum`、`remainder`、`weights` 等位于 `data` 顶层；短名默认指向校验码明细，要取错误字段请写 `data.expected`、`data.sum` 等完整路径。
- 字段选择不会绕过 `mask`；要脱敏仍要加 `mask=1`。

常用组合：

```http
# 只要号码、性别、完整地区、接口版本
GET /api.php?id=11010519491231002X&fields=idcard,gender,birthplace,api_version

# 只要校验码明细，不要逐位乘积，减小响应
GET /api.php?id=11010519491231002X&fields=checksum&exclude=checksum.products,checksum.digits

# 调试请求：返回业务字段 + debug
GET /api.php?id=11010519491231002X&fields=idcard,code,debug&debug=1

# 排除脱敏号和逐位乘积，保留其余全部
GET /api.php?id=11010519491231002X&exclude=idcard_masked,checksum.products

# POST JSON 数组写法
curl -X POST http://127.0.0.1:8099/api.php \
  -H 'Content-Type: application/json' \
  -d '{"id":"11010519491231002X","fields":["idcard","birthplace"],"debug":true}'
```

`debug` 返回结构示例：

```json
{
  "debug": {
    "request_id": "9fef6670",
    "method": "GET",
    "content_type": "",
    "param_keys": ["id", "fields", "debug"],
    "input_length": 18,
    "options": {"upgrade": true, "strict": false, "detail": true, "mask": false},
    "requested_fields": ["idcard", "code", "debug"],
    "excluded_fields": [],
    "result_code": "OK",
    "result_ok": true,
    "rate_limit": {"remaining": 117, "reset": 60},
    "php_version": "8.1.2",
    "memory_kb": 2048,
    "elapsed_ms": 0.36
  }
}
```

`debug` 不包含原始号码，只包含长度、参数名和运行信息，可安全用于排查“为什么这个字段没返回”。

### 5.3 请求示例

**GET（最简）**

```http
GET /idcard-api/api.php?id=11010519491231002X
```

**GET（完整参数）**

```http
GET /idcard-api/api.php?id=11010519491231002X&strict=1&detail=0&mask=1&pretty=1
```

**POST JSON**

```http
POST /idcard-api/api.php
Content-Type: application/json

{"id":"11010519491231002X","strict":true,"detail":false}
```

**POST 表单**

```http
POST /idcard-api/api.php
Content-Type: application/x-www-form-urlencoded

id=11010519491231002X&mask=1
```

**curl**

```bash
# GET
curl "http://127.0.0.1:8099/api.php?id=11010519491231002X&pretty=1"

# POST JSON
curl -X POST "http://127.0.0.1:8099/api.php" \
  -H "Content-Type: application/json" \
  -d '{"id":"11010519491231002X","strict":true}'

# POST 表单
curl -X POST "http://127.0.0.1:8099/api.php" \
  -d "id=11010519491231002X&mask=1"

# 只返回指定字段
curl "http://127.0.0.1:8099/api.php?id=11010519491231002X&fields=idcard,gender,birthplace,region.status"

# 排除大明细并打开调试
curl "http://127.0.0.1:8099/api.php?id=11010519491231002X&exclude=idcard_masked,checksum.products&debug=1"
```

### 5.4 响应结构

```json
{
  "success": true,
  "code": "OK",
  "message": "校验通过",
  "data": { },
  "meta": { }
}
```

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `success` | bool | 是否通过校验 |
| `code` | string | `OK` 或错误码，见 5.8 |
| `message` | string | 人类可读结果；有历史码/未知码提示时为“校验通过（有 1 条提示）” |
| `data` | object | 成功时的号码信息；失败时可能省略，或只带错误相关字段 |
| `meta` | object | 接口与数据版本、服务器时间、耗时 |

> 这是**默认完整响应**。一旦传 `fields`，响应只保留请求的字段，`success`、`code`、`message`、`meta` 不会自动附带；需要标准外层就显式写进 `fields`。

### 5.5 `data` 字段

| 字段 | 类型 | 示例 | 说明 |
| --- | --- | --- | --- |
| `idcard` | string | `11010519491231002X` | 规范化后的 18 位号码；`mask=1` 时为脱敏值 |
| `idcard_masked` | string | `110105********002X` | 始终脱敏：保留前 6 位、后 4 位，中间 8 位为 `*` |
| `input` | string | `11010519491231002X` | 原始输入（规范化后）。15 位升级时保留 15 位原号；`mask=1` 时脱敏 |
| `upgraded_from_15` | bool | `false` | 是否由 15 位自动升级 |
| `address_code` | string | `110105` | 前 6 位地址码 |
| `birthday` | string | `1949-12-31` | 出生日期 `YYYY-MM-DD` |
| `birthday_weekday` | string | `星期六` | 出生当天星期（中文） |
| `gender` | string | `女` | `男` / `女`，由第 17 位奇偶决定 |
| `age` | int | `76` | 周岁 |
| `age_detail` | object | `{"years":76,"months":10,"days":29}` | 周岁、月、天明细 |
| `sequence_code` | string | `002` | 第 15–17 位顺序码 |
| `province` | string | `北京市` | 省级名称 |
| `city` | string | `市辖区` | 地级名称；可能是 `市辖区`、`省直辖县级行政区划`、`自治区直辖县级行政区划`，或与县级市同名 |
| `county` | string | `朝阳区` | 县级名称；省级/地级码时为空 |
| `birthplace` | string | `北京市 朝阳区` | 展示用出生地，自动跳过 `市辖区`、`省直辖县级行政区划` 等通用层级 |
| `region` | object | 见下 | 区划解析明细 |
| `checksum` | object | 见下 | 校验码计算明细 |
| `validations` | object | 见下 | 各项校验结果 |
| `warnings` | array | `[]` | 提示信息；历史码、未知码时非空 |

接口已经把“在哪个地区”拆成 `province`（省级）、`city`（地级）、`county`（县级）、`birthplace`（完整地区）四个字段返回；示例页顶部的“归属地区”面板就是这三栏加完整地区的可视化，历史码还会标出旧名和现行代码。

`region` 子字段：

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `address_code` | string | 输入中的 6 位地址码（历史码保留旧码） |
| `province_code` | string | 省级代码，如 `110000` |
| `city_code` | string | 地级代码，如 `110100`；省级码为空 |
| `county_code` | string | 县级代码；历史码且能对应时给现行代码，否则给旧码 |
| `province` | string | 省级名称，和顶层 `data.province` 相同，便于 `region.province` 简写 |
| `city` | string | 地级名称，和顶层 `data.city` 相同 |
| `county` | string | 县级名称，和顶层 `data.county` 相同 |
| `birthplace` | string | 完整地区，和顶层 `data.birthplace` 相同 |
| `level` | int | `1` 省级、`2` 地级、`3` 县级 |
| `status` | string | `current` 现行 / `historical` 历史 / `unknown` 未知 |
| `historical_name` | string\|null | 历史名称，如 `江北区` |
| `alias_code` | string\|null | 对应的现行代码，如 `500157`；无法对应时为 `null` |

`checksum` 子字段：

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `algorithm` | string | 固定 `ISO 7064:1983 MOD 11-2` |
| `expected` | string | 按前 17 位算出的校验位：`0`–`9` 或 `X` |
| `actual` | string | 号码实际第 18 位 |
| `sum` | int | 加权和 \(S\) |
| `remainder` | int | \(S \bmod 11\)，`0`–`10` |
| `passed` | bool | 成功响应中恒为 `true` |
| `weights` | int[] | 17 个权重，`detail=1` 时返回 |
| `digits` | int[] | 前 17 位数字，`detail=1` 时返回 |
| `products` | int[] | 逐位乘积，`detail=1` 时返回 |

`validations` 子字段（均为 bool）：`length`、`charset`、`birthday`、`sequence`、`checksum`、`region`。非严格模式下地址码未知时 `region=false`，但 `success` 仍为 `true`，同时 `warnings` 给出提示。

### 5.6 `meta` 字段

| 字段 | 示例 | 说明 |
| --- | --- | --- |
| `api_version` | `2.2.0` | 接口版本 |
| `algorithm` | `ISO 7064:1983 MOD 11-2` | 校验码算法 |
| `region_data_version` | `2025-12-31` | 区划数据基准日期 |
| `region_data_source` | 民政部… | 数据来源说明 |
| `region_data_cutoff` | `2025-12-31` | 年度表截止日 |
| `region_data_supplement` | `2026-04-17` | 2026 年补充数据的日期 |
| `region_data_generated` | `2026-11-29` | 本数据文件生成日 |
| `server_time` | `2026-11-29 17:43:10` | 服务器当前时间 |
| `timezone` | `Asia/Shanghai` | 计算时区 |
| `elapsed_ms` | `0.24` | 本次请求耗时（毫秒） |
| `region_data_counts` | `{"current":3215,"historical":24}` | 仅成功响应返回 |

### 5.7 成功响应示例

请求：

```bash
curl "http://127.0.0.1:8099/api.php?id=11010519491231002X&pretty=1"
```

响应（`detail=1` 默认，节选完整结构）：

```json
{
  "success": true,
  "code": "OK",
  "message": "校验通过",
  "data": {
    "idcard": "11010519491231002X",
    "idcard_masked": "110105********002X",
    "input": "11010519491231002X",
    "upgraded_from_15": false,
    "address_code": "110105",
    "birthday": "1949-12-31",
    "birthday_weekday": "星期六",
    "gender": "女",
    "age": 76,
    "age_detail": { "years": 76, "months": 10, "days": 29 },
    "sequence_code": "002",
    "province": "北京市",
    "city": "市辖区",
    "county": "朝阳区",
    "birthplace": "北京市 朝阳区",
    "region": {
      "address_code": "110105",
      "province_code": "110000",
      "city_code": "110100",
      "county_code": "110105",
      "level": 3,
      "status": "current",
      "historical_name": null,
      "alias_code": null
    },
    "checksum": {
      "algorithm": "ISO 7064:1983 MOD 11-2",
      "expected": "X",
      "actual": "X",
      "sum": 167,
      "remainder": 2,
      "passed": true,
      "weights": [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2],
      "digits": [1, 1, 0, 1, 0, 5, 1, 9, 4, 9, 1, 2, 3, 1, 0, 0, 2],
      "products": [7, 9, 0, 5, 0, 20, 2, 9, 24, 27, 7, 18, 30, 5, 0, 0, 4]
    },
    "validations": {
      "length": true,
      "charset": true,
      "birthday": true,
      "sequence": true,
      "checksum": true,
      "region": true
    },
    "warnings": []
  },
  "meta": {
    "api_version": "2.2.0",
    "algorithm": "ISO 7064:1983 MOD 11-2",
    "region_data_version": "2025-12-31",
    "region_data_source": "民政部全国行政区划信息查询平台（截至2025-12-31）＋2026年岑岭县、草湖市设立公告",
    "region_data_cutoff": "2025-12-31",
    "region_data_supplement": "2026-04-17",
    "region_data_generated": "2026-11-29",
    "server_time": "2026-11-29 17:43:10",
    "timezone": "Asia/Shanghai",
    "elapsed_ms": 0.24,
    "region_data_counts": { "current": 3215, "historical": 24 }
  }
}
```

历史码示例（`500105` 为 2025 年 11 月撤销的重庆江北区）：

```json
{
  "success": true,
  "code": "OK",
  "message": "校验通过（有 1 条提示）",
  "data": {
    "idcard": "500105198005200020",
    "address_code": "500105",
    "birthday": "1980-05-20",
    "gender": "女",
    "province": "重庆市",
    "city": "市辖区",
    "county": "两江新区",
    "birthplace": "重庆市 两江新区",
    "region": {
      "status": "historical",
      "historical_name": "江北区",
      "alias_code": "500157"
    },
    "warnings": [
      "地址码 500105 已变更（江北区 → 两江新区，现行代码 500157），证件号码终身不变，按现行区划显示"
    ]
  }
}
```

### 5.8 错误响应示例

```bash
curl "http://127.0.0.1:8099/api.php?id=110105194912310021&pretty=1"
```

```json
{
  "success": false,
  "code": "CHECKSUM",
  "message": "校验位错误：按前 17 位计算应为 X，实际为 1",
  "data": {
    "expected": "X",
    "actual": "1",
    "sum": 167,
    "remainder": 2,
    "weights": [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2]
  },
  "meta": { "api_version": "2.2.0" }
}
```

### 5.9 错误码表

| `code` | HTTP | 含义 | 常见原因 / 处理 |
| --- | --- | --- | --- |
| `OK` | 200 | 校验通过 | — |
| `EMPTY` | 200 | 号码为空 | 没传 `id`，或传了空字符串 |
| `LENGTH` | 200 | 位数不正确 | 不是 18 位；15 位但 `upgrade=0`；输入了 17/19 位 |
| `CHARSET` | 200 | 字符不符合要求 | 前 17 位含字母/汉字/标点；15 位含非数字 |
| `BIRTHDAY_TOO_EARLY` | 200 | 出生年份早于 1900 | 老证/伪造号；本项目下限为 1900-01-01 |
| `BIRTHDAY_INVALID` | 200 | 出生日期不存在 | 2 月 30 日、4 月 31 日、13 月等 |
| `BIRTHDAY_FUTURE` | 200 | 出生日期晚于今天 | 未来日期；按 `Asia/Shanghai` 判断 |
| `SEQUENCE_ZERO` | 200 | 顺序码为 `000` | 真实证件不会用 `000` |
| `CHECKSUM` | 200 | 校验位错误 | 第 18 位与前 17 位不匹配；`data.expected` 给出正确值 |
| `REGION_UNKNOWN` | 200 | 地址码不在区划表 | 仅 `strict=1` 返回；可能为已撤销地区或录入错误 |
| `REGION_HISTORICAL` | 200 | 地址码为历史码 | 仅 `strict=1` 返回；旧证可改用 `strict=0` |
| `INVALID_PARAM` | 400 | 参数类型/长度不合法 | `id` 传成数组，超过 64 字符；`fields` 不是字符串/数组，或超过 64 个字段 |
| `INVALID_FIELD` | 400 | 请求字段不存在 | `fields` / `exclude` 写了协议没有的字段；看 `data.invalid_fields` 和 `data.available_fields` |
| `AMBIGUOUS_FIELD` | 400 | 字段短名有歧义 | 如 `algorithm` 同时命中校验码算法和接口算法；改用 `data.checksum.algorithm` 或 `meta.algorithm` |
| `FIELD_UNAVAILABLE` | 400 | 字段存在但当前响应没有值 | 如空号码请求 `birthplace`、校验失败请求 `meta.region_data_counts`；看 `data.unavailable_fields` 和 `data.original_code` |
| `METHOD_NOT_ALLOWED` | 405 | 请求方法不支持 | 用了 PUT/DELETE 等；只允许 GET/POST/OPTIONS |
| `RATE_LIMITED` | 429 | 触发限流 | 默认每 IP 120 次/分钟；按 `Retry-After` 等待 |
| `INTERNAL_ERROR` | 500 | 服务内部错误 | 查看 PHP 错误日志；响应不暴露细节 |

> 除 `INVALID_PARAM`、`INVALID_FIELD`、`AMBIGUOUS_FIELD`、`FIELD_UNAVAILABLE`、`METHOD_NOT_ALLOWED`、`RATE_LIMITED`、`INTERNAL_ERROR` 外，业务校验失败均返回 **HTTP 200**，调用方要以 `success` / `code` 判断，不能只看 HTTP 状态码。

---

## 6. 校验规则与顺序

`idcard.php` 按以下顺序执行，任一失败立即返回：

1. **规范化**：去首尾空白 → 全角转半角 → 去所有空白/全角空格 → 去 `-`、`—`、`_` → 转大写。
2. **空值**：空字符串 → `EMPTY`。
3. **15 位升级**：长度为 15 且 `upgrade=1` → 校验全数字 → 前 6 位 + `19` + 后 9 位 + 计算校验位。
4. **长度**：必须 18 位 → 否则 `LENGTH`。
5. **字符集**：`^\d{17}[\dX]$` → 否则 `CHARSET`。
6. **出生年**：`>= 1900` → 否则 `BIRTHDAY_TOO_EARLY`。
7. **日期真实性**：`checkdate(月, 日, 年)` → 否则 `BIRTHDAY_INVALID`。
8. **未来日期**：出生日期 > 当前北京时间 → `BIRTHDAY_FUTURE`。
9. **顺序码**：不能为 `000` → 否则 `SEQUENCE_ZERO`。
10. **校验位**：按前 17 位重算，与第 18 位比较 → 否则 `CHECKSUM`。
11. **地址码**：查现行/历史/未知；`strict=1` 时历史码、未知码直接失败。
12. **组装结果**：性别、周岁、星期、出生地、脱敏、提示。

### 各参数的行为

| 场景 | `strict=0`（默认） | `strict=1` |
| --- | --- | --- |
| 现行地址码 | 通过 | 通过 |
| 历史地址码 | 通过，`warnings` 提示，按现行区划显示 | `REGION_HISTORICAL` 失败 |
| 未知地址码 | 通过，`warnings` 提示，`validations.region=false` | `REGION_UNKNOWN` 失败 |

| 场景 | `upgrade=1`（默认） | `upgrade=0` |
| --- | --- | --- |
| 18 位 | 正常校验 | 正常校验 |
| 15 位 | 自动升级后校验，`upgraded_from_15=true` | 返回 `LENGTH` |

| 场景 | `detail=1`（默认） | `detail=0` |
| --- | --- | --- |
| `checksum` | 含 `weights/digits/products` | 只含 `algorithm/sum/remainder/expected/actual/passed` |

| 场景 | `mask=0`（默认） | `mask=1` |
| --- | --- | --- |
| `data.idcard` | 完整号码 | `110105********002X` |
| `data.input` | 完整输入 | 脱敏 |
| `data.idcard_masked` | 始终脱敏 | 始终脱敏 |

---

## 7. 第 18 位校验码算法

> 截至 2026 年 11 月，**GB 11643-1999 仍是现行强制性国家标准**（1999-07-01 实施；2016-12-31 复审结论为“修订”，修订计划 20152318-Q-469 尚未发布新标准）。

### 7.1 号码结构

| 位次 | 1–6 | 7–14 | 15–17 | 18 |
| --- | --- | --- | --- | --- |
| 名称 | 地址码 | 出生日期码 | 顺序码 | 校验码 |
| 内容 | 县级行政区划代码 | `YYYYMMDD` | 同一地址、同日出生者的顺序号 | 由前 17 位计算 |
| 规则 | 见第 8 节 | 1900-01-01 至今天 | 奇数分配给男性，偶数给女性 | `0`–`9` 或 `X` |

> 性别看**第 17 位**（顺序码末位），不是第 18 位。

### 7.2 加权公式

国标以“从右往左”的位置 \(t\) 定义权重：

\[
W_t = 2^{t-1} \bmod 11,\qquad t=18,17,\ldots,2
\]

（校验位 \(t=1\) 时权重为 1。）

换成“从左往右”的位次 \(i=1,\ldots,17\)，等价于：

\[
W_i = 2^{18-i} \bmod 11
\]

加权和：

\[
S=\sum_{i=1}^{17} a_i \times W_i
\]

其中 \(a_i\) 为第 \(i\) 位数字。校验码：

\[
a_{18}=\mathrm{MAP}[\,S \bmod 11\,]
\]

也可用同余式验证：

\[
S + a_{18} \equiv 1 \pmod{11}
\]

其中 `X` 按 10 参与运算。

### 7.3 权重表（从左到右）

| 位次 \(i\) | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 | 11 | 12 | 13 | 14 | 15 | 16 | 17 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 权重 \(W_i\) | 7 | 9 | 10 | 5 | 8 | 4 | 2 | 1 | 6 | 3 | 7 | 9 | 10 | 5 | 8 | 4 | 2 |

### 7.4 余数 → 校验码映射

| \(S \bmod 11\) | 0 | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 校验码 | 1 | 0 | X | 9 | 8 | 7 | 6 | 5 | 4 | 3 | 2 |

### 7.5 完整算例：`11010519491231002X`

前 17 位：`1 1 0 1 0 5 1 9 4 9 1 2 3 1 0 0 2`

| 位次 | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 | 11 | 12 | 13 | 14 | 15 | 16 | 17 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 号码 \(a_i\) | 1 | 1 | 0 | 1 | 0 | 5 | 1 | 9 | 4 | 9 | 1 | 2 | 3 | 1 | 0 | 0 | 2 |
| 权重 \(W_i\) | 7 | 9 | 10 | 5 | 8 | 4 | 2 | 1 | 6 | 3 | 7 | 9 | 10 | 5 | 8 | 4 | 2 |
| 乘积 | 7 | 9 | 0 | 5 | 0 | 20 | 2 | 9 | 24 | 27 | 7 | 18 | 30 | 5 | 0 | 0 | 4 |

\[
S = 7+9+0+5+0+20+2+9+24+27+7+18+30+5+0+0+4 = 167
\]

\[
167 \bmod 11 = 2 \quad(\because 11 \times 15 = 165)
\]

\[
\mathrm{MAP}[2] = X
\]

所以完整号码为 `11010519491231002X`。验证：\(167 + 10 = 177\)，\(177 \bmod 11 = 1\)。

### 7.6 `X` 是什么

`X` 是罗马数字 **10**，不是英文字母。因为校验码有 11 种可能（0–10），10 无法用一位数字表示，国标规定用 `X`。读作“十”（shí）；日常也有读“叉”的，但规范读法是“十”。输入小写 `x`、全角 `Ｘ` 都会被规范化为大写 `X`。

### 7.7 15 位旧号升级

15 位结构：`6 位地址码 + 6 位出生日期（YYMMDD） + 3 位顺序码`。升级规则：

```
前 6 位 + "19" + 原第 7–15 位 + 重新计算的校验位
```

例：`110105491231002` → `110105` + `19` + `491231002` → 前 17 位 `11010519491231002` → 校验位 `X` → `11010519491231002X`。

> 该规则只适用于 1900–1999 年出生的老号；15 位号码本身没有校验位，升级后才有。

### 7.8 能发现哪些错误

MOD 11-2 可以：

- 发现**任意单个数字**输错（0–9 替换）
- 发现**任意相邻两位数字换位**（如 `12` 写成 `21`）
- 发现**单个数字与 X 混淆**（校验位场景）

不能发现所有错误，例如：

- 部分非相邻换位
- 某些两位同时出错且加权和恰好抵消
- 号码本身“编造”但校验位算对（没有与公安人口库比对，无法识别）

再叠加出生日期、顺序码 `000`、地址码检查，可拦截大部分录入错误和随手编造。

---

## 8. 行政区划代码

### 8.1 编码规则

依据 GB/T 2260 与《行政区划代码管理办法》（2025-09-01 施行）：

| 层级 | 6 位结构 | 示例 |
| --- | --- | --- |
| 省级 | 前 2 位省码 + `0000` | `110000` 北京市 |
| 地级 | 前 2 位省码 + 2 位市码 + `00` | `110100` 市辖区 |
| 县级 | 前 2 位省码 + 2 位市码 + 2 位县码 | `110105` 朝阳区 |

县级码的中间两位有特殊规则：

- 直辖市所辖**市辖区**：中间两位为 `01`
- 直辖市所辖**县/自治县**：中间两位为 `02`
- 其他**省直辖/自治区直辖县级**：中间两位为 `90`

### 8.2 数据版本与来源

| 项 | 值 |
| --- | --- |
| 基准数据 | 民政部全国行政区划信息查询平台，**截止 2025-12-31** |
| 数据量 | 现行 **3215** 条（含 `710000` 台湾省、`830000` 台湾居民居住证地址码） |
| 历史码 | **24** 条 |
| 2025 年变更 | 重庆撤销江北区（`500105`）、渝北区（`500112`），设立两江新区（`500157`） |
| 2026 年补充 | 新疆岑岭县（`653132`，2026-03-26）、草湖市（`659013`，2026-04-17） |
| 港澳台 | `710000` 台湾省、`810000` 香港、`820000` 澳门、`830000` 台湾（居住证地址码） |

> `710000` 与 `830000` 都显示“台湾省”：前者是 GB/T 2260 的省级代码，后者是《港澳台居民居住证申领发放办法》中的台湾居民居住证地址码。两者不是同一个码，但都合法。

### 8.3 层级拼装规则

`idcard.php` 不直接存“省 市 县”长字符串，而是按 6 位代码逐级取名称：

- **普通地级市**：`省 + 市 + 县`
- **直辖市**：`省 + 县`，跳过“市辖区”
- **省直辖县级**：`省 + 县`，跳过“省直辖县级行政区划”
- **自治区直辖县级**：`自治区 + 县`，跳过“自治区直辖县级行政区划”
- **不设区的地级市**（如东莞 `441900`、中山 `442000`、儋州 `460400`、嘉峪关 `620200`）：`省 + 市`，`county` 为空
- **省级码**：只有省名
- **历史码**：按对应现行码拼装，同时保留 `historical_name`

这样不会出现旧版把“北京市 市辖区 朝阳区”拼成“北京市 市辖区 朝阳区”或把省直辖县错挂到某个地级市的问题。

### 8.4 历史码表（24 条）

| 旧码 | 历史名称 | 现行代码 | 现行显示 |
| --- | --- | --- | --- |
| `350402` | 梅列区 | `350404` | 福建省 三明市 三元区 |
| `350403` | 三元区（旧码） | `350404` | 福建省 三明市 三元区 |
| `350427` | 沙县 | `350405` | 福建省 三明市 沙县区 |
| `350625` | 长泰县 | `350605` | 福建省 漳州市 长泰区 |
| `350681` | 龙海市 | `350604` | 福建省 漳州市 龙海区 |
| `370634` | 长岛县 | `370614` | 山东省 烟台市 蓬莱区 |
| `370684` | 蓬莱市 | `370614` | 山东省 烟台市 蓬莱区 |
| `410306` | 吉利区 | `410308` | 河南省 洛阳市 孟津区 |
| `410322` | 孟津县 | `410308` | 河南省 洛阳市 孟津区 |
| `410381` | 偃师市 | `410307` | 河南省 洛阳市 偃师区 |
| `411626` | 淮阳县 | `411603` | 河南省 周口市 淮阳区 |
| `431121` | 祁阳县 | `431181` | 湖南省 永州市 祁阳市 |
| `450127` | 横县 | `450181` | 广西壮族自治区 南宁市 横州市 |
| `500105` | 江北区 | `500157` | 重庆市 两江新区 |
| `500112` | 渝北区 | `500157` | 重庆市 两江新区 |
| `513425` | 会理县 | `513402` | 四川省 凉山彝族自治州 会理市 |
| `520221` | 水城县 | `520204` | 贵州省 六盘水市 水城区 |
| `520522` | 黔西县 | `520581` | 贵州省 毕节市 黔西市 |
| `532331` | 禄丰县 | `532302` | 云南省 楚雄彝族自治州 禄丰市 |
| `540422` | 米林县 | `540481` | 西藏自治区 林芝市 米林市 |
| `540530` | 错那县 | `540581` | 西藏自治区 山南市 错那市 |
| `610322` | 凤翔县 | `610305` | 陕西省 宝鸡市 凤翔区 |
| `610928` | 旬阳县 | `610981` | 陕西省 安康市 旬阳市 |
| `632857` | 大柴旦行政委员会 | `null` | 青海省 海西蒙古族藏族自治州 大柴旦行政委员会（非正式县级建制） |

> 身份证号码“终身不变”，所以老证上的旧地址码仍会出现。默认 `strict=0` 放行并提示，`strict=1` 则拒绝。

### 8.5 更新区划数据

**方法一：从平台重新抓取（推荐）**

```bash
cd idcard-api
python3 tools/fetch_region_data.py tools/mca-current.json
python3 tools/build_region_data.py tools/mca-current.json region_data.php
php tests/run.php
```

`fetch_region_data.py` 会遍历省、地、县三级（约 450 次请求，6 线程），只取 6 位代码，不抓乡级。

**方法二：手工替换 JSON**

`tools/mca-2025.json` 是纯 JSON 数组，格式：

```json
[
  {"code":"110000","name":"北京市","level":1},
  {"code":"110101","name":"东城区","level":3}
]
```

替换后执行 `build_region_data.py` 即可。脚本会校验：

- 每条必须是 6 位数字
- 总量不能少于 3000 条（防误传空文件）
- 历史码不能与现行码冲突
- 历史码的 `alias_code` 必须存在于现行表

**新增年份时改哪里**

`tools/build_region_data.py` 顶部的：

- `SPECIAL`：港澳台特殊码
- `SUPPLEMENT`：年度表之后新设的县级建制
- `HISTORICAL`：撤销/更名的旧码
- `base_year` 与 `REGION_DATA_VERSION`：基准年份

修改后重新生成，并跑测试。

---

## 9. 代码调用示例

### 9.1 直接使用 PHP 核心库（不经过 HTTP）

```php
<?php
require __DIR__ . '/idcard.php';

$result = idcard_validate('11010519491231002X', [
    'strict' => true,
    'detail' => false,
    'mask'   => false,
]);

if ($result['ok']) {
    echo $result['data']['birthplace'];      // 北京市 朝阳区
    echo $result['data']['gender'];          // 女
    echo $result['data']['checksum']['sum']; // 167
} else {
    echo $result['code'] . ': ' . $result['message'];
}
```

只算校验位，不校验整个号码：

```php
$c = idcard_checksum('11010519491231002');
echo $c['expected'];  // X
echo $c['sum'];       // 167
```

### 9.2 JavaScript（浏览器 / Node.js 18+）

```js
async function checkId(id) {
  const res = await fetch('/idcard-api/api.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ id, strict: 1, detail: 0 })
  });
  const json = await res.json();          // 业务错误也是 HTTP 200
  if (!json.success) {
    throw new Error(`${json.code}: ${json.message}`);
  }
  return json.data;                       // birthplace / gender / birthday ...
}

checkId('11010519491231002X')
  .then(d => console.log(d.birthplace, d.gender))
  .catch(e => console.error(e.message));
```

### 9.3 Python

```python
import requests

resp = requests.post(
    "http://127.0.0.1:8099/api.php",
    json={"id": "11010519491231002X", "strict": True},
    timeout=5,
)
payload = resp.json()
if not payload["success"]:
    raise ValueError(f'{payload["code"]}: {payload["message"]}')

data = payload["data"]
print(data["birthplace"], data["gender"], data["age"])
```

### 9.4 Java 11+

```java
import java.net.URI;
import java.net.http.*;
import java.nio.charset.StandardCharsets;

var client = HttpClient.newHttpClient();
var request = HttpRequest.newBuilder(URI.create("http://127.0.0.1:8099/api.php"))
        .header("Content-Type", "application/json")
        .POST(HttpRequest.BodyPublishers.ofString(
                "{\"id\":\"11010519491231002X\",\"strict\":true}",
                StandardCharsets.UTF_8))
        .build();

var response = client.send(request, HttpResponse.BodyHandlers.ofString());
System.out.println(response.body());
```

### 9.5 Go

```go
package main

import (
    "fmt"
    "io"
    "net/http"
    "strings"
)

func main() {
    body := strings.NewReader(`{"id":"11010519491231002X","strict":true}`)
    resp, err := http.Post("http://127.0.0.1:8099/api.php", "application/json", body)
    if err != nil {
        panic(err)
    }
    defer resp.Body.Close()
    b, _ := io.ReadAll(resp.Body)
    fmt.Println(string(b))
}
```

### 9.6 PHP cURL

```php
$ch = curl_init('http://127.0.0.1:8099/api.php');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode(['id' => '11010519491231002X']),
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 5,
]);
$body = curl_exec($ch);
curl_close($ch);
$json = json_decode($body, true);
```

---

## 10. 示例页面 `demo.html`

`demo.html` 是一个单文件可视化校验台，打开后可以：

- 输入 18 位 / 15 位号码，自动规范化（空格、全角、小写 x）
- 本地即时校验：位数、日期、顺序码、校验位、地址码层级；区县名称本地解析，不依赖接口
- 展示出生日期、星期、性别、周岁、地址码、地区全称、脱敏号码
- 展开 **18 列校验码计算表**：位次、号码、权重、乘积、加权和、余数、映射、第 18 位对照
- 展示 11 格“余数 → 校验码”映射表，当前余数高亮
- 自动探测同目录 `api.php`；在线时以接口结果覆盖本地结果
- 展示接口 JSON、复制 JSON、加载示例号码
- 内置 **3215 条现行 + 24 条历史**区划，断网/无 PHP 时也能显示省、地级、县级和地区全称
- 结果区新增 **归属地区** 面板：省级 / 地级 / 县级三栏、对应代码、完整地区、历史码变更说明

使用：

```bash
cd idcard-api
php -S 127.0.0.1:8099
# 浏览器打开 http://127.0.0.1:8099/demo.html
```

如果 `api.php` 不在同目录，可在页面“接口联调”输入框里改成实际地址。页面只适合内网/演示，**不要把它部署到公网并让用户输入真实身份证号**。

---

## 11. 测试

```bash
cd idcard-api
php tests/run.php
```

当前结果：

```
通过 78 项，失败 0 项
全部测试通过。
```

覆盖范围：

- GB 11643-1999 附录 B 的国标示例
- 大小写 `X`、全角数字、全角 `X`、空格、连字符、制表符
- 15 位升级、17/19 位、空值、字母、非字符串
- 北京/重庆直辖市，东莞/儋州不设区市，济源/石河子省直辖县
- 台湾 `710000`、`830000`，香港 `810000`，澳门 `820000`
- 2025 重庆两江新区 `500157`、历史江北区 `500105`
- 2026 岑岭县 `653132`、草湖市 `659013`
- 横县 `450127` 历史码、未知码 `999999`
- 2 月 30 日、未来日期、1899 年、顺序码 `000`、校验位错误
- `strict` 历史码拒绝、`mask` 脱敏、`detail=0` 精简、数组输入

新增用例直接往 `tests/run.php` 里加 `run_case(...)` 即可。

---

## 12. 安全与合规

身份证号码属于**敏感个人信息**，受《个人信息保护法》《数据安全法》《网络安全法》约束。使用前请确认：

1. **有合法依据**：履行法定义务、订立/履行合同所必需，或取得个人单独同意；不要为“收集而收集”。
2. **最小必要**：只校验、不存储；确需存储时单独加密、单独授权、限期删除。
3. **传输加密**：必须 HTTPS；优先 POST，避免号码出现在 URL、访问日志、浏览器历史、Referer 中。
4. **脱敏展示**：页面和日志用 `mask=1` 或前端脱敏；不要打印完整号码。
5. **访问控制**：接口加鉴权（Token / 签名 / IP 白名单），不要把 `api.php` 完全裸奔在公网。
6. **不留存**：本项目默认不写数据库、不写日志；如自行加日志，务必过滤 `id`。
7. **限流与监控**：内置 120 次/分钟/IP 只是基础保护，生产环境建议叠加 WAF、验证码、风控。
8. **CORS**：默认 `*` 方便调试；生产环境改成指定域名。
9. **不能作实名核验**：校验位只能证明“号码符合编码规则”，不能证明“此人真实存在”。请不要把它当公安实名接口使用。
10. **儿童信息**：涉及未成年人时，需取得监护人同意，并遵守《儿童个人信息网络保护规定》。

---

## 13. 性能与运维

- 每次请求 `require region_data.php`（约 112 KB，3000+ 数组项），PHP 7.4+ 配合 OPcache 时耗时约 **0.2–0.5 ms**（测试机 PHP 8.1）。
- 若 QPS 很高，可把区划表放进 APCu / Redis，或改为常驻进程（Swoole / RoadRunner）。
- 限流文件写在系统临时目录 `idcard_rl_<md5(ip)>.json`；目录不可写时自动放行，不会因权限导致 500。
- 响应 `Cache-Control: no-store`，避免代理缓存号码。
- 生产环境关闭 `display_errors`（已设 `0`），错误写 `error_log`。
- 建议把 `api.php` 放在独立子域名或内网，前面加反向代理与访问日志脱敏。

---

## 14. FAQ

**Q1：第 18 位真的是算出来的吗？**
是。第 18 位由前 17 位按 ISO 7064:1983 MOD 11-2 计算，不能随意填。算法与算例见第 7 节。

**Q2：为什么 `11010519491231002X` 能通过，`110105194912310021` 不行？**
前者的校验位是 `X`（余数 2 映射为 X）；后者写成了 `1`，重算不匹配，返回 `CHECKSUM`。

**Q3：`X` 怎么读？**
罗马数字 10，规范读“十”（shí）。口语读“叉”也能理解，但正式场合读“十”。

**Q4：15 位号码还能用吗？**
15 位是第一代身份证号码，已停止制发。老证在有效期内仍可能见到。本接口 `upgrade=1` 时自动升为 18 位再校验；`upgrade=0` 时直接拒绝。

**Q5：为什么地址码查不到，但校验位是对的？**
可能是已撤销地区、历史码、录入错误，或号码是编造的。默认 `strict=0` 会通过并给 `warnings`；`strict=1` 会返回 `REGION_UNKNOWN`。

**Q6：为什么 `500105` 现在显示“两江新区”？**
2025 年 11 月，国务院批准撤销重庆江北区、渝北区，设立两江新区（`500157`）。老证号码不变，所以按现行区划显示，并保留 `historical_name=江北区`。

**Q7：为什么 `830000` 和 `710000` 都是台湾省？**
`710000` 是 GB/T 2260 的台湾省代码；`830000` 是台湾居民居住证地址码。两者都合法，但来源不同。

**Q8：周岁为什么和我算的差一天？**
按 `Asia/Shanghai` 时区、生日当天满岁计算；服务器时间或时区不同会差一天。响应 `meta.timezone` 固定为 `Asia/Shanghai`。

**Q9：可以批量校验吗？**
当前接口一次一个号码。批量请在调用方循环，或直接 `require idcard.php` 在本地跑，避免 HTTP 开销和限流。

**Q10：能识别“假证”吗？**
不能。只能识别“号码不符合编码规则”。校验位正确的号码仍可能是编造的；真实核验必须对接公安人口库或其他合法实名渠道。

**Q11：为什么顺序码 `000` 一定失败？**
GB 11643-1999 规定顺序码为同一地址、同日出生者的顺序号，`000` 不是有效分配序号，真实证件不会出现。

**Q12：区划数据为什么不是“今天”的？**
民政部县以上代码按年度公布，平台当前标注截止 **2025-12-31**；2026 年新设的岑岭县、草湖市已按国务院公告补入。区划调整不会每天发生，年度表 + 公告补充已足够。

---

## 15. 版本记录

### v1.0（旧版，用户原始包）

- `api.php` 单文件，压缩式代码
- 仅 GET，仅 `id` 参数
- 依赖外部授时 API（101.35.2.25、苏宁、腾讯）
- `region_data.php` 为“省 市 县”长字符串，层级拼接易错
- 所有错误统一 HTTP 200
- 无 POST、无脱敏、无限流、无测试、无示例页

### v2.2（2026-11-29）

- 新增 `fields` 字段选择：客户端只请求自己需要的字段，支持短名、归属短名和完整路径
- 新增 `exclude` 字段排除：可从完整响应中删除不需要的字段
- 新增 `debug=1` 调试对象：返回方法、参数名、选项、字段、限流、PHP 版本、内存等信息，不返回原始号码
- 新增 `INVALID_FIELD`、`AMBIGUOUS_FIELD`、`FIELD_UNAVAILABLE` 三个错误码；请求不存在的字段、短名歧义、当前响应无值都会明确提示
- 接口版本号更新为 `2.2.0`；不传新参数时响应与 2.1 完全兼容

### v2.1（2026-11-29）

- `demo.html` 内置完整区划数据（现行 3215 条 + 历史 24 条），无 PHP / 断网时也能解析并显示省、地级、县级和地区全称
- 结果区新增“归属地区”面板，三栏展示省 / 地级 / 县级及对应代码，历史码显示旧名、变更说明和现行代码
- 接口版本号更新为 `2.1.0`；接口字段与 2.0 兼容，`province`、`city`、`county`、`birthplace`、`region` 均可直接使用

### v2.0（2026-11-29）

- 拆分 `idcard.php` 核心库与 `api.php` HTTP 层
- 新增 `upgrade`、`strict`、`detail`、`mask`、`pretty` 参数
- 支持 GET、POST JSON、POST 表单
- 新增 14 个错误码与 400/405/429/500 状态码
- 区划数据更新到 2025-12-31，补 2026 岑岭县、草湖市
- 新增 24 条历史码识别与提示
- 修复重庆 2025 区划调整（江北/渝北 → 两江新区）
- 修复旧版名称错标：`411627` 应为太康县、`411626` 应为淮阳县
- 新增 3215 条现行码、24 条历史码
- 新增 `demo.html` 示例页、18 列计算表、接口联调
- 新增 `tests/run.php`，78 项断言
- 新增 `tools/fetch_region_data.py`、`tools/build_region_data.py`
- 移除外部授时依赖，统一使用 `Asia/Shanghai`
- 新增 `mask` 脱敏、`no-store`、CORS、IP 限流、输入长度上限
- 重写使用说明为 Markdown（本文件）

---

## 16. 参考标准与链接

- GB 11643-1999《公民身份号码》（现行，1999-07-01 实施）
  - 全国标准信息公共服务平台：<https://std.samr.gov.cn/gb/search/gbDetailed?id=71F772D75D5FD3A7E05397BE0A0AB82A>
  - 国家标准全文公开系统：<https://openstd.samr.gov.cn/bzgk/gb/newGbInfo?hcno=080D6FBF2BB468F9007657F26D60013E>
- ISO 7064:1983 MOD 11-2 校验码系统
- GB/T 2260《中华人民共和国行政区划代码》
- 民政部全国行政区划信息查询平台：<https://zwfw.mca.gov.cn/appsv2/xzqhcx/index.html>
- 《行政区划代码管理办法》（民政部令第 79 号，2025-09-01 施行）：<https://www.gov.cn/gongbao/2025/issue_12226/202508/content_7036972.html>
- 重庆市 2025 年区划调整公告：<https://www.cq.gov.cn/zwgk/zfxxgkml/szfwj/qtgw/202511/t20251107_15148513.html>
- 重庆两江新区代码公告：<https://mzj.cq.gov.cn/zwgk_218/zfxxgkml/tzgg/202512/t20251205_15215632.html>
- 新疆岑岭县设立公告：<https://www.gov.cn/lianbo/202603/content_7063853.htm>
- 新疆草湖市设立公告：<https://www.xinjiang.gov.cn/xinjiang/tzgg/zwgk_com_list.shtml>
- 港澳台居民居住证地址码：<https://www.mps.gov.cn/n6557558/c6202170/content.html>

---

## 17. 许可与免责

本项目仅供学习、内部系统和个人项目使用。使用方应自行确保收集、传输、存储身份证号码的合法性，并承担合规责任。作者不对因使用本工具造成的任何直接或间接损失负责。
