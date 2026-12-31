# Tables / Records

Namespace: `FediE2EE\PKDServer\Tables\Records`

## Classes

- [Actor](#actor) - class
- [ActorKey](#actorkey) - class
- [AuxDatum](#auxdatum) - class
- [MerkleLeaf](#merkleleaf) - class
- [Peer](#peer) - class
- [ReplicaActor](#replicaactor) - class
- [ReplicaAuxDatum](#replicaauxdatum) - class
- [ReplicaLeaf](#replicaleaf) - class
- [ReplicaPublicKey](#replicapublickey) - class

---

## Actor

**final class** `FediE2EE\PKDServer\Tables\Records\Actor`

**File:** [`src/Tables/Records/Actor.php`](../../../src/Tables/Records/Actor.php)

Abstraction for a row in the Actors table

**Uses:** `FediE2EE\PKDServer\Traits\TableRecordTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$actorID` | `string` |  |
| `$rfc9421pk` | `?FediE2EE\PKD\Crypto\PublicKey` |  |
| `$fireProof` | `bool` |  |
| `$primaryKey` | `?int` |  |
| `$symmetricKeys` | `array` |  |

### Methods

#### [`__construct`](../../../src/Tables/Records/Actor.php#L24-L31)

Returns `void`

**Parameters:**

- `$actorID`: `string`
- `$rfc9421pk`: `?FediE2EE\PKD\Crypto\PublicKey` = null
- `$fireProof`: `bool` = false
- `$primaryKey`: `?int` = null

#### [`create`](../../../src/Tables/Records/Actor.php#L36-L46)

static · Returns `self`

Instantiate a new object without a primary key

**Parameters:**

- `$actorID`: `string`
- `$rfc9421pk`: `string` = ''
- `$fireProof`: `bool` = false

#### [`toArray`](../../../src/Tables/Records/Actor.php#L51-L58)

Returns `array`

#### [`hasPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L36-L39)

Returns `bool`

#### [`getPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L45-L51)

Returns `int`

**Throws:** `TableException`

#### [`attachSymmetricKey`](../../../src/Traits/TableRecordTrait.php#L57-L67)

Returns `self`

**Parameters:**

- `$property`: `string`
- `$key`: `FediE2EE\PKD\Crypto\SymmetricKey`

**Throws:** `TableException`

#### [`getSymmetricKeyForProperty`](../../../src/Traits/TableRecordTrait.php#L73-L82)

Returns `FediE2EE\PKD\Crypto\SymmetricKey`

**Parameters:**

- `$property`: `string`

**Throws:** `TableException`

#### [`getSymmetricKeys`](../../../src/Traits/TableRecordTrait.php#L87-L90)

Returns `array`

#### [`getRfc9421PublicKeys`](../../../src/Traits/TableRecordTrait.php#L106-L109)

Returns `FediE2EE\PKD\Crypto\PublicKey`

Fetch the RFC 9421 public keys for an actor.

If multiple are returned (e.g., via FEP-521a), this will cycle through them until the first Ed25519 or ML-DSA-44 public key is found. We do not support JWS, RSA, or ECDSA keys.

**Parameters:**

- `$actorId`: `string`

**Throws:** `CryptoException`, `FetchException`, `InvalidArgumentException`, `SodiumException`

#### [`jsonDecode`](../../../src/Traits/JsonTrait.php#L15-L18)

static · Returns `array`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonDecodeObject`](../../../src/Traits/JsonTrait.php#L23-L26)

static · Returns `stdClass`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonEncode`](../../../src/Traits/JsonTrait.php#L32-L38)

static · Returns `string`

**Parameters:**

- `$data`: `mixed`

**Throws:** `BaseJsonException`

---

## ActorKey

**class** `FediE2EE\PKDServer\Tables\Records\ActorKey`

**File:** [`src/Tables/Records/ActorKey.php`](../../../src/Tables/Records/ActorKey.php)

Abstraction for a row in the PublicKeys table

**Uses:** `FediE2EE\PKDServer\Traits\TableRecordTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$actor` | `FediE2EE\PKDServer\Tables\Records\Actor` |  |
| `$publicKey` | `FediE2EE\PKD\Crypto\PublicKey` |  |
| `$trusted` | `bool` |  |
| `$insertLeaf` | `FediE2EE\PKDServer\Tables\Records\MerkleLeaf` |  |
| `$revokeLeaf` | `?FediE2EE\PKDServer\Tables\Records\MerkleLeaf` |  |
| `$keyID` | `?string` |  |
| `$primaryKey` | `?int` |  |
| `$symmetricKeys` | `array` |  |

### Methods

#### [`__construct`](../../../src/Tables/Records/ActorKey.php#L18-L28)

Returns `void`

**Parameters:**

- `$actor`: `FediE2EE\PKDServer\Tables\Records\Actor`
- `$publicKey`: `FediE2EE\PKD\Crypto\PublicKey`
- `$trusted`: `bool`
- `$insertLeaf`: `FediE2EE\PKDServer\Tables\Records\MerkleLeaf`
- `$revokeLeaf`: `?FediE2EE\PKDServer\Tables\Records\MerkleLeaf` = null
- `$keyID`: `?string` = null
- `$primaryKey`: `?int` = null

#### [`hasPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L36-L39)

Returns `bool`

#### [`getPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L45-L51)

Returns `int`

**Throws:** `TableException`

#### [`attachSymmetricKey`](../../../src/Traits/TableRecordTrait.php#L57-L67)

Returns `self`

**Parameters:**

- `$property`: `string`
- `$key`: `FediE2EE\PKD\Crypto\SymmetricKey`

**Throws:** `TableException`

#### [`getSymmetricKeyForProperty`](../../../src/Traits/TableRecordTrait.php#L73-L82)

Returns `FediE2EE\PKD\Crypto\SymmetricKey`

**Parameters:**

- `$property`: `string`

**Throws:** `TableException`

#### [`getSymmetricKeys`](../../../src/Traits/TableRecordTrait.php#L87-L90)

Returns `array`

#### [`getRfc9421PublicKeys`](../../../src/Traits/TableRecordTrait.php#L106-L109)

Returns `FediE2EE\PKD\Crypto\PublicKey`

Fetch the RFC 9421 public keys for an actor.

If multiple are returned (e.g., via FEP-521a), this will cycle through them until the first Ed25519 or ML-DSA-44 public key is found. We do not support JWS, RSA, or ECDSA keys.

**Parameters:**

- `$actorId`: `string`

**Throws:** `CryptoException`, `FetchException`, `InvalidArgumentException`, `SodiumException`

#### [`jsonDecode`](../../../src/Traits/JsonTrait.php#L15-L18)

static · Returns `array`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonDecodeObject`](../../../src/Traits/JsonTrait.php#L23-L26)

static · Returns `stdClass`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonEncode`](../../../src/Traits/JsonTrait.php#L32-L38)

static · Returns `string`

**Parameters:**

- `$data`: `mixed`

**Throws:** `BaseJsonException`

---

## AuxDatum

**class** `FediE2EE\PKDServer\Tables\Records\AuxDatum`

**File:** [`src/Tables/Records/AuxDatum.php`](../../../src/Tables/Records/AuxDatum.php)

Abstraction for a row in the AuxData table

**Uses:** `FediE2EE\PKDServer\Traits\TableRecordTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$actor` | `FediE2EE\PKDServer\Tables\Records\Actor` |  |
| `$auxDataType` | `string` |  |
| `$auxData` | `string` |  |
| `$trusted` | `bool` |  |
| `$insertLeaf` | `FediE2EE\PKDServer\Tables\Records\MerkleLeaf` |  |
| `$revokeLeaf` | `?FediE2EE\PKDServer\Tables\Records\MerkleLeaf` |  |
| `$primaryKey` | `?int` |  |
| `$symmetricKeys` | `array` |  |

### Methods

#### [`__construct`](../../../src/Tables/Records/AuxDatum.php#L17-L27)

Returns `void`

**Parameters:**

- `$actor`: `FediE2EE\PKDServer\Tables\Records\Actor`
- `$auxDataType`: `string`
- `$auxData`: `string`
- `$trusted`: `bool`
- `$insertLeaf`: `FediE2EE\PKDServer\Tables\Records\MerkleLeaf`
- `$revokeLeaf`: `?FediE2EE\PKDServer\Tables\Records\MerkleLeaf` = null
- `$primaryKey`: `?int` = null

#### [`getActor`](../../../src/Tables/Records/AuxDatum.php#L32-L35)

**API** · Returns `FediE2EE\PKDServer\Tables\Records\Actor`

#### [`hasPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L36-L39)

Returns `bool`

#### [`getPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L45-L51)

Returns `int`

**Throws:** `TableException`

#### [`attachSymmetricKey`](../../../src/Traits/TableRecordTrait.php#L57-L67)

Returns `self`

**Parameters:**

- `$property`: `string`
- `$key`: `FediE2EE\PKD\Crypto\SymmetricKey`

**Throws:** `TableException`

#### [`getSymmetricKeyForProperty`](../../../src/Traits/TableRecordTrait.php#L73-L82)

Returns `FediE2EE\PKD\Crypto\SymmetricKey`

**Parameters:**

- `$property`: `string`

**Throws:** `TableException`

#### [`getSymmetricKeys`](../../../src/Traits/TableRecordTrait.php#L87-L90)

Returns `array`

#### [`getRfc9421PublicKeys`](../../../src/Traits/TableRecordTrait.php#L106-L109)

Returns `FediE2EE\PKD\Crypto\PublicKey`

Fetch the RFC 9421 public keys for an actor.

If multiple are returned (e.g., via FEP-521a), this will cycle through them until the first Ed25519 or ML-DSA-44 public key is found. We do not support JWS, RSA, or ECDSA keys.

**Parameters:**

- `$actorId`: `string`

**Throws:** `CryptoException`, `FetchException`, `InvalidArgumentException`, `SodiumException`

#### [`jsonDecode`](../../../src/Traits/JsonTrait.php#L15-L18)

static · Returns `array`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonDecodeObject`](../../../src/Traits/JsonTrait.php#L23-L26)

static · Returns `stdClass`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonEncode`](../../../src/Traits/JsonTrait.php#L32-L38)

static · Returns `string`

**Parameters:**

- `$data`: `mixed`

**Throws:** `BaseJsonException`

---

## MerkleLeaf

**class** `FediE2EE\PKDServer\Tables\Records\MerkleLeaf`

**File:** [`src/Tables/Records/MerkleLeaf.php`](../../../src/Tables/Records/MerkleLeaf.php)

Abstraction for a row in the MerkleState table

**Uses:** `FediE2EE\PKDServer\Traits\TableRecordTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$contents` | `string` | (readonly)  |
| `$contentHash` | `string` | (readonly)  |
| `$signature` | `string` | (readonly)  |
| `$publicKeyHash` | `string` | (readonly)  |
| `$inclusionProof` | `?FediE2EE\PKD\Crypto\Merkle\InclusionProof` |  |
| `$created` | `string` | (readonly)  |
| `$wrappedKeys` | `?string` |  |
| `$primaryKey` | `?int` |  |
| `$symmetricKeys` | `array` |  |

### Methods

#### [`__construct`](../../../src/Tables/Records/MerkleLeaf.php#L43-L54)

Returns `void`

**Parameters:**

- `$contents`: `string`
- `$contentHash`: `string`
- `$signature`: `string`
- `$publicKeyHash`: `string`
- `$inclusionProof`: `?FediE2EE\PKD\Crypto\Merkle\InclusionProof` = null
- `$created`: `string` = ''
- `$wrappedKeys`: `?string` = null
- `$primaryKey`: `?int` = null

#### [`from`](../../../src/Tables/Records/MerkleLeaf.php#L66-L84)

static · Returns `self`

**Parameters:**

- `$contents`: `string`
- `$sk`: `FediE2EE\PKD\Crypto\SecretKey|FediE2EE\PKDServer\Dependency\SigningKeys`
- `$rewrappedKeys`: `?string` = null

**Throws:** `BundleException`, `CryptoException`, `InputException`, `MLDSAInternalException`, `NotImplementedException`, `PQCryptoCompatException`, `RandomException`, `SodiumException`

#### [`fromPayload`](../../../src/Tables/Records/MerkleLeaf.php#L99-L109)

static **API** · Returns `self`

**Parameters:**

- `$payload`: `FediE2EE\PKDServer\Protocol\Payload`
- `$sk`: `FediE2EE\PKD\Crypto\SecretKey|FediE2EE\PKDServer\Dependency\SigningKeys`
- `$rewrappedKeys`: `?string` = null

**Throws:** `BundleException`, `CryptoException`, `InputException`, `MLDSAInternalException`, `NotImplementedException`, `PQCryptoCompatException`, `RandomException`, `SodiumException`, `JsonException`

#### [`setPrimaryKey`](../../../src/Tables/Records/MerkleLeaf.php#L111-L115)

Returns `static`

**Parameters:**

- `$primary`: `?int`

#### [`getContents`](../../../src/Tables/Records/MerkleLeaf.php#L120-L123)

Returns `array`

#### [`getInclusionProof`](../../../src/Tables/Records/MerkleLeaf.php#L128-L131)

**API** · Returns `?FediE2EE\PKD\Crypto\Merkle\InclusionProof`

#### [`getSignature`](../../../src/Tables/Records/MerkleLeaf.php#L133-L136)

Returns `string`

#### [`proofFields`](../../../src/Tables/Records/MerkleLeaf.php#L143-L154)

static · Returns `array`

**Parameters:**

- `$entry`: `string`
- `$recordRoot`: `string`
- `$tree`: `FediE2EE\PKD\Crypto\Merkle\IncrementalTree`

**Throws:** `CryptoException`, `SodiumException`

#### [`serializeForMerkle`](../../../src/Tables/Records/MerkleLeaf.php#L160-L167)

Returns `string`

**Throws:** `CryptoException`, `SodiumException`

#### [`hasPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L36-L39)

Returns `bool`

#### [`getPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L45-L51)

Returns `int`

**Throws:** `TableException`

#### [`attachSymmetricKey`](../../../src/Traits/TableRecordTrait.php#L57-L67)

Returns `self`

**Parameters:**

- `$property`: `string`
- `$key`: `FediE2EE\PKD\Crypto\SymmetricKey`

**Throws:** `TableException`

#### [`getSymmetricKeyForProperty`](../../../src/Traits/TableRecordTrait.php#L73-L82)

Returns `FediE2EE\PKD\Crypto\SymmetricKey`

**Parameters:**

- `$property`: `string`

**Throws:** `TableException`

#### [`getSymmetricKeys`](../../../src/Traits/TableRecordTrait.php#L87-L90)

Returns `array`

#### [`getRfc9421PublicKeys`](../../../src/Traits/TableRecordTrait.php#L106-L109)

Returns `FediE2EE\PKD\Crypto\PublicKey`

Fetch the RFC 9421 public keys for an actor.

If multiple are returned (e.g., via FEP-521a), this will cycle through them until the first Ed25519 or ML-DSA-44 public key is found. We do not support JWS, RSA, or ECDSA keys.

**Parameters:**

- `$actorId`: `string`

**Throws:** `CryptoException`, `FetchException`, `InvalidArgumentException`, `SodiumException`

#### [`jsonDecode`](../../../src/Traits/JsonTrait.php#L15-L18)

static · Returns `array`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonDecodeObject`](../../../src/Traits/JsonTrait.php#L23-L26)

static · Returns `stdClass`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonEncode`](../../../src/Traits/JsonTrait.php#L32-L38)

static · Returns `string`

**Parameters:**

- `$data`: `mixed`

**Throws:** `BaseJsonException`

---

## Peer

**class** `FediE2EE\PKDServer\Tables\Records\Peer`

**File:** [`src/Tables/Records/Peer.php`](../../../src/Tables/Records/Peer.php)

**Uses:** `FediE2EE\PKDServer\Traits\TableRecordTrait`, `FediE2EE\PKD\Crypto\UtilTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$hostname` | `string` |  |
| `$uniqueId` | `string` |  |
| `$publicKey` | `FediE2EE\PKD\Crypto\PublicKey` |  |
| `$tree` | `FediE2EE\PKD\Crypto\Merkle\IncrementalTree` |  |
| `$latestRoot` | `string` |  |
| `$cosign` | `bool` |  |
| `$replicate` | `bool` |  |
| `$created` | `DateTimeImmutable` |  |
| `$modified` | `DateTimeImmutable` |  |
| `$wrapConfig` | `?FediE2EE\PKDServer\Protocol\RewrapConfig` |  |
| `$primaryKey` | `?int` |  |
| `$symmetricKeys` | `array` |  |

### Methods

#### [`__construct`](../../../src/Tables/Records/Peer.php#L29-L43)

Returns `void`

**Parameters:**

- `$hostname`: `string`
- `$uniqueId`: `string`
- `$publicKey`: `FediE2EE\PKD\Crypto\PublicKey`
- `$tree`: `FediE2EE\PKD\Crypto\Merkle\IncrementalTree`
- `$latestRoot`: `string`
- `$cosign`: `bool`
- `$replicate`: `bool`
- `$created`: `DateTimeImmutable`
- `$modified`: `DateTimeImmutable`
- `$wrapConfig`: `?FediE2EE\PKDServer\Protocol\RewrapConfig` = null
- `$primaryKey`: `?int` = null

#### [`logUrl`](../../../src/Tables/Records/Peer.php#L45-L50)

Returns `string`

#### [`toArray`](../../../src/Tables/Records/Peer.php#L58-L84)

Returns `array`

**Throws:** `BaseJsonException`, `JsonException`

#### [`hasPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L36-L39)

Returns `bool`

#### [`getPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L45-L51)

Returns `int`

**Throws:** `TableException`

#### [`attachSymmetricKey`](../../../src/Traits/TableRecordTrait.php#L57-L67)

Returns `self`

**Parameters:**

- `$property`: `string`
- `$key`: `FediE2EE\PKD\Crypto\SymmetricKey`

**Throws:** `TableException`

#### [`getSymmetricKeyForProperty`](../../../src/Traits/TableRecordTrait.php#L73-L82)

Returns `FediE2EE\PKD\Crypto\SymmetricKey`

**Parameters:**

- `$property`: `string`

**Throws:** `TableException`

#### [`getSymmetricKeys`](../../../src/Traits/TableRecordTrait.php#L87-L90)

Returns `array`

#### [`getRfc9421PublicKeys`](../../../src/Traits/TableRecordTrait.php#L106-L109)

Returns `FediE2EE\PKD\Crypto\PublicKey`

Fetch the RFC 9421 public keys for an actor.

If multiple are returned (e.g., via FEP-521a), this will cycle through them until the first Ed25519 or ML-DSA-44 public key is found. We do not support JWS, RSA, or ECDSA keys.

**Parameters:**

- `$actorId`: `string`

**Throws:** `CryptoException`, `FetchException`, `InvalidArgumentException`, `SodiumException`

#### [`jsonDecode`](../../../src/Traits/JsonTrait.php#L15-L18)

static · Returns `array`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonDecodeObject`](../../../src/Traits/JsonTrait.php#L23-L26)

static · Returns `stdClass`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonEncode`](../../../src/Traits/JsonTrait.php#L32-L38)

static · Returns `string`

**Parameters:**

- `$data`: `mixed`

**Throws:** `BaseJsonException`

#### `assertAllArrayKeysExist`

static · Returns `void`

This method throws an InputException if any of the expected keys are absent.

It does not return anything.

**Parameters:**

- `$target`: `array`
- `...$arrayKeys`: `string`

**Throws:** `InputException`

#### `allArrayKeysExist`

static · Returns `bool`

This method returns true if every expected array key is found in the target array.

Otherwise, it returns false. This is useful for input validation.

**Parameters:**

- `$target`: `array`
- `...$arrayKeys`: `string`

#### `assertKeyIsAllowed`

static · Returns `void`

Throw an exception if someone attempts to misuse a more broadly acceptable {secret,public} key

for the Public Key Directory protocol (which is more narrowly focused in what it accepts)

**Parameters:**

- `$key`: `FediE2EE\PKD\Crypto\SecretKey|FediE2EE\PKD\Crypto\PublicKey`
- `$version`: `?FediE2EE\PKD\Crypto\Enums\ProtocolVersion` = null

**Throws:** `CryptoException`

#### `constantTimeSelect`

Returns `string`

This is a constant-time conditional select. It should be read like a ternary operation.

$result = ClassWithTrait::constantTimeSelect(1, $left, $right); -> $result === $left. $result = ClassWithTrait::constantTimeSelect(0, $left, $right); -> $result === $right.

**Parameters:**

- `$select`: `int`
- `$left`: `string`
- `$right`: `string`

**Throws:** `CryptoException`

#### `dos2unix`

static · Returns `string`

Normalize line-endings to UNIX-style (LF rather than CRLF).

This is mostly used for PEM-encoded strings.

**Parameters:**

- `$in`: `string`

#### `preAuthEncode`

static · Returns `string`

This is an implementation of PAE() from PASETO. It encodes an array of strings into a flat string consisting of:

1. The number of pieces. 2. For each piece: 1. The length of the piece (in bytes). 2. The contents of the piece. This allows multipart messages to have an injective canonical representation before passing ot a hash function (or other cryptographic function).

**Parameters:**

- `$pieces`: `array`

#### `sortByKey`

static · Returns `void`

This sorts the target array in-place, by its keys, including child arrays.

Used for ensuring arrays are sorted before JSON encoding.

**Parameters:**

- `$arr`: `array`

#### `LE64`

static · Returns `string`

Mostly used by preAuthEncode() above. This packs an integer as 8 bytes.

**Parameters:**

- `$n`: `int`

#### `stringToByteArray`

Returns `array`

Get an array of bytes representing the input string.

**Parameters:**

- `$str`: `string`

#### `stripNewlines`

static · Returns `string`

Strip all newlines (CR, LF) characters from a string.

**Parameters:**

- `$input`: `string`

---

## ReplicaActor

**final class** `FediE2EE\PKDServer\Tables\Records\ReplicaActor`

**File:** [`src/Tables/Records/ReplicaActor.php`](../../../src/Tables/Records/ReplicaActor.php)

**Uses:** `FediE2EE\PKDServer\Traits\TableRecordTrait`, `FediE2EE\PKD\Crypto\UtilTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$actorID` | `string` |  |
| `$rfc9421pk` | `?FediE2EE\PKD\Crypto\PublicKey` |  |
| `$fireProof` | `bool` |  |
| `$primaryKey` | `?int` |  |
| `$symmetricKeys` | `array` |  |

### Methods

#### [`__construct`](../../../src/Tables/Records/ReplicaActor.php#L18-L25)

Returns `void`

**Parameters:**

- `$actorID`: `string`
- `$rfc9421pk`: `?FediE2EE\PKD\Crypto\PublicKey` = null
- `$fireProof`: `bool` = false
- `$primaryKey`: `?int` = null

#### [`toArray`](../../../src/Tables/Records/ReplicaActor.php#L30-L37)

Returns `array`

#### [`hasPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L36-L39)

Returns `bool`

#### [`getPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L45-L51)

Returns `int`

**Throws:** `TableException`

#### [`attachSymmetricKey`](../../../src/Traits/TableRecordTrait.php#L57-L67)

Returns `self`

**Parameters:**

- `$property`: `string`
- `$key`: `FediE2EE\PKD\Crypto\SymmetricKey`

**Throws:** `TableException`

#### [`getSymmetricKeyForProperty`](../../../src/Traits/TableRecordTrait.php#L73-L82)

Returns `FediE2EE\PKD\Crypto\SymmetricKey`

**Parameters:**

- `$property`: `string`

**Throws:** `TableException`

#### [`getSymmetricKeys`](../../../src/Traits/TableRecordTrait.php#L87-L90)

Returns `array`

#### [`getRfc9421PublicKeys`](../../../src/Traits/TableRecordTrait.php#L106-L109)

Returns `FediE2EE\PKD\Crypto\PublicKey`

Fetch the RFC 9421 public keys for an actor.

If multiple are returned (e.g., via FEP-521a), this will cycle through them until the first Ed25519 or ML-DSA-44 public key is found. We do not support JWS, RSA, or ECDSA keys.

**Parameters:**

- `$actorId`: `string`

**Throws:** `CryptoException`, `FetchException`, `InvalidArgumentException`, `SodiumException`

#### [`jsonDecode`](../../../src/Traits/JsonTrait.php#L15-L18)

static · Returns `array`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonDecodeObject`](../../../src/Traits/JsonTrait.php#L23-L26)

static · Returns `stdClass`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonEncode`](../../../src/Traits/JsonTrait.php#L32-L38)

static · Returns `string`

**Parameters:**

- `$data`: `mixed`

**Throws:** `BaseJsonException`

#### `assertAllArrayKeysExist`

static · Returns `void`

This method throws an InputException if any of the expected keys are absent.

It does not return anything.

**Parameters:**

- `$target`: `array`
- `...$arrayKeys`: `string`

**Throws:** `InputException`

#### `allArrayKeysExist`

static · Returns `bool`

This method returns true if every expected array key is found in the target array.

Otherwise, it returns false. This is useful for input validation.

**Parameters:**

- `$target`: `array`
- `...$arrayKeys`: `string`

#### `assertKeyIsAllowed`

static · Returns `void`

Throw an exception if someone attempts to misuse a more broadly acceptable {secret,public} key

for the Public Key Directory protocol (which is more narrowly focused in what it accepts)

**Parameters:**

- `$key`: `FediE2EE\PKD\Crypto\SecretKey|FediE2EE\PKD\Crypto\PublicKey`
- `$version`: `?FediE2EE\PKD\Crypto\Enums\ProtocolVersion` = null

**Throws:** `CryptoException`

#### `constantTimeSelect`

Returns `string`

This is a constant-time conditional select. It should be read like a ternary operation.

$result = ClassWithTrait::constantTimeSelect(1, $left, $right); -> $result === $left. $result = ClassWithTrait::constantTimeSelect(0, $left, $right); -> $result === $right.

**Parameters:**

- `$select`: `int`
- `$left`: `string`
- `$right`: `string`

**Throws:** `CryptoException`

#### `dos2unix`

static · Returns `string`

Normalize line-endings to UNIX-style (LF rather than CRLF).

This is mostly used for PEM-encoded strings.

**Parameters:**

- `$in`: `string`

#### `preAuthEncode`

static · Returns `string`

This is an implementation of PAE() from PASETO. It encodes an array of strings into a flat string consisting of:

1. The number of pieces. 2. For each piece: 1. The length of the piece (in bytes). 2. The contents of the piece. This allows multipart messages to have an injective canonical representation before passing ot a hash function (or other cryptographic function).

**Parameters:**

- `$pieces`: `array`

#### `sortByKey`

static · Returns `void`

This sorts the target array in-place, by its keys, including child arrays.

Used for ensuring arrays are sorted before JSON encoding.

**Parameters:**

- `$arr`: `array`

#### `LE64`

static · Returns `string`

Mostly used by preAuthEncode() above. This packs an integer as 8 bytes.

**Parameters:**

- `$n`: `int`

#### `stringToByteArray`

Returns `array`

Get an array of bytes representing the input string.

**Parameters:**

- `$str`: `string`

#### `stripNewlines`

static · Returns `string`

Strip all newlines (CR, LF) characters from a string.

**Parameters:**

- `$input`: `string`

---

## ReplicaAuxDatum

**final class** `FediE2EE\PKDServer\Tables\Records\ReplicaAuxDatum`

**File:** [`src/Tables/Records/ReplicaAuxDatum.php`](../../../src/Tables/Records/ReplicaAuxDatum.php)

**Uses:** `FediE2EE\PKDServer\Traits\TableRecordTrait`, `FediE2EE\PKD\Crypto\UtilTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$peer` | `FediE2EE\PKDServer\Tables\Records\Peer` |  |
| `$actor` | `FediE2EE\PKDServer\Tables\Records\ReplicaActor` |  |
| `$auxDataType` | `string` |  |
| `$auxData` | `string` |  |
| `$trusted` | `bool` |  |
| `$insertLeaf` | `FediE2EE\PKDServer\Tables\Records\ReplicaLeaf` |  |
| `$revokeLeaf` | `?FediE2EE\PKDServer\Tables\Records\ReplicaLeaf` |  |
| `$primaryKey` | `?int` |  |
| `$symmetricKeys` | `array` |  |

### Methods

#### [`__construct`](../../../src/Tables/Records/ReplicaAuxDatum.php#L16-L27)

Returns `void`

**Parameters:**

- `$peer`: `FediE2EE\PKDServer\Tables\Records\Peer`
- `$actor`: `FediE2EE\PKDServer\Tables\Records\ReplicaActor`
- `$auxDataType`: `string`
- `$auxData`: `string`
- `$trusted`: `bool`
- `$insertLeaf`: `FediE2EE\PKDServer\Tables\Records\ReplicaLeaf`
- `$revokeLeaf`: `?FediE2EE\PKDServer\Tables\Records\ReplicaLeaf` = null
- `$primaryKey`: `?int` = null

#### [`hasPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L36-L39)

Returns `bool`

#### [`getPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L45-L51)

Returns `int`

**Throws:** `TableException`

#### [`attachSymmetricKey`](../../../src/Traits/TableRecordTrait.php#L57-L67)

Returns `self`

**Parameters:**

- `$property`: `string`
- `$key`: `FediE2EE\PKD\Crypto\SymmetricKey`

**Throws:** `TableException`

#### [`getSymmetricKeyForProperty`](../../../src/Traits/TableRecordTrait.php#L73-L82)

Returns `FediE2EE\PKD\Crypto\SymmetricKey`

**Parameters:**

- `$property`: `string`

**Throws:** `TableException`

#### [`getSymmetricKeys`](../../../src/Traits/TableRecordTrait.php#L87-L90)

Returns `array`

#### [`getRfc9421PublicKeys`](../../../src/Traits/TableRecordTrait.php#L106-L109)

Returns `FediE2EE\PKD\Crypto\PublicKey`

Fetch the RFC 9421 public keys for an actor.

If multiple are returned (e.g., via FEP-521a), this will cycle through them until the first Ed25519 or ML-DSA-44 public key is found. We do not support JWS, RSA, or ECDSA keys.

**Parameters:**

- `$actorId`: `string`

**Throws:** `CryptoException`, `FetchException`, `InvalidArgumentException`, `SodiumException`

#### [`jsonDecode`](../../../src/Traits/JsonTrait.php#L15-L18)

static · Returns `array`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonDecodeObject`](../../../src/Traits/JsonTrait.php#L23-L26)

static · Returns `stdClass`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonEncode`](../../../src/Traits/JsonTrait.php#L32-L38)

static · Returns `string`

**Parameters:**

- `$data`: `mixed`

**Throws:** `BaseJsonException`

#### `assertAllArrayKeysExist`

static · Returns `void`

This method throws an InputException if any of the expected keys are absent.

It does not return anything.

**Parameters:**

- `$target`: `array`
- `...$arrayKeys`: `string`

**Throws:** `InputException`

#### `allArrayKeysExist`

static · Returns `bool`

This method returns true if every expected array key is found in the target array.

Otherwise, it returns false. This is useful for input validation.

**Parameters:**

- `$target`: `array`
- `...$arrayKeys`: `string`

#### `assertKeyIsAllowed`

static · Returns `void`

Throw an exception if someone attempts to misuse a more broadly acceptable {secret,public} key

for the Public Key Directory protocol (which is more narrowly focused in what it accepts)

**Parameters:**

- `$key`: `FediE2EE\PKD\Crypto\SecretKey|FediE2EE\PKD\Crypto\PublicKey`
- `$version`: `?FediE2EE\PKD\Crypto\Enums\ProtocolVersion` = null

**Throws:** `CryptoException`

#### `constantTimeSelect`

Returns `string`

This is a constant-time conditional select. It should be read like a ternary operation.

$result = ClassWithTrait::constantTimeSelect(1, $left, $right); -> $result === $left. $result = ClassWithTrait::constantTimeSelect(0, $left, $right); -> $result === $right.

**Parameters:**

- `$select`: `int`
- `$left`: `string`
- `$right`: `string`

**Throws:** `CryptoException`

#### `dos2unix`

static · Returns `string`

Normalize line-endings to UNIX-style (LF rather than CRLF).

This is mostly used for PEM-encoded strings.

**Parameters:**

- `$in`: `string`

#### `preAuthEncode`

static · Returns `string`

This is an implementation of PAE() from PASETO. It encodes an array of strings into a flat string consisting of:

1. The number of pieces. 2. For each piece: 1. The length of the piece (in bytes). 2. The contents of the piece. This allows multipart messages to have an injective canonical representation before passing ot a hash function (or other cryptographic function).

**Parameters:**

- `$pieces`: `array`

#### `sortByKey`

static · Returns `void`

This sorts the target array in-place, by its keys, including child arrays.

Used for ensuring arrays are sorted before JSON encoding.

**Parameters:**

- `$arr`: `array`

#### `LE64`

static · Returns `string`

Mostly used by preAuthEncode() above. This packs an integer as 8 bytes.

**Parameters:**

- `$n`: `int`

#### `stringToByteArray`

Returns `array`

Get an array of bytes representing the input string.

**Parameters:**

- `$str`: `string`

#### `stripNewlines`

static · Returns `string`

Strip all newlines (CR, LF) characters from a string.

**Parameters:**

- `$input`: `string`

---

## ReplicaLeaf

**final class** `FediE2EE\PKDServer\Tables\Records\ReplicaLeaf`

**File:** [`src/Tables/Records/ReplicaLeaf.php`](../../../src/Tables/Records/ReplicaLeaf.php)

**Uses:** `FediE2EE\PKDServer\Traits\TableRecordTrait`, `FediE2EE\PKD\Crypto\UtilTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$root` | `string` |  |
| `$publicKeyHash` | `string` |  |
| `$contentHash` | `string` |  |
| `$signature` | `string` |  |
| `$contents` | `string` |  |
| `$cosignature` | `string` |  |
| `$inclusionProof` | `?FediE2EE\PKD\Crypto\Merkle\InclusionProof` |  |
| `$created` | `string` | (readonly)  |
| `$replicated` | `string` | (readonly)  |
| `$primaryKey` | `?int` |  |
| `$symmetricKeys` | `array` |  |

### Methods

#### [`__construct`](../../../src/Tables/Records/ReplicaLeaf.php#L27-L40)

Returns `void`

**Parameters:**

- `$root`: `string`
- `$publicKeyHash`: `string`
- `$contentHash`: `string`
- `$signature`: `string`
- `$contents`: `string`
- `$cosignature`: `string`
- `$inclusionProof`: `?FediE2EE\PKD\Crypto\Merkle\InclusionProof` = null
- `$created`: `string` = ''
- `$replicated`: `string` = ''
- `$primaryKey`: `?int` = null

#### [`toArray`](../../../src/Tables/Records/ReplicaLeaf.php#L46-L70)

Returns `array`

**Throws:** `JsonException`

#### [`serializeForMerkle`](../../../src/Tables/Records/ReplicaLeaf.php#L78-L85)

**API** · Returns `string`

**Throws:** `SodiumException`, `CryptoException`

#### [`hasPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L36-L39)

Returns `bool`

#### [`getPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L45-L51)

Returns `int`

**Throws:** `TableException`

#### [`attachSymmetricKey`](../../../src/Traits/TableRecordTrait.php#L57-L67)

Returns `self`

**Parameters:**

- `$property`: `string`
- `$key`: `FediE2EE\PKD\Crypto\SymmetricKey`

**Throws:** `TableException`

#### [`getSymmetricKeyForProperty`](../../../src/Traits/TableRecordTrait.php#L73-L82)

Returns `FediE2EE\PKD\Crypto\SymmetricKey`

**Parameters:**

- `$property`: `string`

**Throws:** `TableException`

#### [`getSymmetricKeys`](../../../src/Traits/TableRecordTrait.php#L87-L90)

Returns `array`

#### [`getRfc9421PublicKeys`](../../../src/Traits/TableRecordTrait.php#L106-L109)

Returns `FediE2EE\PKD\Crypto\PublicKey`

Fetch the RFC 9421 public keys for an actor.

If multiple are returned (e.g., via FEP-521a), this will cycle through them until the first Ed25519 or ML-DSA-44 public key is found. We do not support JWS, RSA, or ECDSA keys.

**Parameters:**

- `$actorId`: `string`

**Throws:** `CryptoException`, `FetchException`, `InvalidArgumentException`, `SodiumException`

#### [`jsonDecode`](../../../src/Traits/JsonTrait.php#L15-L18)

static · Returns `array`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonDecodeObject`](../../../src/Traits/JsonTrait.php#L23-L26)

static · Returns `stdClass`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonEncode`](../../../src/Traits/JsonTrait.php#L32-L38)

static · Returns `string`

**Parameters:**

- `$data`: `mixed`

**Throws:** `BaseJsonException`

#### `assertAllArrayKeysExist`

static · Returns `void`

This method throws an InputException if any of the expected keys are absent.

It does not return anything.

**Parameters:**

- `$target`: `array`
- `...$arrayKeys`: `string`

**Throws:** `InputException`

#### `allArrayKeysExist`

static · Returns `bool`

This method returns true if every expected array key is found in the target array.

Otherwise, it returns false. This is useful for input validation.

**Parameters:**

- `$target`: `array`
- `...$arrayKeys`: `string`

#### `assertKeyIsAllowed`

static · Returns `void`

Throw an exception if someone attempts to misuse a more broadly acceptable {secret,public} key

for the Public Key Directory protocol (which is more narrowly focused in what it accepts)

**Parameters:**

- `$key`: `FediE2EE\PKD\Crypto\SecretKey|FediE2EE\PKD\Crypto\PublicKey`
- `$version`: `?FediE2EE\PKD\Crypto\Enums\ProtocolVersion` = null

**Throws:** `CryptoException`

#### `constantTimeSelect`

Returns `string`

This is a constant-time conditional select. It should be read like a ternary operation.

$result = ClassWithTrait::constantTimeSelect(1, $left, $right); -> $result === $left. $result = ClassWithTrait::constantTimeSelect(0, $left, $right); -> $result === $right.

**Parameters:**

- `$select`: `int`
- `$left`: `string`
- `$right`: `string`

**Throws:** `CryptoException`

#### `dos2unix`

static · Returns `string`

Normalize line-endings to UNIX-style (LF rather than CRLF).

This is mostly used for PEM-encoded strings.

**Parameters:**

- `$in`: `string`

#### `preAuthEncode`

static · Returns `string`

This is an implementation of PAE() from PASETO. It encodes an array of strings into a flat string consisting of:

1. The number of pieces. 2. For each piece: 1. The length of the piece (in bytes). 2. The contents of the piece. This allows multipart messages to have an injective canonical representation before passing ot a hash function (or other cryptographic function).

**Parameters:**

- `$pieces`: `array`

#### `sortByKey`

static · Returns `void`

This sorts the target array in-place, by its keys, including child arrays.

Used for ensuring arrays are sorted before JSON encoding.

**Parameters:**

- `$arr`: `array`

#### `LE64`

static · Returns `string`

Mostly used by preAuthEncode() above. This packs an integer as 8 bytes.

**Parameters:**

- `$n`: `int`

#### `stringToByteArray`

Returns `array`

Get an array of bytes representing the input string.

**Parameters:**

- `$str`: `string`

#### `stripNewlines`

static · Returns `string`

Strip all newlines (CR, LF) characters from a string.

**Parameters:**

- `$input`: `string`

---

## ReplicaPublicKey

**final class** `FediE2EE\PKDServer\Tables\Records\ReplicaPublicKey`

**File:** [`src/Tables/Records/ReplicaPublicKey.php`](../../../src/Tables/Records/ReplicaPublicKey.php)

**Uses:** `FediE2EE\PKDServer\Traits\TableRecordTrait`, `FediE2EE\PKD\Crypto\UtilTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$peer` | `FediE2EE\PKDServer\Tables\Records\Peer` |  |
| `$actor` | `FediE2EE\PKDServer\Tables\Records\ReplicaActor` |  |
| `$publicKey` | `FediE2EE\PKD\Crypto\PublicKey` |  |
| `$trusted` | `bool` |  |
| `$insertLeaf` | `FediE2EE\PKDServer\Tables\Records\ReplicaLeaf` |  |
| `$revokeLeaf` | `?FediE2EE\PKDServer\Tables\Records\ReplicaLeaf` |  |
| `$keyID` | `?string` |  |
| `$primaryKey` | `?int` |  |
| `$symmetricKeys` | `array` |  |

### Methods

#### [`__construct`](../../../src/Tables/Records/ReplicaPublicKey.php#L19-L30)

Returns `void`

**Parameters:**

- `$peer`: `FediE2EE\PKDServer\Tables\Records\Peer`
- `$actor`: `FediE2EE\PKDServer\Tables\Records\ReplicaActor`
- `$publicKey`: `FediE2EE\PKD\Crypto\PublicKey`
- `$trusted`: `bool`
- `$insertLeaf`: `FediE2EE\PKDServer\Tables\Records\ReplicaLeaf`
- `$revokeLeaf`: `?FediE2EE\PKDServer\Tables\Records\ReplicaLeaf` = null
- `$keyID`: `?string` = null
- `$primaryKey`: `?int` = null

#### [`hasPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L36-L39)

Returns `bool`

#### [`getPrimaryKey`](../../../src/Traits/TableRecordTrait.php#L45-L51)

Returns `int`

**Throws:** `TableException`

#### [`attachSymmetricKey`](../../../src/Traits/TableRecordTrait.php#L57-L67)

Returns `self`

**Parameters:**

- `$property`: `string`
- `$key`: `FediE2EE\PKD\Crypto\SymmetricKey`

**Throws:** `TableException`

#### [`getSymmetricKeyForProperty`](../../../src/Traits/TableRecordTrait.php#L73-L82)

Returns `FediE2EE\PKD\Crypto\SymmetricKey`

**Parameters:**

- `$property`: `string`

**Throws:** `TableException`

#### [`getSymmetricKeys`](../../../src/Traits/TableRecordTrait.php#L87-L90)

Returns `array`

#### [`getRfc9421PublicKeys`](../../../src/Traits/TableRecordTrait.php#L106-L109)

Returns `FediE2EE\PKD\Crypto\PublicKey`

Fetch the RFC 9421 public keys for an actor.

If multiple are returned (e.g., via FEP-521a), this will cycle through them until the first Ed25519 or ML-DSA-44 public key is found. We do not support JWS, RSA, or ECDSA keys.

**Parameters:**

- `$actorId`: `string`

**Throws:** `CryptoException`, `FetchException`, `InvalidArgumentException`, `SodiumException`

#### [`jsonDecode`](../../../src/Traits/JsonTrait.php#L15-L18)

static · Returns `array`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonDecodeObject`](../../../src/Traits/JsonTrait.php#L23-L26)

static · Returns `stdClass`

**Parameters:**

- `$json`: `string`

**Throws:** `BaseJsonException`

#### [`jsonEncode`](../../../src/Traits/JsonTrait.php#L32-L38)

static · Returns `string`

**Parameters:**

- `$data`: `mixed`

**Throws:** `BaseJsonException`

#### `assertAllArrayKeysExist`

static · Returns `void`

This method throws an InputException if any of the expected keys are absent.

It does not return anything.

**Parameters:**

- `$target`: `array`
- `...$arrayKeys`: `string`

**Throws:** `InputException`

#### `allArrayKeysExist`

static · Returns `bool`

This method returns true if every expected array key is found in the target array.

Otherwise, it returns false. This is useful for input validation.

**Parameters:**

- `$target`: `array`
- `...$arrayKeys`: `string`

#### `assertKeyIsAllowed`

static · Returns `void`

Throw an exception if someone attempts to misuse a more broadly acceptable {secret,public} key

for the Public Key Directory protocol (which is more narrowly focused in what it accepts)

**Parameters:**

- `$key`: `FediE2EE\PKD\Crypto\SecretKey|FediE2EE\PKD\Crypto\PublicKey`
- `$version`: `?FediE2EE\PKD\Crypto\Enums\ProtocolVersion` = null

**Throws:** `CryptoException`

#### `constantTimeSelect`

Returns `string`

This is a constant-time conditional select. It should be read like a ternary operation.

$result = ClassWithTrait::constantTimeSelect(1, $left, $right); -> $result === $left. $result = ClassWithTrait::constantTimeSelect(0, $left, $right); -> $result === $right.

**Parameters:**

- `$select`: `int`
- `$left`: `string`
- `$right`: `string`

**Throws:** `CryptoException`

#### `dos2unix`

static · Returns `string`

Normalize line-endings to UNIX-style (LF rather than CRLF).

This is mostly used for PEM-encoded strings.

**Parameters:**

- `$in`: `string`

#### `preAuthEncode`

static · Returns `string`

This is an implementation of PAE() from PASETO. It encodes an array of strings into a flat string consisting of:

1. The number of pieces. 2. For each piece: 1. The length of the piece (in bytes). 2. The contents of the piece. This allows multipart messages to have an injective canonical representation before passing ot a hash function (or other cryptographic function).

**Parameters:**

- `$pieces`: `array`

#### `sortByKey`

static · Returns `void`

This sorts the target array in-place, by its keys, including child arrays.

Used for ensuring arrays are sorted before JSON encoding.

**Parameters:**

- `$arr`: `array`

#### `LE64`

static · Returns `string`

Mostly used by preAuthEncode() above. This packs an integer as 8 bytes.

**Parameters:**

- `$n`: `int`

#### `stringToByteArray`

Returns `array`

Get an array of bytes representing the input string.

**Parameters:**

- `$str`: `string`

#### `stripNewlines`

static · Returns `string`

Strip all newlines (CR, LF) characters from a string.

**Parameters:**

- `$input`: `string`

---

