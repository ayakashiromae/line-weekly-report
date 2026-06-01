<?php
declare(strict_types=1);

namespace Lwr;

/**
 * iPhoneショートカットから送られる睡眠の生サンプルテキストを解析し、
 * 集計済みのヘルスケア指標(sleep_hours 等)に変換する。
 *
 * 背景:
 *   iOSショートカットのヘルスケア検索は日付の動的指定ができず(「過去1日」が限界)、
 *   かつ継続時間の表記が H:MM:SS / M:SS / SS で揺れる。
 *   そこでショートカット側では集計せず、睡眠サンプルを生のまま送り、
 *   サーバ(本クラス)で「対象日の選別 + 集計」を決定的に行う。
 *   (数値計算はサーバ側で行う、という本システムの方針に一致)
 *
 * 入力テキスト(sleep_raw)の1サンプル形式(ショートカットの辞書→JSON):
 *   {"duration":"14:30","stage":"コア","end":"2026/05/31 0:21","start":"2026/05/31 0:06"}
 *   これが複数連結されて届く(区切りは改行/無しいずれでも可、正規表現で各 {} を抽出)。
 *
 * 対象日の選別:
 *   recorded_date(=昨日)の睡眠とみなすのは「recorded_date の 12:00 以降に start するサンプル」。
 *   どれだけ早く就寝しても正午より前には寝ない、という前提で前夜の主睡眠を切り出す。
 *   (参考: zenn.dev/nylon66 の手法を本システムの recorded_date 設計に合わせて調整)
 *
 * 出力 metrics(分は小数1桁、時間は小数2桁):
 *   sleep_hours      総睡眠時間(深い+コア+レム、覚醒除く)を時間で
 *   sleep_deep_min   深い睡眠(分)
 *   sleep_rem_min    レム睡眠(分)
 *   sleep_core_min   コア睡眠(分)
 *   sleep_awake_min  覚醒(分)
 *   sleep_awake_count 中断回数(覚醒サンプルの出現数)
 */
final class SleepAnalyzer
{
    /** ステージ日本語 → metricsキーの分項目 */
    private const STAGE_MAP = [
        '深い' => 'sleep_deep_min',
        'コア' => 'sleep_core_min',
        'レム' => 'sleep_rem_min',
        '覚醒' => 'sleep_awake_min',
    ];

    /** 総睡眠時間に含めるステージ(覚醒は除く) */
    private const ASLEEP_STAGES = ['深い', 'コア', 'レム'];

