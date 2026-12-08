<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * The request was rejected (HTTP 400, 410 or 422): a missing or invalid parameter,
 * an unsupported parameter, or a retired endpoint. Fix the request; repeating it will not help.
 */
class InvalidRequestException extends ApiException
{
}
