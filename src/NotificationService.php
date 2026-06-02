<?php
declare(strict_types=1);

namespace Lwr;

/**
 * レポート生成失敗時などの通知を担う。
 *
 * 方針(Phase 5 たたき台 v3 セクション5.2): A + D の併用
 *  - A: LINE Bot DM(殿の個人LINEに push)← LineMessenger 経由
 *  - D: ファイルログ(/data/errors/YYYYMMDD.log)
 */
final class NotificationService
{
    public function __construct(
        private readonly LineMessenger $messenger,
        private readonly string $errorLogDir,
        private readonly ?string $notifyUserId = null,
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * エラーを通知する(ファイルログ + 可能ならLINE DM)。
     *
     * @param array<string,mixed> $context
     */
    public function notifyError(string $message, array $context = [], string $subject = '週次レポート生成失敗'): void
    {
        $this->writeFileLog('ERROR', $message, $context);

        if ($this->notifyUserId !== null && $this->notifyUserId !== '') {
            $ts = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i');
            $this->messenger->pushText(
                $this->notifyUserId,
                "[ERROR] {$subject} ({$ts})\n{$message}"
            );
        }
    }

    public function notifyInfo(string $message): void
    {
        $this->writeFileLog('INFO', $message, []);
    }

    private function writeFileLog(string $level, string $message, array $context): void
    {
        if (!is_dir($this->errorLogDir)) {
            @mkdir($this->errorLogDir, 0755, true);
        }
        $tz = new \DateTimeZone('Asia/Tokyo');
        $date = (new \DateTimeImmutable('now', $tz))->format('Ymd');
        $path = rtrim($this->errorLogDir, '/') . "/{$date}.log";

        $ts = (new \DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
        $ctx = empty($context) ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $line = "[{$ts}] [{$level}] {$message}{$ctx}\n";

        @file_put_contents($path, $line, FILE_APPEND);
    }
}
