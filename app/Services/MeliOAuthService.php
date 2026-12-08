<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * OAuth 2.0 de Mercado Libre: Authorization Code (server-side) y refresh token.
 *
 * @see https://developers.mercadolibre.com.mx/es_ar/autenticacion-y-autorizacion
 */
class MeliOAuthService
{
    private const MAX_ATTEMPTS = 3;

    public function tokenEndpoint(): string
    {
        return rtrim((string) config('services.meli.oauth_token_url', 'https://api.mercadolibre.com/oauth/token'), '/');
    }

    /**
     * POST /oauth/token como en la documentación (body x-www-form-urlencoded, Accept: application/json).
     *
     * @param  array<string, string>  $formFields
     * @return array<string, mixed>
     */
    public function requestToken(array $formFields): array
    {
        $lastResponse = null;
        $lastException = null;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $response = Http::timeout(30)
                    ->withHeaders(['Accept' => 'application/json'])
                    ->asForm()
                    ->post($this->tokenEndpoint(), $formFields);

                $lastResponse = $response;
                $lastException = null;
            } catch (ConnectionException $exception) {
                $lastException = $exception;

                if ($attempt < self::MAX_ATTEMPTS) {
                    Sleep::sleep(min(4, 2 ** ($attempt - 1)));

                    continue;
                }

                throw new RuntimeException('Mercado Libre oauth/token: error de conexión.', 0, $exception);
            }

            $data = $response->json();
            if (! is_array($data)) {
                $data = [];
            }

            if ($response->successful() && ! empty($data['access_token'])) {
                return $data;
            }

            if (($response->status() === 429 || $response->serverError()) && $attempt < self::MAX_ATTEMPTS) {
                $retryAfter = trim((string) $response->header('Retry-After'));
                $delay = ctype_digit($retryAfter) ? min(10, max(1, (int) $retryAfter)) : min(4, 2 ** ($attempt - 1));
                Sleep::sleep($delay);

                continue;
            }

            $error = (string) ($data['error'] ?? 'http_'.$response->status());
            $rawDesc = (string) ($data['error_description'] ?? $data['message'] ?? 'solicitud rechazada');
            $desc = $this->sanitizeError($rawDesc);

            throw new RuntimeException("Mercado Libre oauth/token: {$error} — {$desc}");
        }

        $status = $lastResponse?->status() ?? 0;
        throw new RuntimeException("Mercado Libre oauth/token: http_{$status}", 0, $lastException);
    }

    private function sanitizeError(string $message): string
    {
        $sanitized = preg_replace([
            '/Bearer\s+[A-Za-z0-9._~-]+/i',
            '/\b(access_token|refresh_token|client_secret|authorization)\b\s*[=:]\s*[^\s,;]+/i',
            '/\bAPP_USR-[A-Za-z0-9_-]+\b/',
            '/\bTG-[A-Za-z0-9_-]+\b/',
        ], [
            'Bearer [REDACTED]',
            '$1=[REDACTED]',
            '[REDACTED]',
            '[REDACTED]',
        ], trim($message)) ?? 'error';

        return Str::limit(trim($sanitized), 160, '...');
    }

    /**
     * Paso 2: intercambiar `code` por access_token (y refresh_token si scope incluye offline_access).
     *
     * @return array<string, mixed>
     */
    public function exchangeAuthorizationCode(
        string $clientId,
        string $clientSecret,
        string $code,
        string $redirectUri,
        ?string $codeVerifier,
    ): array {
        $body = [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ];

        if ($codeVerifier !== null && $codeVerifier !== '') {
            $body['code_verifier'] = $codeVerifier;
        }

        return $this->requestToken($body);
    }

    /**
     * Renovar access_token con el último refresh_token válido.
     *
     * @return array<string, mixed>
     */
    public function refreshAccessToken(
        string $clientId,
        string $clientSecret,
        string $refreshToken,
    ): array {
        return $this->requestToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
        ]);
    }
}
