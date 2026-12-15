# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.0.1] - 2026-12-15

### Changed

- Copyright holder in LICENSE is now MethorZ.

## [2.0.0] - 2026-12-15

Major release: `CacheControlDirective` is immutable, so code that ignored the return value of its methods must assign it. See [UPGRADE.md](UPGRADE.md).

### Added
- `varyHeaders` constructor argument and `http_cache.vary_headers` factory option merge the listed request headers into the `Vary` header of cacheable responses (case-insensitive, `Vary: *` left alone). Without it no `Vary` header is added, as before.
- `ETagGenerator::canGenerate()` tells whether a response body can be hashed (seekable) and `ETagGenerator::assertSupportedAlgorithm()` checks a hash algorithm.
- `EmptyStream` (internal) is the body of a 304 response, so no PSR-17 stream factory is needed.

### Changed
- **BREAKING:** `CacheControlDirective` is immutable: every method returns a new instance. Code that called a method without using the return value (`$directive->maxAge(60);`) must assign it. `maxAge()`, `sMaxAge()`, `staleWhileRevalidate()` and `staleIfError()` throw an `InvalidArgumentException` for negative values.
- An unknown `etagAlgorithm` now throws an `InvalidArgumentException` when the middleware (or the Mezzio factory) is constructed instead of failing on every request.
- With `useWeakEtag`, the configured `etagAlgorithm` is used (it was always MD5 before); the default is unchanged.
- `cacheableMethods` match case-insensitively (`['get']` previously disabled caching without notice).
- `psr/container` moved from `require-dev` to `require` (`^1.1 || ^2.0`), because the Mezzio factory uses it; `psr/http-factory` removed, it was never used.
- PHPStan: the baseline is gone; the checked-exception rule is ignored for `tests/` only (with justification in `phpstan.neon`), and the copy-pasted Symfony Validator setting is removed. CI runs the tests against lowest and highest dependencies and keys the Composer cache on `composer.json`. PHPUnit fails on deprecations, notices, warnings and risky tests.

### Fixed
- A `304 Not Modified` response now has an empty body and no `Content-Type` and `Content-Length` (RFC 9110 §15.4.5); `ETag`, `Cache-Control` and `Vary` are kept. Previously only `Content-Length` was removed.
- A `HEAD` response with an empty body no longer gets the constant MD5-of-nothing `ETag`, which never matched the `ETag` of the same resource for `GET`.
- A response body that is not seekable no longer makes the middleware throw; it gets no generated `ETag`.
- `If-None-Match` is parsed as an entity-tag list: a comma inside a quoted tag no longer splits it, and `W/` prefixes and surrounding whitespace are handled.

## [1.2.0] - 2026-12-14

### Security
- Responses are no longer publicly cacheable by default. The Mezzio factory sent `Cache-Control: public, max-age=300` for every GET and HEAD, so a CDN or proxy could serve one user's data to another. The factory now sends `private, max-age=300`; shared caching needs the new `'public' => true` option under `http_cache` (only boolean `true` counts; a string such as `'false'` stays private). Without a configured directive, `CacheMiddleware` now sends `private`, and a configured directive that sets neither `public()`, `private()` nor `sMaxAge()` (for example only `maxAge(3600)`) is prefixed with `private`.
- Requests with a credential header (`Authorization`, `Proxy-Authorization`, `Cookie`, `X-API-Key`, `X-Auth-Token`, `X-Access-Token`, `X-Session-Token`), and responses with `Set-Cookie`, now get `Cache-Control: private, no-store`, even when `public` is configured, if the method is in `cacheableMethods` and the status is in `cacheableStatuses`. A `Cache-Control` header set by the handler is still left untouched. Cookies added by outer middleware or by native `session_start()`/`setcookie()` are not visible to the middleware; see the README on pipeline order.
- `308 Permanent Redirect` added to the default `cacheableStatuses`, which now match the heuristically cacheable statuses of RFC 9110 §15.1; a 308 on a credentialed request previously got no `Cache-Control` at all.
- `If-None-Match` now produces `304 Not Modified` only for 2xx responses to `GET` and `HEAD` (a 404, another error or a POST added to `cacheableMethods` is returned unchanged), and `If-None-Match: *` is no longer honoured.

**Behaviour change for consumers:** if you relied on the default public caching, set `'public' => true` (factory) or pass `CacheControlDirective::create()->public()` for routes whose content is identical for every user. Clients sending `If-None-Match: *` now receive the full response instead of 304.

### Added
- `additionalCredentialHeaders` constructor argument and `http_cache.additional_credential_headers` factory option to declare further headers that carry credentials. They extend the built-in list and never replace it; the factory rejects anything but a list of non-empty strings.

### Changed
- PHP requirement raised to `~8.4.28 || ~8.5.13 || ~8.6.0` (8.4.28 and 8.5.13 are security releases). PHP 8.6 is now supported.
- Updated development dependencies: phpunit/phpunit ^13.5, phpstan/phpstan ^2.4, slevomat/coding-standard ^8.32, squizlabs/php_codesniffer ^4.0.4, nyholm/psr7 ^1.8.2 (older releases emit PHP 8.4 deprecations).

## [1.1.0] - 2026-10-22

### Changed
- PHP requirement raised to `~8.4.27 || ~8.5.12` (releases patched for php2shell: CVE-2026-109618, CVE-2026-109619). PHP 8.2 and 8.3 are no longer supported.
- Updated development dependencies: phpunit/phpunit ^13.4, phpstan/phpstan ^2.3, slevomat/coding-standard ^8.31, squizlabs/php_codesniffer ^4.0.1.

## [1.0.0] - 2025-11-27

### Added
- Initial release of HTTP Cache Middleware
- Automatic ETag generation (MD5, SHA256, custom algorithms)
- 304 Not Modified response handling
- Cache-Control header builder with fluent interface
- RFC 7234 (HTTP caching) compliance
- RFC 7232 (conditional requests) compliance
- Support for conditional requests (If-None-Match)
- Strong and weak ETag support
- Wildcard ETag matching
- Per-route cache configuration
- PSR-15 middleware implementation
- Zero-configuration default setup
- Comprehensive test suite (37 tests)
- Complete documentation with examples

[2.0.0]: https://github.com/methorz/http-cache-middleware/releases/tag/v2.0.0
[1.2.0]: https://github.com/methorz/http-cache-middleware/releases/tag/v1.2.0
[1.1.0]: https://github.com/methorz/http-cache-middleware/releases/tag/v1.1.0
[1.0.0]: https://github.com/methorz/http-cache-middleware/releases/tag/v1.0.0

