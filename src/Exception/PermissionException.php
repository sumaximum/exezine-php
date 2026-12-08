<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * The key is valid but may not do this: a restricted key without the permission,
 * or a key pinned to another channel (HTTP 403).
 */
class PermissionException extends ApiException
{
}
