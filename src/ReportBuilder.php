<?php
declare(strict_types=1);

namespace Lwr;

/**
 * Claude API の JSON 中間出力 + サーバ側集計済みヘルスケアデータから、
 * 最終的な Markdown 成果物を組み立てる。
 *
 * 生成物は2種類:
 *  1. 週次レポート本文(プライベート/週次レポート/ に保存)
 *     - サマリ + 体調レポート(主観 + 所見 + ヘルスケアDataviewコールアウトはここではDIY)
 *  2. データノートへの追記行(プライベート/リストデータ/ の各ノートに append)
 *     - - [ ] (item:: ...) (category:: food|place|want) (url:: ...) (added_by:: ...) (added_date:: YYYY-MM-DD)
 *
 * 重要(仕様書 v0.3 / Phase5 v3 準拠):
 *  - ヘルスケア数値はサーバ集計済みの値をそのまま埋める(Claudeに計算させない)
 *  - added_date は必ず YYYY-MM-DD(Dataview の date() が解釈できる形式)
 *  - X 規約遵守: ツイート原文は載せず、Claude要約後の文章のみ
 */
final class ReportBuilder
{
    /**
     * metricsキー → [日本語表示名, 単位] のマップ。
     * ここに無いキーはキー名そのまま・単位なしで表示される(将来の指標追加に強い)。
     */
    private const METRIC_LABELS = [
        'sleep_hours'        => ['総睡眠時間', '時間'],
        'sleep_deep_min'     => ['深い睡眠', '分'],
        'sleep_rem_min'      => ['レム睡眠', '分'],
        'sleep_core_min'     => ['コア睡眠', '分'],
        'sleep_awake_min'    => ['夜間覚醒', '分'],
        'steps'              => ['歩数', '歩'],
        'resting_hr'         => ['安静時心拍数', 'bpm'],
        'hrv'                => ['心拍変動', 'ms'],
        'weight_kg'          => ['体重', 'kg'],
        'body_fat_pct'       => ['体脂肪率', '%'],
        'active_energy_kcal' => ['アクティブエネルギー', 'kcal'],
    ];

    /**
     * metricsキーを「日本語名(単位付き)」に整形する。
     * マップに無いキーはそのまま返す。
     */
    private function metricLabel(string $key): string
    {
        return self::METRIC_LABELS[$key][0] ?? $key;
    }

    /**
     * metricsキーの単位を返す。無ければ空文字。
     */
    private function metricUnit(string $key): string
    {
        return self::METRIC_LABELS[$key][1] ?? '';
    }

    /**
     * LINE簡略レポート(グループ送信用)を組み立てる。
     *
     * 体調要約(メンバーごと1行)+ 今週追加リスト(カテゴリごと件数)。
     *
     * @param array $reportJson Claudeが返したJSON
     * @return string LINE送信用テキスト
     */
    public function buildLineSummary(array $reportJson): string
    {
        $weekStart = $this->shortDate($reportJson['week_start'] ?? '');
        $weekEnd   = $this->shortDate($reportJson['week_end'] ?? '');

        $lines = [];
        $lines[] = "📊 週次レポート({$weekStart}〜{$weekEnd})";
        $lines[] = '';

        // 一週間サマリ
        $summary = trim($reportJson['summary'] ?? '');
        if ($summary !== '') {
            $lines[] = $summary;
            $lines[] = '';
        }

        // 体調(メンバーごと1行サマリ)
        $lines[] = '【体調】';
        foreach (($reportJson['members'] ?? []) as $member) {
            $name = $member['display_name'] ?? $member['alias'] ?? '';
            $oneLine = $member['line_summary'] ?? $this->firstSentence($member['observation'] ?? '');
            $lines[] = "{$name}: {$oneLine}";
        }
        $lines[] = '';

        // 今週追加リスト(件数 + 先頭1件)
        $lines[] = '【今週追加】';
        $lines[] = $this->categoryLine('🍜食べたい', $reportJson['food_list'] ?? []);
        $lines[] = $this->categoryLine('🗺️行きたい', $reportJson['place_list'] ?? []);
        $lines[] = $this->categoryLine('🛍️ほしい', $reportJson['want_list'] ?? []);
        $lines[] = '';
        $lines[] = '詳細はObsidianで';

        return implode("\n", $lines);
    }

