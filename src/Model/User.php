<?php

declare(strict_types=1);

namespace Survos\Forgejo\Model;

final readonly class User
{
    public function __construct(
        public int $id,
        public string $login,
        public bool $isAdmin = false,
        public ?string $fullName = null,
    ) {
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self((int) ($a['id'] ?? 0), (string) $a['login'], (bool) ($a['is_admin'] ?? false), ($a['full_name'] ?? '') ?: null);
    }
}
