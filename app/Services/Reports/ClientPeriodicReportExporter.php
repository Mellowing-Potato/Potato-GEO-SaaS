<?php

namespace App\Services\Reports;

use App\Models\ProjectPeriodicReport;

/**
 * GEO-06：基于冻结 snapshot_payload 的单文件 HTML、防公式注入 CSV 与干净 JSON 导出器。
 *
 * 硬边界：
 *  - 全程只读 ProjectPeriodicReport 及其冻结的 snapshot_payload，绝不二次查询业务表；
 *  - HTML 全量转义，外链仅放行合法 http/https 且强制 target="_blank" rel="noopener noreferrer"，内嵌严格 CSP；
 *  - CSV 带 UTF-8 BOM，对 = / + / - / @ / \t / \r（含前导空白变体）做单引号前缀防公式注入；
 *  - 缺数直接输出「缺数 / 无样本」，绝不伪造 0% 市占率或虚构趋势图。
 */
final class ClientPeriodicReportExporter
{
    public const HTML_CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src 'none'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    /**
     * 生成与冻结快照同源的干净 JSON 数组（不含任何凭据或内部敏感字段）。
     *
     * @return array<string, mixed>
     */
    public function toJsonPayload(ProjectPeriodicReport $report): array
    {
        $payload = is_array($report->snapshot_payload) ? $report->snapshot_payload : [];

        return [
            'object' => 'client_periodic_report_export',
            'id' => $report->id,
            'project_id' => $report->project_id,
            'title' => $report->title,
            'period_start' => $report->period_start?->format('Y-m-d') ?? ($payload['period']['period_start'] ?? null),
            'period_end' => $report->period_end?->format('Y-m-d') ?? ($payload['period']['period_end'] ?? null),
            'question_set_id' => $report->question_set_id,
            'question_set_version_id' => $report->question_set_version_id,
            'config_version' => $report->config_version,
            'baseline_report_id' => $report->baseline_report_id,
            'rule_version' => $report->rule_version,
            'generated_at' => $report->generated_at?->toIso8601String() ?? ($payload['generated_at'] ?? null),
            'notes' => [
                'summary' => $report->notes_summary ?? ($payload['notes']['summary'] ?? null),
                'limitations' => $report->notes_limitations ?? ($payload['notes']['limitations'] ?? null),
                'next_actions' => $report->notes_next_actions ?? ($payload['notes']['next_actions'] ?? null),
            ],
            'snapshot' => $payload,
        ];
    }

    public function toJson(ProjectPeriodicReport $report): string
    {
        return (string) json_encode(
            $this->toJsonPayload($report),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * 生成带 UTF-8 BOM 与公式防注入保护的冻结快照 CSV 明细（覆盖快照元信息、run 级样本、信源级明细与发布核验）。
     */
    public function toCsv(ProjectPeriodicReport $report): string
    {
        $payload = is_array($report->snapshot_payload) ? $report->snapshot_payload : [];
        $monitoring = is_array($payload['monitoring'] ?? null) ? $payload['monitoring'] : [];
        $cohort = is_array($monitoring['cohort'] ?? null) ? $monitoring['cohort'] : [];
        $entityCfg = is_array($monitoring['entity_config'] ?? null) ? $monitoring['entity_config'] : [];
        $work = is_array($payload['completed_work'] ?? null) ? $payload['completed_work'] : [];

        $periodStart = $report->period_start?->format('Y-m-d') ?? ($payload['period']['period_start'] ?? '');
        $periodEnd = $report->period_end?->format('Y-m-d') ?? ($payload['period']['period_end'] ?? '');
        $versionId = $report->question_set_version_id ?? ($cohort['question_set_version_id'] ?? '');
        $configVersion = $report->config_version ?? ($cohort['config_version'] ?? '');
        $entityVersion = $entityCfg['entity_config_version'] ?? '';

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");

        fputcsv($handle, [
            'report_id',
            'report_title',
            'period_start',
            'period_end',
            'question_set_version_id',
            'config_version',
            'entity_config_version',
            'record_type',
            'run_id',
            'batch_id',
            'sample_no',
            'brand_type',
            'intent_tier',
            'question_or_item_title',
            'status',
            'bucket_or_role',
            'qualified',
            'brand_mentioned',
            'competitors_mentioned',
            'citation_status',
            'search_call_count',
            'ownership_or_channel',
            'host',
            'url',
            'detail_excerpt_or_note',
            'error_or_reason',
            'recorded_at',
        ]);

        // 1. 快照摘要行（即使本期零监测数据也清晰标明「监测缺数 / 无样本」与人工备注）
        fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
            $report->id,
            $report->title,
            $periodStart,
            $periodEnd,
            $versionId ?? '',
            $configVersion ?? '',
            $entityVersion,
            'snapshot_meta',
            '',
            '',
            '',
            '',
            '',
            $payload['project']['name'] ?? '',
            $monitoring['status'] ?? 'missing_data',
            $monitoring['status_label'] ?? '监测缺数 / 无样本',
            '',
            '',
            '',
            '',
            '',
            $payload['project']['brand_name'] ?? '',
            '',
            ClientPeriodicReportService::sanitizeHttpUrl($payload['project']['brand_url'] ?? null) ?? '',
            $report->notes_summary ?? ($payload['notes']['summary'] ?? ''),
            $report->notes_limitations ?? ($payload['notes']['limitations'] ?? ''),
            $report->generated_at?->toIso8601String() ?? ($payload['generated_at'] ?? ''),
        ]));

