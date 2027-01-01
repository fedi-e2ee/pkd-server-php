-- A table with one row so we can lock its state with "SELECT ... FOR UPDATE":
CREATE TABLE IF NOT EXISTS pkd_merkle_state (
    singleton INTEGER PRIMARY KEY DEFAULT 1 CHECK (singleton = 1),
    merkle_state LONGTEXT,
    lock_challenge TEXT
);

-- The leaves of the Merkle tree. Sequential.
CREATE TABLE IF NOT EXISTS pkd_merkle_leaves (
    merkleleafid BIGINT AUTO_INCREMENT PRIMARY KEY,
    root VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin,
    prev_root VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, -- encoded Merkle root that this leaf extends; prevents tree forks
    replay_id CHAR(64) UNIQUE,
    publickeyhash TEXT, -- SHA256 of public key that committed to merkle tree
    contenthash TEXT, -- SHA256 of contents. Not the leaf hash.
    signature TEXT, -- MLDSA-44 signature of contenthash and publickey
    contents TEXT, -- Protocol Message being hashes
    inclusionproof TEXT, -- JSON: encodes a proof of inclusion
    wrappedkeys TEXT NULL, -- Optional: Wrapped symmetric keys
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_merkle_leaves_root (root),
    UNIQUE KEY uniq_merkle_leaves_prev_root (prev_root)
);

