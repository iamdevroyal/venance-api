<?php

declare(strict_types=1);

namespace App\Domains\IdentityAccess\Contracts;

interface SmsTransportInterface
{
    public function send(string $e164Phone, string $message): void;
}
