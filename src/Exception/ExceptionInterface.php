<?php

declare(strict_types=1);

namespace Maxfi\Exception;

/**
 * Implemented by every exception the MAXFI library throws.
 * Catch this to handle all library errors in one place.
 */
interface ExceptionInterface extends \Throwable
{
}