-- Transparency Log Witnesses
CREATE TABLE IF NOT EXISTS pkd_merkle_witnesses (
    witnessid BIGINT AUTO_INCREMENT PRIMARY KEY,
    origin TEXT,
    publickey TEXT,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- See: https://github.com/C2SP/C2SP/blob/main/tlog-witness.md
-- https://github.com/C2SP/C2SP/blob/main/tlog-cosignature.md
CREATE TABLE IF NOT EXISTS pkd_merkle_witness_cosignatures (
    cosignatureid BIGINT AUTO_INCREMENT PRIMARY KEY,
    leaf BIGINT,
    witness BIGINT,
    cosignature TEXT,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (leaf) REFERENCES pkd_merkle_leaves(merkleleafid),
    FOREIGN KEY (witness) REFERENCES pkd_merkle_witnesses(witnessid)
);

-- Actors contain an activitypubid (profile ID from activitypub spec) and RFC 9421 public key
CREATE TABLE IF NOT EXISTS pkd_actors (
    actorid BIGINT AUTO_INCREMENT PRIMARY KEY,
    activitypubid TEXT, -- Encrypted, client-side
    activitypubid_idx TEXT, -- Blind index
    rfc9421pubkey TEXT,
    wrap_activitypubid TEXT NULL, -- Wrapped symmetric key for the activitypubid field
    fireproof BOOLEAN DEFAULT FALSE,
    fireproofleaf BIGINT NULL,
    undofireproofleaf BIGINT NULL,
    movedleaf BIGINT NULL,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (fireproofleaf) REFERENCES pkd_merkle_leaves(merkleleafid),
    FOREIGN KEY (undofireproofleaf) REFERENCES pkd_merkle_leaves(merkleleafid),
    FOREIGN KEY (movedleaf) REFERENCES pkd_merkle_leaves(merkleleafid),
    INDEX `pkd_actors_activitypubid_bi` (activitypubid_idx(255))
);

CREATE TABLE IF NOT EXISTS pkd_revoked_keys (
    identity_hash CHAR(64) PRIMARY KEY,
    leaf BIGINT NOT NULL REFERENCES pkd_merkle_leaves(merkleleafid)
);

-- Public Keys
CREATE TABLE IF NOT EXISTS pkd_actors_publickeys (
    actorpublickeyid BIGINT AUTO_INCREMENT PRIMARY KEY,
    actorid BIGINT,
    publickey TEXT, -- Encrypted, client-side
    publickey_hash CHAR(128) NOT NULL, -- SHA-512 hash to prevent duplicates
    publickey_idx TEXT, -- Blind index, used for searching
    wrap_publickey TEXT NULL, -- Wrapped symmetric key for the publickey field
    key_id TEXT NULL, -- Unique, chosen by server
    insertleaf BIGINT,
    revokeleaf BIGINT NULL,
    trusted BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (actorid) REFERENCES pkd_actors(actorid),
    FOREIGN KEY (insertleaf) REFERENCES pkd_merkle_leaves(merkleleafid),
    FOREIGN KEY (revokeleaf) REFERENCES pkd_merkle_leaves(merkleleafid),
    INDEX `pkd_actors_publickeys_publickey_hash_idx` (publickey_hash),
    INDEX `pkd_actors_publickeys_actorid_publickey_idx` (actorid, publickey_idx(255))
);

CREATE TABLE IF NOT EXISTS pkd_actors_auxdata (
    actorauxdataid BIGINT AUTO_INCREMENT PRIMARY KEY,
    actorid BIGINT,
    auxdatatype TEXT,
    auxdata TEXT, -- Encrypted, client-side
    auxdataid TEXT,
    wrap_auxdata TEXT NULL, -- Wrapped symmetric key for the auxdata field
    auxdata_idx TEXT,
    insertleaf BIGINT,
    revokeleaf BIGINT NULL,
    trusted BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (actorid) REFERENCES pkd_actors(actorid),
    FOREIGN KEY (insertleaf) REFERENCES pkd_merkle_leaves(merkleleafid),
    FOREIGN KEY (revokeleaf) REFERENCES pkd_merkle_leaves(merkleleafid),
    INDEX `pkd_actors_auxdata_auxdatatype_idx` (auxdatatype(255)),
    INDEX `pkd_actors_auxdata_auxdata_idx` (auxdata_idx(4)),
    INDEX `pkd_actors_auxdata_actorid_auxdatatype_idx` (actorid, auxdatatype(255))
);

CREATE TABLE IF NOT EXISTS pkd_totp_secrets (
    totpid BIGINT PRIMARY KEY AUTO_INCREMENT,
    domain TEXT,
    secret TEXT,
    wrap_secret TEXT NULL,
    last_time_step BIGINT DEFAULT 0,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pkd_activitystream_queue (
    queueid BIGINT PRIMARY KEY AUTO_INCREMENT,
    message TEXT,
    rate_limits TEXT,
    claimed_until BIGINT NOT NULL DEFAULT 0,
    processed BOOLEAN DEFAULT FALSE,
    successful BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX pkd_queue_pending_idx (processed, queueid)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pkd_log (
    logid BIGINT PRIMARY KEY AUTO_INCREMENT,
    channel TEXT,
    level INTEGER,
    message LONGTEXT,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS pkd_peers(
    peerid BIGINT PRIMARY KEY AUTO_INCREMENT,
    uniqueid TEXT NOT NULL,
    hostname TEXT,
    publickey TEXT,
    incrementaltreestate LONGTEXT,
    latestroot TEXT,
    rewrap TEXT NULL,
    cosign BOOLEAN DEFAULT FALSE,
    replicate BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX `pkd_peers_uniqueid_idx` (uniqueid(255))
);

CREATE TABLE IF NOT EXISTS pkd_merkle_leaf_rewrapped_keys (
    rewrappedkeyid BIGINT PRIMARY KEY AUTO_INCREMENT,
    peer BIGINT NOT NULL,
    leaf BIGINT NOT NULL,
    pkdattrname TEXT,
    rewrapped TEXT,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (peer) REFERENCES pkd_peers (peerid),
    FOREIGN KEY (leaf) REFERENCES pkd_merkle_leaves (merkleleafid)
);

CREATE TABLE IF NOT EXISTS pkd_replica_history (
    replicahistoryid BIGINT AUTO_INCREMENT PRIMARY KEY,
    peer BIGINT NOT NULL,
    root VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin,
    publickeyhash TEXT,
    contenthash TEXT,
    signature TEXT,
    contents TEXT,
    cosignature TEXT,
    inclusionproof TEXT,
    created TIMESTAMP NULL,
    replicated TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (peer) REFERENCES pkd_peers (peerid),
    UNIQUE KEY uk_pkd_replica_history_peer_root (peer, root)
);

CREATE TABLE IF NOT EXISTS pkd_replica_actors (
    replicaactorid BIGINT AUTO_INCREMENT PRIMARY KEY,
    peer BIGINT NOT NULL,
    activitypubid TEXT,
    activitypubid_idx TEXT,
    rfc9421pubkey TEXT,
    wrap_activitypubid TEXT,
    fireproof BOOLEAN DEFAULT FALSE,
    fireproofleaf BIGINT,
    undofireproofleaf BIGINT,
    movedleaf BIGINT,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (peer) REFERENCES pkd_peers (peerid),
    FOREIGN KEY (fireproofleaf) REFERENCES pkd_replica_history (replicahistoryid),
    FOREIGN KEY (undofireproofleaf) REFERENCES pkd_replica_history (replicahistoryid),
    FOREIGN KEY (movedleaf) REFERENCES pkd_replica_history (replicahistoryid),
    UNIQUE KEY uk_pkd_replica_actors_peer_activitypubid (peer, activitypubid(255)),
    KEY idx_pkd_replica_actors_peer_activitypubid_idx (peer, activitypubid_idx(255))
);

CREATE TABLE IF NOT EXISTS pkd_replica_actors_publickeys (
    replicaactorpublickeyid BIGINT AUTO_INCREMENT PRIMARY KEY,
    peer BIGINT NOT NULL,
    actor BIGINT NOT NULL,
    publickey TEXT,
    publickey_idx TEXT,
    wrap_publickey TEXT,
    key_id TEXT,
    insertleaf BIGINT,
    revokeleaf BIGINT,
    trusted BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (peer) REFERENCES pkd_peers (peerid),
    FOREIGN KEY (actor) REFERENCES pkd_replica_actors (replicaactorid),
    FOREIGN KEY (insertleaf) REFERENCES pkd_replica_history (replicahistoryid),
    FOREIGN KEY (revokeleaf) REFERENCES pkd_replica_history (replicahistoryid),
    UNIQUE KEY uk_pkd_replica_actors_publickeys_peer_publickey (peer, publickey(255)),
    KEY idx_pkd_replica_actors_publickeys_peer_publickey_idx (peer, publickey_idx(255))
);

CREATE TABLE IF NOT EXISTS pkd_replica_actors_auxdata (
    replicaactorauxdataid BIGINT AUTO_INCREMENT PRIMARY KEY,
    peer BIGINT NOT NULL,
    actor BIGINT NOT NULL,
    auxdatatype TEXT,
    auxdata TEXT,
    wrap_auxdata TEXT,
    auxdata_idx TEXT,
    insertleaf BIGINT,
    revokeleaf BIGINT,
    trusted BOOLEAN DEFAULT FALSE,
    created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    modified TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (peer) REFERENCES pkd_peers (peerid),
    FOREIGN KEY (actor) REFERENCES pkd_replica_actors (replicaactorid),
    FOREIGN KEY (insertleaf) REFERENCES pkd_replica_history (replicahistoryid),
    FOREIGN KEY (revokeleaf) REFERENCES pkd_replica_history (replicahistoryid),
    KEY idx_pkd_replica_actors_auxdata_peer_auxdata_idx (peer, auxdata_idx(255))
);

CREATE TABLE IF NOT EXISTS pkd_replica_witnesses (
    peer BIGINT NOT NULL REFERENCES pkd_peers(peerid),
    root VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    witness VARCHAR(255) NOT NULL,
    publickey TEXT NOT NULL,
    cosignature TEXT NOT NULL,
    PRIMARY KEY (peer, root, witness)
);
