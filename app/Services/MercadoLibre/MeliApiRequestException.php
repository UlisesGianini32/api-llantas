<?php

namespace App\Services\MercadoLibre;

use RuntimeException;
use Throwable;

class MeliApiRequestException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus = 0,
        ?Throwable $previous = null,
        private readonly ?string $responseBody = null,
        private readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public function responseBody(): ?string
    {
        return $this->responseBody;
    }

    public function retryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }
}
