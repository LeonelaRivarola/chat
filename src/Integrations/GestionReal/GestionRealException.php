<?php
declare(strict_types=1);

namespace Chat\Integrations\GestionReal;

final class GestionRealException extends \RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 0)
    {
        parent::__construct($message);
    }
}
