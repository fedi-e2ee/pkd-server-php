-- A table with one row so we can lock its state:
CREATE TABLE IF NOT EXISTS pkd_merkle_state (
    singleton INTEGER PRIMARY KEY DEFAULT 1 CHECK (singleton = 1),
    merkle_state TEXT,
    lock_challenge TEXT
);

-- The leaves of the Merkle tree. Sequential.
CREATE TABLE IF NOT EXISTS pkd_merkle_leaves (
    merkleleafid INTEGER PRIMARY KEY AUTOINCREMENT,
    root TEXT UNIQUE,
    prev_root TEXT NOT NULL UNIQUE, -- encoded Merkle root that this leaf extends; prevents tree forks
    replay_id CHAR(64) UNIQUE,
    publickeyhash TEXT, -- SHA256 of public key that committed to merkle tree
    contenthash TEXT, -- SHA256 of contents. Not the leaf hash.
    signature TEXT, -- MLDSA-44 signature of contenthash and publickey
    contents TEXT, -- Protocol Message being hashes
    inclusionproof TEXT, -- JSON: encodes a proof of inclusion
    wrappedkeys TEXT, -- Optional: Wrapped symmetric keys
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS pkd_merkle_leaves_idx ON pkd_merkle_leaves (publickeyhash, contenthash, signature);

-- Transparency Log Witnesses
CREATE TABLE IF NOT EXISTS pkd_merkle_witnesses (
    witnessid INTEGER PRIMARY KEY AUTOINCREMENT,
    origin TEXT,
    publickey TEXT,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- See: https://github.com/C2SP/C2SP/blob/main/tlog-witness.md
-- https://github.com/C2SP/C2SP/blob/main/tlog-cosignature.md
CREATE TABLE IF NOT EXISTS pkd_merkle_witness_cosignatures (
    cosignatureid INTEGER PRIMARY KEY AUTOINCREMENT,
    leaf INTEGER,
    witness INTEGER,
    cosignature TEXT,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (leaf) REFERENCES pkd_merkle_leaves (merkleleafid),
    FOREIGN KEY (witness) REFERENCES pkd_merkle_witnesses (witnessid)
);

-- Actors contain an activitypubid (profile ID from activitypub spec) and RFC 9421 public key
CREATE TABLE IF NOT EXISTS pkd_actors (
    actorid INTEGER PRIMARY KEY AUTOINCREMENT,
    activitypubid TEXT, -- Encrypted, client-side
    activitypubid_idx TEXT, -- Blind index
    rfc9421pubkey TEXT,
    wrap_activitypubid TEXT NULL, -- Wrapped symmetric key for the activitypubid field
    fireproof BOOLEAN DEFAULT 0,
    fireproofleaf INTEGER NULL,
    undofireproofleaf INTEGER NULL,
    movedleaf INTEGER NULL,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (fireproofleaf) REFERENCES pkd_merkle_leaves (merkleleafid),
    FOREIGN KEY (undofireproofleaf) REFERENCES pkd_merkle_leaves (merkleleafid),
    FOREIGN KEY (movedleaf) REFERENCES pkd_merkle_leaves (merkleleafid)
);
CREATE UNIQUE INDEX IF NOT EXISTS pkd_actors_activitypubid_idx ON pkd_actors(activitypubid);
CREATE INDEX IF NOT EXISTS pkd_actors_activitypubid_bi_idx ON pkd_actors(activitypubid_idx);

CREATE TABLE IF NOT EXISTS pkd_revoked_keys (
    identity_hash CHAR(64) PRIMARY KEY,
    leaf BIGINT NOT NULL REFERENCES pkd_merkle_leaves(merkleleafid)
);

-- Public Keys
CREATE TABLE IF NOT EXISTS pkd_actors_publickeys (
    actorpublickeyid INTEGER PRIMARY KEY AUTOINCREMENT,
    actorid INTEGER,
    keyid TEXT UNIQUE,
    publickey TEXT, -- Encrypted, client-side
    publickey_idx TEXT, -- Blind index, used for searching
    publickey_hash TEXT NOT NULL, -- SHA-512 hash to prevent duplicates
    wrap_publickey TEXT NULL, -- Wrapped symmetric key for the publickey field
    key_id TEXT NULL, -- Unique, chosen by server
    insertleaf INTEGER,
    revokeleaf INTEGER NULL,
    trusted BOOLEAN DEFAULT 0,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (actorid) REFERENCES pkd_actors (actorid),
    FOREIGN KEY (insertleaf) REFERENCES pkd_merkle_leaves (merkleleafid),
    FOREIGN KEY (revokeleaf) REFERENCES pkd_merkle_leaves (merkleleafid)
);
CREATE INDEX IF NOT EXISTS pkd_actors_publickeys_actorid_publickey_idx ON pkd_actors_publickeys (actorid, publickey_idx);

CREATE TABLE IF NOT EXISTS pkd_actors_auxdata (
    actorauxdataid INTEGER PRIMARY KEY AUTOINCREMENT,
    actorid INTEGER,
    auxdatatype TEXT,
    auxdata TEXT, -- Encrypted, client-side
    auxdataid TEXT,
    wrap_auxdata TEXT NULL, -- Wrapped symmetric key for the auxdata field
    auxdata_idx TEXT, -- Blind index
    insertleaf INTEGER,
    revokeleaf INTEGER NULL,
    trusted BOOLEAN DEFAULT 0,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (actorid) REFERENCES pkd_actors (actorid),
    FOREIGN KEY (insertleaf) REFERENCES pkd_merkle_leaves (merkleleafid),
    FOREIGN KEY (revokeleaf) REFERENCES pkd_merkle_leaves (merkleleafid)
);
CREATE INDEX IF NOT EXISTS pkd_actors_auxdata_auxdatatype_idx ON pkd_actors_auxdata (auxdatatype);
CREATE INDEX IF NOT EXISTS pkd_actors_auxdata_actorid_auxdatatype_idx ON pkd_actors_auxdata (actorid, auxdatatype);

CREATE TABLE IF NOT EXISTS pkd_totp_secrets (
    totpid INTEGER PRIMARY KEY AUTOINCREMENT,
    domain TEXT,
    secret TEXT,
    wrap_secret TEXT NULL,
    last_time_step INTEGER DEFAULT 0,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS pkd_activitystream_queue (
    queueid INTEGER PRIMARY KEY AUTOINCREMENT,
    message TEXT,
    rate_limits TEXT,
    claimed_until BIGINT NOT NULL DEFAULT 0,
    processed BOOLEAN DEFAULT FALSE,
    successful BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS pkd_queue_pending_idx ON pkd_activitystream_queue (queueid) WHERE NOT processed;

CREATE TABLE IF NOT EXISTS pkd_log (
    logid INTEGER PRIMARY KEY AUTOINCREMENT,
    channel INTEGER,
    level INTEGER,
    message TEXT,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS pkd_peers (
    peerid INTEGER PRIMARY KEY AUTOINCREMENT,
    uniqueid TEXT NOT NULL UNIQUE,
    hostname TEXT,
    publickey TEXT,
    incrementaltreestate TEXT,
    latestroot TEXT,
    rewrap TEXT NULL,
    cosign BOOLEAN DEFAULT FALSE,
    replicate BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS pkd_merkle_leaf_rewrapped_keys (
    rewrappedkeyid INTEGER PRIMARY KEY AUTOINCREMENT,
    peer INTEGER NOT NULL,
    leaf INTEGER NOT NULL,
    pkdattrname TEXT,
    rewrapped TEXT,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (peer) REFERENCES pkd_peers (peerid),
    FOREIGN KEY (leaf) REFERENCES pkd_merkle_leaves (merkleleafid)
);

CREATE TABLE IF NOT EXISTS pkd_replica_history (
    replicahistoryid INTEGER PRIMARY KEY AUTOINCREMENT,
    peer INTEGER NOT NULL,
    root TEXT,
    publickeyhash TEXT,
    contenthash TEXT,
    signature TEXT,
    contents TEXT,
    cosignature TEXT,
    inclusionproof TEXT,
    created TIMESTAMP,
    replicated TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (peer) REFERENCES pkd_peers (peerid)
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_pkd_replica_history_peer_root
    ON pkd_replica_history (peer, root);

CREATE TABLE IF NOT EXISTS pkd_replica_actors (
    replicaactorid INTEGER PRIMARY KEY AUTOINCREMENT,
    peer INTEGER NOT NULL,
    activitypubid TEXT,
    activitypubid_idx TEXT,
    rfc9421pubkey TEXT,
    wrap_activitypubid TEXT,
    fireproof BOOLEAN DEFAULT 0,
    fireproofleaf INTEGER,
    undofireproofleaf INTEGER,
    movedleaf INTEGER,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (peer) REFERENCES pkd_peers (peerid),
    FOREIGN KEY (fireproofleaf) REFERENCES pkd_replica_history (replicahistoryid),
    FOREIGN KEY (undofireproofleaf) REFERENCES pkd_replica_history (replicahistoryid),
    FOREIGN KEY (movedleaf) REFERENCES pkd_replica_history (replicahistoryid)
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_pkd_replica_actors_peer_activitypubid
    ON pkd_replica_actors (peer, activitypubid);
CREATE INDEX IF NOT EXISTS idx_pkd_replica_actors_peer_activitypubid_idx
    ON pkd_replica_actors (peer, activitypubid_idx);

CREATE TABLE IF NOT EXISTS pkd_replica_actors_publickeys (
    replicaactorpublickeyid INTEGER PRIMARY KEY AUTOINCREMENT,
    peer INTEGER NOT NULL,
    actor INTEGER NOT NULL,
    publickey TEXT,
    publickey_idx TEXT,
    wrap_publickey TEXT,
    key_id TEXT,
    insertleaf INTEGER,
    revokeleaf INTEGER,
    trusted BOOLEAN DEFAULT 0,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (peer) REFERENCES pkd_peers (peerid),
    FOREIGN KEY (actor) REFERENCES pkd_replica_actors (replicaactorid),
    FOREIGN KEY (insertleaf) REFERENCES pkd_replica_history (replicahistoryid),
    FOREIGN KEY (revokeleaf) REFERENCES pkd_replica_history (replicahistoryid)
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_pkd_replica_actors_publickeys_peer_publickey
    ON pkd_replica_actors_publickeys (peer, publickey);
CREATE INDEX IF NOT EXISTS idx_pkd_replica_actors_publickeys_peer_publickey_idx
    ON pkd_replica_actors_publickeys (peer, publickey_idx);

CREATE TABLE IF NOT EXISTS pkd_replica_actors_auxdata (
    replicaactorauxdataid INTEGER PRIMARY KEY AUTOINCREMENT,
    peer INTEGER NOT NULL,
    actor INTEGER NOT NULL,
    auxdatatype TEXT,
    auxdata TEXT,
    wrap_auxdata TEXT,
    auxdata_idx TEXT,
    insertleaf INTEGER,
    revokeleaf INTEGER,
    trusted BOOLEAN DEFAULT 0,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (peer) REFERENCES pkd_peers (peerid),
    FOREIGN KEY (actor) REFERENCES pkd_replica_actors (replicaactorid),
    FOREIGN KEY (insertleaf) REFERENCES pkd_replica_history (replicahistoryid),
    FOREIGN KEY (revokeleaf) REFERENCES pkd_replica_history (replicahistoryid)
);
CREATE INDEX IF NOT EXISTS idx_pkd_replica_actors_auxdata_peer_auxdata_idx
    ON pkd_replica_actors_auxdata (peer, auxdata_idx);

-- Update modification time triggers
CREATE TRIGGER IF NOT EXISTS update_pkd_actors_modtime
    AFTER UPDATE ON pkd_actors
    FOR EACH ROW
BEGIN
    UPDATE pkd_actors SET modified = CURRENT_TIMESTAMP WHERE actorid = OLD.actorid;
END;

CREATE TRIGGER IF NOT EXISTS update_pkd_actors_publickeys_modtime
    AFTER UPDATE ON pkd_actors_publickeys
    FOR EACH ROW
BEGIN
    UPDATE pkd_actors_publickeys SET modified = CURRENT_TIMESTAMP WHERE actorpublickeyid = OLD.actorpublickeyid;
END;

CREATE TRIGGER IF NOT EXISTS update_pkd_actors_auxdata_modtime
    AFTER UPDATE ON pkd_actors_auxdata
    FOR EACH ROW
BEGIN
    UPDATE pkd_actors_auxdata SET modified = CURRENT_TIMESTAMP WHERE actorauxdataid = OLD.actorauxdataid;
END;

CREATE TABLE IF NOT EXISTS pkd_replica_witnesses (
    peer BIGINT NOT NULL REFERENCES pkd_peers(peerid),
    root VARCHAR(64) NOT NULL,
    witness VARCHAR(255) NOT NULL,
    publickey TEXT NOT NULL,
    cosignature TEXT NOT NULL,
    PRIMARY KEY (peer, root, witness)
);
