# 律诗习作助手（PHP · 本地平水韵格律引擎）

为诗词学会会员做的律诗习作辅助工具：会员给出**题目**和**韵部**，本地模拟模型一次生成多首候选；
服务端用平水韵数据**逐字标注平仄**，检查**押韵、粘对、孤平、三平尾**，识别**入声今读平**、
**多音字按词义判音**、**拗救与特定拗句**、**邻韵借用**，再按**格律得分 + 题意相关度**排序返回。
会员也可以直接粘贴自己写的诗来检查。韵书数据、拼音对照、相关度词库与算法全部在本地，无任何外部请求。

## 快速开始

环境：PHP 8.1+（开发与验证使用 PHP 8.5），需启用 `mbstring`、`json`（Homebrew PHP 默认自带）。无需 Composer、无第三方依赖。

```bash
# 1) 命令行演示：七首最容易判错的名诗 + 一次生成排序（完整输出见 docs/demo-output.txt）
php bin/lvshi.php demo

# 只看易错诗检查 / 只看生成演示
php bin/lvshi.php demo checks
php bin/lvshi.php demo gen

# 2) 检查会员自己的诗（也可 --file poem.txt 或管道输入；--yun 可指定韵部，留空自动推断）
php bin/lvshi.php check --poem "国破山河在，城春草木深。……"
php bin/lvshi.php check --file mypoem.txt --yun 下平十二侵
cat mypoem.txt | php bin/lvshi.php check

# 3) 按题目+韵部生成多首候选并排序
php bin/lvshi.php generate --topic 秋江夜泊 --yun 下平七阳 --count 5 --form lü7
#   --form: lü7 七律(默认) / lü5 五律 / jue7 七绝 / jue5 五绝
#   所有命令加 --json 输出机器可读 JSON

# 4) 查看平水韵 106 部与邻韵聚类
php bin/lvshi.php yunbu

# 5) 启动 Web 服务（页面 + JSON API），浏览器打开 http://127.0.0.1:8000
php bin/lvshi.php serve --port 8000
# 等价于：php -S 127.0.0.1:8000 public/router.php

# 6)（可选）把“本地模拟模型”单独作为 HTTP 服务运行，演示服务边界
php -S 127.0.0.1:8790 bin/mock_model_server.php
curl -s -X POST http://127.0.0.1:8790/generate -H 'Content-Type: application/json' \
     -d '{"topic":"秋江夜泊","yun":"XP7","count":4,"form":"lü7"}'

# 回归测试（173 项断言，覆盖全部关键判音与判定）
php tests/run_tests.php
```

Web API：

| 接口 | 方法 | 入参 | 返回 |
|---|---|---|---|
| `/api/check` | POST | `{poem, yun?}` | 单首逐字检查报告 |
| `/api/generate` | POST | `{topic, yun?, count?, form?}` | 多候选 + 每首检查 + 相关度 + 排序 |
| `/api/demo` | GET | — | 七首演示诗及其检查结果 |
| `/api/yunbu` | GET | — | 106 韵与邻韵聚类 |

## 目录结构

