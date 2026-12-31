# Meta

Namespace: `FediE2EE\PKDServer\Meta`

## Classes

- [Params](#params) - class
- [RecordForTable](#recordfortable) - class
- [Route](#route) - class

---

## Params

**class** `FediE2EE\PKDServer\Meta\Params`

**File:** [`src/Meta/Params.php`](../../../src/Meta/Params.php)

Server configuration parameters

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$logUrl` | `string` | (readonly)  |
| `$hashAlgo` | `string` | (readonly)  |
| `$otpMaxLife` | `int` | (readonly)  |
| `$actorUsername` | `string` | (readonly)  |
| `$hostname` | `string` | (readonly)  |
| `$cacheKey` | `string` | (readonly)  |
| `$httpCacheTtl` | `int` | (readonly)  |
| `$serverAllowsBurnDown` | `bool` | (readonly)  |

### Methods

#### [`__construct`](../../../src/Meta/Params.php#L21-L63)

Returns `void`

These parameters MUST be public and MUST have a default value

**Parameters:**

- `$hashAlgo`: `string` = 'sha256'
- `$otpMaxLife`: `int` = 120
- `$actorUsername`: `string` = 'pubkeydir'
- `$hostname`: `string` = 'localhost'
- `$cacheKey`: `string` = ''
- `$httpCacheTtl`: `int` = 60
- `$serverAllowsBurnDown`: `bool` = true
- `$logUrl`: `?string` = null

**Throws:** `DependencyException`

#### [`getActorUsername`](../../../src/Meta/Params.php#L65-L68)

Returns `string`

#### [`getBurnDownEnabled`](../../../src/Meta/Params.php#L70-L73)

Returns `bool`

#### [`getCacheKey`](../../../src/Meta/Params.php#L75-L78)

Returns `string`

#### [`getHashFunction`](../../../src/Meta/Params.php#L80-L83)

Returns `string`

#### [`getHostname`](../../../src/Meta/Params.php#L85-L88)

Returns `string`

#### [`getHttpCacheTtl`](../../../src/Meta/Params.php#L90-L93)

Returns `int`

#### [`getOtpMaxLife`](../../../src/Meta/Params.php#L95-L98)

Returns `int`

#### [`getEmptyTreeRoot`](../../../src/Meta/Params.php#L100-L103)

Returns `string`

---

## RecordForTable

**class** `FediE2EE\PKDServer\Meta\RecordForTable`

**File:** [`src/Meta/RecordForTable.php`](../../../src/Meta/RecordForTable.php)

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$tableName` | `string` | (readonly)  |

### Methods

#### [`__construct`](../../../src/Meta/RecordForTable.php#L10)

Returns `void`

**Parameters:**

- `$tableName`: `string` = ''

---

## Route

**class** `FediE2EE\PKDServer\Meta\Route`

**File:** [`src/Meta/Route.php`](../../../src/Meta/Route.php)

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$uriPattern` | `string` | (readonly)  |

### Methods

#### [`__construct`](../../../src/Meta/Route.php#L10)

Returns `void`

**Parameters:**

- `$uriPattern`: `string` = ''

---

