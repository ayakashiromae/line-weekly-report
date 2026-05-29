<?php
declare(strict_types=1);

namespace Lwr;

/**
 * YouTube Data API v3 で動画タイトル・チャンネル名等を取得する。
 *
 * 認証: APIキー(クエリパラメータ key=)
 * エンドポイント: https://www.googleapis.com/youtube/v3/videos
 * クォータ: videos.list = 1 unit(無料枠 10,000 units/日)
 *
 * 2026-05-28 に curl で動作実証済みのリクエストをPHP化したもの。
 */
final class YouTubeApiClient
{
    private const ENDPOINT = 'https://www.googleapis.com/youtube/v3/videos';
    private const TIMEOUT_SEC = 15;

    public function __construct(
        private readonly string $apiKey,
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * 動画IDからタイトル・チャンネル名等を取得。
     *
     * @param string $videoId
     * @return array{
     *   ok: bool,
     *   title?: string,
     *   channel_title?: string,
     *   published_at?: string,
     *   error?: string
     * }
     */
    public function fetchVideo(string $videoId): array
    {
        if ($this->apiKey === '') {
            return ['ok' => false, 'error' => 'YOUTUBE_API_KEY not configured'];
        }

        $query = http_build_query([
            'part' => 'snippet',
            'id'   => $videoId,
            'key'  => $this->apiKey,
        ]);
        $url = self::ENDPOINT . '?' . $query;

        $response = $this->httpGet($url);

        if ($response['status'] === 0) {
            $this->logger?->error('YouTube API request failed', ['video_id' => $videoId, 'curl_error' => $response['error']]);
            return ['ok' => false, 'error' => 'network error: ' . $response['error']];
        }

        $data = json_decode($response['body'], true);

        if ($response['status'] !== 200 || !is_array($data)) {
            $detail = is_array($data) ? ($data['error']['message'] ?? 'unknown') : 'invalid json';
            $this->logger?->warning('YouTube API non-200', ['video_id' => $videoId, 'status' => $response['status'], 'detail' => $detail]);
            return ['ok' => false, 'error' => "HTTP {$response['status']}: {$detail}"];
        }

        // 動画が見つからない(削除/限定公開/地域制限)場合 items が空
        if (empty($data['items'][0]['snippet'])) {
            return ['ok' => false, 'error' => 'video not found or unavailable'];
        }

        $snippet = $data['items'][0]['snippet'];

        return [
            'ok'            => true,
            'title'         => $snippet['title'] ?? '',
            'channel_title' => $snippet['channelTitle'] ?? '',
            'published_at'  => $snippet['publishedAt'] ?? '',
        ];
    }

    /**
     * 共通HTTP GET(APIキーはURLに含まれる)。
     *
     * @return array{status:int, body:string, error:string}
     */
    private function httpGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SEC,
            CURLOPT_FAILONERROR    => false,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return [
            'status' => $body === false ? 0 : $status,
            'body'   => $body === false ? '' : (string)$body,
            'error'  => $error,
        ];
    }
}
