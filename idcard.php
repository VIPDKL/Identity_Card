<?php
/**
 * 公民身份号码校验核心库
 * ------------------------------------------------------------
 * 纯函数实现，不依赖 HTTP 上下文，可被 api.php、CLI、单元测试直接复用。
 *
 * 依据：
 *   - GB 11643-1999《公民身份号码》（现行，1999-07-01 实施）
 *   - ISO 7064:1983 MOD 11-2 校验码系统
 *   - GB/T 2260《中华人民共和国行政区划代码》
 *
 * PHP >= 7.0
 */

declare(strict_types=1);

const IDCARD_WEIGHTS = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
const IDCARD_CHECK_MAP = ['1', '0', 'X', '9', '8', '7', '6', '5', '4', '3', '2'];
const IDCARD_MIN_YEAR = 1900;
const IDCARD_ALGORITHM = 'ISO 7064:1983 MOD 11-2';
const IDCARD_TIMEZONE = 'Asia/Shanghai';
const IDCARD_MUNICIPALITIES = ['110000', '120000', '310000', '500000'];
const IDCARD_GENERIC_CITY = ['市辖区', '省直辖县级行政区划', '自治区直辖县级行政区划'];

/**
 * “省直辖县级行政区划”还是“自治区直辖县级行政区划”，按省级名称判断。
 */
function idcard_direct_county_label(string $province): string
{
    return strpos($province, '自治区') !== false ? '自治区直辖县级行政区划' : '省直辖县级行政区划';
}

/**
 * 载入行政区划数据（只加载一次）。
 *
 * @return array{current: array<string,string>, historical: array<string,array{0:string,1:?string}>}
 */
function idcard_region_data(): array
{
    static $data = null;
    if ($data === null) {
        $data = require __DIR__ . '/region_data.php';
    }
    return $data;
}

/**
 * 规范化用户输入：去空白、全角转半角、去连字符、X 统一大写。
 */
function idcard_normalize($raw): string
{
    if (is_int($raw) || is_float($raw)) {
        $raw = (string) $raw;
    }
    if (!is_string($raw)) {
        return '';
    }

    $s = trim($raw);

    if (function_exists('mb_convert_kana')) {
        // a: 全角字母数字 → 半角；s: 全角空格 → 半角空格
        $s = mb_convert_kana($s, 'as', 'UTF-8');
    } else {
        $s = strtr($s, [
            '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4',
            '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
            'Ｘ' => 'X', 'ｘ' => 'X', '　' => ' ',
        ]);
    }

    // 去掉所有空白（含全角空格）和常见分隔符
    $s = preg_replace('/[\s\x{3000}]+/u', '', $s);
    $s = str_replace(['-', '—', '_'], '', $s);

    return strtoupper($s);
}

/**
 * 计算 17 位本体码对应的校验码（第 18 位）。
 *
 * 公式：S = Σ(a_i × W_i)，i = 1..17；W = [7,9,10,5,8,4,2,1,6,3,7,9,10,5,8,4,2]
 *      校验码 = MAP[S mod 11]，MAP = [1,0,X,9,8,7,6,5,4,3,2]
 *
 * @return array{algorithm:string,weights:array<int,int>,digits:array<int,int>,products:array<int,int>,sum:int,remainder:int,expected:string}
 */
function idcard_checksum(string $first17): array
{
    $weights = IDCARD_WEIGHTS;
    $digits = [];
    $products = [];
    $sum = 0;

    for ($i = 0; $i < 17; $i++) {
        $digit = (int) $first17[$i];
        $product = $digit * $weights[$i];
        $digits[] = $digit;
        $products[] = $product;
        $sum += $product;
    }

    $remainder = $sum % 11;

    return [
        'algorithm' => IDCARD_ALGORITHM,
        'weights' => $weights,
        'digits' => $digits,
        'products' => $products,
        'sum' => $sum,
        'remainder' => $remainder,
        'expected' => IDCARD_CHECK_MAP[$remainder],
    ];
}

/**
 * 判断行政区划代码层级：1=省级，2=地级，3=县级。
 */
