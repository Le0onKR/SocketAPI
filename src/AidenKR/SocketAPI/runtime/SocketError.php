<?php

declare(strict_types=1);

namespace AidenKR\SocketAPI\runtime;

use RuntimeException;
use Throwable;

final class SocketError extends RuntimeException {

    public function __construct(
        protected readonly string $operation,
        string $message,
        protected readonly string $cid,
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getOperation(): string
    {
        return $this->operation;
    }

    public function getCID(): string
    {
        return $this->cid;
    }
}