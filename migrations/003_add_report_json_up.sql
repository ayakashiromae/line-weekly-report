-- 003_add_report_json_up.sql
-- weekly_reports に report_json 列を追加。
-- Claude APIが生成したJSON中間出力を丸ごと保存し、翌週の「先週比較」に使う。

ALTER TABLE weekly_reports ADD COLUMN report_json TEXT;
