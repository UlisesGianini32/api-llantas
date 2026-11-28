<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Self-contained fail-closed guard for isolated local MariaDB 10.5.29 concurrency tests.
 * Aligns strictly with repository staging database safety rules so the suite never depends
 * on untracked host files and can never connect to production or shared databases.
 */
final class WarehouseDispatchMariaDbGuard
{
    public const AUTHORIZED_DRIVER = 'mariadb';

    public const AUTHORIZED_HOST = '127.0.0.1';

    public const AUTHORIZED_PORT = '3307';

    /** @var list<string> */
    public const AUTHORIZED_PORTS = ['3307', '3308'];

    public const AUTHORIZED_DATABASE = 'api_llantas_staging_test';

    /** @var list<string> */
    public const AUTHORIZED_DATABASES = [
        'api_llantas_staging_test',
        'api_llantas_staging_core',
    ];

    /** @var list<string> */
    private const FORBIDDEN_MARKERS = [
        'api_llantas_prod',
        'mrpoolhmo',
        'plesk',
        'production',
    ];

    public static function assertAuthorized(
        string $driver,
        string $host,
        string|int $port,
        string $database,
        ?string $password = null,
        ?string $appEnv = null,
    ): void {
        if ($appEnv !== null && $appEnv !== 'testing') {
            throw new RuntimeException("Entorno no autorizado para pruebas MariaDB ({$appEnv}); se requiere APP_ENV=testing.");
        }

        $cleanDriver = strtolower(trim($driver));
        if ($cleanDriver !== self::AUTHORIZED_DRIVER) {
            throw new RuntimeException("Driver no autorizado: '{$driver}'. Se requiere '".self::AUTHORIZED_DRIVER."'.");
        }

        $cleanHost = strtolower(trim($host));
        if ($cleanHost !== self::AUTHORIZED_HOST) {
            throw new RuntimeException("Host rechazado: '{$host}'. Únicamente se permite '".self::AUTHORIZED_HOST."'.");
        }

        $cleanPort = trim((string) $port);
        if (! in_array($cleanPort, self::AUTHORIZED_PORTS, true)) {
            throw new RuntimeException("Puerto rechazado: '{$cleanPort}'. Únicamente se permiten ".implode(', ', self::AUTHORIZED_PORTS).'.');
        }

        $cleanDb = trim($database);
        if (in_array($cleanDb, ['api_llantas', 'api_llantas_staging', 'api_llantas_autopartes_staging_test'], true)) {
            throw new RuntimeException("Base de datos rechazada: '{$cleanDb}' está protegida.");
        }

        foreach (self::FORBIDDEN_MARKERS as $marker) {
            if (str_contains(strtolower($cleanHost), $marker) || str_contains(strtolower($cleanDb), $marker)) {
                throw new RuntimeException("Configuración rechazada por marcador prohibido '{$marker}'.");
            }
        }

        if (! in_array($cleanDb, self::AUTHORIZED_DATABASES, true)) {
            throw new RuntimeException("Base de datos no autorizada: '{$cleanDb}'. Permitidas: ".implode(', ', self::AUTHORIZED_DATABASES).'.');
        }

        if ($password !== null && trim($password) === '') {
            throw new RuntimeException('Se rechaza contraseña vacía para la instancia temporal MariaDB de pruebas.');
        }
    }
}
