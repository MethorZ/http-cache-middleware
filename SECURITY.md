# Security Policy

## Supported Versions

| Version | Supported          |
| ------- | ------------------ |
| 1.2.x   | :white_check_mark: |
| <= 1.1.0 | :x:               |

## Security Advisories

### Shared caches could serve one user's response to another (fixed in 1.2.0)

**Affected versions:** <= 1.1.0. **Fixed in:** 1.2.0 (2026-12-14).

- The Mezzio factory sent `Cache-Control: public, max-age=300` for GET and HEAD responses with a cacheable status (unless the handler set its own `Cache-Control`), including responses to requests with `Authorization` or `Cookie` and responses with `Set-Cookie`. A CDN or proxy could store one user's data and serve it to others.
- `If-None-Match` turned any GET or HEAD response with a cacheable status, even a 404, into `304 Not Modified`, and `If-None-Match: *` matched every resource.

**Action:** upgrade to 1.2.0. Responses are then private by default, and requests with a credential header or responses with `Set-Cookie` get `private, no-store`, within the limits below. If you relied on public caching, opt in explicitly (see CHANGELOG).

**Limits in 1.2.0.** The middleware adds `Cache-Control` only if all of these hold:

- it is enabled and the request method is in `cacheableMethods` (default `GET`, `HEAD`);
- the response status is in `cacheableStatuses` (default 200, 203, 204, 206, 300, 301, 308, 404, 405, 410, 414, 501). Any other status, such as 302 or 500, gets no header from the middleware, with or without credentials;
- the handler set no `Cache-Control` of its own. A handler's header is kept as-is, even if it says `public`.

Detection is limited too:

- credentials: only the headers in `CacheMiddleware::CREDENTIAL_HEADERS` and those you add; not other headers, query-string tokens or client certificates;
- cookies: only `Set-Cookie` on the PSR-7 response that passes through the middleware; not cookies sent by native `session_start()` / `setcookie()` or added later by outer middleware.

**Until you can upgrade**, make the middleware send `private` and purge shared caches that may hold user-specific responses:

- If you construct `CacheMiddleware` yourself, pass `cacheControl: CacheControlDirective::create()->private()`.
- If you use the Mezzio factory, you have to replace it: up to 1.1.0 it hardcodes `public` and has no option to change that. Register your own factory for `CacheMiddleware::class` in your application config, loaded after the `ConfigProvider`, and pass the `private()` directive there. Alternatively, `'http_cache' => ['enabled' => false]` turns the middleware off (no `Cache-Control`, ETags or 304 responses from it).

Sending `private` does not fix the `If-None-Match` problem.

## Reporting a Vulnerability

We take security vulnerabilities seriously. If you discover a security issue, please report it responsibly.

### How to Report

1. **Do NOT** create a public GitHub issue for security vulnerabilities
2. Email the maintainer directly at: **methorz@spammerz.de**
3. Include:
   - Description of the vulnerability
   - Steps to reproduce
   - Potential impact
   - Suggested fix (if any)

### What to Expect

- **Acknowledgment**: Within 48 hours
- **Initial Assessment**: Within 7 days
- **Resolution Timeline**: Depends on severity (critical: ASAP, high: 30 days, medium: 90 days)

### After Resolution

- Security fixes will be released as patch versions
- Credit will be given to reporters (unless anonymity is requested)
- A security advisory will be published for significant vulnerabilities

## Security Best Practices

When using this package:

- **Keep dependencies updated** - Run `composer update` regularly
- **Use latest PHP version** - Security fixes are backported to supported versions only
- **Use private caching for sensitive data** - Never cache user-specific data publicly
- **Understand cache scope** - CDNs and proxies may cache public responses
- **Review caching headers** - Ensure sensitive endpoints don't get cached

## Known Security Considerations

### Private vs Public Caching

```php
// DANGEROUS: User-specific data with public caching
CacheControlDirective::create()->public(); // DON'T use for /api/user/profile

// SAFE: User-specific data with private caching
CacheControlDirective::create()->private(); // Good for /api/user/profile
```

### Sensitive Data Guidelines

| Endpoint Type | Recommended Directive |
|---------------|----------------------|
| Public API (product list) | `public, max-age=3600` |
| User profile | `private, max-age=300` |
| Authentication | `no-store` |
| Financial data | `no-store, no-cache` |
| Session-based | `private, no-cache` |

### ETag Security

- ETags are based on response body hash
- Don't include sensitive data that varies per user in cached responses
- Use weak ETags (`W/`) for semantically equivalent responses

### Cache Poisoning Prevention

- This middleware only handles validation (304 responses)
- Ensure upstream caches (CDNs) are properly configured
- Use `Vary` header for content negotiation

## Contact

- **Security Issues**: methorz@spammerz.de
- **General Issues**: [GitHub Issues](https://github.com/MethorZ/http-cache-middleware/issues)

---

Thank you for helping keep this project secure!