        // 2. Run 级样本明细
        foreach ($monitoring['samples'] ?? [] as $sample) {
            $compStr = implode('; ', array_map('strval', $sample['competitors_mentioned'] ?? []));
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $sample['config_version'] ?? ($configVersion ?? ''),
                $entityVersion,
                'run_sample',
                $sample['run_id'] ?? '',
                $sample['batch_id'] ?? '',
                $sample['sample_no'] ?? '',
                $sample['brand_type'] ?? '',
                $sample['intent_tier'] ?? '',
                $sample['question'] ?? '',
                $sample['status'] ?? '',
                $sample['bucket'] ?? '',
                ($sample['qualified'] ?? false) ? '1' : '0',
                ($sample['brand_mentioned'] ?? null) === null ? '' : (($sample['brand_mentioned'] === true) ? '1' : '0'),
                $compStr,
                $sample['citation_status'] ?? '',
                $sample['search_call_count'] ?? 0,
                trim(($sample['provider'] ?? '').' '.($sample['model'] ?? '')),
                '',
                '',
                $sample['answer_excerpt'] ?? '',
                $sample['error_message'] ?? '',
                $sample['completed_at'] ?? ($sample['created_at'] ?? ''),
            ]));
        }

        // 3. 信源级明细（严格区分 retrieval_only / retrieval_and_citation / answer_citation_only）
        foreach ($monitoring['source_rows'] ?? [] as $src) {
            $safeUrl = ClientPeriodicReportService::sanitizeHttpUrl($src['url'] ?? null) ?? '';
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $configVersion ?? '',
                $entityVersion,
                'source_detail',
                $src['run_id'] ?? '',
                $src['batch_id'] ?? '',
                $src['sample_no'] ?? '',
                $src['brand_type'] ?? '',
                $src['intent_tier'] ?? '',
                $src['question'] ?? '',
                ($src['in_answer_citation'] ?? false) ? 'inline_cited' : 'retrieval_reference',
                $src['source_role'] ?? '',
                '1',
                '',
                '',
                '',
                '',
                ($src['ownership'] ?? '').($src['owner_name'] ? ' ('.$src['owner_name'].')' : ''),
                $src['host'] ?? '',
                $safeUrl,
                $src['title'] ?? ($src['answer_excerpt'] ?? ''),
                '',
                $src['recorded_at'] ?? '',
            ]));
        }

        // 4. 真实已公开链接明细
        foreach ($work['publications']['verified_public_links'] ?? [] as $pub) {
            $safePubUrl = ClientPeriodicReportService::sanitizeHttpUrl($pub['public_url'] ?? null) ?? '';
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $configVersion ?? '',
                $entityVersion,
                'verified_publication',
                '',
                '',
                '',
                '',
                '',
                $pub['article_title'] ?? '',
                'published_public',
                $pub['source_model'] ?? '',
                '',
                '',
                '',
                '',
                '',
                $pub['channel_or_platform'] ?? '',
                $safePubUrl !== '' ? (string) parse_url($safePubUrl, PHP_URL_HOST) : '',
                $safePubUrl,
                '已验证合法 http(s) 公开链接',
                '',
                $pub['published_at'] ?? '',
            ]));
        }

        // 5. 草稿/未公开单列明细（绝不混入 verified_publication）
        foreach ($work['publications']['draft_or_unpublished_items'] ?? [] as $draft) {
            fputcsv($handle, array_map([self::class, 'csvSafeCell'], [
                $report->id,
                $report->title,
                $periodStart,
                $periodEnd,
                $versionId ?? '',
                $configVersion ?? '',
                $entityVersion,
                'draft_or_unpublished',
                '',
                '',
                '',
                '',
                '',
                $draft['article_title'] ?? '',
                $draft['status'] ?? 'draft',
                $draft['source_model'] ?? '',
                '',
                '',
                '',
                '',
                '',
                $draft['channel_or_platform'] ?? '',
                '',
                '',
                '',
                $draft['reason_label'] ?? '草稿/未公开',
                $draft['recorded_at'] ?? '',
            ]));
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * 生成单文件自包含 HTML 周期战报。
     */
    public function toHtml(ProjectPeriodicReport $report): string
    {
        $payload = is_array($report->snapshot_payload) ? $report->snapshot_payload : [];
        $project = is_array($payload['project'] ?? null) ? $payload['project'] : [];
        $period = is_array($payload['period'] ?? null) ? $payload['period'] : [];
        $disclaimers = is_array($payload['disclaimers'] ?? null) ? $payload['disclaimers'] : [];
        $monitoring = is_array($payload['monitoring'] ?? null) ? $payload['monitoring'] : [];
        $cohort = is_array($monitoring['cohort'] ?? null) ? $monitoring['cohort'] : [];
        $entityCfg = is_array($monitoring['entity_config'] ?? null) ? $monitoring['entity_config'] : [];
        $denom = is_array($monitoring['denominator'] ?? null) ? $monitoring['denominator'] : [];
        $work = is_array($payload['completed_work'] ?? null) ? $payload['completed_work'] : [];
        $comparison = is_array($payload['comparison'] ?? null) ? $payload['comparison'] : [];
        $notes = [
            'summary' => $report->notes_summary ?? ($payload['notes']['summary'] ?? null),
            'limitations' => $report->notes_limitations ?? ($payload['notes']['limitations'] ?? null),
            'next_actions' => $report->notes_next_actions ?? ($payload['notes']['next_actions'] ?? null),
        ];

        $periodStart = $report->period_start?->format('Y-m-d') ?? ($period['period_start'] ?? '—');
        $periodEnd = $report->period_end?->format('Y-m-d') ?? ($period['period_end'] ?? '—');
        $generatedAt = $report->generated_at?->toIso8601String() ?? ($payload['generated_at'] ?? '—');
        $cohortLabel = ! empty($cohort['question_set_version_id'])
            ? sprintf(
                '%s · 版本 #%s（v%s） · 配置 %s · %s / %s',
                $cohort['question_set_name'] ?? '固定问集',
                $cohort['question_set_version_id'],
                $cohort['version_number'] ?? '?',
                $cohort['config_version'] ?? '—',
                $cohort['provider'] ?? '—',
                $cohort['model'] ?? '—',
            )
            : '未绑定固定问集同口径版本（监测缺数 / 无样本）';

        $brandUrlHtml = $this->renderSafeLink($project['brand_url'] ?? null);

        $html = [];
        $html[] = '<!DOCTYPE html>';
        $html[] = '<html lang="zh-CN">';
        $html[] = '<head>';
        $html[] = '<meta charset="utf-8">';
        $html[] = '<meta name="viewport" content="width=device-width, initial-scale=1">';
        $html[] = '<meta name="robots" content="noindex, nofollow">';
        $html[] = '<meta http-equiv="Content-Security-Policy" content="'.$this->esc(self::HTML_CSP).'">';
        $html[] = '<title>'.$this->esc($report->title).' · 客户周期战报 #'.$this->esc($report->id).'</title>';
        $html[] = '<style>'.$this->inlineStyles().'</style>';
        $html[] = '</head>';
        $html[] = '<body>';
        $html[] = '<main class="page">';

        // 页头
        $html[] = '<header class="hero">';
        $html[] = '<div class="eyebrow">GEO 客户周期交付战报 · 不可变冻结快照 #'.$this->esc($report->id).' · 规则 '.$this->esc($report->rule_version).'</div>';
        $html[] = '<h1>'.$this->esc($report->title).'</h1>';
        $html[] = '<div class="meta-grid">';
        $html[] = '<div><span class="meta-k">项目 / 品牌</span><strong>'.$this->esc($project['name'] ?? '—').' / '.$this->esc($project['brand_name'] ?? '—').'</strong></div>';
        $html[] = '<div><span class="meta-k">统计周期</span><strong>'.$this->esc($periodStart).' 至 '.$this->esc($periodEnd).'</strong></div>';
        $html[] = '<div><span class="meta-k">快照冻结时间（UTC）</span><strong>'.$this->esc($generatedAt).'</strong></div>';
        $html[] = '<div><span class="meta-k">官网公开地址</span><strong>'.$brandUrlHtml.'</strong></div>';
        $html[] = '<div><span class="meta-k">固定问集与采样配置</span><strong>'.$this->esc($cohortLabel).'</strong></div>';
        $html[] = '<div><span class="meta-k">实体配置版本</span><strong><code>'.$this->esc($entityCfg['entity_config_version'] ?? '—').'</code>（'.(! empty($entityCfg['confirmed']) ? '已人工确认' : '继承项目基础字段').'）</strong></div>';
        $html[] = '</div>';
        $html[] = '</header>';

        // 强制口径与边界声明
        $html[] = '<section class="notice-box" aria-label="统计口径与防误导声明">';
        $html[] = '<h2>测量口径与样本边界声明（必读）</h2>';
        $html[] = '<ul>';
        $html[] = '<li><strong>样本回答声量（SOV）非市场份额：</strong>'.$this->esc($disclaimers['sov_scope'] ?? '样本回答声量仅代表本项目已采集联网回答中的提及命中占比，绝不代表真实行业市场占有率。').'</li>';
        $html[] = '<li><strong>供应商联网 API 采样边界：</strong>'.$this->esc($disclaimers['api_sampling_boundary'] ?? '监测样本来自供应商联网 API 采样，受时间与检索波动影响，不等同消费端产品全量排名。').'</li>';
        $html[] = '<li><strong>零额外模型推理与缺数诚实展示：</strong>'.$this->esc($disclaimers['no_fabricated_effect'] ?? '无样本直接标注「缺数 / 无样本」，不做 0% 伪装，不画虚构趋势曲线，不编造因果归因。').'</li>';
        $html[] = '<li><strong>发布核验口径：</strong>'.$this->esc($disclaimers['publication_boundary'] ?? '仅具备合法 http(s) 公开地址的已完成发布记录计入「真实已公开链接」；草稿与待审单列。').'</li>';
        $html[] = '</ul>';
        $html[] = '</section>';

        // 一、样本覆盖率与缺失拆解
        $html[] = '<section class="card">';
        $html[] = '<div class="section-head"><h2>一、监测样本覆盖率与缺失拆解</h2><span class="badge '.(($monitoring['has_data'] ?? false) ? 'badge-ok' : 'badge-warn').'">'.$this->esc($monitoring['status_label'] ?? '监测缺数 / 无样本').'</span></div>';
        $plannedCount = (int) ($denom['planned_count'] ?? 0);
        if ($plannedCount === 0) {
            $html[] = '<p class="empty-box">本期所选同口径下暂无已入库固定问集监测样本（<strong>缺数 / 无样本</strong>）。系统不做 0% 伪装，亦不绘制虚构曲线。</p>';
            if ((int) ($monitoring['unversioned_runs_in_period_count'] ?? 0) > 0) {
                $html[] = '<p class="hint">注：本周期内另有 '.$this->esc($monitoring['unversioned_runs_in_period_count']).' 条非固定问集自由提问记录，因缺少版本化测量口径，按规定不混入同口径声量统计。</p>';
            }
        } else {
            $html[] = '<div class="kpi-grid">';
            $html[] = $this->kpiCard('计划样本数', (string) $plannedCount, '包含全部采样轮次（冻结 run 数：'.count($monitoring['run_ids'] ?? []).'）');
            $html[] = $this->kpiCard('合格联网回答数', (string) ((int) ($denom['qualified_completed_count'] ?? 0)), '进入品牌提及率与 SOV 分析分母');
            $html[] = $this->kpiCard('样本覆盖率', $this->formatRateText($denom['coverage_rate'] ?? null), '合格联网回答 / 计划样本');
            $html[] = $this->kpiCard('样本缺失率', $this->formatRateText($denom['missing_rate'] ?? null), '失败 '.$this->esc($denom['failed_count'] ?? 0).' · 未知/待核对 '.$this->esc($denom['unknown_count'] ?? 0).' · 未搜索 '.$this->esc($denom['no_search_count'] ?? 0).' · 空回答 '.$this->esc($denom['empty_answer_count'] ?? 0));
            $html[] = '</div>';
            $html[] = '<p class="hint">分母保护规则：失败、待核对/未知（reconciliation_required）、未执行联网搜索或空回答均单列计入缺失拆解，绝不混入合格分母充当「品牌未出现」。</p>';
        }
        $html[] = '</section>';

        // 二、非品牌词 / 含品牌词分层 SOV
        $html[] = '<section class="card">';
        $html[] = '<h2>二、分层样本回答声量（SOV）与品牌引用核验</h2>';
        $html[] = '<p class="hint">非品牌提示词（Unbranded，反映自然品类检索可见性）与含品牌提示词（Branded，反映品牌指名检索表现）严格分表统计，绝不混算平均。</p>';
        $html[] = $this->renderStratumSection('2.1 非品牌提示词（Unbranded）', $monitoring['strata']['unbranded'] ?? []);
        $html[] = $this->renderStratumSection('2.2 含品牌提示词（Branded）', $monitoring['strata']['branded'] ?? []);
        $html[] = '</section>';

        // 三、同口径变化对比
        $html[] = '<section class="card">';
        $html[] = '<h2>三、同口径跨期变化对比</h2>';
        $html[] = $this->renderComparisonSection($comparison);
        $html[] = '</section>';

        // 四、检索参考 vs 正文引用双榜
        $html[] = '<section class="card">';
        $html[] = '<h2>四、高频信源双榜（检索参考 vs 已对齐正文引用）</h2>';
        $html[] = '<p class="hint">「检索参考」为上游联网搜索返回的候选网页；「正文引用」仅统计回答正文显式附带可对齐 URL 或上游结构化锚点的链接，孤立 [1] 数字角标绝不臆造映射。</p>';
        $html[] = $this->renderDualCitationBoards($monitoring['citation_leaderboards'] ?? []);
        $html[] = '</section>';

        // 五、代表回答摘录
        $html[] = '<section class="card">';
        $html[] = '<h2>五、代表回答摘录与原始来源证据</h2>';
        $html[] = $this->renderRepresentativeExcerpts($monitoring['representative_excerpts'] ?? []);
        $html[] = '</section>';

        // 六、本期已完成工作（严格区分真发布 vs 草稿）
        $html[] = '<section class="card">';
        $html[] = '<h2>六、本期已完成工作（严格区分真实已公开链接与草稿）</h2>';
        $html[] = $this->renderCompletedWorkSection($work);
        $html[] = '</section>';

        // 七、人工行动总结、局限补充与下期计划
        $html[] = '<section class="card">';
        $html[] = '<h2>七、本期行动总结、局限说明与下期计划</h2>';
        $html[] = '<div class="notes-grid">';
        $html[] = '<div class="note-block"><h3>本期行动总结</h3><div>'.$this->formatMultilineNote($notes['summary']).'</div></div>';
        $html[] = '<div class="note-block"><h3>局限与外部干扰补充</h3><div>'.$this->formatMultilineNote($notes['limitations'], '未额外补充；请结合上方测量口径声明审阅样本量与模型采样波动。').'</div></div>';
        $html[] = '<div class="note-block"><h3>下期行动计划</h3><div>'.$this->formatMultilineNote($notes['next_actions']).'</div></div>';
        $html[] = '</div>';
        $html[] = '</section>';

        $html[] = '<footer class="foot">言及 GEO 工作台导出 · 快照 #'.$this->esc($report->id).' · 数据已于 '.$this->esc($generatedAt).' 冻结（重开或重导永不随新监测漂移）</footer>';
        $html[] = '</main>';
        $html[] = '</body>';
        $html[] = '</html>';

        return implode("\n", $html);
    }

    /**
     * CSV 公式注入防护：对 =、+、-、@、\t、\r、\n 开头（含前导空格后紧跟 =/+/-/@）的字符串统一加单引号前缀。
     */
    public static function csvSafeCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && (preg_match('/^[=+\-@\t\r\n]/u', $str) === 1 || preg_match('/^\s+[=+\-@]/u', $str) === 1)) {
            return "'".$str;
        }

        return $str;
    }

    // ── HTML 片段渲染辅助 ───────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $stratum
     */
    private function renderStratumSection(string $heading, array $stratum): string
    {
        $denom = is_array($stratum['denominator'] ?? null) ? $stratum['denominator'] : [];
        $sov = is_array($stratum['sov'] ?? null) ? $stratum['sov'] : [];
        $citations = is_array($stratum['citations'] ?? null) ? $stratum['citations'] : [];
        $entities = is_array($sov['entities'] ?? null) ? $sov['entities'] : [];

        $planned = (int) ($denom['planned_count'] ?? 0);
        $qualified = (int) ($denom['qualified_completed_count'] ?? 0);
        $verifiable = (int) ($citations['verifiable_runs_count'] ?? 0);
        $unverifiable = (int) ($citations['unverifiable_runs_count'] ?? 0);

        $out = [];
        $out[] = '<div class="subcard">';
        $out[] = '<div class="section-head"><h3>'.$this->esc($heading).'</h3>';
        $out[] = '<span class="muted">计划 '.$this->esc($planned).' · 合格回答 '.$this->esc($qualified).' · 正文引用可核验 '.$this->esc($verifiable).' / 待判定 '.$this->esc($unverifiable).'</span></div>';

        if ($entities === []) {
            $out[] = '<p class="empty-box">缺数 / 无样本（未配置实体或无记录）。</p></div>';

            return implode("\n", $out);
        }

        $out[] = '<div class="table-wrap"><table><thead><tr>';
        $out[] = '<th>实体</th><th>角色</th><th>合格提及回答数</th><th>回答提及率</th><th>样本回答声量（SOV）</th><th>检索参考域名命中率</th><th>正文引用域名命中率</th>';
        $out[] = '</tr></thead><tbody>';

        foreach ($entities as $ent) {
            $roleLabel = ($ent['entity_type'] ?? '') === 'brand' ? '本品牌' : '对比竞品';
            $configured = (bool) ($ent['configured'] ?? false);
            $hasDomains = ($ent['domains'] ?? []) !== [];
            $mentionedText = ! $configured
                ? '<span class="muted">未配置词条</span>'
                : ($qualified > 0 ? $this->esc($ent['mentioned_runs_count'] ?? 0).' / '.$this->esc($qualified) : '<span class="muted">无样本</span>');

            $out[] = '<tr>';
            $out[] = '<td><strong>'.$this->esc($ent['name'] ?? '—').'</strong>'
                .(! empty($ent['aliases']) ? '<div class="subtext">别名：'.$this->esc(implode('、', $ent['aliases'])).'</div>' : '')
                .(! empty($ent['domains']) ? '<div class="subtext">确认域名：<code>'.$this->esc(implode(', ', $ent['domains'])).'</code></div>' : '')
                .'</td>';
            $out[] = '<td><span class="badge '.(($ent['entity_type'] ?? '') === 'brand' ? 'badge-ok' : 'badge-muted').'">'.$this->esc($roleLabel).'</span></td>';
            $out[] = '<td>'.$mentionedText.'</td>';
            $out[] = '<td>'.$this->formatRateHtml($ent['mention_rate'] ?? null, ! $configured ? '未配置' : '无样本').'</td>';
            $out[] = '<td>'.$this->formatRateHtml($ent['sov'] ?? null, ! $configured ? '未配置' : '无样本').'</td>';
            $out[] = '<td>'.($hasDomains ? $this->formatRateHtml($ent['retrieval_domain_rate'] ?? null, '无样本') : '<span class="muted">未确认域名</span>').'</td>';
            $out[] = '<td>'.($hasDomains ? $this->formatRateHtml($ent['answer_citation_rate'] ?? null, '无样本') : '<span class="muted">未确认域名</span>').'</td>';
            $out[] = '</tr>';
        }

        $out[] = '</tbody></table></div></div>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $comparison
     */
    private function renderComparisonSection(array $comparison): string
    {
        if (empty($comparison['has_baseline'])) {
            return '<p class="empty-box">未选择上期对比战报快照；本期战报仅展示当期冻结观测数据，不做跨期相减。</p>';
        }

        $baseTitle = (string) ($comparison['baseline_title'] ?? ('快照 #'.($comparison['baseline_report_id'] ?? '')));
        $basePeriod = is_array($comparison['baseline_period'] ?? null)
            ? (($comparison['baseline_period']['period_start'] ?? '').' 至 '.($comparison['baseline_period']['period_end'] ?? ''))
            : '—';

        if (empty($comparison['comparable'])) {
            return '<div class="warn-box">'
                .'<strong>跨口径不可比（comparable: false）— 已阻断强行做减法</strong>'
                .'<p>所选对照战报：'.$this->esc($baseTitle).'（'.$this->esc($basePeriod).'）</p>'
                .'<p>不可比原因：'.$this->esc($comparison['reason'] ?? '问集版本或模型配置版本不同，不可直接相减。').'</p>'
                .'</div>';
        }

        $deltas = is_array($comparison['deltas'] ?? null) ? $comparison['deltas'] : [];
        $out = [];
        $out[] = '<div class="notice-inline"><strong>因果审慎提示：</strong>'
            .$this->esc($comparison['causality_disclaimer'] ?? '时间上同时变化，不证明单一动作因果。')
            .'（对照上期：'.$this->esc($baseTitle).' · '.$this->esc($basePeriod).'）';
        if (($comparison['entity_config_same'] ?? true) === false) {
            $out[] = '<br><strong>实体配置变动提示：</strong>本期实体别名/域名版本与上期不同，声量与引用变化可能部分来自实体识别词表调整。';
        }
        $out[] = '</div>';

        $rows = [
            ['样本覆盖率（总体）', $deltas['denominator']['coverage_rate'] ?? null],
            ['非品牌词 · 本品牌回答提及率', $deltas['unbranded']['brand_mention_rate'] ?? null],
            ['非品牌词 · 本品牌样本回答声量（SOV）', $deltas['unbranded']['brand_sov'] ?? null],
            ['非品牌词 · 本品牌检索参考域名率', $deltas['unbranded']['brand_retrieval_rate'] ?? null],
            ['非品牌词 · 本品牌正文引用域名率', $deltas['unbranded']['brand_answer_citation_rate'] ?? null],
            ['含品牌词 · 本品牌回答提及率', $deltas['branded']['brand_mention_rate'] ?? null],
            ['含品牌词 · 本品牌样本回答声量（SOV）', $deltas['branded']['brand_sov'] ?? null],
            ['含品牌词 · 本品牌正文引用域名率', $deltas['branded']['brand_answer_citation_rate'] ?? null],
        ];

        $out[] = '<div class="table-wrap"><table><thead><tr><th>同口径核心指标</th><th>上期快照值</th><th>本期快照值</th><th>同口径变化（百分点 pp）</th></tr></thead><tbody>';
        foreach ($rows as [$label, $diff]) {
            $b = is_array($diff) ? ($diff['baseline'] ?? null) : null;
            $c = is_array($diff) ? ($diff['current'] ?? null) : null;
            $d = is_array($diff) ? ($diff['delta'] ?? null) : null;

            $out[] = '<tr>';
            $out[] = '<td>'.$this->esc($label).'</td>';
            $out[] = '<td>'.$this->formatRateHtml($b, '无样本').'</td>';
            $out[] = '<td>'.$this->formatRateHtml($c, '无样本').'</td>';
            $out[] = '<td>'.$this->formatDeltaHtml($d).'</td>';
            $out[] = '</tr>';
        }
        $out[] = '</tbody></table></div>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $boards
     */
    private function renderDualCitationBoards(array $boards): string
    {
        $retrievalHosts = array_slice($boards['retrieval_hosts'] ?? [], 0, 12);
        $citationHosts = array_slice($boards['answer_citation_hosts'] ?? [], 0, 12);
        $topUrls = array_slice($boards['urls'] ?? [], 0, 15);

        $out = [];
        $out[] = '<div class="dual-grid">';

        // 左榜：检索参考
        $out[] = '<div class="subcard"><h3>检索参考高频域名榜（Retrieval Sources）</h3>';
        if ($retrievalHosts === []) {
            $out[] = '<p class="empty-box">缺数 / 无检索参考记录。</p>';
        } else {
            $out[] = '<div class="table-wrap"><table><thead><tr><th>域名 (Host)</th><th>归属</th><th>检索命中回答数</th><th>检索命中率</th></tr></thead><tbody>';
            foreach ($retrievalHosts as $h) {
                $out[] = '<tr><td><code>'.$this->esc($h['host'] ?? '').'</code></td>'
                    .'<td>'.$this->esc($h['owner_name'] ?? '第三方来源').'</td>'
                    .'<td>'.$this->esc($h['retrieval_run_count'] ?? 0).'</td>'
                    .'<td>'.$this->formatRateHtml($h['retrieval_rate'] ?? null, '无样本').'</td></tr>';
            }
            $out[] = '</tbody></table></div>';
        }
        $out[] = '</div>';

        // 右榜：正文引用
        $out[] = '<div class="subcard"><h3>正文引用高频域名榜（Answer Citations）</h3>';
        if ($citationHosts === []) {
            $out[] = '<p class="empty-box">暂无可验证的显式正文引用域名（上游仅返回检索列表或孤立角标时不冒充正文引用）。</p>';
        } else {
            $out[] = '<div class="table-wrap"><table><thead><tr><th>域名 (Host)</th><th>归属</th><th>正文引用回答数</th><th>可核验正文引用率</th></tr></thead><tbody>';
            foreach ($citationHosts as $h) {
                $out[] = '<tr><td><code>'.$this->esc($h['host'] ?? '').'</code></td>'
                    .'<td>'.$this->esc($h['owner_name'] ?? '第三方来源').'</td>'
                    .'<td>'.$this->esc($h['answer_citation_run_count'] ?? 0).'</td>'
                    .'<td>'.$this->formatRateHtml($h['answer_citation_rate'] ?? null, '无样本').'</td></tr>';
            }
            $out[] = '</tbody></table></div>';
        }
        $out[] = '</div>';
        $out[] = '</div>';

        if ($topUrls !== []) {
            $out[] = '<div class="subcard"><h3>高频信源具体公开链接（可点击核查原文）</h3>';
            $out[] = '<div class="table-wrap"><table><thead><tr><th>来源页面链接</th><th>归属</th><th>检索参考回答数</th><th>正文引用回答数</th></tr></thead><tbody>';
            foreach ($topUrls as $u) {
                $title = ! empty($u['title']) ? (string) $u['title'] : null;
                $out[] = '<tr><td>'.$this->renderSafeLink($u['url'] ?? null, $title)
                    .($title !== null ? '<div class="subtext"><code>'.$this->esc(ClientPeriodicReportService::sanitizeHttpUrl($u['url'] ?? null) ?? '').'</code></div>' : '')
                    .'</td>'
                    .'<td>'.$this->esc($u['owner_name'] ?? '第三方来源').'</td>'
                    .'<td>'.$this->esc($u['retrieval_run_count'] ?? 0).'</td>'
                    .'<td>'.$this->esc($u['answer_citation_run_count'] ?? 0).'</td></tr>';
            }
            $out[] = '</tbody></table></div></div>';
        }

        return implode("\n", $out);
    }

    /**
     * @param  list<array<string, mixed>>  $excerpts
     */
    private function renderRepresentativeExcerpts(array $excerpts): string
    {
        if ($excerpts === []) {
            return '<p class="empty-box">本期暂无可展示的合格联网回答摘录（缺数 / 无样本）。</p>';
        }

        $out = ['<div class="excerpt-list">'];
        foreach ($excerpts as $ex) {
            $brandTag = ($ex['brand_type'] ?? '') === 'branded'
                ? '含品牌词'
                : (($ex['brand_type'] ?? '') === 'unbranded' ? '非品牌词' : '未分层');
            $hitTag = ($ex['brand_mentioned'] ?? null) === true
                ? '<span class="badge badge-ok">提及本品牌</span>'
                : (($ex['brand_mentioned'] ?? null) === false ? '<span class="badge badge-warn">未提及本品牌</span>' : '<span class="badge badge-muted">品牌未评估</span>');
            $comps = ! empty($ex['competitors_mentioned'])
                ? '提及竞品：'.implode('、', array_map('strval', $ex['competitors_mentioned']))
                : '提及竞品：无';

            $out[] = '<article class="excerpt-item">';
            $out[] = '<div class="excerpt-head"><span class="badge badge-muted">Run #'.$this->esc($ex['run_id'] ?? '').' · '.$this->esc($brandTag).' · '.$this->esc($ex['intent_tier'] ?? '—').'</span>'.$hitTag.'<span class="muted">'.$this->esc($comps).'</span></div>';
            $out[] = '<h4>问题：'.$this->esc($ex['question'] ?? '').'</h4>';
            $out[] = '<blockquote>'.$this->esc($ex['answer_excerpt'] ?? '').'</blockquote>';

            $citLinks = [];
            foreach ($ex['verified_citation_urls'] ?? [] as $c) {
                $citLinks[] = $this->renderSafeLink($c['url'] ?? null, $c['title'] ?: ($c['host'] ?? null));
            }
            $retLinks = [];
            foreach ($ex['retrieval_source_urls'] ?? [] as $r) {
                $retLinks[] = $this->renderSafeLink($r['url'] ?? null, $r['title'] ?: ($r['host'] ?? null));
            }

            if ($citLinks !== []) {
                $out[] = '<div class="subtext"><strong>已对齐正文引用：</strong>'.implode(' · ', $citLinks).'</div>';
            }
            if ($retLinks !== []) {
                $out[] = '<div class="subtext"><strong>联网检索参考：</strong>'.implode(' · ', $retLinks).'</div>';
            }
            $out[] = '</article>';
        }
        $out[] = '</div>';

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $work
     */
    private function renderCompletedWorkSection(array $work): string
    {
        $skills = is_array($work['skill_executions'] ?? null) ? $work['skill_executions'] : [];
        $audits = is_array($work['site_audits'] ?? null) ? $work['site_audits'] : [];
        $articles = is_array($work['articles'] ?? null) ? $work['articles'] : [];
        $pubs = is_array($work['publications'] ?? null) ? $work['publications'] : [];

        $verifiedLinks = $pubs['verified_public_links'] ?? [];
        $draftPubs = $pubs['draft_or_unpublished_items'] ?? [];

        $out = [];
        $out[] = '<div class="kpi-grid">';
        $out[] = $this->kpiCard('已完成 GEO 技能执行', (string) ((int) ($skills['completed_count'] ?? 0)), '仅计 status = completed');
        $out[] = $this->kpiCard('官网技术体检快照', (string) ((int) ($audits['total_count'] ?? 0)), sprintf(
            '就绪 %d · 待优化 %d · 阻断 %d',
            (int) ($audits['verdict_counts']['ready'] ?? 0),
            (int) ($audits['verdict_counts']['attention'] ?? 0),
            (int) ($audits['verdict_counts']['blocked'] ?? 0),
        ));
        $out[] = $this->kpiCard(
            '文章新增 / 修订',
            ((int) ($articles['created_count'] ?? 0)).' / '.((int) ($articles['updated_count'] ?? 0)),
            '本地草稿或待审单列：'.((int) ($articles['draft_or_pending_count'] ?? 0)).' 篇',
        );
        $out[] = $this->kpiCard(
            '真实已公开链接',
            (string) ((int) ($pubs['verified_public_count'] ?? 0)),
            '草稿/未公开单列：'.((int) ($pubs['draft_or_unpublished_count'] ?? 0)).' 条（绝不混入已发布）',
        );
        $out[] = '</div>';

        // 真实已公开链接表
        $out[] = '<div class="subcard"><h3>6.1 真实已公开发布链接（已核验 http/https 公开地址）</h3>';
        if ($verifiedLinks === []) {
            $out[] = '<p class="empty-box">本周期内暂无登记真实公开链接的已发布记录。</p>';
        } else {
            $out[] = '<div class="table-wrap"><table><thead><tr><th>文章标题</th><th>发布渠道 / 平台</th><th>公开访问链接</th><th>完成时间</th></tr></thead><tbody>';
            foreach ($verifiedLinks as $link) {
                $out[] = '<tr><td>'.$this->esc($link['article_title'] ?? '').'</td>'
                    .'<td>'.$this->esc($link['channel_or_platform'] ?? '').'</td>'
                    .'<td>'.$this->renderSafeLink($link['public_url'] ?? null).'</td>'
                    .'<td>'.$this->esc($link['published_at'] ?? '').'</td></tr>';
            }
            $out[] = '</tbody></table></div>';
        }
        $out[] = '</div>';

        // 草稿 / 未公开单列表
        $out[] = '<div class="subcard"><h3>6.2 草稿 / 未公开记录（单列展示，不计入「已发布」）</h3>';
        if ($draftPubs === [] && (int) ($articles['draft_or_pending_count'] ?? 0) === 0) {
            $out[] = '<p class="hint">本周期内无待发布草稿或仅接收未公开的分发记录。</p>';
        } else {
            if ((int) ($articles['draft_or_pending_count'] ?? 0) > 0) {
                $sb = $articles['status_breakdown'] ?? [];
                $out[] = '<p class="hint">内容库本地未公开状态：草稿 '.$this->esc($sb['draft'] ?? 0).' 篇 · 编辑中 '.$this->esc($sb['editing'] ?? 0).' 篇 · 待审核 '.$this->esc($sb['pending'] ?? 0).' 篇 · 已审待发 '.$this->esc($sb['approved'] ?? 0).' 篇。</p>';
            }
            if ($draftPubs !== []) {
                $out[] = '<div class="table-wrap"><table><thead><tr><th>文章标题</th><th>渠道 / 平台</th><th>当前状态</th><th>未计入已发布原因</th></tr></thead><tbody>';
                foreach ($draftPubs as $d) {
                    $out[] = '<tr><td>'.$this->esc($d['article_title'] ?? '').'</td>'
                        .'<td>'.$this->esc($d['channel_or_platform'] ?? '').'</td>'
                        .'<td><span class="badge badge-muted">'.$this->esc($d['status'] ?? 'draft').'</span></td>'
                        .'<td>'.$this->esc($d['reason_label'] ?? '草稿/未公开').'</td></tr>';
                }
                $out[] = '</tbody></table></div>';
            }
        }
        $out[] = '</div>';

        // 技能执行与官网体检摘要
        if (! empty($skills['by_skill']) || ! empty($audits['items'])) {
            $out[] = '<div class="dual-grid">';
            $out[] = '<div class="subcard"><h3>6.3 已完成技能执行分布</h3>';
            if (empty($skills['by_skill'])) {
                $out[] = '<p class="hint">本期无已完成技能执行记录。</p>';
            } else {
                $out[] = '<ul>';
                foreach ($skills['by_skill'] as $row) {
                    $out[] = '<li><strong>'.$this->esc($row['skill_name'] ?? $row['skill_id'] ?? '').'</strong>：完成 '.$this->esc($row['count'] ?? 0).' 次</li>';
                }
                $out[] = '</ul>';
            }
            $out[] = '</div>';

            $out[] = '<div class="subcard"><h3>6.4 官网 GEO 技术体检快照</h3>';
            if (empty($audits['items'])) {
                $out[] = '<p class="hint">本期无官网技术体检记录。</p>';
            } else {
                $out[] = '<ul>';
                foreach (array_slice($audits['items'], 0, 10) as $a) {
                    $urlNode = $this->renderSafeLink($a['final_url'] ?: ($a['requested_url'] ?? null));
                    $out[] = '<li>快照 #'.$this->esc($a['id'] ?? '').' · '.$urlNode.' · 结论 <strong>'.$this->esc($a['verdict'] ?? '').'</strong>（HTTP '.$this->esc($a['http_status'] ?? '—').' · 搜索爬虫 '.$this->esc($a['search_bots_status'] ?? '—').'）</li>';
                }
                $out[] = '</ul>';
            }
            $out[] = '</div></div>';
        }

        return implode("\n", $out);
    }

    private function kpiCard(string $label, string $value, string $sub): string
    {
        return '<div class="kpi"><span class="kpi-label">'.$this->esc($label).'</span>'
            .'<strong class="kpi-val">'.$this->esc($value).'</strong>'
            .'<span class="kpi-sub">'.$this->esc($sub).'</span></div>';
    }

    private function renderSafeLink(?string $rawUrl, ?string $label = null): string
    {
        if ($rawUrl === null || trim($rawUrl) === '') {
            return '<span class="muted">未配置</span>';
        }

        $safe = ClientPeriodicReportService::sanitizeHttpUrl($rawUrl);
        if ($safe === null) {
            return '<span class="muted">[非 http(s) 链接已拦截]</span>';
        }

        $text = ($label !== null && trim($label) !== '') ? trim($label) : $safe;

        return '<a href="'.$this->esc($safe).'" target="_blank" rel="noopener noreferrer">'.$this->esc($text).'</a>';
    }

    private function formatRateText(mixed $rate, string $emptyText = '缺数 / 无样本'): string
    {
        if ($rate === null || $rate === '') {
            return $emptyText;
        }

        return number_format(((float) $rate) * 100, 1).'%';
    }

    private function formatRateHtml(mixed $rate, string $emptyText = '缺数 / 无样本'): string
    {
        if ($rate === null || $rate === '') {
            return '<span class="muted">'.$this->esc($emptyText).'</span>';
        }

        return '<strong>'.$this->esc(number_format(((float) $rate) * 100, 1).'%').'</strong>';
    }

    private function formatDeltaHtml(mixed $delta): string
    {
        if ($delta === null || $delta === '') {
            return '<span class="muted">无样本</span>';
        }

        $val = round(((float) $delta) * 100, 1);
        $prefix = $val > 0 ? '+' : '';
        $cls = $val > 0 ? 'delta-up' : ($val < 0 ? 'delta-down' : 'muted');

        return '<span class="'.$cls.'">'.$this->esc($prefix.number_format($val, 1).' pp').'</span>';
    }

    private function formatMultilineNote(?string $note, string $fallback = '未填写'): string
    {
        $trimmed = trim((string) ($note ?? ''));
        if ($trimmed === '') {
            return '<span class="muted">'.$this->esc($fallback).'</span>';
        }

        return nl2br($this->esc($trimmed), false);
    }

    private function esc(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private function inlineStyles(): string
    {
        return <<<'CSS'
:root {
  color-scheme: light;
}
* { box-sizing: border-box; }
body {
  margin: 0;
  background: #F8F8F7;
  color: #171A18;
  font: 14px/1.65 -apple-system, BlinkMacSystemFont, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
}
.page { max-width: 1120px; margin: 0 auto; padding: 28px 20px 48px; display: grid; gap: 18px; }
.hero, .card {
  background: #FFFFFF;
  border: 1px solid #DFE1DF;
  border-radius: 8px;
  padding: 20px 24px;
}
.eyebrow { font-size: 12px; font-weight: 600; color: #2D5F4C; margin-bottom: 6px; }
h1 { margin: 0 0 14px; font-size: 22px; line-height: 1.35; color: #171A18; }
h2 { margin: 0 0 10px; font-size: 16px; line-height: 1.45; color: #171A18; }
h3 { margin: 0 0 8px; font-size: 14px; line-height: 1.45; color: #171A18; }
h4 { margin: 6px 0; font-size: 14px; color: #171A18; }
p { margin: 6px 0; }
a { color: #2D5F4C; text-decoration: underline; word-break: break-all; }
code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12px;
  background: #EFEFED;
  padding: 1px 5px;
  border-radius: 4px;
}
.meta-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 10px 18px;
  padding-top: 12px;
  border-top: 1px solid #EAECEB;
}
.meta-k { display: block; font-size: 12px; color: #5E6560; }
.notice-box {
  background: #E7F0EC;
  border: 1px solid #BDD4CA;
  border-radius: 8px;
  padding: 16px 20px;
}
.notice-box ul { margin: 8px 0 0; padding-left: 20px; display: grid; gap: 4px; font-size: 13px; color: #171A18; }
.notice-inline {
  background: #F8F8F7;
  border: 1px solid #DFE1DF;
  border-left: 3px solid #2D5F4C;
  border-radius: 6px;
  padding: 10px 14px;
  margin-bottom: 12px;
  font-size: 13px;
}
.warn-box {
  background: #FBF4E4;
  border: 1px solid #E8D2A4;
  border-radius: 6px;
  padding: 12px 16px;
  color: #8C5811;
}
.empty-box {
  background: #F8F8F7;
  border: 1px dashed #B8BDB9;
  border-radius: 6px;
  padding: 12px 14px;
  color: #484E4A;
}
.section-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 10px; }
.kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px; margin: 10px 0; }
.kpi { background: #F8F8F7; border: 1px solid #EAECEB; border-radius: 6px; padding: 12px 14px; display: grid; gap: 4px; }
.kpi-label { font-size: 12px; color: #5E6560; }
.kpi-val { font-size: 20px; font-weight: 600; color: #171A18; font-variant-numeric: tabular-nums; }
.kpi-sub { font-size: 12px; color: #484E4A; }
.subcard { margin-top: 12px; padding: 14px; border: 1px solid #EAECEB; border-radius: 6px; background: #FFFFFF; }
.dual-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 12px; }
.table-wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: 13px; }
th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid #EAECEB; vertical-align: top; }
th { font-size: 12px; color: #5E6560; background: #F8F8F7; font-weight: 600; }
.badge { display: inline-block; font-size: 12px; padding: 2px 8px; border-radius: 999px; border: 1px solid transparent; }
.badge-ok { background: #E7F0EC; border-color: #BDD4CA; color: #214738; }
.badge-warn { background: #FBF4E4; border-color: #E8D2A4; color: #8C5811; }
.badge-muted { background: #EFEFED; border-color: #DFE1DF; color: #484E4A; }
.muted, .hint, .subtext { color: #5E6560; font-size: 12px; }
.delta-up { color: #214738; font-weight: 600; }
.delta-down { color: #B42318; font-weight: 600; }
.excerpt-list { display: grid; gap: 12px; }
.excerpt-item { border: 1px solid #EAECEB; border-radius: 6px; padding: 12px 14px; background: #F8F8F7; }
.excerpt-head { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
blockquote {
  margin: 8px 0;
  padding: 8px 12px;
  background: #FFFFFF;
  border-left: 3px solid #2D5F4C;
  color: #171A18;
}
.notes-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 12px; }
.note-block { border: 1px solid #EAECEB; border-radius: 6px; padding: 12px 14px; background: #F8F8F7; }
.foot { text-align: center; font-size: 12px; color: #5E6560; padding-top: 8px; }
@media print {
  body { background: #FFFFFF; }
  .page { max-width: none; padding: 0; }
  .hero, .card { break-inside: avoid; }
}
CSS;
    }
}
