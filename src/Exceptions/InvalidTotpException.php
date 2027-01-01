<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Exceptions;

class InvalidTotpException extends ProtocolException
{
    public function __construct(string $message, public readonly string $domain)
    {
        parent::__construct($message);
    }
}
