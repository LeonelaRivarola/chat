<?php
declare(strict_types=1);

namespace Chat\Services;

use Chat\Core\Config;
use Chat\Core\Db;
use Chat\Core\Log;

/**
 * Atenciones (para reportes). Una atencion empieza con el primer mensaje del cliente cuando no hay otra abierta
 * y termina cuando un operador resuelve la conversacion o cuando pasan EPISODE_IDLE_HOURS sin mensajes.
 * Es solo un registro interno: no cambia el estado de la conversacion ni lo que ven los operadores.
 *
 * Resultado de una atencion cerrada:
 *   resuelta por la IA  = respondio la IA, sin derivacion y sin mensajes de operadores
 *   derivada            = la IA la paso a una persona (handoff_area)
 *   operador            = respondio una persona (sin derivacion de la IA)
 *   sin respuesta       = nadie respondio
 */
final class Episodes
{
    public static function idleHours(): int
    {
        return max(1, (int) Config::get('EPISODE_IDLE_HOURS', '3'));
    }

    /** $kind: in (cliente) | ai | op (operador o telefono). $at en UTC (Y-m-d H:i:s). */
    public static function track(int $convId, string $kind, ?string $at = null): void
    {
        try {
            $at ??= gmdate('Y-m-d H:i:s');
            $ep = Db::one('SELECT id, last_activity_at, first_response_at FROM conversation_episodes WHERE conversation_id = ? AND closed_at IS NULL ORDER BY id DESC LIMIT 1', [$convId]);
            if ($ep && strtotime($ep['last_activity_at'] . ' UTC') < strtotime($at . ' UTC') - self::idleHours() * 3600) {
                self::close((int) $ep['id'], 'idle', null);
                $ep = null;
            }
            if (!$ep) {
                if ($kind !== 'in' && $kind !== 'op') {
                    return; // la IA nunca abre una atencion
                }
                Db::exec('INSERT INTO conversation_episodes (conversation_id, opened_at, last_activity_at) VALUES (?, ?, ?)', [$convId, $at, $at]);
                $ep = ['id' => (int) Db::val('SELECT MAX(id) FROM conversation_episodes WHERE conversation_id = ?', [$convId]), 'first_response_at' => null];
            }
            $col = ['in' => 'in_count', 'ai' => 'ai_count', 'op' => 'op_count'][$kind] ?? null;
            if ($col === null) {
                return;
            }
            Db::exec(
                "UPDATE conversation_episodes SET $col = $col + 1, last_activity_at = GREATEST(last_activity_at, ?),
                        first_response_at = IF(? <> 'in' AND first_response_at IS NULL, ?, first_response_at) WHERE id = ?",
                [$at, $kind, $at, $ep['id']]
            );
        } catch (\PDOException $e) {
            if (!in_array($e->errorInfo[0] ?? '', ['42S02', '42S22'], true)) {   // sin migracion 008: no se registra
                Log::error('episodes', $e->getMessage());
            }
        }
    }

    public static function handoff(int $convId, string $area): void
    {
        try {
            Db::exec('UPDATE conversation_episodes SET handoff_area = ? WHERE conversation_id = ? AND closed_at IS NULL', [$area, $convId]);
        } catch (\PDOException $e) {
            // sin migracion 008
        }
    }

    /** Un operador marco la conversacion como resuelta. */
    public static function resolved(int $convId, ?int $opId): void
    {
        try {
            foreach (Db::all('SELECT id FROM conversation_episodes WHERE conversation_id = ? AND closed_at IS NULL', [$convId]) as $r) {
                self::close((int) $r['id'], 'resolved', $opId);
            }
        } catch (\PDOException $e) {
            // sin migracion 008
        }
    }

    /** Cierra (internamente) las atenciones sin mensajes desde hace EPISODE_IDLE_HOURS. Lo llama el cron. */
    public static function closeIdle(): int
    {
        try {
            return Db::exec(
                "UPDATE conversation_episodes SET closed_at = last_activity_at + INTERVAL " . self::idleHours() . " HOUR, close_reason = 'idle'
                 WHERE closed_at IS NULL AND last_activity_at < UTC_TIMESTAMP() - INTERVAL " . self::idleHours() . " HOUR"
            );
        } catch (\PDOException $e) {
            return 0;
        }
    }

    private static function close(int $id, string $reason, ?int $opId): void
    {
        $closedAt = $reason === 'idle' ? 'last_activity_at + INTERVAL ' . self::idleHours() . ' HOUR' : 'GREATEST(UTC_TIMESTAMP(), last_activity_at)';
        Db::exec("UPDATE conversation_episodes SET closed_at = $closedAt, close_reason = ?, closed_by = ? WHERE id = ? AND closed_at IS NULL",
            [$reason, $opId, $id]);
    }
}
