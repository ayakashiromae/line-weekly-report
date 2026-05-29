#!/usr/bin/env bash
#
# webhook.php への擬似POSTテスト。
# ローカルDocker環境(http://localhost:8080/webhook.php)を叩く。
#
# 使い方:
#   ./tests/test_webhook.sh                       # 全フィクスチャを順次POST
#   ./tests/test_webhook.sh sample_text.json      # 個別実行
#
# 前提:
#   - docker compose up -d 済み
#   - .env に LINE_CHANNEL_SECRET 設定済み
#   - vendor/ がコンテナ内にある (composer install 済み)

set -euo pipefail

cd "$(dirname "$0")/.."

# .env から CHANNEL_SECRET 読み込み
if [[ ! -f .env ]]; then
  echo "ERROR: .env が存在しません。.env.example をコピーして設定してください。" >&2
  exit 1
fi
CHANNEL_SECRET=$(grep '^LINE_CHANNEL_SECRET=' .env | cut -d= -f2- | tr -d '"' | tr -d "'")
if [[ -z "$CHANNEL_SECRET" || "$CHANNEL_SECRET" == "your_channel_secret_here" ]]; then
  echo "ERROR: .env の LINE_CHANNEL_SECRET が未設定です。" >&2
  echo "       ローカルテスト用に適当な値(例: test_secret_local_only)を入れてください。" >&2
  exit 1
fi

WEBHOOK_URL="${WEBHOOK_URL:-http://localhost:8080/webhook.php}"

post_fixture() {
  local fixture="$1"
  local fixture_path="tests/fixtures/${fixture}"

  if [[ ! -f "$fixture_path" ]]; then
    echo "ERROR: フィクスチャが存在しません: $fixture_path" >&2
    return 1
  fi

  local body
  body=$(cat "$fixture_path")

  # HMAC-SHA256(channelSecret, body) を base64
  local signature
  signature=$(printf '%s' "$body" | openssl dgst -sha256 -hmac "$CHANNEL_SECRET" -binary | base64)

  echo "─────────────────────────────────────────────"
  echo "▶ POST $fixture"
  echo "  Signature: ${signature:0:24}..."

  local response
  response=$(curl -sS -X POST "$WEBHOOK_URL" \
    -H "Content-Type: application/json" \
    -H "X-Line-Signature: ${signature}" \
    --data-binary "$body" \
    -w "\nHTTP_STATUS:%{http_code}")

  local http_status="${response##*HTTP_STATUS:}"
  local body_part="${response%HTTP_STATUS:*}"

  echo "  HTTP: $http_status"
  echo "  Body: $body_part"
}

post_invalid_signature() {
  echo "─────────────────────────────────────────────"
  echo "▶ POST with invalid signature (should return 403)"

  local response
  response=$(curl -sS -X POST "$WEBHOOK_URL" \
    -H "Content-Type: application/json" \
    -H "X-Line-Signature: invalid_signature_xxxxx" \
    --data-binary '{"events":[]}' \
    -w "\nHTTP_STATUS:%{http_code}")

  local http_status="${response##*HTTP_STATUS:}"
  echo "  HTTP: $http_status (expected: 403)"
}

if [[ $# -ge 1 ]]; then
  post_fixture "$1"
else
  for f in sample_text.json sample_sticker.json sample_personal_chat.json sample_mixed.json; do
    post_fixture "$f"
  done
  post_invalid_signature
fi

echo "─────────────────────────────────────────────"
echo "完了。DBの中身を見るには:"
echo "  docker compose exec php sqlite3 /data/chat_logs.db 'SELECT * FROM chat_logs;'"
echo "  docker compose exec php sqlite3 /data/chat_logs.db 'SELECT * FROM groups;'"
