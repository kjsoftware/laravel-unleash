<?php

namespace JWebb\Unleash\Exceptions;

use RuntimeException;
use Throwable;

class IncompleteCacheEntryException extends RuntimeException
{
    /**
     * @param list<string> $classes
     */
    public function __construct(public readonly string $cacheKey, public readonly array $classes, ?Throwable $previous = null)
    {
        parent::__construct(sprintf(
            'Unleash cache entry "%s" contains incomplete classes: %s. Check cache.serializable_classes.',
            $cacheKey,
            implode(', ', $classes),
        ), previous: $previous);
    }
}
