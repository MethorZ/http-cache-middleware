<?php

declare(strict_types=1);

namespace MethorZ\HttpCache\Directive;

use InvalidArgumentException;

use function implode;
use function sprintf;

/**
 * Builds Cache-Control header directives
 *
 * Provides a fluent interface for constructing RFC 7234 compliant
 * Cache-Control headers. Instances are immutable: every method returns a
 * new directive and leaves the original untouched.
 *
 * Usage:
 * ```php
 * $directive = CacheControlDirective::create()
 *     ->public()
 *     ->maxAge(3600)
 *     ->mustRevalidate();
 *
 * $header = $directive->toString(); // "public, max-age=3600, must-revalidate"
 * ```
 */
final readonly class CacheControlDirective
{
    /**
     * @param array<string, int|string|bool> $directives Directive values
     */
    private function __construct(private array $directives = [])
    {
    }

    public static function create(): self
    {
        return new self();
    }

    /**
     * Response may be cached by any cache (opposite of private)
     */
    public function public(): self
    {
        return new self([...$this->without('private'), 'public' => true]);
    }

    /**
     * Response intended for single user, not shared caches
     */
    public function private(): self
    {
        return new self([...$this->without('public'), 'private' => true]);
    }

    /**
     * Response must not be cached
     */
    public function noCache(): self
    {
        return new self([...$this->directives, 'no-cache' => true]);
    }

    /**
     * Response must not be stored anywhere
     */
    public function noStore(): self
    {
        return new self([...$this->directives, 'no-store' => true]);
    }

    /**
     * Maximum age in seconds the response is considered fresh
     *
     * @throws InvalidArgumentException When the value is negative
     */
    public function maxAge(int $seconds): self
    {
        $seconds = self::assertNotNegative('max-age', $seconds);

        return new self([...$this->directives, 'max-age' => $seconds]);
    }

    /**
     * Shared cache maximum age (overrides max-age for shared caches)
     *
     * @throws InvalidArgumentException When the value is negative
     */
    public function sMaxAge(int $seconds): self
    {
        $seconds = self::assertNotNegative('s-maxage', $seconds);

        return new self([...$this->directives, 's-maxage' => $seconds]);
    }

    /**
     * Cache must revalidate when stale
     */
    public function mustRevalidate(): self
    {
        return new self([...$this->directives, 'must-revalidate' => true]);
    }

    /**
     * Shared cache must revalidate when stale
     */
    public function proxyRevalidate(): self
    {
        return new self([...$this->directives, 'proxy-revalidate' => true]);
    }

    /**
     * Cache must not transform the response
     */
    public function noTransform(): self
    {
        return new self([...$this->directives, 'no-transform' => true]);
    }

    /**
     * Cache can serve stale response while revalidating
     *
     * @throws InvalidArgumentException When the value is negative
     */
    public function staleWhileRevalidate(int $seconds): self
    {
        $seconds = self::assertNotNegative('stale-while-revalidate', $seconds);

        return new self([...$this->directives, 'stale-while-revalidate' => $seconds]);
    }

    /**
     * Cache can serve stale response if origin is unreachable
     *
     * @throws InvalidArgumentException When the value is negative
     */
    public function staleIfError(int $seconds): self
    {
        $seconds = self::assertNotNegative('stale-if-error', $seconds);

        return new self([...$this->directives, 'stale-if-error' => $seconds]);
    }

    /**
     * Response is immutable (will never change)
     */
    public function immutable(): self
    {
        return new self([...$this->directives, 'immutable' => true]);
    }

    /**
     * Convert directives to Cache-Control header string
     */
    public function toString(): string
    {
        $parts = [];

        foreach ($this->directives as $name => $value) {
            if ($value === true) {
                $parts[] = $name;
            } else {
                $parts[] = $name . '=' . $value;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Get directives as array
     *
     * @return array<string, int|string|bool>
     */
    public function toArray(): array
    {
        return $this->directives;
    }

    /**
     * @return array<string, int|string|bool>
     */
    private function without(string $name): array
    {
        $directives = $this->directives;
        unset($directives[$name]);

        return $directives;
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function assertNotNegative(string $directive, int $seconds): int
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException(
                sprintf('Cache-Control directive "%s" must not be negative, %d given', $directive, $seconds),
            );
        }

        return $seconds;
    }
}
