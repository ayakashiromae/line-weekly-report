<?php
declare(strict_types=1);

namespace Lwr;

/**
 * Webhookペイロードからパースした、保存すべき1メッセージ。
 */
final class ParsedMessage
{
    public function __construct(
        public readonly string $webhookEventId,
        public readonly string $groupId,
        public readonly string $userId,
        public readonly string $messageText,
        public readonly ?string $quotedMessageId,
        public readonly int $lineTimestamp,  // milliseconds
    ) {}
}
