<?php

namespace App\Services\Cargas\SpSync;

class SpSyncException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $controlledMessage,
        ?\Throwable $previous = null,
        public readonly ?string $runId = null,
    ) {
        parent::__construct($controlledMessage, 0, $previous);
    }
}
