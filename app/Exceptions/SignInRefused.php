<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Google or Apple answered, but Elifba does not let that account in (ADRs
 * 008 and 040). The reason is a translation key: the message carries no
 * address or name.
 */
final class SignInRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
