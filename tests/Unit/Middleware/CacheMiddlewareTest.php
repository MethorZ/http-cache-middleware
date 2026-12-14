<?php

declare(strict_types=1);

namespace MethorZ\HttpCache\Tests\Unit\Middleware;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use MethorZ\HttpCache\Directive\CacheControlDirective;
use MethorZ\HttpCache\Middleware\CacheMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use InvalidArgumentException;
use RuntimeException;

final class CacheMiddlewareTest extends TestCase
{
    public function testAddsEtagToResponse(): void
    {
        $middleware = new CacheMiddleware();
        $request = new ServerRequest('GET', '/test');
        $response = $this->createResponse('test content');
        $handler = $this->createHandler($response);

        $result = $middleware->process($request, $handler);

        $this->assertTrue($result->hasHeader('ETag'));
    }

    public function testAddsCacheControlHeader(): void
    {
        $cacheControl = CacheControlDirective::create()->public()->maxAge(3600);
        $middleware = new CacheMiddleware(cacheControl: $cacheControl);

        $request = new ServerRequest('GET', '/test');
        $response = $this->createResponse('test');
        $handler = $this->createHandler($response);

        $result = $middleware->process($request, $handler);

        $this->assertTrue($result->hasHeader('Cache-Control'));
        $this->assertStringContainsString('public', $result->getHeaderLine('Cache-Control'));
    }

    public function testReturns304WhenEtagMatches(): void
    {
        $middleware = new CacheMiddleware();
        $content = 'test content';

        // First request to get ETag
        $request1 = new ServerRequest('GET', '/test');
        $response1 = $this->createResponse($content);
        $handler1 = $this->createHandler($response1);
        $result1 = $middleware->process($request1, $handler1);
        $etag = $result1->getHeaderLine('ETag');

        // Second request with If-None-Match
        $request2 = (new ServerRequest('GET', '/test'))
            ->withHeader('If-None-Match', $etag);
        $response2 = $this->createResponse($content);
        $handler2 = $this->createHandler($response2);
        $result2 = $middleware->process($request2, $handler2);

        $this->assertSame(304, $result2->getStatusCode());
    }

    public function testDoesNotCache304Response(): void
    {
        $middleware = new CacheMiddleware();
        $request = new ServerRequest('GET', '/test');

        $response = (new Response())->withStatus(304);
        $handler = $this->createHandler($response);

        $result = $middleware->process($request, $handler);

        $this->assertFalse($result->hasHeader('ETag'));
    }

    public function testOnlyCachesGetAndHeadMethods(): void
    {
        $middleware = new CacheMiddleware();

        // POST should not be cached
        $postRequest = new ServerRequest('POST', '/test');
        $postResponse = $this->createResponse('test');
        $postHandler = $this->createHandler($postResponse);
        $postResult = $middleware->process($postRequest, $postHandler);

        $this->assertFalse($postResult->hasHeader('ETag'));

        // GET should be cached
        $getRequest = new ServerRequest('GET', '/test');
        $getResponse = $this->createResponse('test');
        $getHandler = $this->createHandler($getResponse);
        $getResult = $middleware->process($getRequest, $getHandler);

        $this->assertTrue($getResult->hasHeader('ETag'));
    }

    public function testDisabledMiddlewareDoesNotModifyResponse(): void
    {
        $middleware = new CacheMiddleware(enabled: false);
        $request = new ServerRequest('GET', '/test');
        $response = $this->createResponse('test');
        $handler = $this->createHandler($response);

        $result = $middleware->process($request, $handler);

        $this->assertFalse($result->hasHeader('ETag'));
        $this->assertFalse($result->hasHeader('Cache-Control'));
    }

    public function testGeneratesWeakEtagWhenConfigured(): void
    {
        $middleware = new CacheMiddleware(useWeakEtag: true);
        $request = new ServerRequest('GET', '/test');
        $response = $this->createResponse('test');
        $handler = $this->createHandler($response);

        $result = $middleware->process($request, $handler);

        $etag = $result->getHeaderLine('ETag');
        $this->assertStringStartsWith('W/"', $etag);
    }

