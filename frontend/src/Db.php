<?php

declare(strict_types=1);

namespace Reader;

use PDO;
use RuntimeException;

/** Builds the PDO connection from the same DB_* variables the backend uses. */
final class Db
{
    private const REQUIRED = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];

    /** @param array<string, string|false> $env */
    public static function connect(array $env, int $timeoutSeconds = 3): PDO
    {
        $missing = array_values(array_filter(
            self::REQUIRED,
            static fn (string $k): bool => !isset($env[$k]) || $env[$k] === false || $env[$k] === ''
        ));
        if ($missing !== []) {
            throw new RuntimeException('Missing environment variables: ' . implode(', ', $missing));
        }
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env['DB_HOST'], $env['DB_PORT'], $env['DB_NAME']);
        $pdo = new PDO($dsn, (string) $env['DB_USER'], (string) $env['DB_PASSWORD'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => $timeoutSeconds,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    /** @return array<string, string|false> */
    public static function envFromProcess(): array
    {
        $env = [];
        foreach (self::REQUIRED as $k) {
            $env[$k] = getenv($k);
        }
        return $env;
    }
}
