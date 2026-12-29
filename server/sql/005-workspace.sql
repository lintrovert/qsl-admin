-- 旧版的台账、账号与设置保留原字段。新扫描会话单独存储以免混用草稿格式。
CREATE TABLE capture_batches(
 id TEXT PRIMARY KEY, actor_id INTEGER NOT NULL REFERENCES users(id),
 expires INTEGER NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
 draft TEXT NOT NULL, preview TEXT NOT NULL DEFAULT '', result TEXT NOT NULL DEFAULT '',
 busy_until INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL
);
CREATE INDEX capture_owner ON capture_batches(actor_id,expires);
CREATE TABLE capture_photos(
 batch TEXT NOT NULL REFERENCES capture_batches(id) ON DELETE CASCADE,
 photo INTEGER NOT NULL, bytes BLOB NOT NULL,
 PRIMARY KEY(batch,photo)
);
CREATE INDEX IF NOT EXISTS ledger_by_status ON cards(status,station_id,card_date);
CREATE INDEX IF NOT EXISTS ledger_by_qso ON cards(station_id,peer_call,qso_date);
CREATE INDEX IF NOT EXISTS requests_review ON requests(status,id);
CREATE TABLE desk_actions(action TEXT NOT NULL,actor_id INTEGER NOT NULL,request_key TEXT NOT NULL,content_hash TEXT NOT NULL,result TEXT NOT NULL,
 PRIMARY KEY(action,actor_id,request_key));
