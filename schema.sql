CREATE TABLE users (
 id INTEGER PRIMARY KEY, username TEXT NOT NULL COLLATE NOCASE UNIQUE, display_name TEXT NOT NULL,
 password_hash TEXT NOT NULL, role TEXT NOT NULL CHECK(role IN ('admin','operator')),
 enabled INTEGER NOT NULL DEFAULT 1, revision INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE stations (
 id INTEGER PRIMARY KEY, callsign TEXT NOT NULL UNIQUE, name TEXT NOT NULL DEFAULT '',
 notes TEXT NOT NULL DEFAULT '', active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL
);
CREATE TABLE members (
 id INTEGER PRIMARY KEY, username TEXT NOT NULL COLLATE NOCASE UNIQUE, password_hash TEXT NOT NULL,
 callsign TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','approved','rejected')),
 proof BLOB, mime TEXT NOT NULL DEFAULT '', reason TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL
);
CREATE UNIQUE INDEX verified_call ON members(callsign) WHERE status='approved';
CREATE TABLE cards (
 id INTEGER PRIMARY KEY, station_id INTEGER NOT NULL REFERENCES stations(id), peer_call TEXT NOT NULL,
 direction TEXT NOT NULL CHECK(direction IN ('in','out')), card_date TEXT NOT NULL,
 quantity INTEGER NOT NULL DEFAULT 1 CHECK(quantity>0), qso_date TEXT NOT NULL DEFAULT '',
 band TEXT NOT NULL DEFAULT '', mode TEXT NOT NULL DEFAULT '', recipient TEXT NOT NULL DEFAULT '',
 address TEXT NOT NULL DEFAULT '', postal TEXT NOT NULL DEFAULT '', notes TEXT NOT NULL DEFAULT '',
 status TEXT NOT NULL CHECK((direction='in' AND status='received') OR (direction='out' AND status IN ('draft','sent','delivered'))),
 carrier TEXT NOT NULL DEFAULT '', tracking TEXT NOT NULL DEFAULT '', sent_date TEXT NOT NULL DEFAULT '',
 code TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1,
 request_key TEXT NOT NULL UNIQUE
);
CREATE INDEX cards_station_date ON cards(station_id,card_date,id);
CREATE INDEX cards_peer ON cards(peer_call,station_id);
CREATE TABLE requests (
 id INTEGER PRIMARY KEY, member_id INTEGER NOT NULL REFERENCES members(id), station_id INTEGER NOT NULL REFERENCES stations(id),
 qso_date TEXT NOT NULL DEFAULT '', band TEXT NOT NULL DEFAULT '', mode TEXT NOT NULL DEFAULT '', quantity INTEGER NOT NULL,
 recipient TEXT NOT NULL, address TEXT NOT NULL, postal TEXT NOT NULL DEFAULT '', message TEXT NOT NULL DEFAULT '',
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','approved','rejected','cancelled')),
 reason TEXT NOT NULL DEFAULT '', card_id INTEGER UNIQUE REFERENCES cards(id), request_key TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL
);
CREATE INDEX requests_member ON requests(member_id,id);
CREATE TABLE throttle(bucket TEXT PRIMARY KEY,hits INTEGER NOT NULL,until_ts INTEGER NOT NULL);
CREATE TABLE settings(name TEXT PRIMARY KEY,value TEXT NOT NULL);
