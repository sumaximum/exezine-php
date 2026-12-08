<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * MAXFI could not process the request (HTTP 5xx). Requests that are safe to repeat
 * are retried automatically before this is thrown.
 */
class ServerException extends ApiException
{
}
