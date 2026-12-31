# Protocol

Namespace: `FediE2EE\PKDServer\Protocol`

## Classes

- [KeyWrapping](#keywrapping) - class
- [Payload](#payload) - class
- [ReplayState](#replaystate) - class
- [RewrapConfig](#rewrapconfig) - class

---

## KeyWrapping

**class** `FediE2EE\PKDServer\Protocol\KeyWrapping`

**File:** [`src/Protocol/KeyWrapping.php`](../../../src/Protocol/KeyWrapping.php)

**Uses:** `FediE2EE\PKDServer\Traits\ConfigTrait`, `FediE2EE\PKD\Crypto\UtilTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$config` | `?FediE2EE\PKDServer\ServerConfig` |  |

### Methods

#### [`__construct`](../../../src/Protocol/KeyWrapping.php#L47-L53)

Returns `void`

**Parameters:**

- `$config`: `?FediE2EE\PKDServer\ServerConfig` = null

**Throws:** `DependencyException`

#### [`rewrapSymmetricKeys`](../../../src/Protocol/KeyWrapping.php#L67-L97)

Returns `void`

Initiate a rewrapping of the symmetric keys associated with a record.

**Parameters:**

- `$merkleRoot`: `string`
- `$keyMap`: `?FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap` = null

**Throws:** `CacheException`, `CryptoException`, `DateMalformedStringException`, `DependencyException`, `HPKEException`, `JsonException`, `SodiumException`, `TableException`

#### [`retrieveLocalWrappedKeys`](../../../src/Protocol/KeyWrapping.php#L105-L116)

Returns `FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap`

**Parameters:**

- `$merkleRoot`: `string`

**Throws:** `CryptoException`, `HPKEException`, `JsonException`, `TableException`

#### [`hpkeWrapSymmetricKeys`](../../../src/Protocol/KeyWrapping.php#L122-L128)

Returns `string`

**Parameters:**

- `$keyMap`: `FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap`

**Throws:** `BaseJsonException`, `HPKEException`

#### [`hpkeUnwrap`](../../../src/Protocol/KeyWrapping.php#L133-L147)

Returns `string`

**Parameters:**

- `$ciphertext`: `string`

**Throws:** `HPKEException`

#### [`serializeKeyMap`](../../../src/Protocol/KeyWrapping.php#L152-L166)

Returns `string`

**Parameters:**

- `$keyMap`: `FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap`

**Throws:** `BaseJsonException`

#### [`deserializeKeyMap`](../../../src/Protocol/KeyWrapping.php#L172-L186)

Returns `FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap`

**Parameters:**

- `$plaintextJsonString`: `string`

**Throws:** `CryptoException`, `JsonException`

#### [`decryptAndGetRewrapped`](../../../src/Protocol/KeyWrapping.php#L202-L216)

Returns `array`

Usage:

[$message, $rewrappedKeys] = $keyWrapping->decryptAndRewrapp

**Parameters:**

- `$merkleRoot`: `string`
- `$wrappedKeys`: `?string` = null

**Throws:** `BaseJsonException`, `CryptoException`, `HPKEException`, `InputException`, `JsonException`, `NotImplementedException`, `TableException`

#### [`unwrapLocalMessage`](../../../src/Protocol/KeyWrapping.php#L227-L262)

Returns `?array`

**Parameters:**

- `$encryptedMessage`: `string`
- `$wrappedKeys`: `?string`

**Throws:** `BaseJsonException`, `CryptoException`, `HPKEException`, `JsonException`, `NotImplementedException`, `TableException`

#### [`getRewrappedFor`](../../../src/Protocol/KeyWrapping.php#L268-L299)

Returns `array`

**Parameters:**

- `$merkleRoot`: `string`

**Throws:** `InputException`

#### [`appCache`](../../../src/Traits/ConfigTrait.php#L46-L49)

Returns `FediE2EE\PKDServer\AppCache`

**Parameters:**

- `$namespace`: `string`
- `$defaultTTL`: `int` = 60

**Throws:** `DependencyException`

#### [`table`](../../../src/Traits/ConfigTrait.php#L56-L80)

Returns `FediE2EE\PKDServer\Table`

**Parameters:**

- `$tableName`: `string`

**Throws:** `CacheException`, `DependencyException`, `TableException`

#### [`injectConfig`](../../../src/Traits/ConfigTrait.php#L110-L113)

Returns `void`

**Parameters:**

- `$config`: `FediE2EE\PKDServer\ServerConfig`

#### [`config`](../../../src/Traits/ConfigTrait.php#L118-L128)

Returns `FediE2EE\PKDServer\ServerConfig`

**Throws:** `DependencyException`

#### [`setWebFinger`](../../../src/Traits/ConfigTrait.php#L133-L137)

Returns `self`

This is intended for mocking in unit tests

**Parameters:**

- `$wf`: `FediE2EE\PKDServer\ActivityPub\WebFinger`

#### [`webfinger`](../../../src/Traits/ConfigTrait.php#L144-L151)

Returns `FediE2EE\PKDServer\ActivityPub\WebFinger`

**Parameters:**

- `$http`: `?GuzzleHttp\Client` = null

**Throws:** `CertaintyException`, `DependencyException`, `SodiumException`

#### [`parseUrlHost`](../../../src/Traits/ConfigTrait.php#L157-L164)

static · Returns `?string`

**Parameters:**

- `$url`: `string`

#### [`assertArray`](../../../src/Traits/ConfigTrait.php#L172-L178)

static · Returns `array`

**Parameters:**

- `$result`: `object|array`

**Throws:** `TypeError`

#### [`assertString`](../../../src/Traits/ConfigTrait.php#L183-L189)

static · Returns `string`

**Parameters:**

- `$value`: `mixed`

**Throws:** `TypeError`

#### [`assertStringOrNull`](../../../src/Traits/ConfigTrait.php#L191-L200)

static · Returns `?string`

**Parameters:**

- `$value`: `mixed`

#### [`assertInt`](../../../src/Traits/ConfigTrait.php#L205-L214)

static · Returns `int`

**Parameters:**

- `$value`: `mixed`

**Throws:** `TypeError`

#### [`rowToStringArray`](../../../src/Traits/ConfigTrait.php#L221-L231)

static · Returns `array`

**Parameters:**

- `$row`: `object|array`

**Throws:** `TypeError`

#### [`decryptedString`](../../../src/Traits/ConfigTrait.php#L237-L247)

static · Returns `string`

**Parameters:**

- `$row`: `array`
- `$key`: `string`

**Throws:** `TypeError`

#### [`blindIndexValue`](../../../src/Traits/ConfigTrait.php#L254-L264)

static · Returns `string`

**Parameters:**

- `$blindIndex`: `array|string`
- `$key`: `?string` = null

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

## Payload

**class** `FediE2EE\PKDServer\Protocol\Payload`

**File:** [`src/Protocol/Payload.php`](../../../src/Protocol/Payload.php)

**Uses:** `FediE2EE\PKDServer\Traits\JsonTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$acceptedRoot` | `?string` |  |
| `$message` | `FediE2EE\PKD\Crypto\Protocol\ProtocolMessageInterface` | (readonly)  |
| `$keyMap` | `FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap` | (readonly)  |
| `$rawJson` | `string` | (readonly)  |

### Methods

#### [`__construct`](../../../src/Protocol/Payload.php#L27-L31)

Returns `void`

**Parameters:**

- `$message`: `FediE2EE\PKD\Crypto\Protocol\ProtocolMessageInterface`
- `$keyMap`: `FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap`
- `$rawJson`: `string`

#### [`sameOrigin`](../../../src/Protocol/Payload.php#L33-L40)

static · Returns `bool`

**Parameters:**

- `$first`: `string`
- `$second`: `string`

#### [`encryptedFields`](../../../src/Protocol/Payload.php#L46-L63)

static · Returns `array`

**Parameters:**

- `$action`: `string`
- `$message`: `array`

#### [`wireKey`](../../../src/Protocol/Payload.php#L65-L68)

static · Returns `string`

**Parameters:**

- `$key`: `FediE2EE\PKD\Crypto\PublicKey`

#### [`signatureInput`](../../../src/Protocol/Payload.php#L76-L84)

static · Returns `string`

**Parameters:**

- `$json`: `string`

**Throws:** `JsonException`, `BundleException`

#### [`decrypt`](../../../src/Protocol/Payload.php#L86-L92)

Returns `FediE2EE\PKD\Crypto\Protocol\ProtocolMessageInterface`

**Parameters:**

- `$recentMerkleRoot`: `string`

#### [`decode`](../../../src/Protocol/Payload.php#L98-L101)

Returns `array`

**Throws:** `JsonException`

#### [`getMerkleTreePayload`](../../../src/Protocol/Payload.php#L109-L117)

Returns `string`

**Throws:** `BundleException`, `InputException`, `JsonException`, `ProtocolException`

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

## ReplayState

**final class** `FediE2EE\PKDServer\Protocol\ReplayState`

**File:** [`src/Protocol/ReplayState.php`](../../../src/Protocol/ReplayState.php)

**Uses:** `FediE2EE\PKDServer\Traits\AuxDataIdTrait`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$tree` | `FediE2EE\PKD\Crypto\Merkle\IncrementalTree` | (readonly)  |

### Methods

#### [`__construct`](../../../src/Protocol/ReplayState.php#L60-L67)

Returns `void`

**Parameters:**

- `$config`: `FediE2EE\PKDServer\ServerConfig`
- `$directoryKey`: `FediE2EE\PKD\Crypto\PublicKey`
- `$logUrl`: `string`
- `$sourcePeerId`: `?int` = null

#### [`actor`](../../../src/Protocol/ReplayState.php#L72-L75)

Returns `?array`

**Parameters:**

- `$actor`: `string`

#### [`append`](../../../src/Protocol/ReplayState.php#L100-L153)

Returns `string`

**Parameters:**

- `$row`: `array`

**Throws:** `BaseJsonException`, `BundleException`, `CryptoException`, `InputException`, `JsonException`, `MLDSAInternalException`, `NotImplementedException`, `ProtocolException`, `SodiumException`

#### [`disclosure`](../../../src/Protocol/ReplayState.php#L234-L264)

static · Returns `array`

**Parameters:**

- `$action`: `string`
- `$committed`: `array`
- `$plain`: `?array`
- `$root`: `string`

**Throws:** `ProtocolException`, `SodiumException`

#### [`normalizeAuxDataId`](../../../src/Traits/AuxDataIdTrait.php#L21-L39)

static · Returns `?string`

**Parameters:**

- `$id`: `string`

#### [`wireAuxDataId`](../../../src/Traits/AuxDataIdTrait.php#L41-L44)

static · Returns `string`

**Parameters:**

- `$id`: `string`

#### [`getAuxDataId`](../../../src/Traits/AuxDataIdTrait.php#L72-L83)

static · Returns `string`

**Parameters:**

- `$auxDataType`: `string`
- `$data`: `string`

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

## RewrapConfig

**class** `FediE2EE\PKDServer\Protocol\RewrapConfig`

**File:** [`src/Protocol/RewrapConfig.php`](../../../src/Protocol/RewrapConfig.php)

**Implements:** `JsonSerializable`

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$cs` | `string` | (readonly)  |
| `$encapsKey` | `string` | (readonly)  |

### Methods

#### [`__construct`](../../../src/Protocol/RewrapConfig.php#L25-L30)

Returns `void`

**Parameters:**

- `$cs`: `string`
- `$encapsKey`: `string`

**Throws:** `HPKEException`

#### [`from`](../../../src/Protocol/RewrapConfig.php#L36-L47)

static · Returns `self`

**Parameters:**

- `$cs`: `ParagonIE\HPKE\HPKE`
- `$encapsKey`: `ParagonIE\HPKE\Interfaces\EncapsKeyInterface`

**Throws:** `DependencyException`, `HPKEException`

#### [`fromJson`](../../../src/Protocol/RewrapConfig.php#L49-L62)

static · Returns `self`

**Parameters:**

- `$json`: `string`

#### [`jsonSerialize`](../../../src/Protocol/RewrapConfig.php#L68-L74)

Returns `array`

**Attributes:** `#[Override]`

#### [`getCipherSuite`](../../../src/Protocol/RewrapConfig.php#L79-L86)

Returns `ParagonIE\HPKE\HPKE`

**Throws:** `HPKEException`

#### [`getEncapsKey`](../../../src/Protocol/RewrapConfig.php#L93-L101)

Returns `ParagonIE\HPKE\Interfaces\EncapsKeyInterface`

**Throws:** `DependencyException`, `HPKEException`

---

