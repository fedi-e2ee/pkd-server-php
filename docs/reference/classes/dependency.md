# Dependency

Namespace: `FediE2EE\PKDServer\Dependency`

## Classes

- [HPKE](#hpke) - class
- [InjectConfigStrategy](#injectconfigstrategy) - class
- [SigningKeys](#signingkeys) - class
- [WrappedEncryptedRow](#wrappedencryptedrow) - class

---

## HPKE

**class** `FediE2EE\PKDServer\Dependency\HPKE`

**File:** [`src/Dependency/HPKE.php`](../../../src/Dependency/HPKE.php)

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$cs` | `ParagonIE\HPKE\HPKE` | (readonly)  |
| `$decapsKey` | `ParagonIE\HPKE\Interfaces\DecapsKeyInterface` | (readonly)  |
| `$encapsKey` | `ParagonIE\HPKE\Interfaces\EncapsKeyInterface` | (readonly)  |
| `$retained` | `array` | (readonly)  |

### Methods

#### [`__construct`](../../../src/Dependency/HPKE.php#L38-L69)

Returns `void`

**Parameters:**

- `$cs`: `ParagonIE\HPKE\HPKE`
- `$decapsKey`: `ParagonIE\HPKE\Interfaces\DecapsKeyInterface`
- `$encapsKey`: `ParagonIE\HPKE\Interfaces\EncapsKeyInterface`
- `$retained`: `array` = []

**Throws:** `DependencyException`, `HPKEException`, `MLKemInternalException`, `PQCryptoCompatException`, `SodiumException`

#### [`suite`](../../../src/Dependency/HPKE.php#L74-L77)

Returns `string`

**Throws:** `HPKEException`

#### [`keyId`](../../../src/Dependency/HPKE.php#L82-L85)

Returns `string`

**Throws:** `HPKEException`

#### [`select`](../../../src/Dependency/HPKE.php#L90-L98)

Returns `self`

**Parameters:**

- `$suite`: `string`
- `$keyId`: `string`

**Throws:** `ProtocolException`

#### [`getCipherSuite`](../../../src/Dependency/HPKE.php#L103-L106)

**API** · Returns `ParagonIE\HPKE\HPKE`

#### [`getDecapsKey`](../../../src/Dependency/HPKE.php#L111-L114)

**API** · Returns `ParagonIE\HPKE\Interfaces\DecapsKeyInterface`

#### [`getEncapsKey`](../../../src/Dependency/HPKE.php#L119-L122)

**API** · Returns `ParagonIE\HPKE\Interfaces\EncapsKeyInterface`

---

## InjectConfigStrategy

**class** `FediE2EE\PKDServer\Dependency\InjectConfigStrategy`

**File:** [`src/Dependency/InjectConfigStrategy.php`](../../../src/Dependency/InjectConfigStrategy.php)

**Extends:** `League\Route\Strategy\ApplicationStrategy`

**Implements:** `League\Route\ContainerAwareInterface`, `League\Route\Strategy\StrategyInterface`

### Methods

#### [`__construct`](../../../src/Dependency/InjectConfigStrategy.php#L25-L32)

Returns `void`

**Throws:** `DependencyException`

#### [`invokeRouteCallable`](../../../src/Dependency/InjectConfigStrategy.php#L38-L69)

Returns `Psr\Http\Message\ResponseInterface`

**Attributes:** `#[Override]`

**Parameters:**

- `$route`: `League\Route\Route`
- `$request`: `Psr\Http\Message\ServerRequestInterface`

**Throws:** `DependencyException`

---

## SigningKeys

**class** `FediE2EE\PKDServer\Dependency\SigningKeys`

**File:** [`src/Dependency/SigningKeys.php`](../../../src/Dependency/SigningKeys.php)

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$secretKey` | `FediE2EE\PKD\Crypto\SecretKey` | (readonly)  |
| `$publicKey` | `FediE2EE\PKD\Crypto\PublicKey` | (readonly)  |

### Methods

#### [`__construct`](../../../src/Dependency/SigningKeys.php#L19-L22)

Returns `void`

**Parameters:**

- `$secretKey`: `FediE2EE\PKD\Crypto\SecretKey`
- `$publicKey`: `FediE2EE\PKD\Crypto\PublicKey`

#### [`signRecord`](../../../src/Dependency/SigningKeys.php#L32-L35)

Returns `FediE2EE\PKD\Crypto\Protocol\LogEntry`

**Parameters:**

- `$record`: `string`

**Throws:** `CryptoException`, `MLDSAInternalException`, `NotImplementedException`, `PQCryptoCompatException`, `RandomException`, `SodiumException`

---

## WrappedEncryptedRow

**class** `FediE2EE\PKDServer\Dependency\WrappedEncryptedRow`

**File:** [`src/Dependency/WrappedEncryptedRow.php`](../../../src/Dependency/WrappedEncryptedRow.php)

Extends the CipherSweet EncryptedRow class to support key-wrapping

**Extends:** `ParagonIE\CipherSweet\EncryptedRow`

### Methods

#### [`getWrappedColumnNames`](../../../src/Dependency/WrappedEncryptedRow.php#L36-L39)

Returns `array`

#### [`addField`](../../../src/Dependency/WrappedEncryptedRow.php#L52-L64)

Returns `static`

**Attributes:** `#[Override]`

Define a field that will be encrypted.

**Parameters:**

- `$fieldName`: `string`
- `$type`: `string` = 'string'
- `$aadSource`: `ParagonIE\CipherSweet\AAD|string` = ''
- `$autoBindContext`: `bool` = false
- `$wrappedKeyColumnName`: `?string` = null

#### [`getExtensionKey`](../../../src/Dependency/WrappedEncryptedRow.php#L72-L75)

Returns `ParagonIE\CipherSweet\Backend\Key\SymmetricKey`

Get the key used to encrypt/decrypt the field symmetric key.

**Throws:** `CipherSweetException`, `CryptoOperationException`

#### [`wrapKey`](../../../src/Dependency/WrappedEncryptedRow.php#L81-L89)

Returns `string`

**Parameters:**

- `$key`: `ParagonIE\CipherSweet\Backend\Key\SymmetricKey`
- `$fieldName`: `string`

**Throws:** `CipherSweetException`, `CryptoOperationException`

#### [`unwrapKey`](../../../src/Dependency/WrappedEncryptedRow.php#L95-L108)

Returns `ParagonIE\CipherSweet\Backend\Key\SymmetricKey`

**Parameters:**

- `$wrapped`: `string`
- `$fieldName`: `string`

**Throws:** `CipherSweetException`, `CryptoOperationException`

#### [`wrapBeforeEncrypt`](../../../src/Dependency/WrappedEncryptedRow.php#L120-L142)

**API** · Returns `array`

**Parameters:**

- `$row`: `array`
- `$symmetricKeyMap`: `array` = []

**Throws:** `CipherSweetException`, `CryptoOperationException`

#### [`purgeWrapKeyCache`](../../../src/Dependency/WrappedEncryptedRow.php#L148-L152)

**API** · Returns `static`

#### [`addBooleanField`](../../../src/Dependency/WrappedEncryptedRow.php#L179-L192)

**API** · Returns `static`

**Attributes:** `#[Override]`

**Parameters:**

- `$fieldName`: `string`
- `$aadSource`: `ParagonIE\CipherSweet\AAD|string` = ''
- `$wrappedKeyColumnName`: `?string` = null
- `$autoBindContext`: `bool` = false

#### [`addFloatField`](../../../src/Dependency/WrappedEncryptedRow.php#L198-L211)

**API** · Returns `static`

**Attributes:** `#[Override]`

**Parameters:**

- `$fieldName`: `string`
- `$aadSource`: `ParagonIE\CipherSweet\AAD|string` = ''
- `$wrappedKeyColumnName`: `?string` = null
- `$autoBindContext`: `bool` = false

#### [`addIntegerField`](../../../src/Dependency/WrappedEncryptedRow.php#L217-L230)

**API** · Returns `static`

**Attributes:** `#[Override]`

**Parameters:**

- `$fieldName`: `string`
- `$aadSource`: `ParagonIE\CipherSweet\AAD|string` = ''
- `$wrappedKeyColumnName`: `?string` = null
- `$autoBindContext`: `bool` = false

#### [`addOptionalBooleanField`](../../../src/Dependency/WrappedEncryptedRow.php#L236-L249)

**API** · Returns `static`

**Attributes:** `#[Override]`

**Parameters:**

- `$fieldName`: `string`
- `$aadSource`: `ParagonIE\CipherSweet\AAD|string` = ''
- `$wrappedKeyColumnName`: `?string` = null
- `$autoBindContext`: `bool` = false

#### [`addOptionalFloatField`](../../../src/Dependency/WrappedEncryptedRow.php#L255-L268)

**API** · Returns `static`

**Attributes:** `#[Override]`

**Parameters:**

- `$fieldName`: `string`
- `$aadSource`: `ParagonIE\CipherSweet\AAD|string` = ''
- `$wrappedKeyColumnName`: `?string` = null
- `$autoBindContext`: `bool` = false

#### [`addOptionalIntegerField`](../../../src/Dependency/WrappedEncryptedRow.php#L274-L287)

**API** · Returns `static`

**Attributes:** `#[Override]`

**Parameters:**

- `$fieldName`: `string`
- `$aadSource`: `ParagonIE\CipherSweet\AAD|string` = ''
- `$wrappedKeyColumnName`: `?string` = null
- `$autoBindContext`: `bool` = false

#### [`addOptionalTextField`](../../../src/Dependency/WrappedEncryptedRow.php#L293-L306)

**API** · Returns `static`

**Attributes:** `#[Override]`

**Parameters:**

- `$fieldName`: `string`
- `$aadSource`: `ParagonIE\CipherSweet\AAD|string` = ''
- `$wrappedKeyColumnName`: `?string` = null
- `$autoBindContext`: `bool` = false

#### [`addTextField`](../../../src/Dependency/WrappedEncryptedRow.php#L312-L325)

**API** · Returns `static`

**Attributes:** `#[Override]`

**Parameters:**

- `$fieldName`: `string`
- `$aadSource`: `ParagonIE\CipherSweet\AAD|string` = ''
- `$wrappedKeyColumnName`: `?string` = null
- `$autoBindContext`: `bool` = false

---

