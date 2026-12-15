<?php
declare(strict_types=1);

namespace Chat\Services\Ai;

/**
 * Aviso local "hay trabajo para la IA", sin pasar por la base de datos.
 * El webhook escribe un archivo en storage/ y bin/ai-worker.php lo lee cada segundo (lectura local, gratis):
 * asi el servicio responde enseguida sin tener que consultar la base cada segundo (cada consulta consume RUs de TiDB).
 * Si el aviso se pierde (otro servidor, permisos), el servicio igual revisa la base cada AI_IDLE_CHECK_SECONDS.
 */
final class Wake
{
    public static function file(): string
    {
        return \defined('ROOT') ? ROOT . '/storage/ai-wake' : \dirname(__DIR__, 3) . '/storage/ai-wake';
    }

    public static function ping(): void
    {
        @file_put_contents(self::file(), sprintf('%.6f-%d', microtime(true), getmypid()), LOCK_EX);
    }

    public static function read(): string
    {
        $v = @file_get_contents(self::file());
        return $v === false ? '' : $v;
    }
}
