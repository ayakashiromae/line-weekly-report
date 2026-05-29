<?php
declare(strict_types=1);

namespace Lwr;

/**
 * chat_logs テーブルへのアクセスを担う。
 */
final class MessageRepository
{
    public function __construct(
        private readonly \PDO $pdo,
    ) {}

    /**
     * メッセージを保存。
     * webhook_event_id が既に存在する場合は INSERT OR IGNORE で何もしない。
     *
     * @return bool true=新規挿入, false=重複でスキップ
     */
    public function save(ParsedMessage $msg): bool
    {
        $sql = <<<'SQL'
INSERT OR IGNORE INTO chat_logs
    (webhook_event_id, group_id, user_id, message_text, quoted_message_id, line_timestamp)
VALUES
    (:webhook_event_id, :group_id, :user_id, :message_text, :quoted_message_id, :line_timestamp)
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':webhook_event_id'  => $msg->webhookEventId,
            ':group_id'          => $msg->groupId,
            ':user_id'           => $msg->userId,
            ':message_text'      => $msg->messageText,
            ':quoted_message_id' => $msg->quotedMessageId,
            ':line_timestamp'    => $msg->lineTimestamp,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * 件数取得(デバッグ・テスト用)。
     */
    public function countAll(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM chat_logs')->fetchColumn();
    }

    /**
     * 件数取得(group_idで絞り込み、デバッグ・テスト用)。
     */
    public function countByGroup(string $groupId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM chat_logs WHERE group_id = :gid');
        $stmt->execute([':gid' => $groupId]);
        return (int)$stmt->fetchColumn();
    }
}