function idcard_region_level(string $code): int
{
    if (substr($code, 4, 2) === '00') {
        return substr($code, 2, 4) === '0000' ? 1 : 2;
    }
    return 3;
}

/**
 * 解析 6 位地址码，拼装省 / 市 / 县全称。
 * 支持现行码、历史码（含“旧码 → 现行码”别名）和未知码。
 */
function idcard_resolve_region(string $code): array
{
    $data = idcard_region_data();
    $current = $data['current'];
    $historical = $data['historical'];

    $status = 'current';
    $historicalName = null;
    $alias = null;
    $effective = $code;
    $known = true;

    if (isset($current[$code])) {
        $effective = $code;
    } elseif (isset($historical[$code])) {
        $status = 'historical';
        $historicalName = $historical[$code][0];
        $alias = $historical[$code][1];
        $effective = $alias !== null ? $alias : $code;
    } else {
        $status = 'unknown';
        $known = false;
    }

    $level = idcard_region_level($effective);
    $provinceCode = substr($effective, 0, 2) . '0000';
    $province = isset($current[$provinceCode]) ? $current[$provinceCode] : '';

    $cityCode = $level >= 2 ? substr($effective, 0, 4) . '00' : '';
    $city = '';
    $county = '';
    $countyCode = '';

    if ($level === 2) {
        $city = isset($current[$effective]) ? $current[$effective] : (string) $historicalName;
    } elseif ($level === 3) {
        if (isset($current[$cityCode])) {
            $city = $current[$cityCode];
        } elseif (in_array($provinceCode, IDCARD_MUNICIPALITIES, true)) {
            $city = '市辖区';
        } elseif (substr($effective, 2, 2) === '90') {
            $city = idcard_direct_county_label($province);
        }

        if ($status === 'current') {
            $county = isset($current[$effective]) ? $current[$effective] : '';
        } elseif ($alias !== null) {
            $county = isset($current[$alias]) ? $current[$alias] : '';
        } else {
            $county = (string) $historicalName;
        }
        $countyCode = $effective;
    }

    $parts = [$province];
    if ($city !== '' && !in_array($city, IDCARD_GENERIC_CITY, true)) {
        $parts[] = $city;
    }
    if ($county !== '') {
        $parts[] = $county;
    }
    $birthplace = trim(implode(' ', array_filter($parts, 'strlen')));

    return [
        'known' => $known,
        'status' => $status,
        'level' => $level,
        'address_code' => $code,
        'province_code' => $provinceCode,
        'city_code' => $cityCode,
        'county_code' => $countyCode,
        'province' => $province,
        'city' => $city,
        'county' => $county,
        'birthplace' => $birthplace,
        'historical_name' => $historicalName,
        'alias_code' => $alias,
    ];
}

/**
 * 年龄与周岁明细（按北京时间计算，生日当天为满岁）。
 */
function idcard_age(string $birthday): array
{
    $tz = new DateTimeZone(IDCARD_TIMEZONE);
    $birth = new DateTimeImmutable($birthday . ' 00:00:00', $tz);
    $now = new DateTimeImmutable('now', $tz);
    $diff = $birth->diff($now);

    return [
        'years' => (int) $diff->y,
        'months' => (int) $diff->m,
        'days' => (int) $diff->d,
    ];
}

/**
 * 脱敏：保留前 6 位和后 4 位，中间 8 位用 * 代替。
 */
function idcard_mask(string $id): string
{
    if (strlen($id) !== 18) {
        return $id;
    }
    return substr($id, 0, 6) . str_repeat('*', 8) . substr($id, -4);
}

/**
 * 中文星期。
 */
function idcard_weekday(string $birthday): string
{
    $names = ['星期一', '星期二', '星期三', '星期四', '星期五', '星期六', '星期日'];
    $tz = new DateTimeZone(IDCARD_TIMEZONE);
    $date = new DateTimeImmutable($birthday . ' 00:00:00', $tz);
    return $names[(int) $date->format('N') - 1];
}

