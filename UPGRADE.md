# Upgrade Guide

## Upgrading from v1.x to v2.0

Version 2.0 introduces a **breaking change**: `CacheControlDirective` is immutable. Every method returns a new instance and leaves the original untouched. Code that calls the package otherwise does not change.

### `CacheControlDirective` is immutable

In v1.x the methods changed the directive and returned it, so the return value could be ignored. From v2.0 a call whose return value is not used has no effect:

```php
// v1.x: worked, the directive was changed in place
$directive = CacheControlDirective::create();
$directive->maxAge(60);

// v2.0: assign the returned instance
$directive = CacheControlDirective::create();
$directive = $directive->maxAge(60);
```

Chained calls (`CacheControlDirective::create()->public()->maxAge(3600)`) keep working. `maxAge()`, `sMaxAge()`, `staleWhileRevalidate()` and `staleIfError()` throw an `InvalidArgumentException` for negative values.

**What to do:**

- Search for calls of `CacheControlDirective` methods whose return value is discarded and assign the result.
- Check that no code passes negative values to `maxAge()`, `sMaxAge()`, `staleWhileRevalidate()` or `staleIfError()`.

### Other behaviour changes

| Area | v1.x | v2.0 |
|---|---|---|
| Unknown `etagAlgorithm` | failed on every request | `InvalidArgumentException` when the middleware (or the Mezzio factory) is constructed |
| `useWeakEtag` | always MD5 | uses the configured `etagAlgorithm` (the default is unchanged) |
| `cacheableMethods` | case-sensitive (`['get']` disabled caching without notice) | case-insensitive |
| `psr/container` | `require-dev` | `require` (`^1.1 \|\| ^2.0`) |
| `psr/http-factory` | required | removed, it was never used |

The full list, including the fixes for `304 Not Modified`, `HEAD` and `If-None-Match`, is in the [CHANGELOG](CHANGELOG.md).
