<?php
declare(strict_types=1);

namespace Lwr;

/**
 * LINE Webhook 署名検証。
 *
 * LINE側は HMAC-SHA256(channelSecret, requestBody) のbase64を
 * X-Line-Signature ヘッダで送ってくる。
 *
 * 参考: https://developers.line.biz/ja/reference/messaging-api/#signature-validation
 */
final class LineSignatureVerifier
{
    public function __construct(
        private readonly string $channelSecret,
    ) {
        if ($channelSecret === '') {
            throw new \InvalidArgumentException('channelSecret must not be empty');
        }
    }

    /**
     * 署名が正しいか検証。
     *
     * @param string $rawBody   生のリクエストボディ(JSONとして解釈する前のもの)
     * @param string $signature X-Line-Signature ヘッダ値
     */
    public function verify(string $rawBody, string $signature): bool
    {
        if ($signature === '') {
            return false;
        }
        $expected = base64_encode(
            hash_hmac('sha256', $rawBody, $this->channelSecret, true)
        );
        return hash_equals($expected, $signature);
    }
}
