<?php
/**
 * 公民身份号码校验 API（HTTP 入口）
 * ------------------------------------------------------------
 * 入口参数、响应结构、错误码见 README.md。
 * 核心算法在 idcard.php，本文件只负责 HTTP 层：参数解析、限流、CORS、JSON 输出。
 *
 * PHP >= 7.0
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Shanghai');
ini_set('display_errors', '0');
error_reporting(E_ALL);

require __DIR__ . '/idcard.php';

// 预载区划数据：确保常量（数据版本 / 来源）在任何分支都可用
idcard_region_data();

/* ----------------------------- 可配置项 ----------------------------- */

/** 每个 IP 每分钟允许的请求数，0 表示关闭限流 */
const API_RATE_LIMIT = 120;

/** 允许的跨域来源，'*' 表示允许任意来源 */
const API_ALLOW_ORIGIN = '*';

/** 单次输入的最大字符数（防止超长字符串） */
const API_MAX_INPUT_LENGTH = 64;

/** 单次 fields / exclude 最多允许的字段数 */
const API_MAX_FIELDS = 64;

/** 当前 API 版本号 */
const API_VERSION = '2.2.0';

/* ----------------------------- 基础函数 ----------------------------- */

function api_headers(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: ' . API_ALLOW_ORIGIN);
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function api_meta(float $start): array
{
    return [
        'api_version' => API_VERSION,
        'algorithm' => IDCARD_ALGORITHM,
        'region_data_version' => defined('REGION_DATA_VERSION') ? REGION_DATA_VERSION : null,
        'region_data_source' => defined('REGION_DATA_SOURCE') ? REGION_DATA_SOURCE : null,
        'region_data_cutoff' => defined('REGION_DATA_CUTOFF') ? REGION_DATA_CUTOFF : null,
        'region_data_supplement' => defined('REGION_DATA_SUPPLEMENT') ? REGION_DATA_SUPPLEMENT : null,
        'region_data_generated' => defined('REGION_DATA_BUILT') ? REGION_DATA_BUILT : null,
        'server_time' => date('Y-m-d H:i:s'),
        'timezone' => IDCARD_TIMEZONE,
        'elapsed_ms' => round((microtime(true) - $start) * 1000, 2),
    ];
}

function api_output(array $payload, int $status = 200, bool $pretty = false): void
{
    http_response_code($status);
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if ($pretty) {
        $flags |= JSON_PRETTY_PRINT;
    }
    $json = json_encode($payload, $flags);
    if ($json === false) {
        http_response_code(500);
        $json = '{"success":false,"code":"INTERNAL_ERROR","message":"响应序列化失败"}';
    }
    echo $json;
}

function api_param(array $params, string $key, $default = null)
{
    return array_key_exists($key, $params) ? $params[$key] : $default;
}

/**
 * 解析布尔参数：1/true/yes/on 为 true，0/false/no/off 为 false，其余取默认值。
 */
function api_bool($value, bool $default): bool
{
    if ($value === null) {
        return $default;
    }
    if (is_bool($value)) {
        return $value;
    }
    $v = strtolower(trim((string) $value));
    if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
        return true;
    }
    if (in_array($v, ['0', 'false', 'no', 'off', ''], true)) {
        return false;
    }
    return $default;
}

/**
 * 判断数组是否为“列表”（键从 0 开始连续递增）。PHP 7 无 array_is_list。
 */
function api_is_list(array $array): bool
{
    $expected = 0;
    foreach ($array as $key => $_) {
        if ($key !== $expected) {
            return false;
        }
        $expected++;
    }
    return true;
}

/**
 * 响应字段白名单。字段名大小写不敏感；数组（如 weights）按整体返回。
 * 这里列出的是“协议支持”的字段，不代表当前响应一定有值。
 */
