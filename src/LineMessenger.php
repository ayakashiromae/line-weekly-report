<?php
declare(strict_types=1);

namespace Lwr;

/**
 * LINE Messaging API の Push 送信を担う汎用クライアント。
 *
 * グループにも個人にも送れる(to に group_id / user_id どちらを入れてもよい)。
 * - 週次簡略レポートの送信(→ グループ)
 * - 失敗通知のDM(→ 個人) ※ NotificationService から利用
 *
 * Push API: POST https://api.line.me/v2/bot/message/push
 */
final class LineMessenger
{
    private const PUSH_ENDPOINT = 'https://api.line.me/v2/bot/message/push';
    private const TIMEOUT_SEC = 10;
    private const MAX_TEXT_LEN = 5000; // LINEテキストメッセージの上限

    public function __construct(
        private readonly string $channelAccessToken,
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * テキストメッセージを push する。
     *
     * @param string $to   送信先(group_id または user_id)
     * @param string $text 本文(5000字超は切り詰め)
     * @return bool 成功可否
     */
    public function pushText(string $to, string $text): bool
    {
        if ($this->channelAccessToken === '') {
            $this->logger?->warning('LINE push skipped: no access token');
            return false;
        }
        if ($to === '') {
            $this->logger?->warning('LINE push skipped: empty recipient');
            return false;
        }

        // 上限超過は切り詰め(末尾に省略記号)
        if (mb_strlen($text) > self::MAX_TEXT_LEN) {
            $text = mb_substr($text, 0, self::MAX_TEXT_LEN - 1) . '…';
        }

        $payload = [
            'to' => $to,
            'messages' => [
                ['type' => 'text', 'text' => $text],
            ],
        ];

        $ch = curl_init(self::PUSH_ENDPOINT);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->channelAccessToken,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT        => self::TIMEOUT_SEC,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $status !== 200) {
            $this->logger?->warning('LINE push failed', [
                'status' => $status,
                'error'  => $error,
                'to'     => substr($to, 0, 8) . '...',
            ]);
            return false;
        }

        $this->logger?->info('LINE push sent', ['to' => substr($to, 0, 8) . '...']);
        return true;
    }
}
