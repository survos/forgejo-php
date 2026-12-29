<?php

declare(strict_types=1);

namespace Survos\Forgejo\Exception;

/** Base for everything this client throws. A message never contains the token. */
class ForgejoException extends \RuntimeException
{
}
