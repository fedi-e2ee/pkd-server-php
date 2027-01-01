CREATE OR REPLACE FUNCTION update_modtime()
    RETURNS TRIGGER AS $body$
BEGIN
    NEW.modified = NOW();
    RETURN NEW;
END;
$body$ language 'plpgsql';

-- A table with one row so we can lock its state with "SELECT ... FOR UPDATE":
CREATE TABLE IF NOT EXISTS pkd_merkle_state (
    singleton INTEGER PRIMARY KEY DEFAULT 1 CHECK (singleton = 1),
    merkle_state TEXT,
    lock_challenge TEXT
);

-- The leaves of the Merkle tree. Sequential.
CREATE TABLE IF NOT EXISTS pkd_merkle_leaves (
    merkleleafid BIGSERIAL PRIMARY KEY,
    root TEXT UNIQUE,
    prev_root TEXT NOT NULL UNIQUE, -- encoded Merkle root that this leaf extends; prevents tree forks
    replay_id CHAR(64) UNIQUE,
    publickeyhash TEXT, -- SHA256 of public key that committed to merkle tree
    contenthash TEXT, -- SHA256 of contents. Not the leaf hash.
    signature TEXT, -- MLDSA-44 signature of contenthash and publickey
    contents TEXT, -- Protocol Message being hashes
    inclusionproof TEXT, -- JSON: encodes a proof of inclusion
    wrappedkeys TEXT NULL, -- Optional: Wrapped symmetric keys
    created TIMESTAMP DEFAULT NOW()
);


-- Transparency Log Witnesses
CREATE TABLE IF NOT EXISTS pkd_merkle_witnesses (
    witnessid BIGSERIAL PRIMARY KEY,
    origin TEXT,
    publickey TEXT,
    created TIMESTAMP DEFAULT NOW()
);

-- See: https://github.com/C2SP/C2SP/blob/main/tlog-witness.md
-- https://github.com/C2SP/C2SP/blob/main/tlog-cosignature.md
CREATE TABLE IF NOT EXISTS pkd_merkle_witness_cosignatures (
    cosignatureid BIGSERIAL PRIMARY KEY,
    leaf BIGINT REFERENCES pkd_merkle_leaves (merkleleafid),
    witness BIGINT REFERENCES pkd_merkle_witnesses (witnessid),
    cosignature TEXT,
    created TIMESTAMP DEFAULT NOW()
);

-- Actors contain an activitypubid (profile ID from activitypub spec) and RFC 9421 public key
CREATE TABLE IF NOT EXISTS pkd_actors (
    actorid BIGSERIAL PRIMARY KEY,
    activitypubid TEXT, -- Encrypted, client-side
    activitypubid_idx TEXT, -- Blind index
    rfc9421pubkey TEXT,
    wrap_activitypubid TEXT NULL, -- Wrapped symmetric key for the activitypubid field
    fireproof BOOLEAN DEFAULT FALSE,
    fireproofleaf BIGINT NULL REFERENCES pkd_merkle_leaves (merkleleafid),
    undofireproofleaf BIGINT NULL REFERENCES pkd_merkle_leaves (merkleleafid),
    movedleaf BIGINT NULL REFERENCES pkd_merkle_leaves (merkleleafid),
    created TIMESTAMP DEFAULT NOW(),
    modified TIMESTAMP DEFAULT NOW()
);
CREATE UNIQUE INDEX ON pkd_actors(activitypubid);
CREATE INDEX ON pkd_actors(activitypubid_idx);

CREATE TABLE IF NOT EXISTS pkd_revoked_keys (
    identity_hash CHAR(64) PRIMARY KEY,
    leaf BIGINT NOT NULL REFERENCES pkd_merkle_leaves(merkleleafid)
);

