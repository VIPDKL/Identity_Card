#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
从民政部「全国行政区划信息查询平台」抓取省 / 地 / 县三级代码，输出 JSON。

用法:
    python3 fetch_region_data.py mca-current.json

输出格式:
    [{"code": "110000", "name": "北京市", "level": 1}, ...]

接口:
    POST https://zwfw.mca.gov.cn/gateway/webglbiz/interface/service/queryXzqhChildren
    Content-Type: application/x-www-form-urlencoded
    parentCode=<12 位 areacode>&checkCode=&nvc=0

说明:
  * 省级 parentCode 传空；其余层级传上一级的 areacode（12 位，不是 6 位 displaycode）。
  * 只展开到县级；县级以下的乡级节点不抓取（乡级代码 9 位，不进入身份证前 6 位）。
  * 平台未收录台湾省（显示“资料暂缺”），由 build_region_data.py 补齐 710000。
  * 请控制并发、遵守平台使用条款；默认 6 线程。
"""

import json
import sys
import threading
import time
from concurrent.futures import ThreadPoolExecutor, as_completed

import requests

URL = "https://zwfw.mca.gov.cn/gateway/webglbiz/interface/service/queryXzqhChildren"
HEADERS = {
    "Content-Type": "application/x-www-form-urlencoded",
    "User-Agent": "Mozilla/5.0 (compatible; region-data-builder/1.0)",
}
_local = threading.local()


def session() -> requests.Session:
    if not hasattr(_local, "s"):
        _local.s = requests.Session()
        _local.s.headers.update(HEADERS)
    return _local.s


def children(areacode: str):
    for attempt in range(4):
        try:
            r = session().post(
                URL,
                data={"parentCode": areacode, "checkCode": "", "nvc": "0"},
                timeout=25,
            )
            payload = r.json()
            if payload.get("code") == 200:
                return payload["data"]["data"]
        except Exception:
            pass
        time.sleep(0.4 * (attempt + 1))
    raise RuntimeError("查询失败: %s" % areacode)


def level_of(code: str) -> int:
    if code[2:] == "0000":
        return 1
    if code[4:] == "00":
        return 2
    return 3


def main():
    dst = sys.argv[1] if len(sys.argv) > 1 else "mca-current.json"

    provinces = children("")
    rows = []
    for p in provinces:
        code = p["displaycode"]
        if not code.isdigit():          # 台湾省显示“资料暂缺”
            continue
        rows.append({"code": code, "name": p["areaname"], "level": 1})

    seconds = []
    with ThreadPoolExecutor(max_workers=6) as pool:
        futures = {
            pool.submit(children, p["areacode"]): p
            for p in provinces
            if p["hasChildren"] and p["displaycode"].isdigit()
        }
        for f in as_completed(futures):
            for c in f.result():
                seconds.append(c)
                rows.append({
                    "code": c["displaycode"],
                    "name": c["areaname"],
                    "level": level_of(c["displaycode"]),
                })

    print("省级 %d，下级节点 %d，开始抓取县级……" % (len(provinces), len(seconds)))
    with ThreadPoolExecutor(max_workers=6) as pool:
        futures = {
            pool.submit(children, c["areacode"]): c
            for c in seconds
            if c["hasChildren"] and level_of(c["displaycode"]) == 2
        }
        done = 0
        for f in as_completed(futures):
            done += 1
            for x in f.result():
                rows.append({
                    "code": x["displaycode"],
                    "name": x["areaname"],
                    "level": level_of(x["displaycode"]),
                })
            if done % 40 == 0:
                print("  已处理 %d/%d" % (done, len(futures)), flush=True)

    rows.sort(key=lambda r: r["code"])
    with open(dst, "w", encoding="utf-8") as f:
        json.dump(rows, f, ensure_ascii=False, separators=(",", ":"))

    print("已写入 %s：%d 条" % (dst, len(rows)))
    print("提示：平台数据有截止日期，变更前请先核对页面说明。")


if __name__ == "__main__":
    main()
