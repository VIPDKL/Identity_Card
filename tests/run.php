<?php
/**
 * 核心库回归测试（CLI）
 *
 * 运行：php tests/run.php
 * 退出码：0 全部通过；1 存在失败用例
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Shanghai');

require __DIR__ . '/../idcard.php';

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($condition) {
        $passed++;
        echo "  ✔ {$name}\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? "（{$detail}）" : '');
        echo "  ✘ {$name}" . ($detail !== '' ? "  {$detail}" : '') . "\n";
    }
}

function run_case(string $title, $id, array $options, callable $assertions): void
{
    echo "\n[{$title}] " . (is_scalar($id) ? $id : gettype($id)) . "\n";
    $result = idcard_validate($id, $options);
    $assertions($result);
}

echo "公民身份号码校验库 · 回归测试\n";
idcard_region_data(); // 触发 region_data.php 载入，确保常量已定义
echo "算法：" . IDCARD_ALGORITHM . "；区划数据：" . REGION_DATA_VERSION . "\n";

/* ---------------- 正常号码 ---------------- */

run_case('国标示例 B1（女）', '11010519491231002X', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('返回码 OK', $r['code'] === 'OK');
    check('性别为女', $r['data']['gender'] === '女');
    check('出生日期正确', $r['data']['birthday'] === '1949-12-31');
    check('出生地为北京市朝阳区', $r['data']['birthplace'] === '北京市 朝阳区', $r['data']['birthplace']);
    check('省级名称', $r['data']['province'] === '北京市');
    check('市级名称为市辖区', $r['data']['city'] === '市辖区');
    check('校验码为 X', $r['data']['checksum']['expected'] === 'X');
    check('加权和为 167', $r['data']['checksum']['sum'] === 167);
    check('余数为 2', $r['data']['checksum']['remainder'] === 2);
    check('包含逐位明细', isset($r['data']['checksum']['weights'], $r['data']['checksum']['products']));
});

run_case('国标示例（男，顺序码 001）', '110105194912310011', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('性别为男', $r['data']['gender'] === '男');
    check('校验码为 1', $r['data']['checksum']['expected'] === '1');
});

run_case('小写 x 自动转大写', '11010519491231002x', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('输出大写 X', substr($r['data']['idcard'], -1) === 'X');
});

run_case('全角数字 + 全角 X', '１１０１０５１９４９１２３１００２Ｘ', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('规范化后为 18 位', strlen($r['data']['idcard']) === 18, $r['data']['idcard']);
});

run_case('带空格与连字符', " 110105-19491231-002X ", [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('编号去掉分隔符', $r['data']['idcard'] === '11010519491231002X');
});

run_case('15 位旧号码自动升级', '110105491231002', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('标记为升级', $r['data']['upgraded_from_15'] === true);
    check('升级结果为 18 位', $r['data']['idcard'] === '11010519491231002X', $r['data']['idcard']);
    check('保留原 15 位输入', $r['data']['input'] === '110105491231002');
});

run_case('15 位但关闭升级', '110105491231002', ['upgrade' => false], function (array $r): void {
    check('返回 LENGTH', $r['code'] === 'LENGTH', $r['code']);
});

run_case('东莞（不设区地级市）', '44190019900101001X', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('出生地为广东省东莞市', $r['data']['birthplace'] === '广东省 东莞市', $r['data']['birthplace']);
    check('区县为空', $r['data']['county'] === '');
});

run_case('济源（省直辖县级市）', '419001199001010019', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('出生地为河南省济源市', $r['data']['birthplace'] === '河南省 济源市', $r['data']['birthplace']);
});

run_case('石河子（自治区直辖县级市）', '659001199001010013', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('出生地为新疆石河子市', $r['data']['birthplace'] === '新疆维吾尔自治区 石河子市', $r['data']['birthplace']);
});

run_case('重庆万州区', '500101199001010018', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('出生地为重庆市万州区', $r['data']['birthplace'] === '重庆市 万州区', $r['data']['birthplace']);
});

run_case('台湾居民居住证地址码 830000', '830000199001010012', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('省级为台湾省', $r['data']['province'] === '台湾省', $r['data']['province']);
    check('出生地为台湾省', $r['data']['birthplace'] === '台湾省', $r['data']['birthplace']);
});

run_case('香港居民居住证地址码 810000', '810000199001010019', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('省级为香港特别行政区', $r['data']['province'] === '香港特别行政区');
});

/* ---------------- 历史地址码 ---------------- */

run_case('横县旧码 → 横州市', '450127199001010017', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('区划状态为历史码', $r['data']['region']['status'] === 'historical');
    check('别名映射到 450181', $r['data']['region']['alias_code'] === '450181');
    check('按现行区划显示横州市', $r['data']['county'] === '横州市', $r['data']['county']);
    check('带提示信息', count($r['data']['warnings']) === 1);
});

run_case('横县旧码 + strict', '450127199001010017', ['strict' => true], function (array $r): void {
    check('返回 REGION_HISTORICAL', $r['code'] === 'REGION_HISTORICAL', $r['code']);
});

