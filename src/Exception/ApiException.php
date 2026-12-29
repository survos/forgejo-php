<?php

declare(strict_types=1);

namespace Survos\Forgejo\Exception;

/** Forgejo answered with an error status. `message` is Forgejo's own explanation when it sent one. */
class ApiException extends ForgejoException
{
    public function __construct(
        public readonly int $status,
        public readonly string $method,
        public readonly string $path,
        public readonly string $body = '',
    ) {
        $decoded = json_decode($body, true);
        $reason = is_array($decoded) && is_string($decoded['message'] ?? null) ? $decoded['message'] : '';
        parent::__construct(sprintf('Forgejo %s %s: %d%s', $method, $path, $status, '' === $reason ? '' : ' '.$reason), $status);
    }
}
