<?php
declare(strict_types=1);

namespace Chat\Core;

final class Http
{
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function error(string $message, int $status = 400, array $extra = []): never
    {
        self::json(['error' => $message] + $extra, $status);
    }

    /** Cuerpo de la peticion: JSON o formulario. */
    public static function body(): array
    {
        $ct = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($ct, 'application/json') !== false) {
            $d = json_decode(file_get_contents('php://input') ?: '', true);
            return is_array($d) ? $d : [];
        }
        return $_POST;
    }

    public static function iso(?string $dt): ?string
    {
        return $dt ? str_replace(' ', 'T', $dt) . 'Z' : null;
    }

    /**
     * IP del visitante. Tras Cloudflare Tunnel todas las conexiones llegan desde 127.0.0.1:
     * con TRUST_PROXY=1 se usa CF-Connecting-IP (solo si el servidor NO es accesible sin pasar por Cloudflare).
     */
    public static function ip(): string
    {
        if (Config::get('TRUST_PROXY') === '1') {
            $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
            if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
                return substr($cf, 0, 45);
            }
        }
        return substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
    }

    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; "
            . "style-src 'self'; script-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        if (Auth::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }
}
