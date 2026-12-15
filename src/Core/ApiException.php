<?php
declare(strict_types=1);

namespace Chat\Core;

final class ApiException extends \RuntimeException
{
    public function __construct(string $message, public int $status = 400, public array $extra = [])
    {
        parent::__construct($message);
    }
}
