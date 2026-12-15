<?php

declare(strict_types=1);

namespace MethorZ\HttpCache\Integration\Mezzio;

use MethorZ\HttpCache\Directive\CacheControlDirective;
use MethorZ\HttpCache\Middleware\CacheMiddleware;
use InvalidArgumentException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

use function is_array;
use function is_string;
use function trim;

/**
 * Mezzio/Laminas ServiceManager factory for CacheMiddleware
 *
 * Reads configuration from 'http_cache' key in container config.
 * Provides sensible defaults for zero-config usage.
 *
 * NOTE: This is a Mezzio-specific integration. For other frameworks,
 * you can manually instantiate CacheMiddleware with your desired configuration.
 *
 * Configuration example (config/autoload/http-cache.global.php):
 * ```php
 * return [
 *     'http_cache' => [
 *         'enabled' => true,
 *         'public' => false,
 *         'max_age' => 3600,
 *         'use_weak_etag' => false,
 *         'etag_algorithm' => 'md5',
 *         'additional_credential_headers' => ['X-Tenant-Session'],
 *         'vary_headers' => ['Accept'],
 *     ],
 * ];
 * ```
 *
 * Responses are private by default. Set 'public' => true only for content
 * that is identical for every user. Requests with a credential header (see
 * CacheMiddleware::CREDENTIAL_HEADERS plus 'additional_credential_headers')
 * and responses with Set-Cookie still get "private, no-store", but only for
 * cacheable methods and statuses and when the handler set no Cache-Control.
 */
final class CacheMiddlewareFactory
{
    /**
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException When etag_algorithm is unknown, or additional_credential_headers or
     *                                  vary_headers is not a list of header names
     */
    public function __invoke(ContainerInterface $container): CacheMiddleware
    {
        // Read configuration from container (if available)
        $config = $container->has('config') ? $container->get('config') : [];

        /** @var array{enabled?: bool, public?: mixed, max_age?: int, use_weak_etag?: bool, etag_algorithm?: string, additional_credential_headers?: mixed, vary_headers?: mixed} $cacheConfig */
        $cacheConfig = is_array($config) && is_array($config['http_cache'] ?? null) ? $config['http_cache'] : [];

        // Extract configuration with sensible defaults
        $enabled = $cacheConfig['enabled'] ?? true;
        // Only a real boolean true opts into shared caching ("false", 1 and similar stay private)
        $public = ($cacheConfig['public'] ?? false) === true;
        $maxAge = $cacheConfig['max_age'] ?? 300; // 5 minutes default
        $useWeakEtag = $cacheConfig['use_weak_etag'] ?? false;
        $etagAlgorithm = $cacheConfig['etag_algorithm'] ?? 'md5';

        // Build Cache-Control directive (private unless shared caching is opted into)
        $directive = CacheControlDirective::create();
        $cacheControl = ($public ? $directive->public() : $directive->private())
            ->maxAge($maxAge);

        return new CacheMiddleware(
            enabled: $enabled,
            cacheControl: $cacheControl,
            useWeakEtag: $useWeakEtag,
            etagAlgorithm: $etagAlgorithm,
            additionalCredentialHeaders: $this->headerNames(
                $cacheConfig['additional_credential_headers'] ?? [],
                'http_cache.additional_credential_headers',
            ),
            varyHeaders: $this->headerNames($cacheConfig['vary_headers'] ?? [], 'http_cache.vary_headers'),
        );
    }

    /**
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    private function headerNames(mixed $headers, string $option): array
    {
        if (!is_array($headers)) {
            throw new InvalidArgumentException($option . ' must be a list of header names');
        }

        $names = [];

        foreach ($headers as $header) {
            if (!is_string($header) || trim($header) === '') {
                throw new InvalidArgumentException($option . ' must contain only non-empty header names');
            }

            $names[] = trim($header);
        }

        return $names;
    }
}