    /**
     * カテゴリ1行: "🍜食べたい: トリュフパスタ 他2件" / "🍜食べたい: (なし)"
     *
     * @param array<int,array> $items
     */
    private function categoryLine(string $label, array $items): string
    {
        $count = count($items);
        if ($count === 0) {
            return "{$label}: (なし)";
        }
        $first = $items[0]['name'] ?? '';
        if ($count === 1) {
            return "{$label}: {$first}";
        }
        $rest = $count - 1;
        return "{$label}: {$first} 他{$rest}件";
    }

    /**
     * "2026-05-18" → "5/18"
     */
    private function shortDate(string $date): string
    {
        $ts = strtotime($date);
        return $ts !== false ? date('n/j', $ts) : $date;
    }

    /**
     * 文章の最初の1文(。で区切る)を返す。長すぎる場合は短縮。
     */
    private function firstSentence(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '記録なし';
        }
        $parts = preg_split('/(?<=。)/u', $text, 2);
        $first = $parts[0] ?? $text;
        // 句点を除いて、長ければ短縮
        $first = rtrim($first, '。');
        if (mb_strlen($first) > 40) {
            $first = mb_substr($first, 0, 40) . '…';
        }
        return $first;
    }

    /**
     * 週次レポート本文(Markdown)を組み立てる。
     *
     * @param array  $reportJson Claudeが返したJSON(summary, members[] を含む)
     * @param array<string, array> $healthByAlias alias => HealthMetricsAggregator::aggregate() の結果
     * @return string Markdown
     */
    public function buildWeeklyReport(array $reportJson, array $healthByAlias): string
    {
        $weekStart = $reportJson['week_start'] ?? '';
        $weekEnd   = $reportJson['week_end'] ?? '';
        $summary   = $reportJson['summary'] ?? '(サマリなし)';

        $out = [];
        $out[] = "# 週次レポート {$weekStart} 〜 {$weekEnd}";
        $out[] = '';
        $out[] = '## 一週間サマリ';
        $out[] = '';
        $out[] = $summary;
        $out[] = '';
        $out[] = '## 体調レポート';
        $out[] = '';

        foreach (($reportJson['members'] ?? []) as $member) {
            $out[] = $this->buildMemberSection($member, $healthByAlias);
        }

        // その他特記事項
        $notes = $reportJson['notes'] ?? [];
        if (!empty($notes)) {
            $out[] = '## その他特記事項';
            $out[] = '';
            foreach ($notes as $note) {
                $out[] = "- {$note}";
            }
            $out[] = '';
        }

        return implode("\n", $out);
    }

    /**
     * メンバー1人分の体調セクション(散文 + ヘルスケアコールアウト)。
     */
    private function buildMemberSection(array $member, array $healthByAlias): string
    {
        $alias       = $member['alias'] ?? '';
        $displayName = $member['display_name'] ?? $alias;
        $subjective  = $member['subjective'] ?? '';
        $observation = $member['observation'] ?? '';

        $lines = [];
        $lines[] = "### {$displayName}";
        $lines[] = '';
        $lines[] = '**主観的所見(LINE上の発言より)**:';
        $lines[] = $subjective;
        $lines[] = '';
        $lines[] = '**所見**:';
        $lines[] = $observation;
        $lines[] = '';

        // ヘルスケアコールアウト(サーバ集計済みデータから)
        $health = $healthByAlias[$alias] ?? null;
        if ($health !== null) {
            $lines[] = $this->buildHealthCallout($displayName, $alias, $health);
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * ヘルスケアコールアウト(Dataview記法、折り畳み)。
     */
    private function buildHealthCallout(string $displayName, string $alias, array $health): string
    {
        $weeklyAvg = $health['weekly_avg'] ?? [];
        $compare   = $health['last_week_compare'] ?? [];
        $daily     = $health['daily'] ?? [];

        $l = [];
        $l[] = "> [!note]- {$displayName} ヘルスケアデータ";
        $l[] = "> **週間平均** (alias:: {$alias})";
        foreach ($weeklyAvg as $key => $val) {
            $label = $this->metricLabel($key);
            $unit  = $this->metricUnit($key);
            $l[] = "> - {$label}: {$val}{$unit} ({$key}_avg:: {$val})";
        }

        if (!empty($compare)) {
            $l[] = '>';
            $l[] = '> **先週比**';
            foreach ($compare as $key => $c) {
                $label = $this->metricLabel($key);
                $unit  = $this->metricUnit($key);
                $sign = $c['diff'] >= 0 ? '+' : '';
                $l[] = "> - {$label}: {$c['last']}{$unit} → {$c['this']}{$unit} ({$sign}{$c['diff']})";
            }
        }

        if (!empty($daily)) {
            $l[] = '>';
            $l[] = '> **日別生データ**';
            foreach ($daily as $day) {
                $fields = [];
                foreach ($day as $k => $v) {
                    $fields[] = "({$k}:: {$v})";
                }
                $l[] = '> - ' . implode(' ', $fields);
            }
        }

        return implode("\n", $l);
    }

    /**
     * データノートへの追記行を、カテゴリ別に組み立てる。
     *
     * 入力は Claude が分類した food_list / place_list / want_list。
     * 各項目: {name, url(任意), added_by, date}
     *
     * @param array $reportJson food_list / place_list / want_list を含むJSON
     * @return array{food: string[], place: string[], want: string[]}
     *         各カテゴリの「- [ ] (item:: ...) ...」行の配列
     */
    public function buildDataNoteLines(array $reportJson): array
    {
        return [
            'food'  => $this->buildCategoryLines($reportJson['food_list'] ?? [], 'food'),
            'place' => $this->buildCategoryLines($reportJson['place_list'] ?? [], 'place'),
            'want'  => $this->buildCategoryLines($reportJson['want_list'] ?? [], 'want'),
        ];
    }

    /**
     * @param array<int,array> $items
     * @param string $category
     * @return string[]
     */
    private function buildCategoryLines(array $items, string $category): array
    {
        $lines = [];
        foreach ($items as $item) {
            $name    = $this->sanitizeInline($item['name'] ?? '');
            $addedBy = $this->sanitizeInline($item['added_by'] ?? '');
            $date    = $this->normalizeDate($item['date'] ?? '');
            $url     = $item['url'] ?? '';

            if ($name === '') {
                continue;
            }

            $parts = [];
            $parts[] = "(item:: {$name})";
            $parts[] = "(category:: {$category})";
            if ($url !== '') {
                $parts[] = "(url:: {$url})";
            }
            $parts[] = "(added_by:: {$addedBy})";
            $parts[] = "(added_date:: {$date})";

            $lines[] = '- [ ] ' . implode(' ', $parts);
        }
        return $lines;
    }

    /**
     * インラインフィールド値に使えない文字を除去/置換。
     * Dataview のインラインフィールドは括弧 ) で閉じるため、値に ) があると壊れる。
     */
    private function sanitizeInline(string $value): string
    {
        // 括弧類を全角に置換(Dataviewのフィールド境界を壊さないため)
        $value = str_replace([')', '('], ['）', '（'], $value);
        // 改行を除去
        $value = str_replace(["\r", "\n"], ' ', $value);
        return trim($value);
    }

    /**
     * 日付を YYYY-MM-DD に正規化。パースできなければ今日の日付。
     */
    private function normalizeDate(string $date): string
    {
        $date = trim($date);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $date;
        }
        // YYYY/MM/DD 等を吸収
        $ts = strtotime($date);
        if ($ts !== false) {
            return date('Y-m-d', $ts);
        }
        return date('Y-m-d');
    }
}
