<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * A method was called with an invalid argument. Raised before any request is sent.
 */
class InvalidArgumentException extends \InvalidArgumentException implements ExceptionInterface
{
}
