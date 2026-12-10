<?php

namespace App\Services\Autopartes\Meli;

use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * PASO 3.7: Protección estricta contra SSRF, DNS rebinding, redirecciones inseguras,
 * MIME falsos y bombas de descompresión para imágenes externas y archivos cargados.
 */
class ExternalImageSecurityService
{
    /** @var list<string> */
    public const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /** @var list<string> */
    private const BLOCKED_HOSTS = [
        'localhost',
        'localhost.localdomain',
        '127.0.0.1',
        '::1',
        '0.0.0.0',
        '169.254.169.254',
        'metadata.google.internal',
        'metadata.goog',
        'metadata',
    ];

    /**
     * Valida URL externa contra SSRF, esquema HTTPS, allowlist de hosts y resolución DNS segura.
     *
     * @param  ?callable(string): list<string>  $dnsResolver  Inyectable para pruebas deterministas de DNS rebinding.
     * @return array{url: string, host: string, resolved_ips: list<string>}
     */
    public function validateExternalUrl(string $url, ?callable $dnsResolver = null): array
    {
        $trimmed = trim($url);
        if ($trimmed === '' || mb_strlen($trimmed) > 1000) {
            throw ValidationException::withMessages(['url' => 'URL vacía o demasiado extensa.']);
        }

        $parsed = parse_url($trimmed);
        if (! is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw ValidationException::withMessages(['url' => 'Formato de URL inválido.']);
        }

        if (strtolower((string) $parsed['scheme']) !== 'https') {
            throw ValidationException::withMessages(['url' => 'Solo se permiten URLs con protocolo HTTPS.']);
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            throw ValidationException::withMessages(['url' => 'No se permiten credenciales incrustadas en la URL.']);
        }

        if (isset($parsed['port']) && (int) $parsed['port'] !== 443) {
            throw ValidationException::withMessages(['url' => 'Solo se permite el puerto estándar HTTPS (443).']);
        }

        $host = strtolower(trim((string) $parsed['host'], '[]'));
        if ($host === '' || in_array($host, self::BLOCKED_HOSTS, true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw ValidationException::withMessages(['url' => "Host bloqueado por política anti-SSRF: [{$host}]."]);
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! $this->isPublicIp($host)) {
                throw ValidationException::withMessages(['url' => "Dirección IP privada o reservada bloqueada: [{$host}]."]);
            }
            throw ValidationException::withMessages(['url' => 'No se permiten direcciones IP directas; el host debe pertenecer a la lista blanca autorizada.']);
        }

        if (! $this->isHostAllowed($host)) {
            throw ValidationException::withMessages([
                'url' => "El host [{$host}] no pertenece a la lista blanca de fuentes de imágenes autorizadas.",
            ]);
        }

        $ips = $this->resolveHostIps($host, $dnsResolver);
        if ($ips === []) {
            throw ValidationException::withMessages(['url' => "No fue posible resolver DNS seguro para [{$host}]."]);
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                throw ValidationException::withMessages([
                    'url' => "Bloqueado por protección anti-DNS-rebinding: [{$host}] resolvió a IP no pública [{$ip}].",
                ]);
            }
        }