    public function __construct(
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * 睡眠生テキストを解析して集計済みmetricsを返す。
     *
     * @param string $rawText      sleep_raw(連結されたJSONサンプル)
     * @param string $recordedDate "YYYY-MM-DD"(昨日)
     * @return array<string,float|int> 集計済み睡眠metrics。サンプルが無ければ空配列。
     */
    public function analyze(string $rawText, string $recordedDate): array
    {
        $samples = $this->parseSamples($rawText);
        if (empty($samples)) {
            $this->logger?->warning('SleepAnalyzer: no samples parsed');
            return [];
        }

        $target = $this->filterTargetNight($samples, $recordedDate);
        if (empty($target)) {
            $this->logger?->warning('SleepAnalyzer: no samples in target window', [
                'recorded_date' => $recordedDate,
                'parsed_count'  => count($samples),
            ]);
            return [];
        }

        // ステージ別に秒を合計
        $secByStage = [
            '深い' => 0.0,
            'コア' => 0.0,
            'レム' => 0.0,
            '覚醒' => 0.0,
        ];
        $awakeCount = 0;

        foreach ($target as $s) {
            $stage = $s['stage'];
            if (!isset($secByStage[$stage])) {
                continue; // 未知ステージ(Asleep等の旧形式)は無視
            }
            $secByStage[$stage] += $s['duration_sec'];
            if ($stage === '覚醒') {
                $awakeCount++;
            }
        }

        // 分換算
        $metrics = [
            'sleep_deep_min'  => round($secByStage['深い'] / 60, 1),
            'sleep_core_min'  => round($secByStage['コア'] / 60, 1),
            'sleep_rem_min'   => round($secByStage['レム'] / 60, 1),
            'sleep_awake_min' => round($secByStage['覚醒'] / 60, 1),
        ];

        // 総睡眠時間(覚醒除く)を時間で
        $asleepSec = 0.0;
        foreach (self::ASLEEP_STAGES as $st) {
            $asleepSec += $secByStage[$st];
        }
        $metrics['sleep_hours'] = round($asleepSec / 3600, 2);

        // 中断回数
        $metrics['sleep_awake_count'] = $awakeCount;

        return $metrics;
    }

    /**
     * 生テキストから各 {...} を抽出して JSON デコード。
     * 連結方式(改行/無し)に依存しないよう、波括弧ブロックを正規表現で拾う。
     *
     * @return array<int,array{stage:string,start:string,end:string,duration_sec:float}>
     */
    private function parseSamples(string $rawText): array
    {
        // {} のネストは無い前提(睡眠サンプルはフラット)
        preg_match_all('/\{[^{}]*\}/', $rawText, $matches);

        $samples = [];
        foreach ($matches[0] as $json) {
            $obj = json_decode($json, true);
            if (!is_array($obj)) {
                continue;
            }
            $stage    = $obj['stage']    ?? null;
            $start    = $obj['start']    ?? null;
            $end      = $obj['end']      ?? null;
            $duration = $obj['duration'] ?? null;

            if (!is_string($stage) || !is_string($start) || !is_string($duration)) {
                continue;
            }

            $sec = $this->parseDurationToSeconds($duration);
            if ($sec === null) {
                continue;
            }

            $samples[] = [
                'stage'        => $stage,
                'start'        => $start,
                'end'          => is_string($end) ? $end : '',
                'duration_sec' => $sec,
            ];
        }
        return $samples;
    }

    /**
     * duration 文字列を秒に変換。3形式対応:
     *   "H:MM:SS" → 時*3600 + 分*60 + 秒
     *   "M:SS"    → 分*60 + 秒
     *   "SS"      → 秒(小数可)
     * パースできなければ null。
     */
    public function parseDurationToSeconds(string $duration): ?float
    {
        $duration = trim($duration);
        if ($duration === '') {
            return null;
        }

        $parts = explode(':', $duration);
        // 各パートが数値(小数含む)であることを確認
        foreach ($parts as $p) {
            if (!is_numeric($p)) {
                return null;
            }
        }

        return match (count($parts)) {
            3 => (float)$parts[0] * 3600 + (float)$parts[1] * 60 + (float)$parts[2],
            2 => (float)$parts[0] * 60 + (float)$parts[1],
            1 => (float)$parts[0],
            default => null,
        };
    }

    /**
     * 対象夜(recorded_date の 12:00 以降に start するサンプル)だけ抽出。
     *
     * start は "2026/05/31 0:06" 形式(スラッシュ区切り、時刻あり)。
     *
     * @param array<int,array{stage:string,start:string,end:string,duration_sec:float}> $samples
     * @return array<int,array{stage:string,start:string,end:string,duration_sec:float}>
     */
    private function filterTargetNight(array $samples, string $recordedDate): array
    {
        $jst = new \DateTimeZone('Asia/Tokyo');
        // 対象窓の開始 = recorded_date の 12:00:00
        try {
            $windowStart = new \DateTimeImmutable($recordedDate . ' 12:00:00', $jst);
        } catch (\Throwable $e) {
            $this->logger?->warning('SleepAnalyzer: invalid recorded_date', ['recorded_date' => $recordedDate]);
            return $samples; // 日付不正時は選別せず全件返す(安全側)
        }
        // 窓の終了 = 翌日(=今日)の 12:00:00(主睡眠は翌朝までに終わる前提)
        $windowEnd = $windowStart->modify('+1 day');

        $result = [];
        foreach ($samples as $s) {
            $startDt = $this->parseShortcutDate($s['start'], $jst);
            if ($startDt === null) {
                continue;
            }
            if ($startDt >= $windowStart && $startDt < $windowEnd) {
                $result[] = $s;
            }
        }
        return $result;
    }

    /**
     * ショートカットの日付文字列をパース。
     * 主形式: "2026/05/31 0:06"(スラッシュ、時刻あり)。
     * 念のため "2026-05-31 0:06" も許容。
     */
    private function parseShortcutDate(string $value, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        // スラッシュをハイフンに正規化してパース
        $normalized = str_replace('/', '-', $value);
        foreach (['Y-n-j G:i', 'Y-n-j H:i', 'Y-m-d H:i', 'Y-m-d G:i'] as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat($fmt, $normalized, $tz);
            if ($dt !== false) {
                return $dt;
            }
        }
        // フォールバック: strtotime
        $ts = strtotime($normalized);
        return $ts !== false ? (new \DateTimeImmutable('@' . $ts))->setTimezone($tz) : null;
    }
}