```
bin/lvshi.php                 CLI 入口（demo/check/generate/yunbu/serve）
bin/mock_model_server.php     本地模拟模型的 HTTP 路由（php -S 用）
public/index.html             会员 Web 单页（生成/检查/演示/韵部，纯原生 JS，离线可用）
public/api.php                JSON API
public/router.php             内置服务器路由
src/Bootstrap.php             自动加载、数据读取、汉字工具
src/Yunshu.php                韵书数据层：106 韵、单字读音、现代拼音、邻韵聚类、韵部输入解析
src/ToneResolver.php          逐字判音：词义规则 > 韵脚从韵 > 常见默认 > 韵书读音 > 今音兜底
src/PoemParser.php            文本切句（忽略标题/作者）、逐字解析、韵脚二次解析
src/MeterPatterns.php         五/七言标准谱、关键位、起式推断、句型序列
src/MeterAnalyzer.php         粘对、孤平、三平尾、特定拗句、本句/对句拗救识别、问题清单
src/RhymeChecker.php          韵脚归属、同韵/邻韵借用/出韵判定、目标韵推断
src/Scorer.php                格律得分与综合排序分（格律 0.6 + 相关度 0.4）
src/Relevance.php             本地题意相关度（主题词扩展 + 语素覆盖 + 题面字面）
src/Pipeline.php              主流程：check() / generate()
src/Report.php                CLI 文本报告（逐字平仄对齐、难点、押韵表、拗救、得分）
src/Model/MockModelService.php     本地模拟模型服务（接口形态同未来真实模型客户端）
src/Model/CandidateGenerator.php   约束槽位生成器（词库 + 谱式 + 韵字池 + 主题亲和 + 确定性种子）
data/yunbu.json               106 韵元数据 + 11 个邻韵聚类（构建产物）
data/chars.json               19643 字 → 古音读音 [平/上/去/入, 韵部 id, 义项注]（构建产物）
data/yun_chars.json           各韵部韵字表（构建产物，生成器选韵脚的权威池）
data/modern.json              41497 字现代拼音与声调（构建产物，用于标出“入声今读平”）
data/polyphone.json           多音多义字按词义判音规则（手工整理，55 字）
data/topics.json              7 个主题的本地相关度词库
data/wordbank.json            生成器二字词库（约 200 词，带主题标签）+ 30 平韵常用韵字 + 仄尾字
data/demo_poems.json          七首易错演示诗与预期判定
scripts/build_data.py         从 vendor/upstream 原始数据构建 data/*.json（python3 -I 运行）
vendor/upstream/              第三方原始数据（仅数据，未执行其中任何代码）
tests/run_tests.php           173 项回归断言
docs/demo-output.txt          一次完整 `php bin/lvshi.php demo` 的存档输出
```

## 格律引擎规则（按常见做法）

**标准谱**（P=平，Z=仄；关键位为五言二四、七言二四六）：

| 句型 | 五言 | 七言 |
|---|---|---|
| A 仄起仄收 | `ZZPPZ` 仄仄平平仄 | `PPZZPPZ` 平平仄仄平平仄 |
| B 平起平收 | `PPZZP` 平平仄仄平 | `ZZPPZZP` 仄仄平平仄仄平 |
| C 平起仄收 | `PPPZZ` 平平平仄仄 | `ZZPPPZZ` 仄仄平平平仄仄 |
| D 仄起平收 | `ZZZPP` 仄仄仄平平 | `PPZZZPP` 平平仄仄仄平平 |

首句第二字定平/仄起，首句末字平收即首句入韵，据此推出全篇句型序列，再逐句比对。
非关键位允许“一三五不论”的自由变化。

**必查项与判定**：

- **押韵**：偶数句韵脚（首句入韵时含首句）须为平声且同属目标韵部；目标韵可由会员指定，
  或按韵脚字在平水韵中的平声韵归属投票推断。
- **粘**：L2↔L3、L4↔L5、L6↔L7 的第二字同调；**对**：一联内各关键位平仄相反。
- **孤平**：B 型句首字拗仄且救位仍仄（五言 `ZPZZP`、七言 `ZZZPZZP`）判孤平；
  救位用平（五言 `ZPPZP`、七言 `ZZZPPZP`）判**孤平本句自救，合格**。
- **三平尾**：末三字皆平（如 `…PPP`）判硬伤。
- **特定拗句**：五言 `PPZPZ`（平平仄平仄）、七言 `…PPZPZ`（仄仄平平仄平仄，“鲤鱼翻波”）
  是 C 型的公认变格，**不判失对/拗病**。
- **对句相救**：A 型出句末关键位拗仄（五言第 4 字、七言第 6 字），对句 B 型相应救位以平相救
  （经典例：“野火烧不尽”第 4 字“不”拗 ↔ “春风吹又生”第 3 字“吹”救），两句均判合格。
- **邻韵借用**：106 韵按音近归为 11 个聚类（东冬、江阳、支微齐、鱼虞、佳灰、
  真文元寒删先、萧肴豪、歌麻、庚青蒸、尤、侵覃盐咸）。韵脚与主韵同聚类而异部时单独标出：
  首句借邻韵称“孤雁出群格”，按常见做法视为允许（info，不扣分）；偶数句借邻韵提示斟酌（warn）；
  跨聚类为出韵（error）。

**入声与多音字**：

- 韵书 `cat=ru` 的字一律判仄；若其现代拼音为阴平/阳平（独 dú、浊 zhuó、国 guó、别 bié、
  急 jí、白 bái、一 yī、接 jiē…），报告用 `入!` 与“今读 x（阳平）”特别提示，但平仄仍按古音。
