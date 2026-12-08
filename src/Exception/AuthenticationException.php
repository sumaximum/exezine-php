<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * The API key is missing, invalid or revoked, or a live key was used by an account
 * that is not enabled for live payments yet (HTTP 401).
 */
class AuthenticationException extends ApiException
{
}
