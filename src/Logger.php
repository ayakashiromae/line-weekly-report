<?php
declare(strict_types=1);

namespace Lwr;

/**
 * 最小ロガー。
 * Dockerのstderrに流す + ファイルにも吐く。
 * 将来Monolog等に差し替える前提でPSR-3互換のメソッド名にしている(が依存はしない)。
 */
final class Logger
{
    public function __construct(
        private readonly ?string $logPath = null,
    ) {}

    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->write('WARN', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    private function write(string $level, string $message, array $context): void
    {
        $ts = date('Y-m-d H:i:s');
        $ctx = empty($context) ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $line = "[{$ts}] [{$level}] {$message}{$ctx}\n";

        // stderrへ
        file_put_contents('php://stderr', $line);

        // ファイルへ(指定があれば)
        if ($this->logPath !== null) {
            $dir = dirname($this->logPath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            @file_put_contents($this->logPath, $line, FILE_APPEND);
        }
    }
}