/**
 * 校验身份证号码。
 *
 * 选项：
 *   upgrade  bool 默认 true   15 位旧号码自动升为 18 位
 *   strict   bool 默认 false  地址码必须是现行有效代码
 *   detail   bool 默认 true   是否返回逐位计算明细
 *   mask     bool 默认 false  返回的 idcard 是否脱敏
 *
 * @return array{ok:bool,code:string,message:string,data:array<string,mixed>}
 */
function idcard_validate($raw, array $options = []): array
{
    $upgrade = array_key_exists('upgrade', $options) ? (bool) $options['upgrade'] : true;
    $strict = array_key_exists('strict', $options) ? (bool) $options['strict'] : false;
    $detail = array_key_exists('detail', $options) ? (bool) $options['detail'] : true;
    $mask = array_key_exists('mask', $options) ? (bool) $options['mask'] : false;

    $input = idcard_normalize($raw);

    if ($input === '') {
        return idcard_error('EMPTY', '身份证号码不能为空（参数 id）');
    }

    $upgradedFrom15 = false;
    $original15 = null;

    if (strlen($input) === 15) {
        if (!$upgrade) {
            return idcard_error(
                'LENGTH',
                '15 位旧号码需要设置 upgrade=1 自动升级为 18 位',
                ['length' => 15, 'hint' => 'GB 11643-1999 起统一使用 18 位号码']
            );
        }
        if (!preg_match('/^\d{15}$/D', $input)) {
            return idcard_error('CHARSET', '15 位旧号码只能由 15 位数字组成', ['length' => 15]);
        }

        $original15 = $input;
        $first17 = substr($input, 0, 6) . '19' . substr($input, 6, 9);
        $input = $first17 . idcard_checksum($first17)['expected'];
        $upgradedFrom15 = true;
    }

    if (strlen($input) !== 18) {
        return idcard_error(
            'LENGTH',
            '身份证号码位数不正确：应为 18 位，当前为 ' . strlen($input) . ' 位',
            ['length' => strlen($input), 'hint' => '18 位 = 6 位地址码 + 8 位出生日期 + 3 位顺序码 + 1 位校验码']
        );
    }

    if (!preg_match('/^\d{17}[\dX]$/D', $input)) {
        return idcard_error(
            'CHARSET',
            '身份证号码格式不正确：前 17 位必须是数字，末位只能是数字或 X',
            ['length' => 18, 'hint' => '请检查是否混入了字母、空格或标点']
        );
    }

    $year = (int) substr($input, 6, 4);
    $month = (int) substr($input, 10, 2);
    $day = (int) substr($input, 12, 2);
    $birthday = sprintf('%04d-%02d-%02d', $year, $month, $day);

    if ($year < IDCARD_MIN_YEAR) {
        return idcard_error(
            'BIRTHDAY_TOO_EARLY',
            '出生年份不能早于 ' . IDCARD_MIN_YEAR . ' 年',
            ['birthday' => $birthday]
        );
    }

    if (!checkdate($month, $day, $year)) {
        return idcard_error(
            'BIRTHDAY_INVALID',
            '出生日期无效：' . $birthday . ' 不是真实存在的日期',
            ['birthday' => $birthday]
        );
    }

    $tz = new DateTimeZone(IDCARD_TIMEZONE);
    $birthDate = new DateTimeImmutable($birthday . ' 00:00:00', $tz);
    $now = new DateTimeImmutable('now', $tz);
    if ($birthDate > $now) {
        return idcard_error(
            'BIRTHDAY_FUTURE',
            '出生日期不能晚于当前日期（' . $now->format('Y-m-d') . '）',
            ['birthday' => $birthday, 'today' => $now->format('Y-m-d')]
        );
    }

    $sequence = substr($input, 14, 3);
    if ($sequence === '000') {
        return idcard_error(
            'SEQUENCE_ZERO',
            '顺序码不能为 000，真实证件不会使用该序号',
            ['sequence' => $sequence]
        );
    }

    $checksum = idcard_checksum(substr($input, 0, 17));
    $actual = $input[17];
    if ($checksum['expected'] !== $actual) {
        $message = '校验位错误：按前 17 位计算应为 ' . $checksum['expected'] . '，实际为 ' . $actual;
        return idcard_error('CHECKSUM', $message, [
            'expected' => $checksum['expected'],
            'actual' => $actual,
            'sum' => $checksum['sum'],
            'remainder' => $checksum['remainder'],
            'weights' => $checksum['weights'],
        ]);
    }

    $addressCode = substr($input, 0, 6);
    $region = idcard_resolve_region($addressCode);

    if ($region['status'] === 'unknown' && $strict) {
        return idcard_error(
            'REGION_UNKNOWN',
            '地址码 ' . $addressCode . ' 不在现行行政区划代码表中',
            ['address_code' => $addressCode, 'hint' => '如为老证件，可关闭 strict 参数']
        );
    }

    if ($region['status'] === 'historical' && $strict) {
        return idcard_error(
            'REGION_HISTORICAL',
            '地址码 ' . $addressCode . ' 为历史代码（' . $region['historical_name'] . '），strict 模式要求现行代码',
            ['address_code' => $addressCode, 'historical_name' => $region['historical_name'], 'alias_code' => $region['alias_code']]
        );
    }

    $warnings = [];
    if ($region['status'] === 'historical') {
        if ($region['alias_code'] !== null) {
            $warnings[] = '地址码 ' . $addressCode . ' 已变更（' . $region['historical_name'] . ' → ' . $region['county']
                . '，现行代码 ' . $region['alias_code'] . '），证件号码终身不变，按现行区划显示';
        } else {
            $warnings[] = '地址码 ' . $addressCode . ' 为历史代码（' . $region['historical_name'] . '），已不在现行区划表中';
        }
    } elseif ($region['status'] === 'unknown') {
        $warnings[] = '地址码 ' . $addressCode . ' 未在现行区划代码表中，可能为已撤销地区或录入有误';
    }

    $gender = ((int) $input[16]) % 2 === 1 ? '男' : '女';
    $age = idcard_age($birthday);

    $data = [
        'idcard' => $mask ? idcard_mask($input) : $input,
        'idcard_masked' => idcard_mask($input),
        'input' => $mask ? idcard_mask($input) : ($upgradedFrom15 ? $original15 : $input),
        'upgraded_from_15' => $upgradedFrom15,
        'address_code' => $addressCode,
        'birthday' => $birthday,
        'birthday_weekday' => idcard_weekday($birthday),
        'gender' => $gender,
        'age' => $age['years'],
        'age_detail' => $age,
        'sequence_code' => $sequence,
        'province' => $region['province'],
        'city' => $region['city'],
        'county' => $region['county'],
        'birthplace' => $region['birthplace'],
        'region' => [
            'address_code' => $region['address_code'],
            'province_code' => $region['province_code'],
            'city_code' => $region['city_code'],
            'county_code' => $region['county_code'],
            'province' => $region['province'],
            'city' => $region['city'],
            'county' => $region['county'],
            'birthplace' => $region['birthplace'],
            'level' => $region['level'],
            'status' => $region['status'],
            'historical_name' => $region['historical_name'],
            'alias_code' => $region['alias_code'],
        ],
        'checksum' => [
            'algorithm' => IDCARD_ALGORITHM,
            'expected' => $checksum['expected'],
            'actual' => $actual,
            'sum' => $checksum['sum'],
            'remainder' => $checksum['remainder'],
            'passed' => true,
        ],
        'validations' => [
            'length' => true,
            'charset' => true,
            'birthday' => true,
            'sequence' => true,
            'checksum' => true,
            'region' => $region['known'],
        ],
        'warnings' => $warnings,
    ];

    if ($detail) {
        $data['checksum']['weights'] = $checksum['weights'];
        $data['checksum']['digits'] = $checksum['digits'];
        $data['checksum']['products'] = $checksum['products'];
    }

    return [
        'ok' => true,
        'code' => 'OK',
        'message' => $warnings ? '校验通过（有 1 条提示）' : '校验通过',
        'data' => $data,
    ];
}

/**
 * 构造统一的错误结构。
 */
function idcard_error(string $code, string $message, array $data = []): array
{
    return [
        'ok' => false,
        'code' => $code,
        'message' => $message,
        'data' => $data,
    ];
}