function api_known_fields(): array
{
    static $fields = null;
    if ($fields !== null) {
        return $fields;
    }

    $fields = [
        // 顶层
        'success', 'code', 'message', 'data', 'meta', 'debug',
        // 基本资料
        'data.idcard', 'data.idcard_masked', 'data.input', 'data.upgraded_from_15',
        'data.address_code', 'data.birthday', 'data.birthday_weekday', 'data.gender',
        'data.age', 'data.age_detail', 'data.age_detail.years', 'data.age_detail.months',
        'data.age_detail.days', 'data.sequence_code', 'data.province', 'data.city',
        'data.county', 'data.birthplace',
        // 区划明细
        'data.region', 'data.region.address_code', 'data.region.province_code',
        'data.region.city_code', 'data.region.county_code', 'data.region.province',
        'data.region.city', 'data.region.county', 'data.region.birthplace',
        'data.region.level', 'data.region.status', 'data.region.historical_name',
        'data.region.alias_code',
        // 校验码明细
        'data.checksum', 'data.checksum.algorithm', 'data.checksum.expected',
        'data.checksum.actual', 'data.checksum.sum', 'data.checksum.remainder',
        'data.checksum.passed', 'data.checksum.weights', 'data.checksum.digits',
        'data.checksum.products',
        // 校验结果
        'data.validations', 'data.validations.length', 'data.validations.charset',
        'data.validations.birthday', 'data.validations.sequence',
        'data.validations.checksum', 'data.validations.region',
        'data.warnings',
        // 错误响应中可能出现的 data 字段
        'data.length', 'data.hint', 'data.today', 'data.sequence', 'data.expected',
        'data.actual', 'data.sum', 'data.remainder', 'data.weights',
        'data.historical_name', 'data.alias_code',
        // meta
        'meta.api_version', 'meta.algorithm', 'meta.region_data_version',
        'meta.region_data_source', 'meta.region_data_cutoff',
        'meta.region_data_supplement', 'meta.region_data_generated',
        'meta.server_time', 'meta.timezone', 'meta.elapsed_ms',
        'meta.region_data_counts', 'meta.region_data_counts.current',
        'meta.region_data_counts.historical',
    ];

    return $fields;
}

/**
 * 解析 fields / exclude 参数。
 * 支持 "a,b,c"、JSON 字符串数组、逗号（中英文）和空白分隔。
 *
 * @return array{tokens:array<int,string>,error:?string}
 */
function api_parse_field_list($value, string $name): array
{
    if ($value === null) {
        return ['tokens' => [], 'error' => null];
    }

    $chunks = [];
    if (is_array($value)) {
        foreach ($value as $item) {
            if (!is_string($item)) {
                return ['tokens' => [], 'error' => "参数 {$name} 的数组元素必须全部是字符串"];
            }
            $chunks[] = $item;
        }
    } elseif (is_string($value)) {
        $chunks[] = $value;
    } else {
        return ['tokens' => [], 'error' => "参数 {$name} 必须是逗号分隔字符串或字符串数组"];
    }

    $tokens = [];
    $seen = [];
    foreach ($chunks as $chunk) {
        $parts = preg_split('/[,，\s]+/u', $chunk);
        if ($parts === false) {
            $parts = [$chunk];
        }
        foreach ($parts as $part) {
            $token = trim((string) $part);
            if ($token === '') {
                continue;
            }
            $key = strtolower($token);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $tokens[] = $token;
            if (count($tokens) > API_MAX_FIELDS) {
                return ['tokens' => [], 'error' => "参数 {$name} 最多允许 " . API_MAX_FIELDS . ' 个字段'];
            }
        }
    }

    return ['tokens' => $tokens, 'error' => null];
}

/**
 * 把字段 token 解析成完整路径。
 * 规则：完整路径优先；否则先查 data.<token>，再查 meta.<token>；
 * 同时命中 data 和 meta 的短名（如 algorithm）会报歧义，要求写完整路径。
 *
 * @return array{paths:array<int,string>,invalid:array<int,string>,ambiguous:array<int,array{field:string,candidates:array<int,string>}>,available:array<int,string>}
 */
function api_resolve_fields(array $tokens): array
{
    $known = api_known_fields();
    $map = array_fill_keys($known, true);
    $roots = ['success', 'code', 'message', 'data', 'meta', 'debug'];
    // 这些字段只在错误响应的 data 顶层出现；短名优先指向正常响应里的同名字段。
    $errorOnly = [
        'data.length', 'data.hint', 'data.today', 'data.sequence', 'data.expected',
        'data.actual', 'data.sum', 'data.remainder', 'data.weights',
        'data.historical_name', 'data.alias_code',
    ];
    $errorMap = array_fill_keys($errorOnly, true);
    $paths = [];
    $invalid = [];
    $ambiguous = [];

    foreach ($tokens as $token) {
        $t = strtolower(trim($token));
        if ($t === '') {
            continue;
        }

        // 完整路径、顶层字段：按字面匹配
        if (in_array($t, $roots, true) || (strpos($t, '.') !== false && isset($map[$t]))) {
            $paths[$t] = true;
            continue;
        }

        // 直接 data.xxx 优先（如 birthday、gender、birthplace）
        // 只在错误里出现的 data.xxx 不参与短名优先，必须写完整路径。
        if (isset($map['data.' . $t]) && !isset($errorMap['data.' . $t])) {
            $paths['data.' . $t] = true;
            continue;
        }

        $candidates = [];
        // meta.xxx、以及任意以 .xxx 结尾的嵌套路径
        foreach ($known as $path) {
            if (isset($errorMap[$path])) {
                continue;
            }
            $suffix = '.' . $t;
            if (substr($path, -strlen($suffix)) === $suffix) {
                $candidates[$path] = true;
            }
        }

        $list = array_keys($candidates);
        if (count($list) === 1) {
            $paths[$list[0]] = true;
        } elseif (count($list) > 1) {
            $ambiguous[] = ['field' => $token, 'candidates' => $list];
        } else {
            $invalid[] = $token;
        }
    }

    return [
        'paths' => array_keys($paths),
        'invalid' => $invalid,
        'ambiguous' => $ambiguous,
        'available' => $known,
    ];
}

