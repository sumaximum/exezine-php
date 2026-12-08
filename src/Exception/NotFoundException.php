<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * The object does not exist, belongs to another account, or belongs to the other mode
 * (a test key never sees live objects and vice versa) (HTTP 404).
 */
class NotFoundException extends ApiException
{
}
