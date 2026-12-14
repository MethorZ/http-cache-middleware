<?php

declare(strict_types=1);

namespace MethorZ\HttpCache\Tests\Unit\Integration\Mezzio;

use InvalidArgumentException;
use MethorZ\HttpCache\Integration\Mezzio\CacheMiddlewareFactory;
use MethorZ\HttpCache\Middleware\CacheMiddleware;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final class CacheMiddlewareFactoryTest extends TestCase
{
    /**
     * @throws ContainerExceptionInterface
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testDefaultConfigurationIsPrivate(): void
    {
        $middleware = (new CacheMiddlewareFactory())($this->createContainer([]));

        $this->assertSame('private, max-age=300', $this->cacheControlFor($middleware));
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testPublicCachingIsOptIn(): void
    {
        $middleware = (new CacheMiddlewareFactory())($this->createContainer([
            'http_cache' => ['public' => true, 'max_age' => 60],
        ]));

        $this->assertSame('public, max-age=60', $this->cacheControlFor($middleware));
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testNonBooleanPublicValueStaysPrivate(): void
    {
        $middleware = (new CacheMiddlewareFactory())($this->createContainer([
            'http_cache' => ['public' => 'false'],
        ]));

        $this->assertSame('private, max-age=300', $this->cacheControlFor($middleware));
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws ExpectationFailedException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testConfiguredAdditionalCredentialHeaderIsNeverStored(): void
    {
        $middleware = (new CacheMiddlewareFactory())($this->createContainer([
            'http_cache' => ['public' => true, 'additional_credential_headers' => ['X-Tenant-Session']],
        ]));

        $this->assertSame(
            'private, no-store',
            $this->cacheControlFor($middleware, ['X-Tenant-Session' => 'abc123']),
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException
     */
    public function testRejectsInvalidAdditionalCredentialHeaders(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CacheMiddlewareFactory())($this->createContainer([
            'http_cache' => ['additional_credential_headers' => ['X-Valid', 42]],
        ]));
    }

    /**
     * @param array<string, string> $requestHeaders
     *
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    private function cacheControlFor(CacheMiddleware $middleware, array $requestHeaders = []): string
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], 'body');
            }
        };

        $request = new ServerRequest('GET', '/test', $requestHeaders);

        return $middleware->process($request, $handler)->getHeaderLine('Cache-Control');
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createContainer(array $config): ContainerInterface
    {
        return new class ($config) implements ContainerInterface {
            /**
             * @param array<string, mixed> $config
             */
            public function __construct(private readonly array $config)
            {
            }

            public function get(string $id): mixed
            {
                return $this->config;
            }

            public function has(string $id): bool
            {
                return $id === 'config';
            }
        };
    }
}