/**
 * 取嵌套路径的值；$exists 通过引用返回是否真实存在。
 */
function api_get_path(array $payload, string $path, bool &$exists)
{
    $exists = true;
    $current = $payload;
    foreach (explode('.', $path) as $segment) {
        if (!is_array($current) || !array_key_exists($segment, $current)) {
            $exists = false;
            return null;
        }
        $current = $current[$segment];
    }
    return $current;
}

/**
 * 按点号路径写入嵌套数组。
 */
function api_set_path(array &$target, string $path, $value): void
{
    $segments = explode('.', $path);
    $last = count($segments) - 1;
    $ref = &$target;
    foreach ($segments as $i => $segment) {
        if ($i === $last) {
            $ref[$segment] = $value;
            return;
        }
        if (!isset($ref[$segment]) || !is_array($ref[$segment])) {
            $ref[$segment] = [];
        }
        $ref = &$ref[$segment];
    }
}

/**
 * 删除嵌套路径；不存在返回 false。
 */
function api_unset_path(array &$target, string $path): bool
{
    $segments = explode('.', $path);
    $last = count($segments) - 1;
    $ref = &$target;
    foreach ($segments as $i => $segment) {
        if ($i === $last) {
            if (!is_array($ref) || !array_key_exists($segment, $ref)) {
                return false;
            }
            unset($ref[$segment]);
            return true;
        }
        if (!is_array($ref) || !array_key_exists($segment, $ref) || !is_array($ref[$segment])) {
            return false;
        }
        $ref = &$ref[$segment];
    }
    return false;
}

/**
 * 收集当前响应中实际存在的字段路径；列表只收自身，不展开下标。
 *
 * @param array<int,string> $paths
 */
function api_collect_paths(array $node, string $prefix, array &$paths): void
{
    $isList = api_is_list($node);
    foreach ($node as $key => $value) {
        $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
        $paths[] = $path;
        if (is_array($value) && !$isList && !api_is_list($value)) {
            api_collect_paths($value, $path, $paths);
        }
    }
}

/**
 * @return array<int,string>
 */
function api_payload_paths(array $payload): array
{
    $paths = [];
    api_collect_paths($payload, '', $paths);
    return $paths;
}

/**
 * 只保留请求的字段路径。
 *
 * @param array<int,string> $paths
 * @param array<int,string> $missing
 */
function api_project_payload(array $payload, array $paths, array &$missing): array
{
    if ($paths === []) {
        return $payload;
    }

    $out = [];
    foreach ($paths as $path) {
        $exists = false;
        $value = api_get_path($payload, $path, $exists);
        if (!$exists) {
            $missing[] = $path;
            continue;
        }
        api_set_path($out, $path, $value);
    }
    return $out;
}

/**
 * 删除排除字段路径（不存在则忽略）。
 *
 * @param array<int,string> $paths
 */
function api_exclude_payload(array $payload, array $paths): array
{
    foreach ($paths as $path) {
        api_unset_path($payload, $path);
    }
    return $payload;
}

/**
 * 调试信息：只包含结构、参数名和统计，不返回原始身份证号。
 */
function api_debug_info(
    string $method,
    string $contentType,
    array $params,
    array $options,
    array $fieldTokens,
    array $excludeTokens,
    array $limit,
    array $result,
    $rawId,
    float $start
): array {
    return [
        'request_id' => bin2hex(random_bytes(4)),
        'method' => $method,
        'content_type' => $contentType,
        'param_keys' => array_keys($params),
        'input_length' => is_string($rawId) ? strlen($rawId) : 0,
        'options' => $options,
        'requested_fields' => $fieldTokens,
        'excluded_fields' => $excludeTokens,
        'result_code' => $result['code'],
        'result_ok' => $result['ok'],
        'rate_limit' => [
            'remaining' => $limit['remaining'],
            'reset' => $limit['reset'],
        ],
        'php_version' => PHP_VERSION,
        'memory_kb' => round(memory_get_usage(true) / 1024, 1),
        'elapsed_ms' => round((microtime(true) - $start) * 1000, 2),
    ];
}