-- Public Keys
CREATE TABLE IF NOT EXISTS pkd_actors_publickeys (
    actorpublickeyid BIGSERIAL PRIMARY KEY,
    actorid BIGINT REFERENCES pkd_actors (actorid),
    publickey TEXT, -- Encrypted, client-side
    publickey_idx TEXT, -- Blind index, used for searching
    publickey_hash TEXT NOT NULL, -- SHA-512 hash to prevent duplicates
    wrap_publickey TEXT NULL, -- Wrapped symmetric key for the publickey field
    key_id TEXT NULL, -- Unique, chosen by server
    insertleaf BIGINT REFERENCES pkd_merkle_leaves (merkleleafid),
    revokeleaf BIGINT NULL REFERENCES pkd_merkle_leaves (merkleleafid),
    trusted BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT NOW(),
    modified TIMESTAMP DEFAULT NOW()
);
CREATE INDEX ON pkd_actors_publickeys (actorid, publickey_idx);

CREATE TABLE IF NOT EXISTS pkd_actors_auxdata (
    actorauxdataid BIGSERIAL PRIMARY KEY,
    actorid BIGINT REFERENCES pkd_actors (actorid),
    auxdatatype TEXT,
    auxdataid TEXT,
    auxdata TEXT, -- Encrypted, client-side
    wrap_auxdata TEXT NULL, -- Wrapped symmetric key for the auxdata field
    auxdata_idx TEXT,
    insertleaf BIGINT REFERENCES pkd_merkle_leaves (merkleleafid),
    revokeleaf BIGINT NULL REFERENCES pkd_merkle_leaves (merkleleafid),
    trusted BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT NOW(),
    modified TIMESTAMP DEFAULT NOW()
);
CREATE INDEX ON pkd_actors_auxdata (auxdatatype);
CREATE INDEX ON pkd_actors_auxdata (auxdata_idx);
CREATE INDEX ON pkd_actors_auxdata (actorid, auxdatatype);

