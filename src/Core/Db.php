<?php
declare(strict_types=1);

namespace Chat\Core;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                Config::get('DB_HOST', '127.0.0.1'),
                Config::get('DB_PORT', '3306'),
                Config::get('DB_NAME', 'chat_whatsapp')
            );
            $opts = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // Base remota (TiDB Cloud, Oracle): cada viaje a la base cuesta decenas de ms.
                // - Prepares emulados: 1 viaje por consulta en vez de 2-3 (preparar, ejecutar, cerrar).
                // - Conexion persistente: reutiliza la conexion TLS entre pedidos (evita ~4-5 viajes de handshake).
                PDO::ATTR_EMULATE_PREPARES => Config::get('DB_EMULATE_PREPARES', '1') === '1',
                PDO::ATTR_PERSISTENT => Config::get('DB_PERSISTENT', '1') === '1',
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00', NAMES utf8mb4",
            ];
            // MySQL en Oracle Cloud: si exige TLS, indicar el certificado CA en DB_SSL_CA.
            if ($ca = Config::get('DB_SSL_CA')) {
                $opts[PDO::MYSQL_ATTR_SSL_CA] = $ca;
            }
            self::$pdo = new PDO($dsn, Config::get('DB_USER', 'root'), Config::get('DB_PASS', ''), $opts);
        }
        return self::$pdo;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function val(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function exec(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    /**
     * Ejecuta una consulta. Si la base corto la conexion por inactividad (TiDB Cloud y otras bases remotas lo hacen),
     * se reconecta y reintenta UNA vez. Dentro de una transaccion no reintenta: lo hecho antes se perdio con la conexion.
     */
    private static function run(string $sql, array $params): \PDOStatement
    {
        $inTx = self::$pdo !== null && self::$pdo->inTransaction();
        try {
            $st = self::pdo()->prepare($sql);
            $st->execute($params);
            return $st;
        } catch (\PDOException $e) {
            if ($inTx || !self::isConnectionLost($e)) {
                throw $e;
            }
            self::$pdo = null;
            $st = self::pdo()->prepare($sql);
            $st->execute($params);
            return $st;
        }
    }

    public static function isConnectionLost(\PDOException $e): bool
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        $msg = $e->getMessage();
        return in_array($code, [2006, 2013], true) || str_contains($msg, 'gone away') || str_contains($msg, 'Lost connection');
    }

    public static function insert(string $sql, array $params = []): int
    {
        self::exec($sql, $params);
        return (int) self::pdo()->lastInsertId();
    }

    public static function isDuplicate(\PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
