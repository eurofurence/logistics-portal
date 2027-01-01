<?php

namespace App\Services;

use RuntimeException;

class SsoException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 400)
    {
        parent::__construct($reason);
    }
}
