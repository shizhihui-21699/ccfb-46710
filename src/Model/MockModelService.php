<?php
/**
 * MockModelService — 本地模拟模型服务。
 *
 * 替代真实大模型：接收“题目 + 韵部 + 数量 + 体裁”，用 CandidateGenerator
 * 一次性产出多首候选（带策略标签与确定性种子）。接口形态与未来接入真实
 * 模型客户端一致（generate() 返回候选数组），Pipeline 负责对候选做格律校验
 * 与排序——模型只负责生成，校验权在本地格律引擎。
 *
 * 也可通过 bin/mock_model_server.php 以 HTTP 方式独立运行（php -S 路由）。
 */

declare(strict_types=1);

namespace Lishi\Model;

use Lishi\Relevance;
use Lishi\Yunshu;

class MockModelService
{
    public string $modelId = 'local-mock-lvshi-v1';

    public function __construct(private ?CandidateGenerator $generator = null)
    {
        $this->generator ??= new CandidateGenerator();
    }

    /**
     * @param array{topic:string,yun?:string,count?:int,form?:string} $req
     * @return array{model:string,topicMatch:?array,yun:array,candidates:array}
     */
    public function generate(array $req): array
    {
        $topicInput = trim((string)($req['topic'] ?? ''));
        $yunInput = trim((string)($req['yun'] ?? 'XP7'));
        $count = max(1, min(8, (int)($req['count'] ?? 4)));
        $form = (string)($req['form'] ?? 'lü7');

        $yun = Yunshu::resolveYunInput($yunInput) ?? Yunshu::yunById('XP7');
        // 押韵一律使用平声韵；若用户给了仄韵，回退到同聚类或七阳并提示
        if ($yun['cat'] !== 'ping') {
            $yun = Yunshu::yunById('XP7');
        }

        [$len, $lineCount] = $this->parseForm($form);
        $topicMatch = $topicInput !== '' ? Relevance::matchTopic($topicInput) : null;

        $candidates = $this->generator->generate($yun['id'], $len, $lineCount, $count, $topicMatch);

        return [
            'model' => $this->modelId,
            'topicInput' => $topicInput,
            'topicMatch' => $topicMatch ? ['key' => $topicMatch['key'], 'name' => $topicMatch['name']] : null,
            'yun' => ['id' => $yun['id'], 'full' => $yun['full']],
            'form' => $form,
            'candidates' => $candidates,
        ];
    }

    /** @return array{0:int,1:int} [每句字数, 句数] */
    private function parseForm(string $form): array
    {
        $f = str_replace([' ', '　'], '', $form);
        $seven = str_contains($f, '7') || str_contains($f, '七');
        $jue = str_contains($f, 'jue') || str_contains($f, '绝');
        return [$seven ? 7 : 5, $jue ? 4 : 8];
    }
}
