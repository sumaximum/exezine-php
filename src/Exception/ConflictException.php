<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * The request conflicts with the current state, e.g. a payout that can no longer be
 * canceled or a payout reference reused with other parameters (HTTP 409).
 */
class ConflictException extends ApiException
{
}