        return [
            'url' => $trimmed,
            'host' => $host,
            'resolved_ips' => $ips,
        ];
    }

    /**
     * Descarga segura de imagen externa validando cada salto de redirección (sin enviar cookies/tokens)
     * e inspeccionando el binario real (MIME, dimensiones, píxeles y SHA-256).
     *
     * @param  ?callable(string): list<string>  $dnsResolver
     * @return array{
     *     bytes: string,
     *     final_url: string,
     *     mime_type: string,
     *     width: int,
     *     height: int,
     *     size_bytes: int,
     *     sha256: string
     * }
     */
    public function fetchAndValidateImage(string $url, ?callable $dnsResolver = null): array
    {
        $currentUrl = $url;
        $maxRedirects = 3;
        $maxBytes = max(262144, (int) config('autopartes.meli.media_max_bytes', 8 * 1024 * 1024));

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $validated = $this->validateExternalUrl($currentUrl, $dnsResolver);

            $response = Http::withoutRedirecting()
                ->timeout(10)
                ->withHeaders(['User-Agent' => 'AutopartesMediaValidator/1.0'])
                ->get($validated['url']);

            $status = $response->status();
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if ($hop >= $maxRedirects) {
                    throw ValidationException::withMessages(['url' => 'Se excedió el máximo de redirecciones permitidas (3).']);
                }
                $location = trim((string) $response->header('Location'));
                if ($location === '') {
                    throw ValidationException::withMessages(['url' => 'Redirección sin encabezado Location válido.']);
                }
                $currentUrl = $location;

                continue;
            }

            if (! $response->successful()) {
                throw ValidationException::withMessages(['url' => "La fuente externa devolvió HTTP {$status}."]);
            }

            $bytes = $response->body();
            if (strlen($bytes) > $maxBytes) {
                throw ValidationException::withMessages(['url' => 'La imagen externa supera el tamaño máximo permitido.']);
            }

            $inspected = $this->inspectImageBytes($bytes);

            return array_merge($inspected, [
                'bytes' => $bytes,
                'final_url' => $validated['url'],
            ]);
        }

        throw ValidationException::withMessages(['url' => 'No se pudo completar la descarga segura de la imagen.']);
    }

    /**
     * Valida binario real de imagen (MIME por contenido, dimensiones, bomba de píxeles y SHA-256).
     *
     * @return array{mime_type: string, width: int, height: int, size_bytes: int, sha256: string}
     */
    public function inspectImageBytes(string $bytes): array
    {
        $sizeBytes = strlen($bytes);
        $maxBytes = max(262144, (int) config('autopartes.meli.media_max_bytes', 8 * 1024 * 1024));
        if ($sizeBytes === 0) {
            throw ValidationException::withMessages(['file' => 'El archivo de imagen está vacío.']);
        }
        if ($sizeBytes > $maxBytes) {
            throw ValidationException::withMessages(['file' => "La imagen supera el tamaño máximo permitido ({$maxBytes} bytes)."]);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = strtolower((string) $finfo->buffer($bytes));
        if (! in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            throw ValidationException::withMessages([
                'file' => "Tipo MIME real no permitido: [{$mime}]. Solo se aceptan JPEG, PNG o WEBP válidos.",
            ]);
        }

        $info = @getimagesizefromstring($bytes);
        if (! is_array($info) || empty($info[0]) || empty($info[1])) {
            throw ValidationException::withMessages(['file' => 'El binario no corresponde a una imagen válida o está corrupto.']);
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        $maxPixels = max(1000000, (int) config('autopartes.meli.media_max_pixels', 25000000));
        if (($width * $height) > $maxPixels) {
            throw ValidationException::withMessages(['file' => 'Imagen rechazada por exceder el límite seguro de píxeles (protección contra bomba de descompresión).']);
        }

        $minDim = max(200, (int) config('autopartes.meli.media_min_dimension', 500));
        if (max($width, $height) < $minDim) {
            throw ValidationException::withMessages([
                'file' => "Imagen demasiado pequeña ({$width}x{$height}). Mercado Libre exige al menos {$minDim}px en su lado mayor.",
            ]);
        }

        return [
            'mime_type' => $mime,
            'width' => $width,
            'height' => $height,
            'size_bytes' => $sizeBytes,
            'sha256' => hash('sha256', $bytes),
        ];
    }

    public function isHostAllowed(string $host): bool
    {
        $allowed = (array) config('autopartes.meli.media_allowed_hosts', []);
        foreach ($allowed as $entry) {
            $pattern = strtolower(trim((string) $entry));
            if ($pattern === '') {
                continue;
            }
            if ($host === $pattern || str_ends_with($host, '.'.$pattern)) {
                return true;
            }
        }

        return false;
    }

    public function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /**
     * @param  ?callable(string): list<string>  $dnsResolver
     * @return list<string>
     */
    private function resolveHostIps(string $host, ?callable $dnsResolver): array
    {
        if ($dnsResolver !== null) {
            return array_values(array_filter(array_map('strval', $dnsResolver($host))));
        }

        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }

        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (! empty($rec['ipv6'])) {
                        $ips[] = (string) $rec['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }
}
