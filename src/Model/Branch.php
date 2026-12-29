<?php

declare(strict_types=1);

namespace Survos\Forgejo\Model;

final readonly class Branch
{
    public function __construct(
        public string $name,
        public string $commit,
        public bool $protected = false,
    ) {
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self((string) ($a['name'] ?? ''), (string) ($a['commit']['id'] ?? ''), (bool) ($a['protected'] ?? false));
    }
}
