-- 001_init のロールバック
-- 警告: 全データが消失する。本番では事前バックアップ必須

DROP INDEX IF EXISTS idx_created_at;
DROP INDEX IF EXISTS idx_group_timestamp;

DROP TABLE IF EXISTS weekly_reports;
DROP TABLE IF EXISTS groups;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS chat_logs;
