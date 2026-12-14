<?php

declare(strict_types=1);

namespace MethorZ\HttpCache\Middleware;

use MethorZ\HttpCache\Directive\CacheControlDirective;
use MethorZ\HttpCache\Generator\ETagGenerator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function in_array;
use function str_contains;
use function strtoupper;

/**
 * PSR-15 middleware for HTTP caching with ETag support
 *
 * Features:
 * - Automatic ETag generation
 * - 304 Not Modified responses
 * - Cache-Control header management
 * - Conditional request handling (If-None-Match)
 * - RFC 7234 & RFC 7232 compliance
 *
 * Usage:
 * ```php
 * $middleware = new CacheMiddleware(
 *     enabled: true,
 *     cacheControl: CacheControlDirective::create()->public()->maxAge(3600)
 * );
 * ```
 */
final readonly class CacheMiddleware implements MiddlewareInterface
{
    /**
     * Request headers that identify a user. When the middleware sets Cache-Control
     * (cacheable method and status, none set by the handler), such requests get
     * "private, no-store". Always checked; additionalCredentialHeaders extends this list.
     */
    public const array CREDENTIAL_HEADERS = [
        'Authorization',
        'Proxy-Authorization',
        'Cookie',
        'X-API-Key',
        'X-Auth-Token',
        'X-Access-Token',
        'X-Session-Token',
    ];

    /**
     * @var list<string>
     */
    private array $credentialHeaders;

    /**
     * @param array<string> $cacheableMethods HTTP methods eligible for caching
     * @param array<int> $cacheableStatuses Status codes eligible for caching; the default is the
     *                                      heuristically cacheable set of RFC 9110 §15.1
     * @param array<string> $additionalCredentialHeaders Further request headers that carry credentials;
     *                                                   added to CREDENTIAL_HEADERS, never replacing them
     */
    public function __construct(
        private bool $enabled = true,
        private ?CacheControlDirective $cacheControl = null,
        private bool $useWeakEtag = false,
        private string $etagAlgorithm = 'md5',
        private array $cacheableMethods = ['GET', 'HEAD'],
        private array $cacheableStatuses = [200, 203, 204, 206, 300, 301, 308, 404, 405, 410, 414, 501],
        array $additionalCredentialHeaders = [],
    ) {
        $this->credentialHeaders = array_values([...self::CREDENTIAL_HEADERS, ...$additionalCredentialHeaders]);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        // Skip if caching is disabled
        if (!$this->enabled) {
            return $handler->handle($request);
        }

        // Only cache specific methods
        if (!$this->isCacheableMethod($request->getMethod())) {
            return $handler->handle($request);
        }

        // Get response from handler
        $response = $handler->handle($request);

        // Only cache specific status codes
        if (!$this->isCacheableStatus($response->getStatusCode())) {
            return $response;
        }

        // A Cache-Control set by the handler is respected as-is
        if (!$response->hasHeader('Cache-Control')) {
            $response = $response->withHeader('Cache-Control', $this->resolveCacheControl($request, $response));
        }

        // Generate ETag if not present
        if (!$response->hasHeader('ETag')) {
            $etag = $this->useWeakEtag
                ? ETagGenerator::generateWeak($response)
                : ETagGenerator::generateWithAlgorithm($response, $this->etagAlgorithm);

            $response = $response->withHeader('ETag', $etag);
        }

        // Handle conditional requests
        return $this->handleConditionalRequest($request, $response);
    }

    /**
     * Handle If-None-Match conditional requests
     *
     * @throws \InvalidArgumentException
     */
    private function handleConditionalRequest(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $responseEtag = $response->getHeaderLine('ETag');

        if ($responseEtag === '') {
            return $response;
        }

        // Only a successful (2xx) response to GET or HEAD may become 304 Not Modified (RFC 9110 §13.1.2)
        $status = $response->getStatusCode();

        if ($status < 200 || $status > 299 || !in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
            return $response;
        }

        // Check If-None-Match header
        $ifNoneMatch = $request->getHeaderLine('If-None-Match');

        if ($ifNoneMatch !== '' && $this->etagMatches($responseEtag, $ifNoneMatch)) {
            // Return 304 Not Modified (RFC 7232 §4.1)
            // Remove Content-Length to indicate no body content
            return $response
                ->withStatus(304, 'Not Modified')
                ->withoutHeader('Content-Length');
        }

        return $response;
    }

    /**
     * Cache-Control for a response whose handler did not set one
     *
     * Requests carrying credentials and responses setting a cookie are never
     * stored, whatever directive is configured. A configured directive that
     * neither says public nor sets s-maxage is marked private, so shared
     * caches only store a response the application explicitly opted in.
     */
    private function resolveCacheControl(ServerRequestInterface $request, ResponseInterface $response): string
    {
        if ($response->hasHeader('Set-Cookie')) {
            return 'private, no-store';
        }

        foreach ($this->credentialHeaders as $header) {
            if ($request->hasHeader($header)) {
                return 'private, no-store';
            }
        }

        if ($this->cacheControl === null) {
            return 'private';
        }

        $directives = $this->cacheControl->toArray();
        $configured = $this->cacheControl->toString();

        if (isset($directives['public']) || isset($directives['private']) || isset($directives['s-maxage'])) {
            return $configured;
        }

        return $configured === '' ? 'private' : 'private, ' . $configured;
    }

    /**
     * Check if ETag matches conditional header
     *
     * The wildcard "*" is not honoured: for GET and HEAD it would turn every
     * existing resource into a 304, whatever its content.
     */
    private function etagMatches(string $etag, string $ifNoneMatch): bool
    {
        // Handle multiple ETags (comma-separated)
        if (str_contains($ifNoneMatch, ',')) {
            $etags = array_map('trim', explode(',', $ifNoneMatch));

            foreach ($etags as $conditionalEtag) {
                if (ETagGenerator::matches($etag, $conditionalEtag)) {
                    return true;
                }
            }

            return false;
        }

        // Single ETag comparison
        return ETagGenerator::matches($etag, $ifNoneMatch);
    }

    /**
     * Check if HTTP method is cacheable
     */
    private function isCacheableMethod(string $method): bool
    {
        return in_array(strtoupper($method), $this->cacheableMethods, true);
    }

    /**
     * Check if HTTP status code is cacheable
     */
    private function isCacheableStatus(int $status): bool
    {
        return in_array($status, $this->cacheableStatuses, true);
    }
}
