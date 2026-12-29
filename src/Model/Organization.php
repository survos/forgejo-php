<?php

declare(strict_types=1);

namespace Survos\Forgejo\Model;

final readonly class Organization
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $fullName = null,
        public string $visibility = 'public',
        public ?string $description = null,
    ) {
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self((int) ($a['id'] ?? 0), (string) ($a['username'] ?? $a['name']), ($a['full_name'] ?? '') ?: null,
            (string) ($a['visibility'] ?? 'public'), ($a['description'] ?? '') ?: null);
    }
}
