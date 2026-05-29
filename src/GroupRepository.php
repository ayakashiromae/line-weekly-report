<?php
declare(strict_types=1);

namespace Lwr;

/**
 * groups テーブルへのアクセスを担う。
 *
 * a-3方針: 未登録グループからWebhookが来たら、自動でINSERT(template='unknown')する。
 * 運用時に手動で 'couple' / 'company' / 'task' に変更する想定。
 */
final class GroupRepository
{
    public function __construct(
        private readonly \PDO $pdo,
    ) {}

    /**
     * グループが存在しなければ template='unknown' で挿入。
     * 既存ならノータッチ(template変更はDB手作業の責務)。
     *
     * @return bool true=新規挿入, false=既存
     */
    public function ensureExists(string $groupId): bool
    {
        $sql = <<<'SQL'
INSERT OR IGNORE INTO groups (group_id, group_name, extraction_template, enabled)
VALUES (:gid, '', 'unknown', 1)
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':gid' => $groupId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * groupId からテンプレート名を取得。未登録ならnull。
     */
    public function findTemplate(string $groupId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT extraction_template FROM groups WHERE group_id = :gid');
        $stmt->execute([':gid' => $groupId]);
        $val = $stmt->fetchColumn();
        return $val === false ? null : (string)$val;
    }
}
