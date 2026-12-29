<?php

declare(strict_types=1);

namespace Survos\Forgejo\Model;

/** An LFS pointer: what `git lfs ls-files --json` lists for each file. */
final readonly class LfsObject
{
    public function __construct(
        public string $oid,
        public int $size,
    ) {
        if (!preg_match('/^[0-9a-f]{64}$/D', $oid) || $size < 0) {
            throw new \InvalidArgumentException('An LFS object needs a SHA-256 oid and a size.');
        }
    }
}
