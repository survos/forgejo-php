<?php

declare(strict_types=1);

namespace Survos\Forgejo\Model;

/** The answer to an LFS batch "download" query: which objects the server holds. Nothing is downloaded. */
final readonly class LfsAvailability
{
    /**
     * @param list<string> $present oids the server can serve
     * @param list<string> $missing oids it reported as absent (or answered with any other per-object error)
     */
    public function __construct(
        public array $present,
        public array $missing,
    ) {
    }

    public function complete(): bool
    {
        return [] === $this->missing;
    }
}
