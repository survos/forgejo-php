<?php

declare(strict_types=1);

namespace Survos\Forgejo\Exception;

/** 401 or 403: the token is missing, wrong, expired, or lacks the scope or permission for this call. */
final class AuthenticationException extends ApiException
{
}
