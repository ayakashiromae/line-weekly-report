# LINE週次レポートシステム

LINEグループのトーク履歴を蓄積し、週次でClaude APIに解析させて自動レポート生成。

## 構成

- PHP 8.3-fpm-alpine + Nginx + SQLite3 PDO(Composer同梱)
- タイムゾーン: Asia/Tokyo
- PSR-4 オートロード(`Lwr\\` ネームスペース → `src/`)

## 起動

```bash
# 1. 環境変数準備
cp .env.example .env
# .env を編集して LINE_CHANNEL_SECRET / LINE_CHANNEL_ACCESS_TOKEN / ANTHROPIC_API_KEY を入れる
# (ローカルテストだけなら LINE_CHANNEL_SECRET=test_local_secret_xxx 等で動く)

# 2. コンテナ起動
docker compose up -d --build

# 3. Composer install(初回のみ)
docker compose exec php composer install

# 4. マイグレーション
docker compose exec php php migrate.php

# 5. ヘルスチェック
# ブラウザで http://localhost:8080
```

## ローカルテスト

### ユニットテスト

```bash
docker compose exec php php tests/run_unit_tests.php
```

### Webhook擬似POSTテスト

```bash
./tests/test_webhook.sh                       # 全フィクスチャ
./tests/test_webhook.sh sample_text.json      # 個別
```

### DB確認

```bash
docker compose exec php sqlite3 /data/chat_logs.db "SELECT * FROM chat_logs;"
docker compose exec php sqlite3 /data/chat_logs.db "SELECT * FROM groups;"
```

### グループのテンプレート設定(運用時)

新規グループは自動で `extraction_template='unknown'` で登録されます。
夫婦版グループの templateを `couple` に変更:

```bash
docker compose exec php sqlite3 /data/chat_logs.db \
  "UPDATE groups SET extraction_template='couple', group_name='夫婦版' WHERE group_id='<GROUP_ID>';"
```

## ファイル構成

```
line-weekly-report/
├── public/             # Webルート(Nginx公開)
│   ├── index.php       # ヘルスチェック
│   └── webhook.php     # LINE Webhook受信
├── src/                # アプリケーションコード(PSR-4)
│   ├── Config.php
│   ├── Database.php
│   ├── GroupRepository.php
│   ├── LineSignatureVerifier.php
│   ├── Logger.php
│   ├── MessageRepository.php
│   ├── ParsedMessage.php
│   └── WebhookParser.php
├── migrations/         # SQLiteマイグレーション
│   └── 001_init.sql
├── tests/              # テスト
│   ├── fixtures/       # JSONフィクスチャ
│   ├── run_unit_tests.php
│   └── test_webhook.sh
├── docker/             # Docker設定
│   ├── php/Dockerfile
│   └── nginx/default.conf
├── data/               # SQLite + ログ(gitignore)
├── exports/            # 週次エクスポートMD(gitignore)
├── reports/            # 詳細レポートMD(gitignore)
├── composer.json
├── docker-compose.yml
├── migrate.php
├── .env.example
└── .env                # gitignore
```

## 詳細仕様

Obsidianの `line_weekly_report_spec.md` 参照。
