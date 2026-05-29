-- 003_add_report_json_down.sql
-- ロールバック: report_json 列を削除。
-- SQLiteは古いバージョンだとDROP COLUMN非対応だが、3.35.0+(2021)で対応済み。

ALTER TABLE weekly_reports DROP COLUMN report_json;
