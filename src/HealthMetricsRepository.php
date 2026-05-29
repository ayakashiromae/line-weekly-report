<?php
declare(strict_types=1);

namespace Lwr;

/**
 * health_metricsテーブルへのアクセスを担う。
 *
 * 同一user_alias × recorded_date のINSERTはUNIQUE制約 + INSERT OR REPLACE で更新挙動。
 * 「同じ日のデータを上書き保存」を前提にしている(深夜のオートメーション再送、過去日修正に対応)。
 */
final class HealthMetricsRepository
{
    public function __construct(
        private readonly \PDO $pdo,
    ) {}

    /**
     * 保存(同一user_alias × recorded_date は上書き更新)。
     *
     * @param string $userAlias    "shiromae" / "kake" 等
     * @param string $recordedDate "YYYY-MM-DD" 形式
     * @param array<string,mixed> $metrics 各種計測値の連想配列
     * @return bool true=成功
     */
    public function save(string $userAlias, string $recordedDate, array $metrics): bool
    {
        $sql = <<<'SQL'
INSERT INTO health_metrics (user_alias, recorded_date, metrics_json)
VALUES (:user_alias, :recorded_date, :metrics_json)
ON CONFLICT(user_alias, recorded_date) DO UPDATE SET
    metrics_json = excluded.metrics_json,
    created_at = CURRENT_TIMESTAMP
SQL;
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute([
            ':user_alias'    => $userAlias,
            ':recorded_date' => $recordedDate,
            ':metrics_json'  => json_encode($metrics, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * 件数(テスト用)
     */
    public function countAll(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM health_metrics')->fetchColumn();
    }

    /**
     * 特定ユーザーの最新N件
     */
    public function findRecentByUser(string $userAlias, int $limit = 7): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT recorded_date, metrics_json FROM health_metrics
             WHERE user_alias = :user_alias
             ORDER BY recorded_date DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':user_alias', $userAlias);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
