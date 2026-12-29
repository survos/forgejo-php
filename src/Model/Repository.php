<?php

declare(strict_types=1);

namespace Survos\Forgejo\Model;

final readonly class Repository
{
    /**
     * @param bool $empty Forgejo's own flag. It can stay true for a while after the first push into a repository
     *                    created empty; ask for the default branch when it matters.
     */
    public function __construct(
        public int $id,
        public string $owner,
        public string $name,
        public bool $private,
        public bool $archived,
        public bool $empty,
        public string $defaultBranch,
        public ?string $cloneUrl = null,
        public ?string $htmlUrl = null,
        public ?string $description = null,
        public bool $mirror = false,
        public int $size = 0,
        public ?\DateTimeImmutable $updatedAt = null,
    ) {
    }

    public function fullName(): string
    {
        return $this->owner.'/'.$this->name;
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        [$owner, $name] = isset($a['full_name']) ? explode('/', (string) $a['full_name'], 2) : [(string) ($a['owner']['login'] ?? ''), (string) $a['name']];

        return new self((int) ($a['id'] ?? 0), $owner, $name, (bool) ($a['private'] ?? true), (bool) ($a['archived'] ?? false),
            (bool) ($a['empty'] ?? false), (string) (($a['default_branch'] ?? '') ?: 'main'), ($a['clone_url'] ?? '') ?: null,
            ($a['html_url'] ?? '') ?: null, ($a['description'] ?? '') ?: null, (bool) ($a['mirror'] ?? false), (int) ($a['size'] ?? 0),
            isset($a['updated_at']) ? new \DateTimeImmutable((string) $a['updated_at']) : null);
    }
}
