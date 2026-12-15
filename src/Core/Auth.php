<?php
declare(strict_types=1);

namespace Chat\Core;

final class Auth
{
    private const IDLE_SECONDS = 43200; // 12 h sin actividad (lo aplica DbSessionHandler)
    private static ?array $user = null;

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        return Config::get('TRUST_PROXY') === '1' && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', (string) self::IDLE_SECONDS);
        // Sesiones en la base: varios servidores web comparten el login (ver DbSessionHandler).
        session_set_save_handler(new DbSessionHandler(self::IDLE_SECONDS), true);
        session_name('chatsid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    /** Id del usuario de la sesion, sin consultar la base (solo para la consulta liviana de novedades). */
    public static function uid(): int
    {
        self::start();
        return (int) ($_SESSION['uid'] ?? 0);
    }

    /** Usuario actual leido siempre de la base (respeta bajas y cambios de rol al instante). */
    public static function user(): ?array
    {
        self::start();
        if (self::$user !== null) {
            return self::$user;
        }
        $id = (int) ($_SESSION['uid'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $u = Db::one('SELECT id, name, email, role, department_id, is_active FROM operators WHERE id = ?', [$id]);
        if (!$u || !$u['is_active']) {
            self::logout();
            return null;
        }
        return self::$user = $u;
    }

    public static function require(): array
    {
        $u = self::user();
        if (!$u) {
            Http::error('No autenticado', 401);
        }
        return $u;
    }

    /** @param string[] $roles */
    public static function requireRole(array $roles): array
    {
        $u = self::require();
        if (!in_array($u['role'], $roles, true)) {
            Http::error('No tenes permiso para esta accion', 403);
        }
        return $u;
    }

    /** @return array|string usuario o mensaje de error */
    public static function login(string $email, string $password): array|string
    {
        self::start();
        $email = strtolower(trim($email));
        $ip = Http::ip();

        $byEmail = (int) Db::val('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE', [$email]);
        $byIp = (int) Db::val('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE', [$ip]);
        if ($byEmail >= 5 || $byIp >= 20) {
            return 'Demasiados intentos. Espera 15 minutos.';
        }

        $u = Db::one('SELECT * FROM operators WHERE email = ?', [$email]);
        // Hash ficticio para que el tiempo de respuesta no revele si el usuario existe.
        $hash = $u['password_hash'] ?? '$2y$10$usesomesillystringforsalt.abcdefghijklmnopqrstuvwxyz012';
        $ok = password_verify($password, $hash) && $u && $u['is_active'];

        if (!$ok) {
            Db::exec('INSERT INTO login_attempts (ip, email) VALUES (?,?)', [$ip, $email]);
            Log::audit($u['id'] ?? null, 'login_failed', 'operator', $u['id'] ?? null, $email);
            return 'Email o contrasena incorrectos.';
        }

        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            Db::exec('UPDATE operators SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
        }
        Db::exec('DELETE FROM login_attempts WHERE email = ?', [$email]);
        Db::exec('UPDATE operators SET last_login_at = UTC_TIMESTAMP() WHERE id = ?', [$u['id']]);

        session_regenerate_id(true);
        $_SESSION['uid'] = (int) $u['id'];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        Log::audit((int) $u['id'], 'login', 'operator', (int) $u['id']);
        self::$user = null;
        return self::user() ?? 'No se pudo iniciar sesion.';
    }

    public static function logout(): void
    {
        self::start();
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        self::$user = null;
    }

    public static function csrf(): string
    {
        self::start();
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function checkCsrf(?string $token = null): void
    {
        self::start();
        $token ??= $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (empty($_SESSION['csrf']) || !is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
            Http::error('Token CSRF invalido. Recarga la pagina.', 419);
        }
    }
}
