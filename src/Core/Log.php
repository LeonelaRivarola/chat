<?php
declare(strict_types=1);

namespace Chat\Core;

final class Log
{
    /** Registra un error en la tabla error_log (y en archivo si la base no responde). */
    public static function error(string $source, string $message, array $context = []): void
    {
        try {
            Db::exec(
                'INSERT INTO error_log (source, message, context) VALUES (?,?,?)',
                [substr($source, 0, 60), substr($message, 0, 1000), $context ? json_encode($context, JSON_UNESCAPED_UNICODE) : null]
            );
        } catch (\Throwable $e) {
            @file_put_contents(
                ROOT . '/storage/logs/app.log',
                gmdate('c') . " [$source] $message " . json_encode($context) . "\n",
                FILE_APPEND
            );
        }
    }

    public static function audit(?int $operatorId, string $action, ?string $entity = null, ?int $entityId = null, ?string $details = null): void
    {
        try {
            Db::exec(
                'INSERT INTO audit_log (operator_id, action, entity, entity_id, details, ip) VALUES (?,?,?,?,?,?)',
                [$operatorId, substr($action, 0, 60), $entity, $entityId, $details !== null ? substr($details, 0, 2000) : null, Http::ip()]
            );
        } catch (\Throwable $e) {
            self::error('audit', $e->getMessage());
        }
    }
}
