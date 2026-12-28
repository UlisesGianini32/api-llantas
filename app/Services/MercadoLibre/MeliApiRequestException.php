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

    /**
     * Distingue un HTTP 403 específico por recurso obsoleto/deprecado (p.ej. multiget GET /items?ids=...)
     * de un HTTP 403 real de autorización o permisos.
     */
    public function isDeprecatedResourceError(): bool
    {
        if ($this->httpStatus !== 403) {
            return false;
        }

        $haystack = strtolower($this->getMessage().' '.($this->responseBody ?? ''));

        return str_contains($haystack, 'resource deprecated')
            || str_contains($haystack, 'no longer allowed to consume this resource')
            || str_contains($haystack, 'resource_deprecated');
    }
}