- 多音字按同句词义搭配命中 `data/polyphone.json` 规则，例如：
  胜＝承受/禁得起 → 平声十蒸（“浑欲不胜簪”），胜＝胜负/优美 → 去声径韵（“胜日”）；
  教＝使令 → 平声三肴（“不教胡马度阴山”），教＝教化 → 去声效韵；
  将＝将领 → 去声漾韵（“飞将在”），将＝持/将要 → 平声阳韵；
  难＝艰难 → 平声寒韵（“艰难苦恨”“时难”），难＝灾难 → 去声翰韵；
  比（比邻）韵书另收平声支韵一读，按常见格律取仄声。
- 韵书未收的字用本地现代拼音按今调暂判并明确标记；拿不准的多音异读取常见做法并在报告中说明。

**得分与排序**：格律分从 100 起按问题权重扣分（出韵/韵脚仄 14–16、孤平 16、三平尾 14、
失对 6、失粘 5、未救关键位拗 5、偶数句邻韵 7、未知字少量），拗救与变格不扣分。
相关度 0–100 由本地主题词库扩展命中（46 分上限）＋主题语素覆盖（34）＋题面原字/二字组字面命中（24）构成。
综合分 = 格律×0.6 + 相关度×0.4，降序排列，同分依次比格律、相关度。

## 命令行演示的七首“容易判错的诗”

| 诗 | 作者 | 主要考点 | 引擎结论 |
|---|---|---|---|
| 访戴天山道士不遇（五律） | 李白 | 首句“中”（一东）借二冬韵脚；入声鹿/竹/碧/不 | 主韵 SP2 二冬推断正确，L1 标 `linyun_first` |
| 赋得古原草送别（五律） | 白居易 | “野火烧不尽/春风吹又生”对句相救；入声一/不/接/别 | 识别 `duiju` 救，无失对 |
| 春望（五律） | 杜甫 | 胜（承受→平）、更（愈加→仄）、溅（去）；国/别/白今平古入 | 100 分，关键位全合 |
| 登高（七律） | 杜甫 | 独/浊/急/白今读阳平仍判仄；“艰难”之难读平保粘 | 100 分，粘对全合 |
| 送杜少府之任蜀州（五律） | 王勃 | “无为在歧路”平平仄平仄特定拗句；“比”取仄 | 识别 `special`，不误判失对 |
| 出塞（七绝） | 王昌龄 | 教（使令→平）、将（将领→仄）、还（归→删）；月/不入 | 100 分 |
| 无题·相见时难别亦难（七律） | 李商隐 | 看/相/难/吟/探/为多音词义；别/亦/蜡/觉/月入声 | 100 分 |

测试套件另含一首**故意带坑的合成五律**（出韵“秋”、孤平“夜船对雨中”、三平尾“客路江波东”），
断言三类缺陷均被检出且得分 ≤60、CLI 退出码为 1。

## 数据来源与重建

- 韵书底本：[jkak/pingShuiYun](https://github.com/jkak/pingShuiYun) 的 `oriYunDict.json`（平水韵 106 部韵字）
  与 `baseCharDict.json`（单字→声调类/韵目/义项，约 2 万字），存于 `vendor/upstream/`。
- 现代拼音：[mozillazg/pinyin-data](https://github.com/mozillazg/pinyin-data) `pinyin.txt`。
- 重建本地数据（仅标准库 Python，不执行第三方任何代码）：

```bash
python3 -I scripts/build_data.py
```

构建产物写入 `data/yunbu.json`、`data/chars.json`、`data/yun_chars.json`、`data/modern.json`；
`polyphone.json`、`topics.json`、`wordbank.json`、`demo_poems.json` 为手工整理的应用数据。

## 说明与边界

- 本工具面向近体诗（五/七言绝句、律诗；8 句以上按同谱循环分析）。古体诗、词、乐府不在格律校验范围内。
- 平水韵数据采用上游数据集的韵目次序（如上声二十五为“有”、二十八为“俭”，与“酒/有/柳”归属一致）。
- 模拟模型是确定性的模板槽位生成（固定种子），用于替代真实模型服务；接入真实模型时只需让模型返回候选诗文本，
  后续 `Pipeline::check()` 与排序链路无需改动（`MockModelService` 即适配层范例）。
- 所有判定在本机完成；Web 页面不加载任何 CDN 或外部字体，离线可用。