run_case('未知地址码 999999', '999999194912310025', [], function (array $r): void {
    check('格式校验仍通过', $r['ok'] === true, $r['message']);
    check('区划状态 unknown', $r['data']['region']['status'] === 'unknown');
    check('region 校验项为 false', $r['data']['validations']['region'] === false);
});

run_case('未知地址码 + strict', '999999194912310025', ['strict' => true], function (array $r): void {
    check('返回 REGION_UNKNOWN', $r['code'] === 'REGION_UNKNOWN', $r['code']);
});

/* ---------------- 异常号码 ---------------- */

run_case('空值', '', [], function (array $r): void {
    check('返回 EMPTY', $r['code'] === 'EMPTY', $r['code']);
});

run_case('17 位', '11010519491231002', [], function (array $r): void {
    check('返回 LENGTH', $r['code'] === 'LENGTH', $r['code']);
});

run_case('19 位', '11010519491231002X0', [], function (array $r): void {
    check('返回 LENGTH', $r['code'] === 'LENGTH', $r['code']);
});

run_case('含字母', '1101051949123100AX', [], function (array $r): void {
    check('返回 CHARSET', $r['code'] === 'CHARSET', $r['code']);
});

run_case('2 月 30 日', '110105194902300020', [], function (array $r): void {
    check('返回 BIRTHDAY_INVALID', $r['code'] === 'BIRTHDAY_INVALID', $r['code']);
});

run_case('未来出生日期', '110105209912310029', [], function (array $r): void {
    check('返回 BIRTHDAY_FUTURE', $r['code'] === 'BIRTHDAY_FUTURE', $r['code']);
});

run_case('1899 年', '110105180012310027', [], function (array $r): void {
    check('返回 BIRTHDAY_TOO_EARLY', $r['code'] === 'BIRTHDAY_TOO_EARLY', $r['code']);
});

run_case('顺序码 000', '110105194912310003', [], function (array $r): void {
    check('返回 SEQUENCE_ZERO', $r['code'] === 'SEQUENCE_ZERO', $r['code']);
});

run_case('校验位错误', '110105194912310021', [], function (array $r): void {
    check('返回 CHECKSUM', $r['code'] === 'CHECKSUM', $r['code']);
    check('提示应为 X', $r['data']['expected'] === 'X', (string) $r['data']['expected']);
    check('实际为 1', $r['data']['actual'] === '1');
});

run_case('脱敏输出', '11010519491231002X', ['mask' => true], function (array $r): void {
    check('返回脱敏号码', $r['data']['idcard'] === '110105********002X', $r['data']['idcard']);
    check('input 同步脱敏', $r['data']['input'] === '110105********002X', $r['data']['input']);
});

run_case('精简模式', '11010519491231002X', ['detail' => false], function (array $r): void {
    check('不返回逐位明细', !isset($r['data']['checksum']['products']));
    check('仍返回加权和', isset($r['data']['checksum']['sum']));
});


run_case('重庆两江新区（2025 新码）', '50015719900101001X', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('县级为两江新区', $r['data']['county'] === '两江新区', $r['data']['county']);
    check('出生地为重庆市 两江新区', $r['data']['birthplace'] === '重庆市 两江新区', $r['data']['birthplace']);
});

run_case('重庆江北区（历史码）', '500105198005200020', [], function (array $r): void {
    check('非严格模式通过', $r['ok'] === true, $r['message']);
    check('区划状态 historical', $r['data']['region']['status'] === 'historical');
    check('现行地为两江新区', $r['data']['county'] === '两江新区', $r['data']['county']);
    check('产生历史码提示', count($r['data']['warnings']) > 0 && strpos($r['data']['warnings'][0], '已变更') !== false);
});

run_case('重庆江北区（历史码，strict）', '500105198005200020', ['strict' => true], function (array $r): void {
    check('严格模式拒绝', $r['code'] === 'REGION_HISTORICAL', $r['code']);
});

run_case('新疆岑岭县（2026 新设）', '653132200001010013', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('县级为岑岭县', $r['data']['county'] === '岑岭县', $r['data']['county']);
});

run_case('新疆草湖市（2026 新设）', '659013200001010022', [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
    check('出生地为新疆维吾尔自治区 草湖市', $r['data']['birthplace'] === '新疆维吾尔自治区 草湖市', $r['data']['birthplace']);
});

/* ---------------- 压力 / 边界 ---------------- */

run_case('空白字符包裹', "\t\n 11010519491231002X \r\n", [], function (array $r): void {
    check('校验通过', $r['ok'] === true, $r['message']);
});

run_case('非字符串输入', ['array'], [], function (array $r): void {
    check('返回 EMPTY', $r['code'] === 'EMPTY', $r['code']);
});

echo "\n----------------------------------------\n";
echo "通过 {$passed} 项，失败 {$failed} 项\n";
if ($failed > 0) {
    echo "失败用例：\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
echo "全部测试通过。\n";
exit(0);
