<?php

declare(strict_types=1);

namespace MethorZ\HttpCache\Middleware;

use MethorZ\HttpCache\Directive\CacheControlDirective;
use MethorZ\HttpCache\Generator\ETagGenerator;
use MethorZ\HttpCache\Http\EmptyStream;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function preg_match;
use function preg_match_all;
use function sprintf;
use function strtolower;
use function strtoupper;
use function trim;

/**
 * PSR-15 middleware for HTTP caching with ETag support
 *
 * Features:
 * - Automatic ETag generation
 * - 304 Not Modified responses
 * - Cache-Control header management
 * - Optional Vary header for headers the representation depends on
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
     * Header field name (RFC 9110 token) without the wildcard
     */
    private const string HEADER_NAME_PATTERN = "/^[A-Za-z0-9!#$%&'+.^_`|~-]+$/";

    /**
     * @var list<string>
     */
    private array $credentialHeaders;

    /**
     * @var list<string>
     */
    private array $cacheableMethods;

    /**
     * @var list<string>
     */
    private array $varyHeaders;

    /**
     * @param string $etagAlgorithm Hash algorithm for strong and weak ETags, one of hash_algos()
     * @param array<string> $cacheableMethods HTTP methods eligible for caching (case-insensitive)
     * @param array<int> $cacheableStatuses Status codes eligible for caching; the default is the
     *                                      heuristically cacheable set of RFC 9110 §15.1
     * @param array<string> $additionalCredentialHeaders Further request headers that carry credentials;
     *                                                   added to CREDENTIAL_HEADERS, never replacing them
     * @param array<string> $varyHeaders Request headers the response depends on (for example Accept);
     *                                   merged into the Vary header of cacheable responses
     *
     * @throws InvalidArgumentException When the ETag algorithm is unknown or a Vary header name is invalid
     */
    public function __construct(
        private bool $enabled = true,
        private ?CacheControlDirective $cacheControl = null,
        private bool $useWeakEtag = false,
        private string $etagAlgorithm = 'md5',
        array $cacheableMethods = ['GET', 'HEAD'],
        private array $cacheableStatuses = [200, 203, 204, 206, 300, 301, 308, 404, 405, 410, 414, 501],
        array $additionalCredentialHeaders = [],
        array $varyHeaders = [],
    ) {
        ETagGenerator::assertSupportedAlgorithm($etagAlgorithm);

        foreach ($varyHeaders as $header) {
            if (preg_match(self::HEADER_NAME_PATTERN, $header) !== 1) {
                throw new InvalidArgumentException(sprintf('"%s" is not a valid Vary header name', $header));
            }
        }

        $this->credentialHeaders = array_values([...self::CREDENTIAL_HEADERS, ...$additionalCredentialHeaders]);
        $this->cacheableMethods = array_values(array_map(
            static fn (string $method): string => strtoupper(trim($method)),
            $cacheableMethods,
        ));
        $this->varyHeaders = array_values($varyHeaders);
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

        $response = $this->withVary($response);

        // A Cache-Control set by the handler is respected as-is
        if (!$response->hasHeader('Cache-Control')) {
            $response = $response->withHeader('Cache-Control', $this->resolveCacheControl($request, $response));
        }

        // Generate ETag if not present
        if (!$response->hasHeader('ETag') && $this->canGenerateEtag($request, $response)) {
            $etag = ETagGenerator::generateWithAlgorithm($response, $this->etagAlgorithm, $this->useWeakEtag);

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
            // Return 304 Not Modified (RFC 9110 §15.4.5): no content, so no
            // representation metadata; validators, Cache-Control and Vary stay
            return $response
                ->withStatus(304, 'Not Modified')
                ->withBody(new EmptyStream())
                ->withoutHeader('Content-Type')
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
     * The header is parsed as a list of entity-tags (RFC 9110 §8.8.3), so a
     * comma inside a quoted tag does not split it, and weak comparison applies
     * (RFC 9110 §13.1.2). The wildcard "*" is not honoured: for GET and HEAD it
     * would turn every existing resource into a 304, whatever its content.
     */
    private function etagMatches(string $etag, string $ifNoneMatch): bool
    {
        if (preg_match_all('/(?:W\/)?"[^"]*"/', $ifNoneMatch, $matches) === 0) {
            return false;
        }

        foreach ($matches[0] as $conditionalEtag) {
            if (ETagGenerator::matches($etag, $conditionalEtag)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an ETag should be computed for the response
     *
     * A HEAD response is usually sent without a body, and the ETag of an empty
     * body would never match the one the same resource has for GET. A body that
     * cannot be rewound (streamed) cannot be hashed without consuming it.
     */
    private function canGenerateEtag(ServerRequestInterface $request, ResponseInterface $response): bool
    {
        if (strtoupper($request->getMethod()) === 'HEAD' && $response->getBody()->getSize() === 0) {
            return false;
        }

        return ETagGenerator::canGenerate($response);
    }

    /**
     * Merge the configured Vary headers into the response
     *
     * Existing Vary entries are kept (names compare case-insensitively), and
     * "Vary: *" is never extended.
     *
     * @throws InvalidArgumentException
     */
    private function withVary(ResponseInterface $response): ResponseInterface
    {
        if ($this->varyHeaders === []) {
            return $response;
        }

        $existing = array_values(array_filter(
            array_map('trim', explode(',', $response->getHeaderLine('Vary'))),
            static fn (string $name): bool => $name !== '',
        ));

        if (in_array('*', $existing, true)) {
            return $response;
        }

        $known = array_map('strtolower', $existing);

        foreach ($this->varyHeaders as $header) {
            if (!in_array(strtolower($header), $known, true)) {
                $existing[] = $header;
                $known[] = strtolower($header);
            }
        }

        return $response->withHeader('Vary', implode(', ', $existing));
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
