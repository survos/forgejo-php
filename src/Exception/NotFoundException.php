<?php

declare(strict_types=1);

namespace Survos\Forgejo\Exception;

/**
 * 404. Forgejo also answers 404 for a private resource the token cannot see, so "not found" can mean "not visible":
 * the lookup methods that return null say "absent or hidden", never "certainly absent".
 */
final class NotFoundException extends ApiException
{
}
