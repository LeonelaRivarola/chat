<?php
declare(strict_types=1);

namespace Chat\Integrations\Ai;

final class LlmException extends \RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 0)
    {
        parent::__construct($message);
    }
}
