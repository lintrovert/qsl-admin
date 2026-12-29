ALTER TABLE members ADD COLUMN recovery_email TEXT NOT NULL DEFAULT '';
CREATE TABLE member_mail_challenges (
 member_id INTEGER NOT NULL REFERENCES members(id) ON DELETE CASCADE,
 purpose TEXT NOT NULL CHECK(purpose IN ('bind','reset')),
 address TEXT NOT NULL, token_hash TEXT NOT NULL, revision INTEGER NOT NULL,
 issued_at INTEGER NOT NULL, expires_at INTEGER NOT NULL,
 PRIMARY KEY(member_id,purpose)
);
