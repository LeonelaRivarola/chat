<?php
declare(strict_types=1);

namespace Chat\Core;

use PDO;

/**
 * Sesiones PHP guardadas en la base de datos: varios servidores web comparten el login.
 * No usa bloqueo de sesion; para no "resucitar" una sesion cerrada por una peticion concurrente,
 * solo escribe datos cuando cambian (login, logout, token CSRF). El resto de las peticiones apenas renuevan la marca de actividad.
 */
final class DbSessionHandler implements \SessionHandlerInterface
{
    private string $loaded = '';
    private string $loadedId = '';
    private int $loadedAt = 0;

    public function __construct(private int $ttl)
    {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $this->loaded = '';
        $this->loadedId = $id;
        $row = Db::one('SELECT data, updated_at FROM sessions WHERE id = ?', [$id]);
        if (!$row) {
            return '';
        }
        $this->loadedAt = (int) strtotime($row['updated_at'] . ' UTC');
        if ($this->loadedAt < time() - $this->ttl) {
            Db::exec('DELETE FROM sessions WHERE id = ?', [$id]);
            return '';
        }
        return $this->loaded = (string) $row['data'];
    }

    public function write(string $id, string $data): bool
    {
        if ($id === $this->loadedId && $data === $this->loaded) {
            if ($data !== '' && time() - $this->loadedAt > 60) {
                Db::exec('UPDATE sessions SET updated_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
            }
            return true;
        }
        $st = Db::pdo()->prepare('INSERT INTO sessions (id, data, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at)');
        $st->bindValue(1, $id);
        $st->bindValue(2, $data, PDO::PARAM_LOB);
        $st->execute();
        if (random_int(1, 200) === 1) {
            $this->gc($this->ttl);
        }
        return true;
    }

    public function destroy(string $id): bool
    {
        Db::exec('DELETE FROM sessions WHERE id = ?', [$id]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return Db::exec('DELETE FROM sessions WHERE updated_at < UTC_TIMESTAMP() - INTERVAL ' . (int) $max_lifetime . ' SECOND');
    }
}