CREATE TABLE IF NOT EXISTS pkd_totp_secrets (
    totpid BIGSERIAL PRIMARY KEY,
    domain TEXT,
    secret TEXT,
    wrap_secret TEXT NULL,
    last_time_step BIGINT DEFAULT 0,
    created TIMESTAMP DEFAULT NOW(),
    modified TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS pkd_activitystream_queue (
    queueid BIGSERIAL PRIMARY KEY,
    message TEXT,
    rate_limits TEXT,
    claimed_until BIGINT NOT NULL DEFAULT 0,
    processed BOOLEAN DEFAULT FALSE,
    successful BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT NOW(),
    modified TIMESTAMP DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS pkd_queue_pending_idx ON pkd_activitystream_queue (queueid) WHERE NOT processed;

CREATE TABLE IF NOT EXISTS pkd_log (
    logid BIGSERIAL PRIMARY KEY,
    channel TEXT,
    level INTEGER,
    message TEXT,
    created TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS pkd_peers (
    peerid BIGSERIAL PRIMARY KEY,
    uniqueid TEXT NOT NULL UNIQUE,
    hostname TEXT,
    publickey TEXT,
    incrementaltreestate TEXT,
    latestroot TEXT,
    rewrap TEXT NULL,
    cosign BOOLEAN DEFAULT FALSE,
    replicate BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT NOW(),
    modified TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS pkd_merkle_leaf_rewrapped_keys (
    rewrappedkeyid BIGSERIAL PRIMARY KEY ,
    peer BIGINT NOT NULL REFERENCES pkd_peers (peerid),
    leaf BIGINT NOT NULL REFERENCES pkd_merkle_leaves (merkleleafid),
    pkdattrname TEXT,
    rewrapped TEXT,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS pkd_replica_history (
    replicahistoryid BIGSERIAL PRIMARY KEY,
    peer BIGINT NOT NULL REFERENCES pkd_peers (peerid),
    root TEXT,
    publickeyhash TEXT,
    contenthash TEXT,
    signature TEXT,
    contents TEXT,
    cosignature TEXT,
    inclusionproof TEXT,
    created TIMESTAMP,
    replicated TIMESTAMP DEFAULT NOW()
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_pkd_replica_history_peer_root
    ON pkd_replica_history (peer, root);

CREATE TABLE IF NOT EXISTS pkd_replica_actors (
    replicaactorid BIGSERIAL PRIMARY KEY,
    peer BIGINT NOT NULL REFERENCES pkd_peers (peerid),
    activitypubid TEXT,
    activitypubid_idx TEXT, -- Blind index
    rfc9421pubkey TEXT,
    wrap_activitypubid TEXT NULL,
    fireproof BOOLEAN DEFAULT FALSE,
    fireproofleaf BIGINT NULL REFERENCES pkd_replica_history(replicahistoryid),
    undofireproofleaf BIGINT NULL REFERENCES pkd_replica_history(replicahistoryid),
    movedleaf BIGINT NULL REFERENCES pkd_replica_history(replicahistoryid),
    created TIMESTAMP DEFAULT NOW(),
    modified TIMESTAMP DEFAULT NOW()
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_pkd_replica_actors_peer_activitypubid
    ON pkd_replica_actors (peer, activitypubid);
CREATE INDEX IF NOT EXISTS idx_pkd_replica_actors_peer_activitypubid_idx
    ON pkd_replica_actors (peer, activitypubid_idx);

CREATE TABLE IF NOT EXISTS pkd_replica_actors_publickeys (
    replicaactorpublickeyid BIGSERIAL PRIMARY KEY,
    peer BIGINT NOT NULL REFERENCES pkd_peers (peerid),
    actor BIGINT NOT NULL REFERENCES pkd_replica_actors (replicaactorid),
    publickey TEXT, -- Encrypted, client-side
    publickey_idx TEXT, -- Blind index, used for searching
    wrap_publickey TEXT NULL, -- Wrapped symmetric key for the publickey field
    key_id TEXT NULL, -- Unique, chosen by server
    insertleaf BIGINT NULL REFERENCES pkd_replica_history(replicahistoryid),
    revokeleaf BIGINT NULL REFERENCES pkd_replica_history(replicahistoryid),
    trusted BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT NOW(),
    modified TIMESTAMP DEFAULT NOW()
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_pkd_replica_actors_publickeys_peer_publickey
    ON pkd_replica_actors_publickeys (peer, publickey);
CREATE INDEX IF NOT EXISTS idx_pkd_replica_actors_publickeys_peer_publickey_idx
    ON pkd_replica_actors_publickeys (peer, publickey_idx);

CREATE TABLE IF NOT EXISTS pkd_replica_actors_auxdata (
    replicaactorauxdataid BIGSERIAL PRIMARY KEY,
    peer BIGINT NOT NULL REFERENCES pkd_peers (peerid),
    actor BIGINT NOT NULL REFERENCES pkd_replica_actors (replicaactorid),
    auxdatatype TEXT,
    auxdata TEXT, -- Encrypted, client-side
    wrap_auxdata TEXT NULL, -- Wrapped symmetric key for the auxdata field
    auxdata_idx TEXT,
    insertleaf BIGINT NULL REFERENCES pkd_replica_history(replicahistoryid),
    revokeleaf BIGINT NULL REFERENCES pkd_replica_history(replicahistoryid),
    trusted BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT NOW(),
    modified TIMESTAMP DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_pkd_replica_actors_auxdata_peer_auxdata_idx
    ON pkd_replica_actors_auxdata (peer, auxdata_idx);

-- Update modification time triggers
DROP TRIGGER IF EXISTS update_pkd_actors_modtime ON pkd_actors;
CREATE TRIGGER update_pkd_actors_modtime
    BEFORE UPDATE ON pkd_actors
    FOR EACH ROW EXECUTE PROCEDURE update_modtime();

DROP TRIGGER IF EXISTS update_pkd_actors_publickeys_modtime ON pkd_actors_publickeys;
CREATE TRIGGER update_pkd_actors_publickeys_modtime
    BEFORE UPDATE ON pkd_actors_publickeys
    FOR EACH ROW EXECUTE PROCEDURE update_modtime();

DROP TRIGGER IF EXISTS update_pkd_actors_auxdata_modtime ON pkd_actors_auxdata;
CREATE TRIGGER update_pkd_actors_auxdata_modtime
    BEFORE UPDATE ON pkd_actors_auxdata
    FOR EACH ROW EXECUTE PROCEDURE update_modtime();

CREATE TABLE IF NOT EXISTS pkd_replica_witnesses (
    peer BIGINT NOT NULL REFERENCES pkd_peers(peerid),
    root VARCHAR(64) NOT NULL,
    witness VARCHAR(255) NOT NULL,
    publickey TEXT NOT NULL,
    cosignature TEXT NOT NULL,
    PRIMARY KEY (peer, root, witness)
);
