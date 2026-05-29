<?php
declare(strict_types=1);

namespace Lwr;

/**
 * health_metrics テーブルから、指定週のヘルスケアデータを集計する。
 *
 * 重要な設計方針(Phase 5 たたき台 v3 準拠):
 * - 数値計算は「サーバ側」で行い、Claudeには集計済みの値を渡す。
 *   LLMに数値計算させると誤差・誤りが出るため。
 * - 出力は weekly_avg(週間平均) / last_week_compare(先週比) / daily(日別生データ)の3層。
 *
 * metrics_json はフラットな連想配列(例: {"steps":1503,"sleep_hours":7.5,"hrv":42,...})。
 * どのキーが入るかはiOSショートカット側の送信内容次第なので、
 * 存在するキーだけを動的に集計する(欠損に強い設計)。
 */
final class HealthMetricsAggregator
{
    public function __construct(
        private readonly \PDO $pdo,
    ) {}

    /**
     * 指定ユーザー・指定週のヘルスケアデータを集計する。
     *
     * @param string $userAlias  "shiromae" / "kake" 等
     * @param string $weekStart  週の開始日 "YYYY-MM-DD"(月曜想定)
     * @param string $weekEnd    週の終了日 "YYYY-MM-DD"(日曜想定)
     * @return array{
     *   weekly_avg: array<string,float>,
     *   last_week_compare: array<string,array{this:float,last:float,diff:float}>,
     *   daily: array<int,array<string,mixed>>,
     *   days_with_data: int
     * }
     */
    public function aggregate(string $userAlias, string $weekStart, string $weekEnd): array
    {
        $thisWeek = $this->fetchRange($userAlias, $weekStart, $weekEnd);

        // 先週の範囲を計算(weekStartの7日前 〜 weekEndの7日前)
        $lastWeekStart = $this->shiftDate($weekStart, -7);
        $lastWeekEnd   = $this->shiftDate($weekEnd, -7);
        $lastWeek = $this->fetchRange($userAlias, $lastWeekStart, $lastWeekEnd);

        $weeklyAvg = $this->computeAverages($thisWeek);
        $lastWeekAvg = $this->computeAverages($lastWeek);
        $compare = $this->computeComparison($weeklyAvg, $lastWeekAvg);

        return [
            'weekly_avg'        => $weeklyAvg,
            'last_week_compare' => $compare,
            'daily'             => $this->buildDaily($thisWeek),
            'days_with_data'    => count($thisWeek),
        ];
    }

    /**
     * 指定範囲の日別データを取得。
     *
     * @return array<int,array{recorded_date:string, metrics:array<string,mixed>}>
     */
    private function fetchRange(string $userAlias, string $start, string $end): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT recorded_date, metrics_json FROM health_metrics
             WHERE user_alias = :alias AND recorded_date BETWEEN :start AND :end
             ORDER BY recorded_date ASC'
        );
        $stmt->execute([':alias' => $userAlias, ':start' => $start, ':end' => $end]);
        $rows = $stmt->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $metrics = json_decode($row['metrics_json'], true);
            if (!is_array($metrics)) {
                continue;
            }
            $result[] = [
                'recorded_date' => $row['recorded_date'],
                'metrics'       => $metrics,
            ];
        }
        return $result;
    }

    /**
     * 各数値メトリクスの平均を計算。
     * 存在する数値キーだけを対象にする(欠損日は分母から除外)。
     *
     * @param array<int,array{recorded_date:string, metrics:array<string,mixed>}> $days
     * @return array<string,float> メトリクス名 => 平均値(小数1桁丸め)
     */
    private function computeAverages(array $days): array
    {
        $sums = [];
        $counts = [];

        foreach ($days as $day) {
            foreach ($day['metrics'] as $key => $value) {
                if (!is_int($value) && !is_float($value)) {
                    continue; // 数値以外は平均対象外
                }
                $sums[$key] = ($sums[$key] ?? 0) + $value;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        $avg = [];
        foreach ($sums as $key => $sum) {
            $avg[$key] = round($sum / $counts[$key], 1);
        }
        return $avg;
    }

    /**
     * 今週平均と先週平均を比較。
     * 両方に存在するキーだけ比較対象にする。
     *
     * @param array<string,float> $thisAvg
     * @param array<string,float> $lastAvg
     * @return array<string,array{this:float,last:float,diff:float}>
     */
    private function computeComparison(array $thisAvg, array $lastAvg): array
    {
        $compare = [];
        foreach ($thisAvg as $key => $thisVal) {
            if (!isset($lastAvg[$key])) {
                continue;
            }
            $compare[$key] = [
                'this' => $thisVal,
                'last' => $lastAvg[$key],
                'diff' => round($thisVal - $lastAvg[$key], 1),
            ];
        }
        return $compare;
    }

    /**
     * 日別生データを整形(recorded_date を各行に展開)。
     *
     * @param array<int,array{recorded_date:string, metrics:array<string,mixed>}> $days
     * @return array<int,array<string,mixed>>
     */
    private function buildDaily(array $days): array
    {
        $daily = [];
        foreach ($days as $day) {
            $daily[] = array_merge(
                ['date' => $day['recorded_date']],
                $day['metrics'],
            );
        }
        return $daily;
    }

    /**
     * "YYYY-MM-DD" を $days 日ずらす。
     */
    private function shiftDate(string $date, int $days): string
    {
        $dt = new \DateTimeImmutable($date);
        return $dt->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }
}
