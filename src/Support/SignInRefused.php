<?php

declare(strict_types=1);

namespace AltDesign\RiffRaff\Support;

use RuntimeException;

/**
 * RiffRaff answered the email and password sign-in with a refusal. The message
 * is RiffRaff's own, so it stays accurate as the reasons for refusing change.
 */
class SignInRefused extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
