-- LINE週次レポートシステム - 初期スキーマ
-- 仕様書 v0.1 セクション4 準拠
-- 適用: docker compose exec --user www-data php php migrate.php
-- 注意: PRAGMAはトランザクション内で実行できないため migrate.php 側で設定する

-- ----------------------------------------------------------------------
-- chat_logs: メッセージ本体
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS chat_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    webhook_event_id TEXT UNIQUE NOT NULL,
    group_id TEXT NOT NULL,
    user_id TEXT NOT NULL,
    message_text TEXT NOT NULL,
    quoted_message_id TEXT,
    line_timestamp INTEGER NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_group_timestamp ON chat_logs(group_id, line_timestamp);
CREATE INDEX IF NOT EXISTS idx_created_at ON chat_logs(created_at);

-- ----------------------------------------------------------------------
-- users: ユーザーマッピング
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    user_id TEXT PRIMARY KEY,
    display_name TEXT NOT NULL,
    alias TEXT
);

-- ----------------------------------------------------------------------
-- groups: グループ設定
-- a-3方針: 未登録グループからWebhookが来たら自動でINSERT、template='unknown'
-- 運用時に手動で 'couple' / 'company' / 'task' に変更
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS groups (
    group_id TEXT PRIMARY KEY,
    group_name TEXT NOT NULL DEFAULT '',
    extraction_template TEXT NOT NULL DEFAULT 'unknown',
    enabled INTEGER DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- ----------------------------------------------------------------------
-- weekly_reports: 週次レポート履歴
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS weekly_reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    group_id TEXT NOT NULL,
    week_start DATE NOT NULL,
    week_end DATE NOT NULL,
    detail_path TEXT,
    summary_text TEXT,
    status TEXT DEFAULT 'pending',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(group_id, week_start)
);
