<?php
/**
 * run_tests.php — 助手核心判定的回归测试（纯 PHP，无依赖）。
 * 运行：php tests/run_tests.php
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/Bootstrap.php';

use Lishi\Pipeline;
use Lishi\Relevance;
use Lishi\ToneResolver;
use Lishi\Yunshu;
use Lishi\Model\MockModelService;

$pass = 0;
$fail = 0;
function check(bool $cond, string $name = '', string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ✓ {$name}\n";
    } else {
        $fail++;
        echo "  ✗ {$name} {$detail}\n";
    }
}
function eq($a, $b, string $name = ''): void
{
    check($a === $b, $name ?: "eq " . json_encode($a, JSON_UNESCAPED_UNICODE) . "===" . json_encode($b, JSON_UNESCAPED_UNICODE),
        "expected=" . json_encode($b, JSON_UNESCAPED_UNICODE) . " actual=" . json_encode($a, JSON_UNESCAPED_UNICODE));
}

echo "== 1. 数据层 ==\n";
$yb = Yunshu::yunbu();
eq(count($yb['yuns']), 106, '平水韵 106 部');
check(count(Yunshu::chars()) > 19000, '单字读音库 > 19000 字（实际 ' . count(Yunshu::chars()) . '）');
eq(Yunshu::resolveYunInput('二冬')['id'], 'SP2', '“二冬”解析为 SP2（上平二冬）');
eq(Yunshu::resolveYunInput('下平七阳')['id'], 'XP7', '“下平七阳”解析为 XP7');
eq(Yunshu::resolveYunInput('一东')['id'], 'SP1', '“一东”解析为 SP1');
check(Yunshu::isLinYun('SP1', 'SP2'), '一东/二冬为邻韵');
check(Yunshu::isLinYun('XP7', 'SP3'), '七阳/三江为邻韵（江阳聚类）');
check(!Yunshu::isLinYun('SP1', 'XP7'), '一东与七阳非邻韵');
check(Yunshu::linYunIds('XP7') === ['SP3'], 'XP7 邻韵为 SP3');

echo "== 2. 逐字判音（入声 / 多音字按义） ==\n";
$r = new ToneResolver();
$du = $r->resolve('独', '百年多病独登台');
eq($du->tone, 'Z', '独：入声判仄');
eq($du->cat, 'ru', '独：cat=ru');
check($du->modernFlatRusheng === true, '独：今读 dú 阳平，标记 modernFlatRusheng');
$zhuo = $r->resolve('浊', '潦倒新停浊酒杯');
check($zhuo->modernFlatRusheng === true && $zhuo->tone === 'Z', '浊：今读 zhuó 阳平仍判仄');
$guo = $r->resolve('国', '国破山河在');
check($guo->modernFlatRusheng === true, '国：今读 guó 阳平，入声判仄');
$sheng = $r->resolve('胜', '浑欲不胜簪');
eq($sheng->tone, 'P', '胜（不胜簪=承受）按义读平');
eq($sheng->yun, 'XP10', '胜（承受）归平声十蒸');
$sheng2 = $r->resolve('胜', '胜日寻芳泗水滨');
eq($sheng2->tone, 'Z', '胜（胜日=优美）读去声判仄');
$jiao = $r->resolve('教', '不教胡马度阴山');
eq($jiao->tone, 'P', '教（使令）读平');
eq($jiao->yun, 'XP3', '教（使也）归三肴');
$jiang = $r->resolve('将', '但使龙城飞将在');
eq($jiang->tone, 'Z', '将（飞将=将领）读去声判仄');
eq($jiang->yun, 'Q23', '将（将帅）归二十三漾');
$geng = $r->resolve('更', '白头搔更短');
eq($geng->tone, 'Z', '更（愈加）读去声判仄');
$jian = $r->resolve('溅', '感时花溅泪');
eq($jian->tone, 'Z', '溅（迸射）读去声判仄');
$nan = $r->resolve('难', '艰难苦恨繁霜鬓');
eq($nan->tone, 'P', '难（艰难）读平');
$bi = $r->resolve('比', '天涯若比邻');
eq($bi->tone, 'Z', '比（比邻）按常见格律读仄');
$wen = $r->resolve('闻', '溪午不闻钟');
eq($wen->tone, 'P', '闻（听见）取平声首常读（覆盖韵书去声首读）');
$shen = $r->resolve('深', '树深时见鹿');
eq($shen->tone, 'P', '深取平声侵韵（覆盖上游去声首读）');
$yin = $r->resolve('吟', '夜吟应觉月光寒');
eq($yin->tone, 'P', '吟（吟咏）读平');
$tan = $r->resolve('探', '青鸟殷勤为探看');
eq($tan->tone, 'Z', '探（探看）读去声');
$wei = $r->resolve('为', '青鸟殷勤为探看');
eq($wei->tone, 'Z', '为（因为/为了）读去声');
$kan = $r->resolve('看', '青鸟殷勤为探看', 'SP14', true);
eq($kan->tone, 'P', '看（探看，韵脚）读平十四寒');
$shui = $r->resolve('水', '犬吠水声中');
eq($shui->cat, 'shang', '水取上声四纸常见读（不取上游罕见入声首读）');
$zuo = $r->resolve('作', '万里悲秋常作客');
eq($zuo->cat, 'ru', '作按平水入声十药');

echo "== 3. 七首演示诗整体判定 ==\n";
$demo = json_decode(file_get_contents(dirname(__DIR__) . '/data/demo_poems.json'), true, 512, JSON_THROW_ON_ERROR);
$results = [];
foreach ($demo['poems'] as $p) {
    $r = Pipeline::check($p['text'], null);
    $results[$p['id']] = $r;
    check($r['ok'], "{$p['id']} 解析成功（{$r['form']}）");
    eq($r['yun']['id'], $p['expectYun'], "{$p['id']} 主韵推断 {$p['expectYun']}");
    check($r['score']['score'] >= 98, "{$p['id']} 格律高分（{$r['score']['score']}）");
    $hard = array_filter($r['issues'], fn($i) => in_array($i['code'], ['shidui', 'zhanian', 'ao_key', 'guping', 'sanpingwei', 'chuyun', 'rhyme_ze'], true));
    check(count($hard) === 0, "{$p['id']} 无未救格律硬伤（实际问题码：" . implode(',', array_map(fn($i) => $i['code'], $r['issues'])) . "）");
}

$dt = $results['daitianshan'];
$lin = null;
foreach ($dt['rhyme']['table'] as $row) {
    if ($row['char'] === '中') {
        $lin = $row;
    }
}
check($lin && $lin['status'] === 'linyun_first' && $lin['yun'] === 'SP1', '访戴：首句“中”标为首句邻韵（一东借二冬）');
check(count($dt['meter']['rescues']) === 0, '访戴：无拗救（全诗正格）');

$cy = $results['caoyuan'];
$duiju = null;
foreach ($cy['meter']['rescues'] as $rs) {
    if ($rs['kind'] === 'duiju') {
        $duiju = $rs;
    }
}
check($duiju !== null && in_array(3, $duiju['lines'], true) && in_array(4, $duiju['lines'], true), '草：识别“野火烧不尽/春风吹又生”对句相救（L3↔L4）');
check(!empty($cy['meter']['dui']) && count(array_filter($cy['meter']['dui'], fn($d) => $d['status'] === 'violation')) === 0, '草：对检查无未豁免失对');
$cyL3 = $cy['lines'][2]['chars']; // 野火烧不尽
eq($cyL3[2]['ch'], '烧', '草 L3 第三字为烧');
eq($cyL3[2]['tone'], 'P', '草：“野火烧不尽”之烧为动词读平（不被“野火”语境误判去声）');

$cw = $results['chunwang'];
$l8 = $cw['lines'][7]['chars'];
eq($l8[3]['ch'], '胜', '春望 L8 第4字为胜');
eq($l8[3]['tone'], 'P', '春望：胜判平（关键位合 D 谱）');
$l7 = $cw['lines'][6]['chars'];
eq($l7[3]['ch'], '更', '春望 L7 第4字为更'); eq($l7[3]['tone'], 'Z', '春望：更（更短）判仄');
$l3 = $cw['lines'][2]['chars'];
eq($l3[3]['ch'], '溅', '春望 L3 第4字为溅'); eq($l3[3]['tone'], 'Z', '春望：溅判仄');
$modernFlat = [];
foreach ($cw['lines'] as $ld) {
    foreach ($ld['chars'] as $c) {
        if ($c['modernFlatRusheng']) {
            $modernFlat[] = $c['ch'];
        }
    }
}
check(in_array('国', $modernFlat, true) && in_array('别', $modernFlat, true) && in_array('白', $modernFlat, true), '春望：国/别/白 标记为入声今读平');

$dg = $results['denggao'];
$dgFlat = [];
foreach ($dg['lines'] as $ld) {
    foreach ($ld['chars'] as $c) {
        if ($c['modernFlatRusheng']) {
            $dgFlat[] = $c['ch'];
        }
    }
}
foreach (['急', '白', '独', '浊'] as $ch) {
    check(in_array($ch, $dgFlat, true), "登高：{$ch} 为入声今读平陷阱并判仄");
}
$dgL7 = $dg['lines'][6]['chars']; // 艰难苦恨繁霜鬓
eq($dgL7[1]['ch'], '难', '登高 L7 第二字为难'); eq($dgL7[1]['tone'], 'P', '登高：艰难之难判平（保粘）');

$sd = $results['songdushaofu'];
$special = null;
foreach ($sd['meter']['rescues'] as $rs) {
    if ($rs['kind'] === 'special' && ($rs['line'] ?? 0) === 7) {
        $special = $rs;
    }
}
check($special !== null, '送杜：L7“无为在歧路”识别为特定拗句（平平仄平仄）');
$sdL6 = $sd['lines'][5]['chars']; // 天涯若比邻
eq($sdL6[3]['ch'], '比'); eq($sdL6[3]['tone'], 'Z', '送杜：比判仄，L6 合 B 谱');

$cs = $results['chusai'];
$csL4 = $cs['lines'][3]['chars']; // 不教胡马度阴山
eq($csL4[1]['ch'], '教'); eq($csL4[1]['tone'], 'P', '出塞：教判平（关键位）');
$csL3 = $cs['lines'][2]['chars']; // 但使龙城飞将在
eq($csL3[5]['ch'], '将'); eq($csL3[5]['tone'], 'Z', '出塞：将（飞将）判仄（关键位）');
eq($cs['yun']['id'], 'SP15', '出塞：主韵十五删（关/还/山）');

$wt = $results['wuti'];
$wtL8 = $wt['lines'][7]['chars']; // 青鸟殷勤为探看
eq($wtL8[6]['ch'], '看'); eq($wtL8[6]['tone'], 'P', '无题：看韵脚判平');
eq($wtL8[5]['ch'], '探'); eq($wtL8[5]['tone'], 'Z', '无题：探判仄（关键位）');
$wtL6 = $wt['lines'][5]['chars']; // 夜吟应觉月光寒
eq($wtL6[1]['ch'], '吟'); eq($wtL6[1]['tone'], 'P', '无题：吟判平（保粘）');

echo "== 4. 合成缺陷诗（孤平 + 三平尾 + 出韵） ==\n";
$bad = "秋江一望空，野渡口舟秋。\n野竹分青霭，夜船对雨中。\n秋风吹夜雨，客路江波东。\n岸柳垂杨路，长亭把酒同。";
$br = Pipeline::check($bad, 'SP1');
$codes = array_column($br['issues'], 'code');
check(in_array('chuyun', $codes, true), '缺陷诗：L2“秋”（尤韵）对一东出韵被检出');
check(in_array('guping', $codes, true), '缺陷诗：L4“夜船对雨中”孤平（无救）被检出');
check(in_array('sanpingwei', $codes, true), '缺陷诗：L6“客路江波东”三平尾被检出');
check($br['score']['score'] <= 60, '缺陷诗得分显著低（' . $br['score']['score'] . '）');
check($br['meter']['hasError'], '缺陷诗判定为有错误');
// 自动推断韵部同样应得 SP1
$br2 = Pipeline::check($bad);
eq($br2['yun']['id'], 'SP1', '缺陷诗主韵自动推断为 SP1（4 个东韵字压过 1 个尤韵）');

echo "== 5. 相关度（本地算法） ==\n";
$tm = Relevance::matchTopic('秋江夜泊');
eq($tm['key'], 'qiujangyebo', '题目匹配到秋江夜泊主题库');
$relHigh = Relevance::scorePoem("秋江夜泊舟，霜风江月流。\n芦花飞岸雪，渔火对孤舟。", $tm);
$relLow = Relevance::scorePoem("春眠不觉晓，处处闻啼鸟。\n夜来风雨声，花落知多少。", $tm);
check($relHigh['score'] > 55, "相关度：切题诗高分（{$relHigh['score']}）");
check($relLow['score'] < $relHigh['score'] - 20, "相关度：无关诗显著更低（低 {$relLow['score']} vs 高 {$relHigh['score']}）");
$tm2 = Relevance::matchTopic('咏梅');
check($tm2 !== null && $tm2['key'] === 'yongmei', '“咏梅”匹配咏梅主题');

echo "== 6. 本地模拟模型生成与排序 ==\n";
$g = Pipeline::generate('秋江夜泊', 'XP7', 5, 'lü7');
eq(count($g['candidates']), 5, '生成 5 首候选');
$prev = PHP_INT_MAX;
$sorted = true;
$linFound = false;
$rough = null;
foreach ($g['candidates'] as $c) {
    if ($c['totalScore'] > $prev) {
        $sorted = false;
    }
    $prev = $c['totalScore'];
    $lines = explode("\n", $c['poem']);
    eq(count($lines), 8, "候选 #{$c['rank']} 八句");
    foreach ($lines as $ln) {
        eq(count(lishi_han_chars($ln)), 7, "候选 #{$c['rank']} 每句七字（{$ln}）");
    }
    foreach ($c['check']['rhyme']['table'] as $row) {
        if ($row['status'] === 'linyun_first') {
            $linFound = true;
        }
    }
    if ($c['strategy'] === 'rough') {
        $rough = $c;
    }
}
check($sorted, '候选按综合分降序排列');
check($linFound, '候选中包含首句邻韵策略并被标注');
check($rough !== null && $rough['meterScore'] < 80, '粗放草稿格律分低（' . ($rough['meterScore'] ?? '?') . '）且参与排序');
check($g['candidates'][0]['totalScore'] >= $g['candidates'][count($g['candidates']) - 1]['totalScore'], '榜首综合分不低于末位');

$g5 = Pipeline::generate('山居', 'SP11', 2, 'lü5');
eq(count($g5['candidates']), 2, '五言生成 2 首');
foreach ($g5['candidates'] as $c) {
    foreach (explode("\n", $c['poem']) as $ln) {
        eq(count(lishi_han_chars($ln)), 5, '五言每句五字');
    }
}
$gj = Pipeline::generate('边塞', 'SP15', 2, 'jue7');
foreach ($gj['candidates'] as $c) {
    eq(count(explode("\n", $c['poem'])), 4, '七绝四句');
}

echo "== 7. MockModelService HTTP 边界类可用 ==\n";
$svc = new MockModelService();
$resp = $svc->generate(['topic' => '送别', 'yun' => 'SP11', 'count' => 2, 'form' => 'lü5']);
eq(count($resp['candidates']), 2, 'MockModelService::generate 返回候选');
eq($resp['model'], 'local-mock-lvshi-v1', '模型标识为本地模拟服务');

echo "\n========================================\n";
echo "结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
