<?php
declare(strict_types=1);

namespace Lwr;

/**
 * メッセージ本文から X(Twitter) / YouTube の URL を抽出し、ID を取り出す。
 *
 * 設計方針(仕様書 v0.3 / Phase 5 たたき台 v3 準拠):
 * - X は x.com / twitter.com 両ドメイン対応(かけさんの古いアプリが twitter.com を生成するため)
 * - YouTube は watch / shorts / youtu.be の3形式対応
 * - 抽出したIDはそのまま api.x.com / googleapis.com に渡せる(動作実証済み 2026-05-28)
 * - クエリパラメータ(?s=12&t=...)は無視される
 */
final class UrlExtractor
{
    // X / Twitter のツイートURL(両ドメイン)
    private const X_PATTERN = '~https?://(?:www\.)?(?:x|twitter)\.com/\w+/status/(\d+)~i';

    // YouTube 各形式
    private const YT_PATTERNS = [
        '~https?://(?:www\.)?youtube\.com/watch\?[^ ]*v=([\w-]+)~i',
        '~https?://(?:www\.)?youtube\.com/shorts/([\w-]+)~i',
        '~https?://youtu\.be/([\w-]+)~i',
    ];

    /**
     * テキストから全種類のURLを抽出。
     *
     * @return array{
     *   tweets: string[],   ツイートIDの配列(重複排除済み)
     *   youtube: string[]   動画IDの配列(重複排除済み)
     * }
     */
    public function extract(string $text): array
    {
        return [
            'tweets'  => $this->extractTweetIds($text),
            'youtube' => $this->extractYouTubeIds($text),
        ];
    }

    /**
     * X/Twitter のツイートIDを抽出(重複排除)。
     *
     * @return string[]
     */
    public function extractTweetIds(string $text): array
    {
        preg_match_all(self::X_PATTERN, $text, $matches);
        return array_values(array_unique($matches[1]));
    }

    /**
     * YouTube の動画IDを抽出(重複排除)。
     *
     * @return string[]
     */
    public function extractYouTubeIds(string $text): array
    {
        $ids = [];
        foreach (self::YT_PATTERNS as $pattern) {
            preg_match_all($pattern, $text, $matches);
            foreach ($matches[1] as $id) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * テキストにURLが1つでも含まれるか(軽量判定)。
     */
    public function hasAnyUrl(string $text): bool
    {
        if (preg_match(self::X_PATTERN, $text)) {
            return true;
        }
        foreach (self::YT_PATTERNS as $pattern) {
            if (preg_match($pattern, $text)) {
                return true;
            }
        }
        return false;
    }
}
