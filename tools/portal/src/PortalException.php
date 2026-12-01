<?php

declare(strict_types=1);

final class PortalException extends RuntimeException
{
    /** @param string[] $details */
    public function __construct(string $message, public readonly array $details = [])
    {
        parent::__construct($details ? $message . PHP_EOL . '  ' . implode(PHP_EOL . '  ', $details) : $message);
    }
}
