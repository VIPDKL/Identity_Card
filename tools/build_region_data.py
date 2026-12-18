#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
由「全国行政区划信息查询平台」导出的 JSON 生成 region_data.php。

用法:
    python3 build_region_data.py mca-2025.json ../region_data.php

数据来源:
    民政一体化政务服务平台 · 全国行政区划信息查询平台
    https://zwfw.mca.gov.cn/appsv2/xzqhcx/index.html
    页面标注：数据截止日期为 2025 年 12 月 31 日。

导出方法（脚本已内置遍历逻辑，此处仅作说明）:
    POST https://zwfw.mca.gov.cn/gateway/webglbiz/interface/service/queryXzqhChildren
    Content-Type: application/x-www-form-urlencoded
    parentCode=<12 位 areacode>&checkCode=&nvc=0
    省级 parentCode 为空；逐级取 displaycode（6 位）即可得到省、地、县三级代码。
    不要继续展开县级以下的乡级节点（乡级代码为 9 位，不进入身份证前 6 位）。

补充说明:
  * 台湾省、港澳居民居住证地址码不在平台县以上表中，单独补齐。
  * 2026 年 3 月、4 月国务院批准设立的岑岭县（653132）、草湖市（659013）
    尚未进入 2025 年度表，按官方公告补入。
  * 旧版代码放在 historical 表，用于识别“号码终身不变”的老身份证；
    能确认对应关系的给出当前代码作为别名。