/**
 * 简单固定窗口限流：每个 IP 一个临时文件。
 * 文件不可写时直接放行，避免因权限问题导致接口不可用。
 *
 * @return array{allowed:bool,remaining:int,reset:int}
 */
function api_rate_limit(string $ip): array
{
    if (API_RATE_LIMIT <= 0) {
        return ['allowed' => true, 'remaining' => -1, 'reset' => 0];
    }

    $file = sys_get_temp_dir() . '/idcard_rl_' . md5($ip) . '.json';
    $now = time();
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return ['allowed' => true, 'remaining' => -1, 'reset' => 0];
    }

    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return ['allowed' => true, 'remaining' => -1, 'reset' => 0];
    }

    $raw = stream_get_contents($fp);
    $state = json_decode((string) $raw, true);
    if (!is_array($state) || !isset($state['window'], $state['count'])) {
        $state = ['window' => $now, 'count' => 0];
    }

    if ($now - (int) $state['window'] >= 60) {
        $state = ['window' => $now, 'count' => 0];
    }

    $state['count'] = (int) $state['count'] + 1;
    $remaining = API_RATE_LIMIT - $state['count'];
    $reset = (int) $state['window'] + 60 - $now;

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($state));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    return [
        'allowed' => $state['count'] <= API_RATE_LIMIT,
        'remaining' => max(0, $remaining),
        'reset' => max(0, $reset),
    ];
}

/* ----------------------------- 主流程 ----------------------------- */

$start = microtime(true);
api_headers();

$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method !== 'GET' && $method !== 'POST') {
    api_output([
        'success' => false,
        'code' => 'METHOD_NOT_ALLOWED',
        'message' => '仅支持 GET 或 POST 请求',
        'meta' => api_meta($start),
    ], 405);
    exit;
}

