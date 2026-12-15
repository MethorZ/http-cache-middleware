# MethorZ HTTP Cache Middleware

**PSR-15 HTTP caching middleware with ETag support and RFC 7234 compliance**

[![CI](https://github.com/MethorZ/http-cache-middleware/actions/workflows/ci.yml/badge.svg)](https://github.com/MethorZ/http-cache-middleware/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/MethorZ/http-cache-middleware/graph/badge.svg)](https://codecov.io/gh/MethorZ/http-cache-middleware)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg)](https://phpstan.org/)
[![PHP Version](https://img.shields.io/badge/php-~8.4.28%20%7C%7C%20~8.5.13%20%7C%7C%20~8.6.0-blue)](https://php.net)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)

Automatic HTTP caching for PSR-15 applications with ETag generation, 304 Not Modified responses, and Cache-Control header management. Zero configuration, production-ready.

---

## ✨ Features

- 🏷️ **Automatic ETag Generation** - MD5/SHA256/custom algorithm support
- 🚀 **304 Not Modified** - Automatic conditional request handling
- 📋 **Cache-Control Builder** - Fluent interface for RFC 7234 directives
- ✅ **RFC Compliant** - RFC 7234 (caching) & RFC 7232 (conditional requests)
- 🎯 **Conditional Requests** - `If-None-Match` (one or several ETags, parsed as an entity-tag list)
- 🔀 **Vary Support** - Optional `Vary` headers for responses that depend on request headers
- 🔒 **Private by Default** - Credentialed requests and cookie-setting responses get `private, no-store` ([limits](#cache-control-rules))
- 💪 **Strong & Weak ETags** - Full support for both ETag types
- 🔧 **Zero Configuration** - Sensible defaults, works out-of-the-box
- 🎨 **Highly Customizable** - Control caching behavior per-route
- 📦 **Framework Agnostic** - Works with any PSR-15 application

---

## 📦 Installation

```bash
composer require methorz/http-cache-middleware
```

---

## 🚀 Quick Start

### **Basic Usage**

```php
use MethorZ\HttpCache\Middleware\CacheMiddleware;

// Add to middleware pipeline
$app->pipe(new CacheMiddleware());
```

That's it! `GET` and `HEAD` responses with a cacheable status (see below) will now have:
- Automatic ETag generation
- 304 Not Modified responses (for 2xx responses only)
- `Cache-Control: private` unless you configure a directive

### **Cache-Control Rules**

The middleware sets `Cache-Control` only when the request method is in `cacheableMethods`, the response status is in `cacheableStatuses` and the handler did not set one; a header set by the handler is always kept. In that case:

| Situation | `Cache-Control` |
|-----------|-----------------|
| Request has a credential header (see below), or response has `Set-Cookie` | `private, no-store` (even if you configured `public`) |
| A directive with `public()`, `private()` or `sMaxAge()` is configured | the configured directive |
| Any other configured directive (e.g. only `maxAge(3600)`) | `private, ` + the configured directive |
| No directive configured | `private` |

The middleware therefore never marks a response as storable by shared caches (CDNs, proxies) unless you opt into `public()` (or `sMaxAge()`) and it detects no credentials or cookies.

Credential headers recognised by default (`CacheMiddleware::CREDENTIAL_HEADERS`): `Authorization`, `Proxy-Authorization`, `Cookie`, `X-API-Key`, `X-Auth-Token`, `X-Access-Token`, `X-Session-Token`. Add your own with `additionalCredentialHeaders` (or `additional_credential_headers` in the factory config); they extend the defaults and never replace them:

```php
$middleware = new CacheMiddleware(
    cacheControl: CacheControlDirective::create()->public()->maxAge(3600),
    additionalCredentialHeaders: ['X-Tenant-Session'],
);
```

Any other header you do not declare, a query-string token or a client certificate cannot be detected; do not configure `public()` for those routes, or set `Cache-Control` in the handler.

The default `cacheableStatuses` is the heuristically cacheable set of RFC 9110 §15.1 (200, 203, 204, 206, 300, 301, 308, 404, 405, 410, 414, 501). Responses with any other status pass through without a `Cache-Control` header; if you narrow the list, the statuses you remove lose this protection too.

`304 Not Modified` is only sent for 2xx responses to `GET` and `HEAD`, even if you add other methods to `cacheableMethods`. A 304 has an empty body and no `Content-Type` or `Content-Length` (RFC 9110 §15.4.5); `ETag`, `Cache-Control` and `Vary` are kept. Method names in `cacheableMethods` are matched case-insensitively.

### **Vary**

A response that depends on a request header (for example `Accept` for content negotiation) must say so, otherwise a shared cache can serve the representation for one client to another. The middleware sets no `Vary` header unless you list the headers:

```php
$middleware = new CacheMiddleware(
    cacheControl: CacheControlDirective::create()->public()->maxAge(3600),
    varyHeaders: ['Accept', 'Accept-Language'],
);
```

The listed names are merged into a `Vary` header the handler already set (names compare case-insensitively, existing entries stay first, `Vary: *` is left alone) and are sent on cacheable responses, including the 304. Without `varyHeaders` the behaviour is unchanged.

### **ETag Limits**

- A `HEAD` response with an empty body gets no generated `ETag`: the hash of an empty body would never match the `ETag` the same resource has for `GET`. A `HEAD` response that carries a body gets the same `ETag` as `GET`.
- A response body that is not seekable (a pipe or socket stream) cannot be hashed without consuming it, so it gets no generated `ETag` and no 304; the middleware does not throw.
- An `ETag` the handler already set is never replaced.
- `If-None-Match` is parsed as a list of entity-tags (`"a", W/"b"`); a comma inside a quoted tag does not split it, and comparison is weak (`W/` prefixes are ignored).

> **Pipeline order matters.** The middleware only sees headers present when the handler's response passes through it. A `Set-Cookie` added later by an outer middleware (for example a session middleware piped *before* `CacheMiddleware`), or a cookie sent by PHP's native `session_start()` / `setcookie()` (which bypass the PSR-7 response), is invisible to it. Pipe `CacheMiddleware` outside (before) any middleware that sets cookies, and do not use native session cookies on routes that may be publicly cached.

---

## 📖 Detailed Usage

### **With Cache-Control Directives**

```php
use MethorZ\HttpCache\Middleware\CacheMiddleware;
use MethorZ\HttpCache\Directive\CacheControlDirective;

$cacheControl = CacheControlDirective::create()
    ->public()
    ->maxAge(3600)
    ->mustRevalidate();

$middleware = new CacheMiddleware(cacheControl: $cacheControl);
```

**Generated Headers**:
```
ETag: "5d41402abc4b2a76b9719d911017c592"
Cache-Control: public, max-age=3600, must-revalidate
```

### **Configuration Options**

```php
$middleware = new CacheMiddleware(
    enabled: true,                  // Enable/disable caching
    cacheControl: $directive,       // Cache-Control directive
    useWeakEtag: false,            // Use weak ETags (W/)
    etagAlgorithm: 'md5',          // Hash algorithm for strong and weak ETags (any of hash_algos())
    cacheableMethods: ['GET', 'HEAD'], // Cacheable HTTP methods (case-insensitive)
    cacheableStatuses: [200, 203, 204, 206, 300, 301, 308, 404, 405, 410, 414, 501], // the default
    additionalCredentialHeaders: [], // see Cache-Control Rules
    varyHeaders: [],                 // see Vary
);
```

An unknown `etagAlgorithm` or an invalid `varyHeaders` name throws an `InvalidArgumentException` when the middleware is constructed, not on the first request.

`cacheableStatuses` **replaces** the default list, it does not extend it. A status you leave out gets no `Cache-Control` (so no `private, no-store` for credentialed or cookie-setting responses), no `ETag` and no 304 from the middleware.

### **Development Mode (Disable Caching)**

For development, you want fresh data on every request. Simply disable the middleware:

```php
// Option 1: Conditionally add middleware based on environment
if (getenv('APP_ENV') !== 'development') {
    $app->pipe(new CacheMiddleware());
}

// Option 2: Disable via constructor parameter
$middleware = new CacheMiddleware(
    enabled: getenv('APP_ENV') !== 'development'
);

// Option 3: Don't add middleware to pipeline in development
// (recommended - cleanest approach)
```

**Recommended approach**: Only add `CacheMiddleware` to your production pipeline configuration, not in development.

---

## 🎯 Cache-Control Directive Builder

Fluent interface for building Cache-Control headers. Directives are immutable: every method returns a new instance, so use the returned value (`$directive = $directive->maxAge(60);`). Negative values for `maxAge()`, `sMaxAge()`, `staleWhileRevalidate()` and `staleIfError()` throw an `InvalidArgumentException`.

### **Common Patterns**

**Public, cacheable for 1 hour**:
```php
CacheControlDirective::create()
    ->public()
    ->maxAge(3600)
    ->mustRevalidate();
// Output: "public, max-age=3600, must-revalidate"
```

**Private, no caching**:
```php
CacheControlDirective::create()
    ->private()
    ->noCache();
// Output: "private, no-cache"
```

**Immutable assets (images, CSS, JS)**:
```php
CacheControlDirective::create()
    ->public()
    ->maxAge(31536000) // 1 year
    ->immutable();
// Output: "public, max-age=31536000, immutable"
```

**API responses with shared cache**:
```php
CacheControlDirective::create()
    ->public()
    ->maxAge(300)      // Browser cache: 5 minutes
    ->sMaxAge(3600)    // CDN cache: 1 hour
    ->staleWhileRevalidate(60);
// Output: "public, max-age=300, s-maxage=3600, stale-while-revalidate=60"
```

### **All Directives**

| Method | Description | Example |
|--------|-------------|---------|
| `public()` | Cache may be stored by any cache | `public` |
| `private()` | Cache only for single user | `private` |
| `noCache()` | Must revalidate before use | `no-cache` |
| `noStore()` | Must not be stored anywhere | `no-store` |
| `maxAge(int)` | Maximum freshness time | `max-age=3600` |
| `sMaxAge(int)` | Shared cache max age | `s-maxage=7200` |
| `mustRevalidate()` | Must revalidate when stale | `must-revalidate` |
| `proxyRevalidate()` | Proxy must revalidate | `proxy-revalidate` |
| `noTransform()` | Cache must not transform response | `no-transform` |
| `staleWhileRevalidate(int)` | Serve stale while fetching fresh | `stale-while-revalidate=60` |
| `staleIfError(int)` | Serve stale if origin errors | `stale-if-error=120` |
| `immutable()` | Response will never change | `immutable` |

---

## 🏷️ ETag Generation

### **Automatic ETag Generation**

```php
use MethorZ\HttpCache\Generator\ETagGenerator;

// Strong ETag (exact match required)
$etag = ETagGenerator::generate($response);
// Output: "5d41402abc4b2a76b9719d911017c592"

// Weak ETag (semantic equality)
$weakEtag = ETagGenerator::generateWeak($response);
// Output: W/"5d41402abc4b2a76b9719d911017c592"

// Custom algorithm (strong, or weak with weak: true)
$sha256Etag = ETagGenerator::generateWithAlgorithm($response, 'sha256');
$weakSha256 = ETagGenerator::generateWithAlgorithm($response, 'sha256', weak: true);

// The body must be seekable; check first when it may be streamed
ETagGenerator::canGenerate($response); // false for pipes and sockets
```

`generate()` and `generateWeak()` always use MD5. `CacheMiddleware` uses its `etagAlgorithm` for strong and weak ETags alike. An unsupported algorithm throws an `InvalidArgumentException`; a body that is not seekable throws a `RuntimeException` (the middleware avoids this by calling `canGenerate()` first).

### **ETag Utilities**

```php
// Check if ETag is weak
ETagGenerator::isWeak('W/"abc"'); // true
ETagGenerator::isWeak('"abc"');   // false

// Extract hash value
ETagGenerator::extractHash('"abc123"');   // "abc123"
ETagGenerator::extractHash('W/"abc123"'); // "abc123"

// Compare ETags
ETagGenerator::matches('"abc"', 'W/"abc"', weakComparison: true);  // true
ETagGenerator::matches('"abc"', 'W/"abc"', weakComparison: false); // false
```

---

## 🔄 How It Works

### **1. First Request (Cache Miss)**

```
Client → GET /api/items
Server → 200 OK
         ETag: "abc123"
         Cache-Control: public, max-age=3600
         Body: {...}
```

**Client caches response with ETag**

### **2. Subsequent Request (Cache Validation)**

```
Client → GET /api/items
         If-None-Match: "abc123"
Server → 304 Not Modified
         ETag: "abc123"
         Cache-Control: public, max-age=3600
         (empty body)
```

**Benefits**:
- ⚡ **Faster**: No body transmission (~95% bandwidth reduction)
- 💰 **Cheaper**: Reduced server CPU & network costs
- 🌍 **Better UX**: Instant responses for unchanged resources

---

## 🎯 Use Cases

### **1. Static Asset Caching**

```php
// For images, CSS, JS with content hashing in filename
$middleware = new CacheMiddleware(
    cacheControl: CacheControlDirective::create()
        ->public()
        ->maxAge(31536000) // 1 year
        ->immutable(),
);
```

### **2. API Response Caching**

```php
// Cache API responses for 5 minutes
$middleware = new CacheMiddleware(
    cacheControl: CacheControlDirective::create()
        ->public()
        ->maxAge(300)
        ->mustRevalidate(),
);
```

### **3. Dynamic Content with Validation**

```php
// Always validate with server, but use weak ETags
$middleware = new CacheMiddleware(
    useWeakEtag: true,
    cacheControl: CacheControlDirective::create()
        ->public()
        ->noCache() // Always revalidate
        ->maxAge(0),
);
```

### **4. Private User Data**

```php
// Cache in browser only, not in shared caches
$middleware = new CacheMiddleware(
    cacheControl: CacheControlDirective::create()
        ->private()
        ->maxAge(300),
);
```

### **5. CDN Integration**

```php
// Different cache times for browser vs CDN
$middleware = new CacheMiddleware(
    cacheControl: CacheControlDirective::create()
        ->public()
        ->maxAge(300)      // Browser: 5 minutes
        ->sMaxAge(3600)    // CDN: 1 hour
        ->staleWhileRevalidate(60),
);
```

---

## 🔧 Configuration Examples

### **Mezzio / Laminas**

The bundled `ConfigProvider` registers a factory that reads the `http_cache` config key. Its default is `Cache-Control: private, max-age=300`; set `public` to `true` only for content that is identical for every user:

```php
// config/autoload/http-cache.global.php
return [
    'http_cache' => [
        'enabled' => true,
        'public' => false,      // default; only boolean true sends "public, max-age=..."
        'max_age' => 300,
        'use_weak_etag' => false,
        'etag_algorithm' => 'md5',              // any of hash_algos(); unknown names are rejected
        'additional_credential_headers' => [], // extra headers that carry credentials
        'vary_headers' => [],                  // e.g. ['Accept'] for content negotiation
    ],
];
```

Or register your own factory:

```php
// config/autoload/middleware.global.php
use MethorZ\HttpCache\Middleware\CacheMiddleware;
use MethorZ\HttpCache\Directive\CacheControlDirective;

return [
    'dependencies' => [
        'factories' => [
            CacheMiddleware::class => function (): CacheMiddleware {
                return new CacheMiddleware(
                    cacheControl: CacheControlDirective::create()
                        ->public()
                        ->maxAge(3600),
                );
            },
        ],
    ],
];

// config/pipeline.php
$app->pipe(CacheMiddleware::class);
```

### **Per-Route Configuration**

```php
// Apply different caching strategies per route
$publicCaching = new CacheMiddleware(
    cacheControl: CacheControlDirective::create()->public()->maxAge(3600),
);

$privateCaching = new CacheMiddleware(
    cacheControl: CacheControlDirective::create()->private()->maxAge(300),
);

$app->get('/api/public', [$publicCaching, PublicHandler::class]);
$app->get('/api/user/profile', [$privateCaching, ProfileHandler::class]);
```

---

## 📊 HTTP Headers Reference

### **Request Headers (Client → Server)**

| Header | Description | Example |
|--------|-------------|---------|
| `If-None-Match` | Conditional request with one or several ETags (`*` is not honoured) | `"abc123"` or `W/"abc123", "def"` |

### **Response Headers (Server → Client)**

| Header | Description | Example |
|--------|-------------|---------|
| `ETag` | Entity tag for resource version | `"abc123"` or `W/"abc123"` |
| `Cache-Control` | Caching directives | `public, max-age=3600` |
| `Vary` | Request headers the response depends on (only with `varyHeaders`) | `Accept, Accept-Language` |

---

## 🧪 Testing

```bash
# Run tests
composer test

# Static analysis
composer analyze

# Code style
composer cs-check
composer cs-fix
```

**Test Coverage**: 89 tests, 124 assertions, 100% passing

---

## ⚡ Performance Impact

### **Bandwidth Savings**

```
Without caching:
GET /api/items → 200 OK (10 KB body) → 10 KB transferred

With caching (subsequent requests):
GET /api/items (If-None-Match: "abc123") → 304 Not Modified → ~500 bytes transferred

Savings: ~95% bandwidth reduction
```

### **Server Load Reduction**

- ✅ 304 responses send no body, which saves bandwidth (the handler still runs)
- ✅ ETag comparison is instant (simple hash check)
- ✅ Lower CPU usage for repeated identical requests

---

## 🔒 Security Considerations

### **Private vs Public**

```php
// ❌ Don't cache sensitive user data publicly
CacheControlDirective::create()->public(); // Bad for /api/user/profile

// ✅ Use private for user-specific data
CacheControlDirective::create()->private(); // Good for /api/user/profile
```

As a safety net, a request carrying a credential header, or a response carrying `Set-Cookie`, gets `Cache-Control: private, no-store` even if you configured `public()`, but only for the methods, statuses and detection limits described under [Cache-Control Rules](#cache-control-rules). If a handler sets `Cache-Control` itself, the middleware leaves it untouched, so only do that when the content is safe to share.

### **Conditional Requests**

Only 2xx responses to `GET` and `HEAD` are turned into `304 Not Modified`; errors such as 404 and other methods are returned unchanged. `If-None-Match: *` is not honoured, because for `GET` and `HEAD` it would answer every existing resource with 304.

### **Cache Invalidation**

This middleware handles **validation** (304 responses), not **invalidation**. For cache invalidation:
- Change resource content → new ETag → cache miss → fresh response
- Use `no-cache` directive → always revalidate with server
- Use CDN purge APIs for immediate invalidation

---

## 📚 Resources

- [RFC 7234: HTTP Caching](https://tools.ietf.org/html/rfc7234)
- [RFC 7232: Conditional Requests](https://tools.ietf.org/html/rfc7232)
- [MDN: HTTP Caching](https://developer.mozilla.org/en-US/docs/Web/HTTP/Caching)
- [MDN: Cache-Control](https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Cache-Control)

---

## 🔗 Related Packages

This package is part of the MethorZ HTTP middleware ecosystem:

| Package | Description |
|---------|-------------|
| **[methorz/http-dto](https://github.com/methorz/http-dto)** | Automatic HTTP ↔ DTO conversion with validation |
| **[methorz/http-problem-details](https://github.com/methorz/http-problem-details)** | RFC 7807 error handling middleware |
| **[methorz/http-cache-middleware](https://github.com/methorz/http-cache-middleware)** | HTTP caching with ETag support (this package) |
| **[methorz/http-request-logger](https://github.com/methorz/http-request-logger)** | Structured logging with request tracking |
| **[methorz/openapi-generator](https://github.com/methorz/openapi-generator)** | Automatic OpenAPI spec generation |

These packages work together seamlessly in PSR-15 applications.

---

## 📄 License

MIT License. See [LICENSE](LICENSE) for details.

---

## 🤝 Contributing

Contributions welcome! See [CONTRIBUTING.md](CONTRIBUTING.md) for guidelines.

---

## 🔗 Links

- [Changelog](CHANGELOG.md)
- [Contributing](CONTRIBUTING.md)
- [Security](SECURITY.md)
- [Issues](https://github.com/MethorZ/http-cache-middleware/issues)