"""

import datetime
import json
import os
import sys

# 港澳台相关地址码（来源：《港澳台居民居住证申领发放办法》第三条）
SPECIAL = {
    "710000": "台湾省",              # GB/T 2260 台湾省
    "810000": "香港特别行政区",       # 香港居民居住证地址码
    "820000": "澳门特别行政区",       # 澳门居民居住证地址码
    "830000": "台湾省",              # 台湾居民居住证地址码
}

# 2026 年新设县级建制（国务院批准，民政部确定代码）
SUPPLEMENT = {
    "653132": ("岑岭县", "2026-03-26"),   # 新疆喀什地区，县人民政府驻新华镇
    "659013": ("草湖市", "2026-04-17"),   # 新疆维吾尔自治区直辖县级市
}

# 已撤销 / 更名 / 合并的县级代码 => (历史名称, 现行代码或 None)
# 数据来自历年民政部区划调整公告；无法确认现行代码的填 None。
HISTORICAL = {
    "350402": ("梅列区", "350404"),        # 三明市 梅列区并入三元区
    "350403": ("三元区", "350404"),        # 三明市 三元区改码
    "350427": ("沙县", "350405"),          # 沙县撤县设区
    "350625": ("长泰县", "350605"),        # 长泰撤县设区
    "350681": ("龙海市", "350604"),        # 龙海撤市设区
    "370634": ("长岛县", "370614"),        # 长岛县并入蓬莱区
    "370684": ("蓬莱市", "370614"),        # 蓬莱撤市设区
    "410306": ("吉利区", "410308"),        # 吉利区并入孟津区
    "410322": ("孟津县", "410308"),        # 孟津撤县设区
    "410381": ("偃师市", "410307"),        # 偃师撤市设区
    "411626": ("淮阳县", "411603"),        # 淮阳撤县设区
    "431121": ("祁阳县", "431181"),        # 祁阳撤县设市
    "450127": ("横县", "450181"),          # 横县撤县设市
    "500105": ("江北区", "500157"),        # 2025-11 重庆撤销江北区，并入两江新区
    "500112": ("渝北区", "500157"),        # 2025-11 重庆撤销渝北区，并入两江新区
    "513425": ("会理县", "513402"),        # 会理撤县设市
    "520221": ("水城县", "520204"),        # 水城撤县设区
    "520522": ("黔西县", "520581"),        # 黔西撤县设市
    "532331": ("禄丰县", "532302"),        # 禄丰撤县设市
    "540422": ("米林县", "540481"),        # 米林撤县设市
    "540530": ("错那县", "540581"),        # 错那撤县设市
    "610322": ("凤翔县", "610305"),        # 凤翔撤县设区
    "610928": ("旬阳县", "610981"),        # 旬阳撤县设市
    "632857": ("大柴旦行政委员会", None),   # 非正式县级建制，代码仍可能出现在老证上
}


def php_quote(s):
    return s.replace("\\", "\\\\").replace("'", "\\'")


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        sys.exit(1)

    src = sys.argv[1]
    dst = sys.argv[2] if len(sys.argv) > 2 else "region_data.php"

    with open(src, "r", encoding="utf-8") as f:
        items = json.load(f)

    current = {}
    for item in items:
        code, name = str(item["code"]), str(item["name"]).replace("*", "").strip()
        if len(code) != 6 or not code.isdigit():
            raise SystemExit("非法代码: %r" % code)
        current[code] = name

    if len(current) < 3000:
        raise SystemExit("数据量异常，仅 %d 条，请检查源文件" % len(current))

    # 港澳台特殊码
    for code, name in SPECIAL.items():
        current.setdefault(code, name)

    # 2026 年新设县级建制
    for code, (name, _) in SUPPLEMENT.items():
        current[code] = name

    # 校验历史码不与现行码冲突、别名必须存在
    conflicts = [k for k in HISTORICAL if k in current]
    if conflicts:
        raise SystemExit("历史码与现行码冲突: %s" % conflicts)
    bad_alias = [k for k, (_, alias) in HISTORICAL.items() if alias and alias not in current]
    if bad_alias:
        raise SystemExit("历史码别名不存在于现行表: %s" % bad_alias)

    base_year = "2025"
    built = datetime.date.today().isoformat()

    lines = []
    lines.append("<?php")
    lines.append("/**")
    lines.append(" * 全国县以上行政区划代码（省级 / 地级 / 县级）")
    lines.append(" *")
    lines.append(" * 数据来源：民政部全国行政区划信息查询平台，数据截止 2025-12-31")
    lines.append(" * 补充：2026 年国务院批准设立的岑岭县（653132）、草湖市（659013）")
    lines.append(" *       港澳台居民居住证地址码 810000 / 820000 / 830000，台湾省 710000")
    lines.append(" * 生成时间：%s" % built)
    lines.append(" * 生成脚本：tools/build_region_data.py")
    lines.append(" *")
    lines.append(" * 结构说明：")
    lines.append(" *   current    code => 短名称")
    lines.append(" *   historical code => [历史名称, 现行代码或 null]，用于识别终身不变的老号码")
    lines.append(" *")
    lines.append(" * 注意：本文件只存“短名称”，省 / 市 / 县全称由 idcard.php 按代码层级拼装，")
    lines.append(" *       避免“省 市 县”字符串拼接造成的层级错位。")
    lines.append(" */")
    lines.append("")
    lines.append("define('REGION_DATA_VERSION', '%s-12-31');" % base_year)
    lines.append("define('REGION_DATA_CUTOFF', '%s-12-31');" % base_year)
    lines.append("define('REGION_DATA_SUPPLEMENT', '2026-04-17');")
    lines.append("define('REGION_DATA_BUILT', '%s');" % built)
    lines.append(
        "define('REGION_DATA_SOURCE', '民政部全国行政区划信息查询平台（截至2025-12-31）"
        "＋2026年岑岭县、草湖市设立公告');"
    )
    lines.append("define('REGION_DATA_CURRENT_COUNT', %d);" % len(current))
    lines.append("define('REGION_DATA_HISTORICAL_COUNT', %d);" % len(HISTORICAL))
    lines.append("")
    lines.append("return [")
    lines.append("    'current' => [")
    for code in sorted(current):
        lines.append("        '%s' => '%s'," % (code, php_quote(current[code])))
    lines.append("    ],")
    lines.append("    'historical' => [")
    for code in sorted(HISTORICAL):
        name, alias = HISTORICAL[code]
        alias_php = "null" if alias is None else "'%s'" % alias
        lines.append("        '%s' => ['%s', %s]," % (code, php_quote(name), alias_php))
    lines.append("    ],")
    lines.append("];")
    lines.append("")

    with open(dst, "w", encoding="utf-8", newline="\n") as f:
        f.write("\n".join(lines))

    print("已生成 %s" % os.path.abspath(dst))
    print("现行代码 %d 条，历史码 %d 条" % (len(current), len(HISTORICAL)))


if __name__ == "__main__":
    main()