    public function testHandlesMultipleEtagsInIfNoneMatch(): void
    {
        $middleware = new CacheMiddleware();
        $content = 'test content';

        // Get the actual ETag
        $request1 = new ServerRequest('GET', '/test');
        $response1 = $this->createResponse($content);
        $handler1 = $this->createHandler($response1);
        $result1 = $middleware->process($request1, $handler1);
        $actualEtag = $result1->getHeaderLine('ETag');

        // Request with multiple ETags including the actual one
        $request2 = (new ServerRequest('GET', '/test'))
            ->withHeader('If-None-Match', '"old-etag", ' . $actualEtag);
        $response2 = $this->createResponse($content);
        $handler2 = $this->createHandler($response2);
        $result2 = $middleware->process($request2, $handler2);

        $this->assertSame(304, $result2->getStatusCode());
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testIgnoresWildcardIfNoneMatchForGet(): void
    {
        $middleware = new CacheMiddleware();
        $request = (new ServerRequest('GET', '/test'))
            ->withHeader('If-None-Match', '*');
        $response = $this->createResponse('test');
        $handler = $this->createHandler($response);

        $result = $middleware->process($request, $handler);

        $this->assertSame(200, $result->getStatusCode());
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testDoesNotReturn304ForNonSuccessfulResponse(): void
    {
        $middleware = new CacheMiddleware();
        $response = $this->createResponse('not found')
            ->withStatus(404)
            ->withHeader('ETag', '"missing"');
        $request = (new ServerRequest('GET', '/missing'))
            ->withHeader('If-None-Match', '"missing"');

        $result = $middleware->process($request, $this->createHandler($response));

        $this->assertSame(404, $result->getStatusCode());
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testDefaultCacheControlIsPrivate(): void
    {
        $middleware = new CacheMiddleware();
        $request = new ServerRequest('GET', '/test');

        $result = $middleware->process($request, $this->createHandler($this->createResponse('test')));

        $this->assertSame('private', $result->getHeaderLine('Cache-Control'));
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    #[DataProvider('credentialedRequestProvider')]
    public function testCredentialedRequestIsNeverPubliclyCacheable(string $header, string $value): void
    {
        $middleware = new CacheMiddleware(
            cacheControl: CacheControlDirective::create()->public()->maxAge(3600),
        );
        $request = (new ServerRequest('GET', '/test'))->withHeader($header, $value);

        $result = $middleware->process($request, $this->createHandler($this->createResponse('user data')));

        $this->assertSame('private, no-store', $result->getHeaderLine('Cache-Control'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function credentialedRequestProvider(): iterable
    {
        yield 'Authorization' => ['Authorization', 'Bearer secret-token'];
        yield 'Cookie' => ['Cookie', 'session=abc123'];
        yield 'Proxy-Authorization' => ['Proxy-Authorization', 'Basic dXNlcjpwYXNz'];
        yield 'X-API-Key' => ['X-API-Key', 'secret-key'];
        yield 'X-Auth-Token' => ['X-Auth-Token', 'secret-token'];
        yield 'X-Access-Token' => ['X-Access-Token', 'secret-token'];
        yield 'X-Session-Token' => ['X-Session-Token', 'secret-token'];
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testAdditionalCredentialHeaderIsNeverPubliclyCacheable(): void
    {
        $middleware = new CacheMiddleware(
            cacheControl: CacheControlDirective::create()->public()->maxAge(3600),
            additionalCredentialHeaders: ['X-Tenant-Session'],
        );
        $request = (new ServerRequest('GET', '/test'))->withHeader('x-tenant-session', 'abc123');

        $result = $middleware->process($request, $this->createHandler($this->createResponse('user data')));

        $this->assertSame('private, no-store', $result->getHeaderLine('Cache-Control'));
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testAdditionalCredentialHeadersDoNotReplaceBuiltInOnes(): void
    {
        $middleware = new CacheMiddleware(
            cacheControl: CacheControlDirective::create()->public()->maxAge(3600),
            additionalCredentialHeaders: ['X-Tenant-Session'],
        );
        $request = (new ServerRequest('GET', '/test'))->withHeader('Authorization', 'Bearer secret-token');

        $result = $middleware->process($request, $this->createHandler($this->createResponse('user data')));

        $this->assertSame('private, no-store', $result->getHeaderLine('Cache-Control'));
    }

    /**
     * 308 is heuristically cacheable (RFC 9110 §15.1), so it must be covered by default
     *
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testPermanentRedirectOnCredentialedRequestIsNotStored(): void
    {
        $middleware = new CacheMiddleware(
            cacheControl: CacheControlDirective::create()->public()->maxAge(3600),
        );
        $request = (new ServerRequest('GET', '/old'))->withHeader('Cookie', 'session=abc123');
        $response = (new Response(308))->withHeader('Location', '/new');

        $result = $middleware->process($request, $this->createHandler($response));

        $this->assertSame('private, no-store', $result->getHeaderLine('Cache-Control'));
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testConfiguredDirectiveWithoutVisibilityIsPrivate(): void
    {
        $middleware = new CacheMiddleware(cacheControl: CacheControlDirective::create()->maxAge(3600));
        $request = new ServerRequest('GET', '/test');

        $result = $middleware->process($request, $this->createHandler($this->createResponse('test')));

        $this->assertSame('private, max-age=3600', $result->getHeaderLine('Cache-Control'));
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testConfiguredSharedMaxAgeIsKeptVerbatim(): void
    {
        $middleware = new CacheMiddleware(
            cacheControl: CacheControlDirective::create()->maxAge(60)->sMaxAge(3600),
        );
        $request = new ServerRequest('GET', '/test');

        $result = $middleware->process($request, $this->createHandler($this->createResponse('test')));

        $this->assertSame('max-age=60, s-maxage=3600', $result->getHeaderLine('Cache-Control'));
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testDoesNotReturn304ForUnsafeMethod(): void
    {
        $middleware = new CacheMiddleware(cacheableMethods: ['GET', 'POST']);
        $response = $this->createResponse('created')->withHeader('ETag', '"v1"');
        $request = (new ServerRequest('POST', '/items'))->withHeader('If-None-Match', '"v1"');

        $result = $middleware->process($request, $this->createHandler($response));

        $this->assertSame(200, $result->getStatusCode());
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testResponseSettingCookieIsNeverPubliclyCacheable(): void
    {
        $middleware = new CacheMiddleware(
            cacheControl: CacheControlDirective::create()->public()->maxAge(3600),
        );
        $request = new ServerRequest('GET', '/login');
        $response = $this->createResponse('welcome')->withHeader('Set-Cookie', 'session=abc123; HttpOnly');

        $result = $middleware->process($request, $this->createHandler($response));

        $this->assertSame('private, no-store', $result->getHeaderLine('Cache-Control'));
    }

    /**
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testRespectsHandlerCacheControlOnCredentialedRequest(): void
    {
        $middleware = new CacheMiddleware();
        $request = (new ServerRequest('GET', '/test'))->withHeader('Authorization', 'Bearer secret-token');
        $response = $this->createResponse('shared')->withHeader('Cache-Control', 'public, max-age=60');

        $result = $middleware->process($request, $this->createHandler($response));

        $this->assertSame('public, max-age=60', $result->getHeaderLine('Cache-Control'));
    }

    public function testDoesNotOverwriteExistingCacheControl(): void
    {
        $cacheControl = CacheControlDirective::create()->public()->maxAge(3600);
        $middleware = new CacheMiddleware(cacheControl: $cacheControl);

        $request = new ServerRequest('GET', '/test');
        $response = $this->createResponse('test')
            ->withHeader('Cache-Control', 'private, max-age=60');
        $handler = $this->createHandler($response);

        $result = $middleware->process($request, $handler);

        $this->assertStringContainsString('private', $result->getHeaderLine('Cache-Control'));
        $this->assertStringNotContainsString('public', $result->getHeaderLine('Cache-Control'));
    }

    public function testDoesNotOverwriteExistingEtag(): void
    {
        $middleware = new CacheMiddleware();
        $request = new ServerRequest('GET', '/test');
        $response = $this->createResponse('test')
            ->withHeader('ETag', '"custom-etag"');
        $handler = $this->createHandler($response);

        $result = $middleware->process($request, $handler);

        $this->assertSame('"custom-etag"', $result->getHeaderLine('ETag'));
    }

    private function createResponse(string $content): ResponseInterface
    {
        $response = new Response();
        $body = new Stream(fopen('php://temp', 'r+'));
        $body->write($content);
        $body->rewind();

        return $response->withBody($body);
    }

    private function createHandler(ResponseInterface $response): RequestHandlerInterface
    {
        return new class ($response) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }
}
