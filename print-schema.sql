CREATE TABLE label_batches (
    id INTEGER PRIMARY KEY,
    station_id INTEGER NOT NULL REFERENCES stations(id),
    peer_call TEXT NOT NULL,
    card_date TEXT NOT NULL,
    direction TEXT NOT NULL,
    quantity INTEGER NOT NULL CHECK(quantity>0),
    cards_each INTEGER NOT NULL CHECK(cards_each>0),
    used INTEGER CHECK(used BETWEEN 0 AND quantity),
    notes TEXT NOT NULL DEFAULT '',
    request_key TEXT NOT NULL UNIQUE,
    actor_id INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL,
    closed_at TEXT
);
CREATE TABLE label_issues (
    peer_call TEXT NOT NULL,
    card_date TEXT NOT NULL,
    serial INTEGER NOT NULL CHECK(serial>0),
    revision INTEGER NOT NULL CHECK(revision>0),
    code TEXT NOT NULL UNIQUE,
    state TEXT NOT NULL CHECK(state IN ('reserved','issued','released','retired')),
    batch_id INTEGER REFERENCES label_batches(id),
    position INTEGER,
    card_id INTEGER REFERENCES cards(id),
    PRIMARY KEY(peer_call,card_date,serial,revision)
);
CREATE UNIQUE INDEX label_serial_in_use ON label_issues(peer_call,card_date,serial) WHERE state<>'released';
CREATE UNIQUE INDEX label_batch_positions ON label_issues(batch_id,position) WHERE state IN ('reserved','issued');
CREATE INDEX label_batch_history ON label_issues(batch_id,state,position);
CREATE TABLE label_reprints (
    id INTEGER PRIMARY KEY,
    request_key TEXT NOT NULL UNIQUE,
    actor_id INTEGER NOT NULL REFERENCES users(id),
    kind TEXT NOT NULL CHECK(kind IN ('card','address','reserved')),
    batch_id INTEGER REFERENCES label_batches(id)
);
CREATE TABLE label_reprint_cards (
    reprint_id INTEGER NOT NULL REFERENCES label_reprints(id),
    card_id INTEGER NOT NULL REFERENCES cards(id),
    PRIMARY KEY(reprint_id,card_id)
);
