#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
build_data.py — 把 vendor/upstream 下的开源平水韵数据转换为助手使用的本地 JSON 数据。

输入（均为第三方数据，仅作数据处理，不执行其中任何内容）：
  vendor/upstream/oriYunDict.json    106 韵 -> 韵字串（jkak/pingShuiYun）
  vendor/upstream/baseCharDict.json 单字 -> [[声调类, 韵目, 义项注], ...]
  vendor/upstream/pinyin.txt         现代拼音（mozillazg/pinyin-data）

输出（data/）：
  yunbu.json     106 韵元数据 + 邻韵聚类
  chars.json     单字 -> 古音读音列表 [cat, yunId, note]
  yun_chars.json 韵部 -> 韵字数组（供生成器选韵脚）
  modern.json    单字 -> [现代拼音(带调号), 声调1-4/0]

用法：python3 -I scripts/build_data.py [repo_root]
"""
import json
import os
import re
import sys

ROOT = sys.argv[1] if len(sys.argv) > 1 else os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
UP = os.path.join(ROOT, "vendor", "upstream")
OUT = os.path.join(ROOT, "data")
os.makedirs(OUT, exist_ok=True)

CN_DIGITS = "零一二三四五六七八九"


def cn_num(n):
    if n <= 0:
        return ""
    if n < 10:
        return CN_DIGITS[n]
    if n == 10:
        return "十"
    if n < 20:
        return "十" + CN_DIGITS[n - 10]
    t, u = divmod(n, 10)
    return CN_DIGITS[t] + "十" + (CN_DIGITS[u] if u else "")


# ---------------------------------------------------------------- 106 韵 canonical
YUNS = [
    ("上平", "ping", [
        ("SP1", 1, "东"), ("SP2", 2, "冬"), ("SP3", 3, "江"), ("SP4", 4, "支"),
        ("SP5", 5, "微"), ("SP6", 6, "鱼"), ("SP7", 7, "虞"), ("SP8", 8, "齐"),
        ("SP9", 9, "佳"), ("SP10", 10, "灰"), ("SP11", 11, "真"), ("SP12", 12, "文"),
        ("SP13", 13, "元"), ("SP14", 14, "寒"), ("SP15", 15, "删"),
    ]),
    ("下平", "ping", [
        ("XP1", 1, "先"), ("XP2", 2, "萧"), ("XP3", 3, "肴"), ("XP4", 4, "豪"),
        ("XP5", 5, "歌"), ("XP6", 6, "麻"), ("XP7", 7, "阳"), ("XP8", 8, "庚"),
        ("XP9", 9, "青"), ("XP10", 10, "蒸"), ("XP11", 11, "尤"), ("XP12", 12, "侵"),
        ("XP13", 13, "覃"), ("XP14", 14, "盐"), ("XP15", 15, "咸"),
    ]),
    ("上声", "shang", [
        ("SS1", 1, "董"), ("SS2", 2, "肿"), ("SS3", 3, "讲"), ("SS4", 4, "纸"),
        ("SS5", 5, "尾"), ("SS6", 6, "语"), ("SS7", 7, "麌"), ("SS8", 8, "荠"),
        ("SS9", 9, "蟹"), ("SS10", 10, "贿"), ("SS11", 11, "轸"), ("SS12", 12, "吻"),
        ("SS13", 13, "阮"), ("SS14", 14, "旱"), ("SS15", 15, "潸"), ("SS16", 16, "铣"),
        ("SS17", 17, "筱"), ("SS18", 18, "巧"), ("SS19", 19, "皓"), ("SS20", 20, "哿"),
        ("SS21", 21, "马"), ("SS22", 22, "养"), ("SS23", 23, "梗"), ("SS24", 24, "迥"),
        ("SS25", 25, "有"), ("SS26", 26, "寝"), ("SS27", 27, "感"), ("SS28", 28, "俭"),
        ("SS29", 29, "豏"),
    ]),
    ("去声", "qu", [
        ("Q1", 1, "送"), ("Q2", 2, "宋"), ("Q3", 3, "绛"), ("Q4", 4, "寘"),
        ("Q5", 5, "未"), ("Q6", 6, "御"), ("Q7", 7, "遇"), ("Q8", 8, "霁"),
        ("Q9", 9, "泰"), ("Q10", 10, "卦"), ("Q11", 11, "队"), ("Q12", 12, "震"),
        ("Q13", 13, "问"), ("Q14", 14, "愿"), ("Q15", 15, "翰"), ("Q16", 16, "谏"),
        ("Q17", 17, "霰"), ("Q18", 18, "啸"), ("Q19", 19, "效"), ("Q20", 20, "号"),
        ("Q21", 21, "个"), ("Q22", 22, "祃"), ("Q23", 23, "漾"), ("Q24", 24, "敬"),
        ("Q25", 25, "径"), ("Q26", 26, "宥"), ("Q27", 27, "沁"), ("Q28", 28, "勘"),
        ("Q29", 29, "艳"), ("Q30", 30, "陷"),
    ]),
    ("入声", "ru", [
        ("R1", 1, "屋"), ("R2", 2, "沃"), ("R3", 3, "觉"), ("R4", 4, "质"),
        ("R5", 5, "物"), ("R6", 6, "月"), ("R7", 7, "曷"), ("R8", 8, "黠"),
        ("R9", 9, "屑"), ("R10", 10, "药"), ("R11", 11, "陌"), ("R12", 12, "锡"),
        ("R13", 13, "职"), ("R14", 14, "缉"), ("R15", 15, "合"), ("R16", 16, "叶"),
        ("R17", 17, "洽"),
    ]),
]

# 邻韵聚类：常见做法中音近可借用的平声韵
CLUSTERS = {
    "C_DONG": ["SP1", "SP2"],
    "C_JIANGYANG": ["SP3", "XP7"],
    "C_ZHIWEIQI": ["SP4", "SP5", "SP8"],
    "C_YU": ["SP6", "SP7"],
    "C_JIAHUI": ["SP9", "SP10"],
    "C_ZHENWEN": ["SP11", "SP12", "SP13", "SP14", "SP15", "XP1"],
    "C_XIAOYAO": ["XP2", "XP3", "XP4"],
    "C_GEMA": ["XP5", "XP6"],
    "C_GENGQING": ["XP8", "XP9", "XP10"],
    "C_YOU": ["XP11"],
    "C_QINKAN": ["XP12", "XP13", "XP14", "XP15"],
}
CLUSTER_NAMES = {
    "C_DONG": "东冬", "C_JIANGYANG": "江阳", "C_ZHIWEIQI": "支微齐",
    "C_YU": "鱼虞", "C_JIAHUI": "佳灰", "C_ZHENWEN": "真文元寒删先",
    "C_XIAOYAO": "萧肴豪", "C_GEMA": "歌麻", "C_GENGQING": "庚青蒸",
    "C_YOU": "尤", "C_QINKAN": "侵覃盐咸",
}

yun_meta = {}
name_to_id = {}
id_to_cluster = {}
for sec, cat, items in YUNS:
    for yid, no, name in items:
        yun_meta[yid] = {
            "id": yid, "sec": sec, "cat": cat, "no": no,
            "label": cn_num(no) + name,
            "name": name,
            "full": f"{sec}{cn_num(no)}{name}",
            "cluster": "",
        }
        name_to_id[name] = yid
for cid, ids in CLUSTERS.items():
    for yid in ids:
        id_to_cluster[yid] = cid
for yid, m in yun_meta.items():
    m["cluster"] = id_to_cluster.get(yid, "")

CAT_MAP = {"平": "ping", "上": "shang", "去": "qu", "入": "ru"}


def load_json_tolerant(path):
    raw = open(path, "rb").read()
    try:
        return json.loads(raw.decode("utf-8"))
    except UnicodeDecodeError:
        return json.loads(raw.decode("utf-8", errors="surrogatepass"))


# ------------------------------------------------------- 1) yunbu.json + 校验 ori
ori = load_json_tolerant(os.path.join(UP, "oriYunDict.json"))
assert len(ori) == 106, f"oriYunDict 韵数异常: {len(ori)}"
# 个别键带 UTF-8 BOM（如 "﻿一东平"），统一去掉
ori = {k.lstrip("﻿").lstrip("﻿"): v for k, v in ori.items()}
ori_keys = set(ori.keys())
missing_keys = []
for yid, m in yun_meta.items():
    key = m["label"] + {"ping": "平", "shang": "上", "qu": "去", "ru": "入"}[m["cat"]]
    if key not in ori_keys:
        missing_keys.append(key)
if missing_keys:
    print("WARN: 上游韵键未直接匹配:", missing_keys)

yunbu_out = {
    "version": 1,
    "source": "平水韵106部（据 jkak/pingShuiYun 数据整理）",
    "clusters": [{"id": cid, "name": CLUSTER_NAMES[cid], "yuns": ids}
                 for cid, ids in CLUSTERS.items()],
    "yuns": list(yun_meta.values()),
}
json.dump(yunbu_out, open(os.path.join(OUT, "yunbu.json"), "w", encoding="utf-8"),
          ensure_ascii=False, separators=(",", ":"))

# ------------------------------------------------------- 2) chars.json
base = load_json_tolerant(os.path.join(UP, "baseCharDict.json"))
chars_out = {}
unmapped_labels = {}
for ch, readings in base.items():
    if any(ord(c) > 0xFFFF or 0xD800 <= ord(c) <= 0xDFFF for c in ch):
        continue  # 代理区/扩展区生僻字，本助手常用范围之外
    arr = []
    for r in readings:
        if not isinstance(r, list) or len(r) < 2:
            continue
        cat_c, label = r[0], (r[1] or "").replace("﻿", "").strip()
        note = (r[2] if len(r) > 2 else "") or ""
        cat = CAT_MAP.get(cat_c)
        if cat is None:
            continue
        # label 形如 十蒸 / 二十一个 / 一东（可能带 BOM）
        mobj = re.match(r"^([一二三四五六七八九十]+)(.+)$", label)
        yid = None
        if mobj:
            name = mobj.group(2)
            yid = name_to_id.get(name)
        if yid is None:
            unmapped_labels[label] = unmapped_labels.get(label, 0) + 1
            continue
        arr.append([cat, yid, note])
    if arr:
        chars_out[ch] = arr
json.dump(chars_out, open(os.path.join(OUT, "chars.json"), "w", encoding="utf-8"),
          ensure_ascii=False, separators=(",", ":"))

# ------------------------------------------------------- 3) yun_chars.json
HAN = re.compile(r"[一-鿿]")
yun_chars = {yid: [] for yid in yun_meta}
for key, s in ori.items():
    cat_c = key[-1]
    label = key[:-1]
    mobj = re.match(r"^([一二三四五六七八九十]+)(.+)$", label)
    if not mobj:
        continue
    yid = name_to_id.get(mobj.group(2))
    if not yid:
        continue
    seen = set()
    for c in HAN.findall(s):
        if c not in seen and not (0xD800 <= ord(c) <= 0xDFFF):
            seen.add(c)
            yun_chars[yid].append(c)
json.dump(yun_chars, open(os.path.join(OUT, "yun_chars.json"), "w", encoding="utf-8"),
          ensure_ascii=False, separators=(",", ":"))

# ------------------------------------------------------- 4) modern.json
tone_mark = {
    "ā": ("a", 1), "á": ("a", 2), "ǎ": ("a", 3), "à": ("a", 4),
    "ē": ("e", 1), "é": ("e", 2), "ě": ("e", 3), "è": ("e", 4),
    "ī": ("i", 1), "í": ("i", 2), "ǐ": ("i", 3), "ì": ("i", 4),
    "ō": ("o", 1), "ó": ("o", 2), "ǒ": ("o", 3), "ò": ("o", 4),
    "ū": ("u", 1), "ú": ("u", 2), "ǔ": ("u", 3), "ù": ("u", 4),
    "ǖ": ("ü", 1), "ǘ": ("ü", 2), "ǚ": ("ü", 3), "ǜ": ("ü", 4),
}
modern = {}
for line in open(os.path.join(UP, "pinyin.txt"), encoding="utf-8"):
    line = line.strip()
    if not line or line.startswith("#") or ":" not in line:
        continue
    cp, rest = line.split(":", 1)
    m = re.match(r"U\+([0-9A-Fa-f]+)", cp.strip())
    if not m:
        continue
    ch = chr(int(m.group(1), 16))
    pys = rest.split("#", 1)[0].strip().split(",")
    first = pys[0].strip()
    tone = 0
    for c in first:
        if c in tone_mark:
            tone = tone_mark[c][1]
            break
    modern[ch] = [first, tone]
json.dump(modern, open(os.path.join(OUT, "modern.json"), "w", encoding="utf-8"),
          ensure_ascii=False, separators=(",", ":"))

print(f"yunbu: {len(yun_meta)} 韵; clusters: {len(CLUSTERS)}")
print(f"chars: {len(chars_out)} 字; modern: {len(modern)} 字")
print(f"unmapped rhyme labels: {unmapped_labels if unmapped_labels else '无'}")
# 关键抽查
for ch in ["胜", "教", "将", "看", "回", "独", "浊", "国", "别", "一", "不", "中", "还", "更"]:
    print(ch, chars_out.get(ch), "| modern:", modern.get(ch))
