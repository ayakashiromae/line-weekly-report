<?php
declare(strict_types=1);

namespace Lwr;

/**
 * LINE Webhookペイロードを解析し、保存対象のメッセージのみ抽出する。
 *
 * 抽出ポリシー(仕様書セクション2に基づく):
 *  - events[].type === 'message' のみ対象
 *  - events[].message.type === 'text' のみ対象(スタンプ・画像・動画等は除外)
 *  - events[].source.type === 'group' のみ対象(個人チャット・複数人チャット room は対象外)
 *  - その他はスキップ(エラーにはしない)
 *
 * LINE Webhookは1リクエストに複数イベントを含み得る点に注意。
 */
final class WebhookParser
{
    /**
     * @param array<string,mixed> $payload json_decode済みの連想配列
     * @return array{messages: ParsedMessage[], skipped: array<int, string>}
     *   messages: 抽出された保存対象メッセージの配列
     *   skipped: スキップ理由のリスト(デバッグ用)
     */
    public function parse(array $payload): array
    {
        $messages = [];
        $skipped = [];

        $events = $payload['events'] ?? null;
        if (!is_array($events)) {
            return ['messages' => [], 'skipped' => ['no events array']];
        }

        foreach ($events as $i => $event) {
            $reason = $this->extractMessage($event, $messages);
            if ($reason !== null) {
                $skipped[] = "event[{$i}]: {$reason}";
            }
        }

        return ['messages' => $messages, 'skipped' => $skipped];
    }

    /**
     * 単一eventを処理。抽出できればmessages配列に追加、できなければスキップ理由を返す。
     *
     * @param mixed $event
     * @param array<int, ParsedMessage> $messages 参照渡しで追加
     * @return string|null スキップ理由(nullなら抽出成功)
     */
    private function extractMessage(mixed $event, array &$messages): ?string
    {
        if (!is_array($event)) {
            return 'event is not array';
        }

        $type = $event['type'] ?? null;
        if ($type !== 'message') {
            return "type={$type} (not message)";
        }

        $message = $event['message'] ?? null;
        if (!is_array($message)) {
            return 'message field missing';
        }

        $msgType = $message['type'] ?? null;
        if ($msgType !== 'text') {
            return "message.type={$msgType} (not text)";
        }

        $source = $event['source'] ?? null;
        if (!is_array($source)) {
            return 'source field missing';
        }

        $sourceType = $source['type'] ?? null;
        if ($sourceType !== 'group') {
            return "source.type={$sourceType} (not group)";
        }

        $groupId = $source['groupId'] ?? null;
        $userId = $source['userId'] ?? null;
        if (!is_string($groupId) || $groupId === '') {
            return 'source.groupId missing';
        }
        if (!is_string($userId) || $userId === '') {
            // 公式アカウントの利用規約に同意していないユーザーは userId が来ない可能性あり
            return 'source.userId missing (user may not have consented)';
        }

        $webhookEventId = $event['webhookEventId'] ?? null;
        if (!is_string($webhookEventId) || $webhookEventId === '') {
            return 'webhookEventId missing';
        }

        $text = $message['text'] ?? null;
        if (!is_string($text)) {
            return 'message.text missing or not string';
        }

        $timestamp = $event['timestamp'] ?? null;
        if (!is_int($timestamp)) {
            return 'timestamp missing or not int';
        }

        $quotedMessageId = $message['quotedMessageId'] ?? null;
        if ($quotedMessageId !== null && !is_string($quotedMessageId)) {
            $quotedMessageId = null;
        }

        $messages[] = new ParsedMessage(
            webhookEventId: $webhookEventId,
            groupId: $groupId,
            userId: $userId,
            messageText: $text,
            quotedMessageId: $quotedMessageId,
            lineTimestamp: $timestamp,
        );

        return null;
    }
}
