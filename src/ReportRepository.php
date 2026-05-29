<?php
declare(strict_types=1);

namespace Lwr;

/**
 * weekly_reports テーブルの CRUD と、
 * Obsidian 向けファイル出力(週次レポート本文 + データノート追記)を担う。
 *
 * - weekly_reports: レポート履歴 + report_json(先週比較用)
 * - 週次レポート本文: {vaultReportDir}/{week_start}_週次レポート.md に書き出し
 * - データノート追記: {vaultDataDir}/{食べたい|行きたい|ほしい}データ.md の
 *   「## 項目リスト」見出し直後に追記
 */
final class ReportRepository
{
    /** カテゴリ → データノートのファイル名 */
    private const DATA_NOTE_FILES = [
        'food'  => '食べたいデータ.md',
        'place' => '行きたいデータ.md',
        'want'  => 'ほしいデータ.md',
    ];

    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $vaultReportDir, // 週次レポート本文の出力先
        private readonly string $vaultDataDir,   // データノートのディレクトリ
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * 先週のレポートJSONを取得(先週比較用)。無ければ null。
     */
    public function findLastWeekJson(string $groupId, string $thisWeekStart): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT report_json FROM weekly_reports
             WHERE group_id = :gid AND week_start < :ws
             ORDER BY week_start DESC LIMIT 1'
        );
        $stmt->execute([':gid' => $groupId, ':ws' => $thisWeekStart]);
        $json = $stmt->fetchColumn();
        if ($json === false || $json === null || $json === '') {
            return null;
        }
        $decoded = json_decode((string)$json, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * weekly_reports に保存(UPSERT)。
     *
     * @return bool 成功可否
     */
    public function save(
        string $groupId,
        string $weekStart,
        string $weekEnd,
        string $detailPath,
        string $summaryText,
        array $reportJson,
        string $status = 'done',
    ): bool {
        $sql = <<<'SQL'
INSERT INTO weekly_reports
    (group_id, week_start, week_end, detail_path, summary_text, status, report_json)
VALUES
    (:gid, :ws, :we, :dp, :st, :status, :rj)
ON CONFLICT(group_id, week_start) DO UPDATE SET
    week_end = excluded.week_end,
    detail_path = excluded.detail_path,
    summary_text = excluded.summary_text,
    status = excluded.status,
    report_json = excluded.report_json
SQL;
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute([
            ':gid'    => $groupId,
            ':ws'     => $weekStart,
            ':we'     => $weekEnd,
            ':dp'     => $detailPath,
            ':st'     => $summaryText,
            ':status' => $status,
            ':rj'     => json_encode($reportJson, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * 週次レポート本文を Obsidian vault に書き出す。
     *
     * @return string 書き出したファイルの絶対パス
     */
    public function writeWeeklyReportFile(string $weekStart, string $markdown): string
    {
        if (!is_dir($this->vaultReportDir)) {
            @mkdir($this->vaultReportDir, 0755, true);
        }
        $path = rtrim($this->vaultReportDir, '/') . "/{$weekStart}_週次レポート.md";
        file_put_contents($path, $markdown);
        return $path;
    }

    /**
     * データノートの「## 項目リスト」見出し直後に行を追記する。
     *
     * @param array{food:string[],place:string[],want:string[]} $linesByCategory
     * @return array<string,int> カテゴリ => 追記した行数
     */
    public function appendToDataNotes(array $linesByCategory): array
    {
        $appended = [];
        foreach ($linesByCategory as $category => $lines) {
            if (empty($lines)) {
                $appended[$category] = 0;
                continue;
            }
            $fileName = self::DATA_NOTE_FILES[$category] ?? null;
            if ($fileName === null) {
                continue;
            }
            $path = rtrim($this->vaultDataDir, '/') . '/' . $fileName;
            $appended[$category] = $this->insertAfterHeading($path, '## 項目リスト', $lines);
        }
        return $appended;
    }

    /**
     * 指定ファイルの見出し直後に行を挿入。
     * 見出しが無ければファイル末尾に追記(見出しごと作る)。
     *
     * @param string[] $newLines
     * @return int 挿入した行数
     */
    private function insertAfterHeading(string $path, string $heading, array $newLines): int
    {
        if (!is_file($path)) {
            // ファイルが無ければ最低限のヘッダ付きで新規作成
            $this->logger?->warning('Data note not found, creating', ['path' => $path]);
            $content = "{$heading}\n\n" . implode("\n", $newLines) . "\n";
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, $content);
            return count($newLines);
        }

        $content = file_get_contents($path);
        $lines = explode("\n", $content);

        // 見出し行を探す
        $insertAt = null;
        foreach ($lines as $i => $line) {
            if (trim($line) === $heading) {
                $insertAt = $i + 1;
                break;
            }
        }

        if ($insertAt === null) {
            // 見出しが無ければ末尾に見出しごと追加
            $content = rtrim($content, "\n") . "\n\n{$heading}\n\n" . implode("\n", $newLines) . "\n";
            file_put_contents($path, $content);
            return count($newLines);
        }

        // 見出し直後の空行をスキップして挿入位置を決める
        while (isset($lines[$insertAt]) && trim($lines[$insertAt]) === '') {
            $insertAt++;
        }

        array_splice($lines, $insertAt, 0, $newLines);
        file_put_contents($path, implode("\n", $lines));
        return count($newLines);
    }
}
