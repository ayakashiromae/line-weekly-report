<?php
declare(strict_types=1);

namespace Lwr;

/**
 * chat_logs テーブルから、指定グループ・指定週のメッセージを抽出する。
 *
 * users テーブルで user_id → alias / display_name を解決し、
 * Claude API に渡しやすい形(発言者名 + 本文 + 時刻)に整形する。
 *
 * line_timestamp はミリ秒なので、JST日付・時刻への変換もここで行う。
 */
final class ChatLogAggregator
{
    public function __construct(
        private readonly \PDO $pdo,
    ) {}

    /**
     * 指定グループ・指定週のメッセージを取得。
     *
     * week_start / week_end は YYYY-MM-DD(JST基準)。
     * 内部で JST の 00:00:00 〜 23:59:59 をミリ秒エポックに変換して絞り込む。
     *
     * @param string $groupId
     * @param string $weekStart "YYYY-MM-DD"
     * @param string $weekEnd   "YYYY-MM-DD"
     * @return array<int,array{
     *   alias:string,
     *   display_name:string,
     *   text:string,
     *   jst_datetime:string,
     *   jst_date:string,
     *   line_timestamp:int
     * }>
     */
    public function aggregate(string $groupId, string $weekStart, string $weekEnd): array
    {
        $jst = new \DateTimeZone('Asia/Tokyo');
        $startMs = (new \DateTimeImmutable($weekStart . ' 00:00:00', $jst))->getTimestamp() * 1000;
        $endMs   = (new \DateTimeImmutable($weekEnd . ' 23:59:59', $jst))->getTimestamp() * 1000 + 999;

        $sql = <<<'SQL'
SELECT
    c.message_text,
    c.line_timestamp,
    c.user_id,
    COALESCE(u.alias, '') AS alias,
    COALESCE(u.display_name, c.user_id) AS display_name
FROM chat_logs c
LEFT JOIN users u ON u.user_id = c.user_id
WHERE c.group_id = :gid
  AND c.line_timestamp BETWEEN :start_ms AND :end_ms
ORDER BY c.line_timestamp ASC
SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':gid', $groupId);
        $stmt->bindValue(':start_ms', $startMs, \PDO::PARAM_INT);
        $stmt->bindValue(':end_ms', $endMs, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $ts = (int)$row['line_timestamp'];
            $dt = (new \DateTimeImmutable('@' . intdiv($ts, 1000)))->setTimezone($jst);
            $alias = $row['alias'] !== '' ? $row['alias'] : $row['display_name'];

            $result[] = [
                'alias'          => $alias,
                'display_name'   => $row['display_name'],
                'text'           => $row['message_text'],
                'jst_datetime'   => $dt->format('Y-m-d H:i'),
                'jst_date'       => $dt->format('Y-m-d'),
                'line_timestamp' => $ts,
            ];
        }
        return $result;
    }

    /**
     * Claude API のプロンプトに埋め込みやすい、1行1発言のテキスト形式に整形。
     *
     * 例:
     *   2026-05-22 18:47 [しろまえ] このパスタ食べたい https://...
     *   2026-05-23 09:12 [かけ] ここ行きたくない?
     *
     * @param array<int,array{alias:string,text:string,jst_datetime:string}> $messages
     */
    public function formatForPrompt(array $messages): string
    {
        $lines = [];
        foreach ($messages as $m) {
            $lines[] = "{$m['jst_datetime']} [{$m['alias']}] {$m['text']}";
        }
        return implode("\n", $lines);
    }
}
