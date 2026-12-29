ALTER TABLE cards ADD COLUMN qso_time TEXT NOT NULL DEFAULT '';
ALTER TABLE cards ADD COLUMN frequency TEXT NOT NULL DEFAULT '';
ALTER TABLE cards ADD COLUMN rst_sent TEXT NOT NULL DEFAULT '';
ALTER TABLE cards ADD COLUMN rst_received TEXT NOT NULL DEFAULT '';
ALTER TABLE cards ADD COLUMN reply TEXT NOT NULL DEFAULT '';
ALTER TABLE cards ADD COLUMN scan_imported INTEGER NOT NULL DEFAULT 0;

-- 首条通联保留在 cards，追加通联不增加实物张数和标签。
CREATE TABLE card_qsos (
 id INTEGER PRIMARY KEY, card_id INTEGER NOT NULL REFERENCES cards(id) ON DELETE CASCADE,
 qso_date TEXT NOT NULL, qso_time TEXT NOT NULL DEFAULT '', frequency TEXT NOT NULL DEFAULT '',
 band TEXT NOT NULL DEFAULT '', mode TEXT NOT NULL DEFAULT '', rst_sent TEXT NOT NULL DEFAULT '',
 rst_received TEXT NOT NULL DEFAULT '', reply TEXT NOT NULL DEFAULT ''
);
CREATE INDEX card_qsos_card ON card_qsos(card_id,qso_date);

CREATE TABLE scan_batches (
 id TEXT PRIMARY KEY, actor_id INTEGER NOT NULL REFERENCES users(id),
 expires INTEGER NOT NULL, version INTEGER NOT NULL DEFAULT 1, reading_until INTEGER NOT NULL DEFAULT 0,
 draft TEXT NOT NULL, result TEXT NOT NULL DEFAULT ''
);
CREATE INDEX scan_batches_expires ON scan_batches(expires);
CREATE TABLE scan_images (
 batch TEXT NOT NULL REFERENCES scan_batches(id) ON DELETE CASCADE,
 photo INTEGER NOT NULL, bytes BLOB NOT NULL, PRIMARY KEY(batch,photo)
);