try {
    $contentType = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string) $_SERVER['CONTENT_TYPE']) : '';
    $params = $_GET;
    if ($method === 'POST') {
        if (strpos($contentType, 'application/json') !== false) {
            $body = file_get_contents('php://input');
            $json = json_decode((string) $body, true);
            if (is_array($json)) {
                $params = array_merge($params, $json);
            }
        } else {
            $params = array_merge($params, $_POST);
        }
    }

    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
    $limit = api_rate_limit($ip);
    if (!$limit['allowed']) {
        header('Retry-After: ' . $limit['reset']);
        api_output([
            'success' => false,
            'code' => 'RATE_LIMITED',
            'message' => '请求过于频繁，请稍后再试',
            'data' => ['limit_per_minute' => API_RATE_LIMIT, 'retry_after' => $limit['reset']],
            'meta' => api_meta($start),
        ], 429);
        exit;
    }

    $rawId = api_param($params, 'id', null);
    if (is_array($rawId) || is_object($rawId)) {
        api_output([
            'success' => false,
            'code' => 'INVALID_PARAM',
            'message' => '参数 id 必须是字符串',
            'meta' => api_meta($start),
        ], 400);
        exit;
    }

    if (is_string($rawId) && strlen($rawId) > API_MAX_INPUT_LENGTH) {
        api_output([
            'success' => false,
            'code' => 'INVALID_PARAM',
            'message' => '参数 id 过长（最多 ' . API_MAX_INPUT_LENGTH . ' 个字符）',
            'meta' => api_meta($start),
        ], 400);
        exit;
    }

    $fieldParsed = api_parse_field_list(api_param($params, 'fields'), 'fields');
    if ($fieldParsed['error'] !== null) {
        api_output([
            'success' => false,
            'code' => 'INVALID_PARAM',
            'message' => $fieldParsed['error'],
            'data' => ['parameter' => 'fields'],
            'meta' => api_meta($start),
        ], 400);
        exit;
    }

    $excludeParsed = api_parse_field_list(api_param($params, 'exclude'), 'exclude');
    if ($excludeParsed['error'] !== null) {
        api_output([
            'success' => false,
            'code' => 'INVALID_PARAM',
            'message' => $excludeParsed['error'],
            'data' => ['parameter' => 'exclude'],
            'meta' => api_meta($start),
        ], 400);
        exit;
    }

    $fieldResolved = api_resolve_fields($fieldParsed['tokens']);
    $excludeResolved = api_resolve_fields($excludeParsed['tokens']);
    $invalidFields = array_merge($fieldResolved['invalid'], $excludeResolved['invalid']);
    $ambiguousFields = array_merge($fieldResolved['ambiguous'], $excludeResolved['ambiguous']);

    if ($invalidFields !== [] || $ambiguousFields !== []) {
        $parts = [];
        if ($invalidFields !== []) {
            $parts[] = '请求字段不存在：' . implode('、', $invalidFields);
        }
        if ($ambiguousFields !== []) {
            $names = [];
            $examples = [];
            foreach ($ambiguousFields as $item) {
                $names[] = $item['field'];
                foreach ($item['candidates'] as $candidate) {
                    $examples[] = $candidate;
                }
            }
            $parts[] = '字段有歧义：' . implode('、', $names)
                . '（可用完整路径：' . implode('、', array_slice(array_unique($examples), 0, 6)) . '）';
        }
        api_output([
            'success' => false,
            'code' => $invalidFields !== [] ? 'INVALID_FIELD' : 'AMBIGUOUS_FIELD',
            'message' => implode('；', $parts),
            'data' => [
                'invalid_fields' => $invalidFields,
                'ambiguous_fields' => $ambiguousFields,
                'available_fields' => api_known_fields(),
                'total_available' => count(api_known_fields()),
            ],
            'meta' => api_meta($start),
        ], 400);
        exit;
    }

    $options = [
        'upgrade' => api_bool(api_param($params, 'upgrade'), true),
        'strict' => api_bool(api_param($params, 'strict'), false),
        'detail' => api_bool(api_param($params, 'detail'), true),
        'mask' => api_bool(api_param($params, 'mask'), false),
    ];

    $debug = api_bool(api_param($params, 'debug'), false);
    $wantDebug = $debug || in_array('debug', $fieldResolved['paths'], true);
    $result = idcard_validate($rawId, $options);

    $payload = [
        'success' => $result['ok'],
        'code' => $result['code'],
        'message' => $result['message'],
        'data' => $result['data'],
        'meta' => api_meta($start),
    ];

    if ($result['ok']) {
        $payload['meta']['region_data_counts'] = [
            'current' => defined('REGION_DATA_CURRENT_COUNT') ? REGION_DATA_CURRENT_COUNT : null,
            'historical' => defined('REGION_DATA_HISTORICAL_COUNT') ? REGION_DATA_HISTORICAL_COUNT : null,
        ];
    }

    if ($wantDebug) {
        $payload['debug'] = api_debug_info(
            $method, $contentType, $params, $options, $fieldParsed['tokens'],
            $excludeParsed['tokens'], $limit, $result, $rawId, $start
        );
    }

    $payload['meta']['elapsed_ms'] = round((microtime(true) - $start) * 1000, 2);

    if ($fieldResolved['paths'] !== []) {
        $missing = [];
        $projected = api_project_payload($payload, $fieldResolved['paths'], $missing);
        if ($missing !== []) {
            api_output([
                'success' => false,
                'code' => 'FIELD_UNAVAILABLE',
                'message' => '当前响应没有请求的字段：' . implode('、', $missing),
                'data' => [
                    'unavailable_fields' => $missing,
                    'available_in_response' => api_payload_paths($payload),
                    'original_code' => $result['code'],
                    'original_message' => $result['message'],
                ],
                'meta' => api_meta($start),
            ], 400);
            exit;
        }
        $payload = $projected;
    }

    // debug=1 是调试开关：即使 fields 只选了业务字段，也补回 debug（除非显式 exclude=debug）
    if ($debug && !isset($payload['debug']) && !in_array('debug', $excludeResolved['paths'], true)) {
        $payload['debug'] = api_debug_info(
            $method, $contentType, $params, $options, $fieldParsed['tokens'],
            $excludeParsed['tokens'], $limit, $result, $rawId, $start
        );
    }

    if ($excludeResolved['paths'] !== []) {
        $payload = api_exclude_payload($payload, $excludeResolved['paths']);
    }

    if (isset($payload['meta']) && is_array($payload['meta']) && array_key_exists('elapsed_ms', $payload['meta'])) {
        $payload['meta']['elapsed_ms'] = round((microtime(true) - $start) * 1000, 2);
    }

    $pretty = api_bool(api_param($params, 'pretty'), false);
    api_output($payload, 200, $pretty);
} catch (Throwable $e) {
    error_log('[idcard-api] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    api_output([
        'success' => false,
        'code' => 'INTERNAL_ERROR',
        'message' => '服务内部错误，请检查服务器日志',
        'meta' => api_meta($start),
    ], 500);
}
