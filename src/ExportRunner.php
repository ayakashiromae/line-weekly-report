<?php
declare(strict_types=1);

namespace Lwr;

/**
 * 週次レポート生成の全体オーケストレーション。
 *
 * フロー:
 *  1. chat_logs と health_metrics から週次データを集計(サーバ側計算)
 *  2. メッセージ内のURLを展開(X API / YouTube API)
 *  3. Claude API にプロンプトを投げてレポートJSON生成
 *  4. JSONをMarkdownに整形して週次レポートファイル出力
 *  5. food/place/want をデータノートに追記
 *  6. weekly_reports に保存(report_json含む)
 *  7. 失敗時は NotificationService で通知
 *
 * X規約遵守: ツイート原文は展開後Claudeに渡すのみ。保存はClaude要約後の文章だけ。
 */
final class ExportRunner
{
    public function __construct(
        private readonly ChatLogAggregator $chatAgg,
        private readonly HealthMetricsAggregator $healthAgg,
        private readonly UrlExtractor $urlExtractor,
        private readonly XApiClient $xClient,
        private readonly YouTubeApiClient $ytClient,
        private readonly ClaudeApiClient $claude,
        private readonly ReportBuilder $builder,
        private readonly ReportRepository $repo,
        private readonly NotificationService $notifier,
        private readonly LineMessenger $messenger,
        private readonly Logger $logger,
        /** @var string[] このグループに属するメンバーのalias一覧(ヘルスケア集計対象) */
        private readonly array $memberAliases,
        private readonly string $systemPrompt,
        private readonly string $userPromptTemplate,
    ) {}

    /**
     * 週次レポートを生成する。
     *
     * @param string $groupId
     * @param string $weekStart "YYYY-MM-DD"
     * @param string $weekEnd   "YYYY-MM-DD"
     * @return array{ok: bool, report_path?: string, error?: string}
     */
    public function run(string $groupId, string $weekStart, string $weekEnd): array
    {
        $this->logger->info('Export start', ['group' => $groupId, 'week' => "{$weekStart}〜{$weekEnd}"]);

        try {
            // 1. 集計
            $messages = $this->chatAgg->aggregate($groupId, $weekStart, $weekEnd);
            $chatText = $this->chatAgg->formatForPrompt($messages);

            $healthByAlias = [];
            foreach ($this->memberAliases as $alias) {
                $healthByAlias[$alias] = $this->healthAgg->aggregate($alias, $weekStart, $weekEnd);
            }

            // 2. URL展開(規約遵守: 取得した本文はClaudeに渡すのみ、原文保存しない)
            $expandedUrls = $this->expandUrls($messages);

            // 3. 先週分の取得(比較用)
            $lastWeek = $this->repo->findLastWeekJson($groupId, $weekStart);

            // 4. プロンプト組み立て
            $userPrompt = $this->buildUserPrompt(
                $weekStart, $weekEnd, $chatText, $healthByAlias, $expandedUrls, $lastWeek
            );

            // 5. Claude生成(JSON)
            $result = $this->claude->completeJson($this->systemPrompt, $userPrompt);
            if (!$result['ok']) {
                // リトライ1回(temperature下げ)
                $this->logger->warning('Claude first attempt failed, retrying', ['error' => $result['error']]);
                $result = $this->claude->completeJson($this->systemPrompt, $userPrompt, 4096, 0.2);
            }
            if (!$result['ok']) {
                $this->notifier->notifyError('Claude APIエラー: ' . ($result['error'] ?? 'unknown'));
                return ['ok' => false, 'error' => $result['error'] ?? 'claude failed'];
            }

            $reportJson = $result['json'];

            // 6. Markdown整形 + ファイル出力
            $markdown = $this->builder->buildWeeklyReport($reportJson, $healthByAlias);
            $reportPath = $this->repo->writeWeeklyReportFile($weekStart, $markdown);

            // 7. データノート追記
            $dataLines = $this->builder->buildDataNoteLines($reportJson);
            $appended = $this->repo->appendToDataNotes($dataLines);

            // 8. weekly_reports保存
            $summary = $reportJson['summary'] ?? '';
            $this->repo->save($groupId, $weekStart, $weekEnd, $reportPath, $summary, $reportJson);

            // 9. LINE簡略レポートを元グループへ送信
            $lineSummary = $this->builder->buildLineSummary($reportJson);
            $pushed = $this->messenger->pushText($groupId, $lineSummary);
            if (!$pushed) {
                // 送信失敗してもレポート生成自体は成功扱い(ログのみ)
                $this->logger->warning('LINE summary push failed (report itself OK)');
            }

            $this->logger->info('Export done', [
                'report_path' => $reportPath,
                'appended'    => $appended,
                'line_pushed' => $pushed,
                'usage'       => $result['usage'] ?? [],
            ]);

            return ['ok' => true, 'report_path' => $reportPath];

        } catch (\Throwable $e) {
            $this->logger->error('Export exception', ['msg' => $e->getMessage()]);
            $this->notifier->notifyError('レポート生成中に例外: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * メッセージ内のURLを展開し、Claudeに渡すコンテキスト文字列を作る。
     * X規約遵守: 本文はここでメモリ上に保持するのみ、永続化しない。
     *
     * @param array<int,array{text:string}> $messages
     * @return string 展開結果(URLごとの取得内容)
     */
    private function expandUrls(array $messages): string
    {
        $expanded = [];
        foreach ($messages as $m) {
            $ids = $this->urlExtractor->extract($m['text']);

            foreach ($ids['tweets'] as $tweetId) {
                $r = $this->xClient->fetchTweet($tweetId);
                if ($r['ok']) {
                    $expanded[] = "[ツイート @{$r['author_username']}] {$r['text']}";
                }
            }
            foreach ($ids['youtube'] as $videoId) {
                $r = $this->ytClient->fetchVideo($videoId);
                if ($r['ok']) {
                    $expanded[] = "[YouTube動画] {$r['title']}(by {$r['channel_title']})";
                }
            }
        }
        return implode("\n", $expanded);
    }

    /**
     * ユーザープロンプトのテンプレートに値を埋め込む。
     */
    private function buildUserPrompt(
        string $weekStart,
        string $weekEnd,
        string $chatText,
        array $healthByAlias,
        string $expandedUrls,
        ?array $lastWeek,
    ): string {
        $healthText = '';
        foreach ($healthByAlias as $alias => $h) {
            $healthText .= "\n[{$alias}]\n";
            $healthText .= "週間平均: " . json_encode($h['weekly_avg'], JSON_UNESCAPED_UNICODE) . "\n";
            $healthText .= "先週比: " . json_encode($h['last_week_compare'], JSON_UNESCAPED_UNICODE) . "\n";
            $healthText .= "データ日数: {$h['days_with_data']}\n";
        }

        $lastWeekText = $lastWeek !== null
            ? ('先週サマリ: ' . ($lastWeek['summary'] ?? ''))
            : '(初回のため先週データなし)';

        $replacements = [
            '{{WEEK_START}}'        => $weekStart,
            '{{WEEK_END}}'          => $weekEnd,
            '{{CHAT_LOGS}}'         => $chatText !== '' ? $chatText : '(今週のメッセージなし)',
            '{{HEALTH_DATA}}'       => $healthText !== '' ? $healthText : '(ヘルスケアデータなし)',
            '{{EXPANDED_URLS}}'     => $expandedUrls !== '' ? $expandedUrls : '(展開対象URLなし)',
            '{{LAST_WEEK_SUMMARY}}' => $lastWeekText,
        ];

        return strtr($this->userPromptTemplate, $replacements);
    }
}
