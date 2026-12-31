# Middleware

Namespace: `FediE2EE\PKDServer\Middleware`

## Classes

- [RateLimitMiddleware](#ratelimitmiddleware) - class

---

## RateLimitMiddleware

**class** `FediE2EE\PKDServer\Middleware\RateLimitMiddleware`

**File:** [`src/Middleware/RateLimitMiddleware.php`](../../../src/Middleware/RateLimitMiddleware.php)

**Implements:** `Psr\Http\Server\MiddlewareInterface`

### Methods

#### [`__construct`](../../../src/Middleware/RateLimitMiddleware.php#L32-L37)

Returns `void`

**Parameters:**

- `$config`: `?FediE2EE\PKDServer\ServerConfig` = null

#### [`getConfig`](../../../src/Middleware/RateLimitMiddleware.php#L39-L45)

Returns `FediE2EE\PKDServer\ServerConfig`

#### [`process`](../../../src/Middleware/RateLimitMiddleware.php#L48-L86)

Returns `Psr\Http\Message\ResponseInterface`

**Attributes:** `#[Override]`

**Parameters:**

- `$request`: `Psr\Http\Message\ServerRequestInterface`
- `$handler`: `Psr\Http\Server\RequestHandlerInterface`

---

